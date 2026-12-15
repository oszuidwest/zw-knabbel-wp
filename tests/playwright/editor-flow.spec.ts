import type { Locator, Page } from '@playwright/test';
import { expect, test } from './fixtures';
import {
    BABBEL_ADMIN,
    babbelStoryStatus,
    controlStory,
    currentPostID,
    disposeBabbelContext,
    expectBabbelEnabled,
    getBabbelStory,
    openEditor,
    openRadioNewsBox,
    openSidebar,
    radioNewsBox,
    radioNewsButton,
    radioNewsSwitch,
    savePost,
    setBabbelEnabled,
} from './utils';

const runID = Date.now().toString();
const originalTitle = `Browser E2E bericht ${runID}`;
const originalContent =
    'Dit artikel wordt volledig via de WordPress-editor gepubliceerd en naar Babbel gestuurd.';
// Keep in sync with the AI Client MU plugin and tests/e2e/suite.php.
const generatedText = 'Deterministische E2E-radiospreektekst.';
const tryAgain = { name: 'Try again' };

const settingsURL = '/wp-admin/options-general.php?page=zw-knabbel-wp-settings';

async function submitSettings(page: Page): Promise<void> {
    await Promise.all([
        page.waitForURL(
            /\/wp-admin\/options-general\.php\?page=zw-knabbel-wp-settings/,
        ),
        page.locator('button[form="knabbel-settings-form"]').click(),
    ]);
}

async function setBabbelPassword(page: Page, password: string): Promise<void> {
    await page.goto(settingsURL);
    await page
        .locator('[name="knabbel_settings[api_password]"]')
        .fill(password);
    await submitSettings(page);
}

function syncNotices(page: Page): { inline: Locator; top: Locator } {
    return {
        inline: page.locator('.knabbel-sync-notice'),
        // Core's notice at the top of the editor, outside the sidebar.
        top: page
            .locator('.editor-notices__pinned')
            .filter({ hasText: 'Babbel was not updated' }),
    };
}

test.describe
    .serial('WordPress redacteursflow', () => {
        let postID = 0;
        let storyID = '';

        test.afterAll(async () => {
            await disposeBabbelContext();
        });

        test('beheerder configureert en test de integratie via Instellingen', async ({
            page,
        }) => {
            await page.goto(settingsURL);

            const settings = {
                api_base_url: 'http://babbel:8080/api/v1',
                api_username: BABBEL_ADMIN.username,
                api_password: BABBEL_ADMIN.password,
                start_days_offset: '1',
                end_days_offset: '2',
                word_limit: '40',
            };
            for (const [key, value] of Object.entries(settings)) {
                await page
                    .locator(`[name="knabbel_settings[${key}]"]`)
                    .fill(value);
            }
            await page.getByLabel('AI Model').selectOption('openai/gpt-4.1');

            const debugMode = page.locator(
                '[name="knabbel_settings[debug_mode]"]',
            );
            if (!(await debugMode.isChecked())) {
                await page
                    .getByText('Enable Debug Mode', { exact: true })
                    .click();
            }

            // On by default; switched off here and on again below, so each save is proven.
            const updateToggles = ['update_title', 'update_dates'].map((key) =>
                page.locator(`[name="knabbel_settings[${key}]"]`),
            );
            const flip = (toggle: Locator) =>
                page.locator('label.knabbel-toggle', { has: toggle }).click();
            for (const toggle of updateToggles) {
                await expect(toggle).toBeChecked();
                await flip(toggle);
            }

            await submitSettings(page);
            await expect(
                page.locator('[name="knabbel_settings[api_base_url]"]'),
            ).toHaveValue('http://babbel:8080/api/v1');
            await expect(debugMode).toBeChecked();
            for (const toggle of updateToggles) {
                await expect(toggle).not.toBeChecked();
                await flip(toggle);
            }
            await submitSettings(page);
            for (const toggle of updateToggles) {
                await expect(toggle).toBeChecked();
            }
            await expect(
                page.getByRole('link', { name: 'Manage AI providers' }),
            ).toHaveAttribute('href', /options-connectors\.php$/);
            await expect(page.getByLabel('AI Model')).toHaveValue(
                'openai/gpt-4.1',
            );
            await expect(
                page.getByLabel('Speech Text Generation Prompt'),
            ).toBeVisible();
            await expect(
                page.locator('[name="knabbel_settings[few_shot_count]"]'),
            ).toHaveCount(0);

            await page.locator('#test-babbel-api').click();
            await expect(page.locator('#api-test-result')).toHaveClass(
                /success/,
            );
            await expect(page.locator('#api-test-result')).toContainText(
                /admin/i,
            );
        });

        test('redacteur publiceert een bericht en laat de wachtrij het naar Babbel sturen', async ({
            page,
        }) => {
            await openEditor(page);
            await page.evaluate(
                ({ title, content }) => {
                    const { blocks, data } = window.wp;
                    data.dispatch('core/editor').editPost({
                        title,
                        status: 'publish',
                    });
                    data.dispatch('core/block-editor').insertBlocks(
                        blocks.createBlock('core/paragraph', { content }),
                        undefined,
                        undefined,
                        // Keep the Post tab open in the sidebar.
                        false,
                    );
                },
                { title: originalTitle, content: originalContent },
            );
            await setBabbelEnabled(page, true);

            await savePost(page);
            postID = await currentPostID(page);
            // The save only queues a run.
            const queued = await controlStory(page, postID, 'inspect');
            expect(queued.pending).toBe(1);
            expect(queued.state).toEqual({});

            const result = await controlStory(page, postID, 'run');
            expect(result.state.status).toBe('sent');
            storyID = result.state.story_id || '';

            await openEditor(page, postID);
            await expect(
                page.locator('.knabbel-status-badge.sent'),
            ).toBeAttached();
            await expectBabbelEnabled(page, true);

            const story = await getBabbelStory(storyID);
            expect(story.title).toBe(originalTitle);
            expect(story.text).toBe(generatedText);
            expect(story.metadata?.wordpress_id).toBe(postID);
        });

        test('redacteur schakelt Babbel uit en herstelt daarna hetzelfde verhaal', async ({
            page,
        }) => {
            await openEditor(page, postID);
            await setBabbelEnabled(page, false);
            await savePost(page);
            expect((await controlStory(page, postID, 'run')).state.status).toBe(
                'deleted',
            );
            expect(await babbelStoryStatus(storyID)).toBe(404);

            await openEditor(page, postID);
            // With the setting off there is no box; the Summary row is the switch.
            await expect(radioNewsBox(page)).toHaveCount(0);
            await expectBabbelEnabled(page, false);
            await setBabbelEnabled(page, true);
            await savePost(page);
            expect((await controlStory(page, postID, 'run')).state.status).toBe(
                'sent',
            );
            await getBabbelStory(storyID);
        });

        test('redacteur ziet een Babbel-fout na de run zonder herladen en probeert opnieuw met de knop', async ({
            page,
        }) => {
            const { inline, top } = syncNotices(page);
            const message =
                'Login failed: API error: HTTP 401 - Invalid username or password';

            await setBabbelPassword(page, 'definitely-wrong-password');
            try {
                await openEditor(page, postID);
                await openSidebar(page);
                await expect(inline).toHaveCount(0);
                await page.evaluate(() =>
                    window.wp.data
                        .dispatch('core/editor')
                        .editPost({ title: 'Browser E2E titel tijdens fout' }),
                );
                await savePost(page);
                // The save only queues the run. The open editor checks back
                // and shows its error without a reload.
                await controlStory(page, postID, 'run');
                await expect(inline).toContainText(message);
                await expect(top).toContainText(message);
                expect(
                    await page.evaluate(() =>
                        window.wp.data
                            .select('core/editor')
                            .isEditedPostDirty(),
                    ),
                ).toBe(false);
            } finally {
                await setBabbelPassword(page, BABBEL_ADMIN.password);
            }

            await openEditor(page, postID);
            await openSidebar(page);
            await expect(inline).toContainText('Babbel was not updated');
            await expect(inline).toContainText(message);
            await expect(top).toContainText(message);
            await expect(top.getByRole('button', tryAgain)).toBeVisible();

            // A published post without a change cannot be saved the usual way,
            // but the button can. The queued run hides the error at once.
            expect(
                await page.evaluate(() =>
                    window.wp.data.select('core/editor').isEditedPostDirty(),
                ),
            ).toBe(false);
            await inline.getByRole('button', tryAgain).click();
            await expect(inline).toHaveCount(0);
            await expect(top).toHaveCount(0);
            expect((await controlStory(page, postID, 'run')).state.status).toBe(
                'sent',
            );
            expect((await getBabbelStory(storyID)).title).toBe(
                'Browser E2E titel tijdens fout',
            );
        });

        test('de Radionieuws-regel staat alleen bij berichten', async ({
            page,
        }) => {
            await page.goto('/wp-admin/post-new.php?post_type=page');
            await page.waitForFunction(() =>
                window.wp?.data?.select('core/editor')?.getCurrentPostId(),
            );
            await openSidebar(page);
            // Wait for core's Summary rows first.
            // Not by role: a welcome guide can hide the sidebar from the
            // accessibility tree, which would make this pass without checking.
            const summary = page.locator('.editor-post-summary');
            await expect(
                summary.getByText('Status', { exact: true }),
            ).toBeVisible();
            await expect(
                summary.getByText('Radio News', { exact: true }),
            ).toHaveCount(0);
        });

        test('beheerder zet de spreektekst aan en Radio News verhuist naar de meta box', async ({
            page,
        }) => {
            await page.goto(settingsURL);
            const setting = page.locator(
                '[name="knabbel_settings[speech_text_box]"]',
            );
            await expect(setting).not.toBeChecked();
            await page
                .locator('label.knabbel-toggle', { has: setting })
                .click();
            await submitSettings(page);
            await expect(setting).toBeChecked();

            const box = await openRadioNewsBox(page, postID);
            await openSidebar(page);
            await expect(
                page
                    .locator('.editor-post-summary')
                    .getByText('Status', { exact: true }),
            ).toBeVisible();
            await expect(radioNewsButton(page)).toHaveCount(0);
            await expect(radioNewsSwitch(box)).toBeChecked();
            const textarea = box.getByLabel('Text for the newsreader');
            await expect(textarea).toHaveValue(generatedText);
            await radioNewsSwitch(box).uncheck();
            await expect(textarea).toHaveCount(0);
            await savePost(page);
            expect((await controlStory(page, postID, 'run')).state.status).toBe(
                'deleted',
            );
            await radioNewsSwitch(box).check();
            await expect(box).toContainText(
                'Save the post to enable Radio News.',
            );
            await savePost(page);
            expect((await controlStory(page, postID, 'run')).state.status).toBe(
                'sent',
            );

            // Only posts get the box.
            await page.goto('/wp-admin/post-new.php?post_type=page');
            await page.waitForFunction(() =>
                window.wp?.data?.select('core/editor')?.getCurrentPostId(),
            );
            await expect(radioNewsBox(page)).toHaveCount(0);
        });

        test('redacteur past de radiotekst aan in de meta box en de run stuurt hem naar Babbel', async ({
            page,
        }) => {
            const editedText = 'Een nieuw bericht. '.repeat(22).trim();
            const box = await openRadioNewsBox(page, postID);
            const textarea = box.getByLabel('Text for the newsreader');
            // The box reads the story from Babbel.
            await expect(textarea).toHaveValue(generatedText);
            await expect(box).toContainText('Babbel: Draft');
            await expect(textarea).toHaveAccessibleDescription(
                'Words: 2 (guideline: 40)',
            );

            // The newsreader is Knabbel's choice, so the box offers none.
            await expect(
                box.getByLabel('Newsreader', { exact: true }),
            ).toHaveCount(0);

            // Setting the breaking flag while typing keeps the text being typed.
            await textarea.click();
            await textarea.fill(editedText);
            await expect(textarea).toHaveAccessibleDescription(
                /^Words: 66 \(guideline: 40\)/,
            );
            await Promise.all([
                page.waitForEvent('dialog').then((dialog) => dialog.dismiss()),
                page.evaluate(() => window.location.reload()),
            ]);
            // The real API's recorded flag is covered by E2E-028.
            await page.route(
                /radio-text(?:[?&]|$)/,
                async (route) => {
                    const response = await route.fetch();
                    const json = await response.json();
                    json.story.has_audio = true;
                    await route.fulfill({ response, json });
                },
                { times: 1 },
            );
            // The toggle shows the saved state, so it turns on once the choice is stored.
            await box.getByLabel('Breaking news').click();
            await expect(box.getByLabel('Breaking news')).toBeChecked();
            const waiting = box.getByText('Waiting to be sent to Babbel.');
            await expect(waiting).toBeVisible();
            await expect(
                box.getByRole('button', { name: 'Reload' }),
            ).toBeVisible();
            await expect(textarea).toHaveValue(editedText);
            await expect(box).toContainText(
                'The text has changes that are not saved.',
            );

            await expect(box).toContainText('Babbel: Recorded');
            const save = box.getByRole('button', { name: 'Save text' });
            const [warning] = await Promise.all([
                page.waitForEvent('dialog').then(async (dialog) => {
                    await dialog.dismiss();
                    return dialog.message();
                }),
                save.click(),
            ]);
            expect(warning).toContain('differ from the recording');
            await expect(save).toBeEnabled();
            await Promise.all([
                page.waitForEvent('dialog').then((dialog) => dialog.accept()),
                save.click(),
            ]);
            await expect(box).not.toContainText(
                'The text has changes that are not saved.',
            );
            // Saving the text does not make the post itself dirty.
            expect(
                await page.evaluate(() =>
                    window.wp.data.select('core/editor').isEditedPostDirty(),
                ),
            ).toBe(false);
            await box.screenshot({
                path: test.info().outputPath('meta-box.png'),
            });

            expect((await controlStory(page, postID, 'run')).state.status).toBe(
                'sent',
            );
            const story = await getBabbelStory(storyID);
            await expect(waiting).toHaveCount(0);
            await expect(box.getByLabel('Breaking news')).toBeChecked();
            expect(story.text).toBe(editedText);
            expect(story.is_breaking).toBe(true);
            expect(story.metadata?.original_speech_text).toBe(generatedText);
        });

        test('redacteur genereert de tekst in de meta box voordat het bericht live staat', async ({
            page,
        }) => {
            const panel = await openRadioNewsBox(page);
            await page.evaluate(() =>
                window.wp.data.dispatch('core/editor').editPost({
                    title: 'Browser E2E concept met radiotekst',
                    content:
                        '<!-- wp:paragraph --><p>Een concept waarvan de radiotekst vooraf klaarstaat.</p><!-- /wp:paragraph -->',
                }),
            );
            await radioNewsSwitch(panel).check();
            const generate = panel.getByRole('button', {
                name: 'Generate with AI',
            });
            // The text is made from the saved article.
            await expect(generate).toBeDisabled();
            await expect(panel).toContainText('Save the article first');
            await savePost(page);
            await generate.click();
            const textarea = panel.getByLabel('Text for the newsreader');
            await expect(textarea).toHaveValue(generatedText);
            await expect(panel).toContainText(
                'Sent to Babbel once the article is published or scheduled.',
            );

            const regenerate = panel.getByRole('button', {
                name: 'Generate again',
            });
            await textarea.fill(generatedText.replace('.', '&#46; '));
            await regenerate.click();
            await expect(textarea).toHaveValue(generatedText);

            // Generating again over an edit asks first; declining keeps the edit.
            await textarea.fill('Eigen versie van de redactie.');
            await panel.getByRole('button', { name: 'Save text' }).click();
            await expect(panel).not.toContainText(
                'The text has changes that are not saved.',
            );
            await Promise.all([
                page.waitForEvent('dialog').then((dialog) => dialog.dismiss()),
                regenerate.click(),
            ]);
            await expect(textarea).toHaveValue('Eigen versie van de redactie.');
            await Promise.all([
                page.waitForEvent('dialog').then((dialog) => dialog.accept()),
                regenerate.click(),
            ]);
            await expect(textarea).toHaveValue(generatedText);

            const draftID = await currentPostID(page);
            await page.evaluate(() =>
                window.wp.data
                    .dispatch('core/editor')
                    .editPost({ status: 'publish' }),
            );
            await savePost(page);
            expect(
                (await controlStory(page, draftID, 'run')).state.status,
            ).toBe('sent');
            await panel.getByRole('button', { name: 'Reload' }).click();
            await expect(panel).toContainText('Babbel: Draft');
            await expect(textarea).toHaveValue(generatedText);
        });

        test('een collega slaat op terwijl de redacteur typt; breaking omzetten verschuift de basis niet en opslaan geeft een conflict', async ({
            page,
            expectedBrowserErrors,
        }) => {
            // The refused save is the point of this test; Chrome logs every 409.
            expectedBrowserErrors.push(
                /^console\.error: Failed to load resource: the server responded with a status of 409 \(Conflict\) \(.*knabbel%2Fv1%2Fposts%2F\d+%2Fradio-text/,
            );
            const panel = await openRadioNewsBox(page);
            await radioNewsSwitch(panel).check();
            const draftID = await currentPostID(page);
            const textarea = panel.getByLabel('Text for the newsreader');
            await expect(textarea).toHaveValue('');
            const breaking = panel.getByLabel('Breaking news');

            const mine = 'Mijn versie, getypt terwijl een collega opslaat.';
            const colleague =
                'Opgeslagen door een collega in een ander venster.';
            await textarea.fill(mine);
            await radioNewsSwitch(panel).uncheck();
            await radioNewsSwitch(panel).check();
            await expect(textarea).toHaveValue(mine);
            // The colleague's panel opened on the same text and saves first.
            const colleagueSaves = (text: string, base: string | null) =>
                page.evaluate(
                    ({ id, text, base }) =>
                        window.wp.apiFetch({
                            path: `/knabbel/v1/posts/${id}/radio-text`,
                            method: 'PUT',
                            data: { text, base_text: base },
                        }),
                    { id: draftID, text, base },
                );
            await colleagueSaves(colleague, null);

            // Changing the flag while typing must not take the colleague's text as the base of the typed one.
            await breaking.click();
            await expect(breaking).toBeChecked();
            await expect(textarea).toHaveValue(mine);
            const revised = 'Mijn herziene versie.';
            await textarea.fill(revised);

            await panel.getByRole('button', { name: 'Save text' }).click();
            await expect(panel).toContainText(
                'The text changed since you opened it.',
            );
            await expect(panel.locator('blockquote')).toHaveText(colleague);
            await expect(textarea).toHaveValue(revised);
            await textarea.fill(mine);
            await expect(
                panel.getByRole('button', { name: 'Overwrite with my text' }),
            ).toHaveCount(0);
            await panel.getByRole('button', { name: 'Save text' }).click();

            const useCurrent = panel.getByRole('button', {
                name: 'Use the current text',
            });
            await expect(useCurrent).toBeVisible();
            const latest = 'De laatste versie van mijn collega.';
            const latestInfo = await colleagueSaves(latest, colleague);
            const radioPath = /radio-text(?:[?&]|$)/;
            const clickAction = async (label: string) => {
                const [request] = await Promise.all([
                    page.waitForRequest(radioPath),
                    panel.getByRole('button', { name: label }).click(),
                ]);
                return request.postDataJSON();
            };
            const retry = await clickAction('Overwrite with my text');
            expect(retry).toEqual({ text: mine, base_text: colleague });
            await expect(panel.locator('blockquote')).toHaveText(latest);
            // E2E-026 covers parking. Give the successful read a parked notice.
            latestInfo.pending.conflict_text = 'Herzien in Knabbel.';
            const replies = [{ story_error: 'Babbel unavailable' }, latestInfo];
            await page.route(
                radioPath,
                (route) => route.fulfill({ json: replies.shift() }),
                { times: 2 },
            );
            await useCurrent.click();
            await expect(panel).toContainText('Babbel unavailable');
            await expect(textarea).toHaveValue(mine);
            await useCurrent.click();
            await expect(textarea).toHaveValue(latest);
            const expected = {
                discard_text: true,
                base_text: latest,
                seen_conflict: latestInfo.pending.conflict_text,
            };
            expect(await clickAction('Use the Babbel text')).toEqual(expected);
            await expect(panel.locator('blockquote')).toHaveCount(0);

            await textarea.fill(mine);
            latestInfo.pending.text = 'Een nog niet getoonde versie.';
            await colleagueSaves(latestInfo.pending.text, latest);
            latestInfo.pending.is_breaking = false;
            await page.route(
                radioPath,
                (route) => route.fulfill({ json: latestInfo }),
                { times: 1 },
            );
            await breaking.click();
            await expect(breaking).not.toBeChecked();
            await expect(textarea).toHaveValue(mine);
            expect(await clickAction('Send my text anyway')).toEqual({
                text: mine,
                base_text: latest,
                seen_conflict: latestInfo.pending.conflict_text,
            });
            await expect(panel.locator('blockquote')).toHaveText(
                latestInfo.pending.text,
            );
            await textarea.fill(revised);
            expect(await clickAction('Use the Babbel text')).toEqual(expected);
            await expect(textarea).toHaveValue(latestInfo.pending.text);
        });
    });
