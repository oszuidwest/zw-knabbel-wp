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
const unsaved = 'The text has changes that are not saved.';
// The radio text route, not its generate route.
const radioPath = /radio-text(?:[?&]|$)/;
// A test that is refused a save on purpose; Chrome logs every 409.
const refusedSave =
    /^console\.error: Failed to load resource: the server responded with a status of 409 \(Conflict\) \(.*knabbel%2Fv1%2Fposts%2F\d+%2Fradio-text/;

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

function radioTextField(box: Locator): Locator {
    return box.getByLabel('Text for the newsreader');
}

/** Save the text as a colleague in another window would, straight to the API. */
async function saveAsColleague(
    page: Page,
    postID: number,
    text: string,
    base: string,
): Promise<void> {
    await page.evaluate(
        ({ id, text, base }) =>
            window.wp.apiFetch({
                path: `/knabbel/v1/posts/${id}/radio-text`,
                method: 'PUT',
                data: { text, base_text: base },
            }),
        { id: postID, text, base },
    );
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

        test('redacteur past de radiotekst aan in de meta box en Babbel heeft hem meteen', async ({
            page,
        }) => {
            const editedText = 'Een nieuw bericht. '.repeat(22).trim();
            const box = await openRadioNewsBox(page, postID);
            const textarea = radioTextField(box);
            // The box reads the story from Babbel.
            await expect(textarea).toHaveValue(generatedText);
            await expect(box).toContainText('Babbel: Draft');
            await expect(textarea).toHaveAccessibleDescription(
                'Words: 2 (guideline: 40)',
            );

            await textarea.fill(editedText);
            await expect(textarea).toHaveAccessibleDescription(
                /^Words: 66 \(guideline: 40\)/,
            );
            // Leaving with unsaved typing asks first.
            await Promise.all([
                page.waitForEvent('dialog').then((dialog) => dialog.dismiss()),
                page.evaluate(() => window.location.reload()),
            ]);
            // The flag goes to Babbel at once and keeps the typing.
            const breaking = box.getByLabel('Breaking news');
            await breaking.click();
            await expect(breaking).toBeChecked();
            await expect(textarea).toHaveValue(editedText);
            expect((await getBabbelStory(storyID)).is_breaking).toBe(true);

            await box.getByRole('button', { name: 'Save text' }).click();
            await expect(box).not.toContainText(unsaved);
            // Saving the text does not make the post itself dirty.
            expect(
                await page.evaluate(() =>
                    window.wp.data.select('core/editor').isEditedPostDirty(),
                ),
            ).toBe(false);
            await box.screenshot({
                path: test.info().outputPath('meta-box.png'),
            });

            // No run: Babbel has the text already.
            expect((await controlStory(page, postID, 'inspect')).pending).toBe(
                0,
            );
            const story = await getBabbelStory(storyID);
            expect(story.text).toBe(editedText);
            expect(story.metadata?.original_speech_text).toBe(generatedText);
        });

        test('een collega slaat eerder op; de redacteur overschrijft of neemt de huidige tekst', async ({
            page,
            expectedBrowserErrors,
        }) => {
            expectedBrowserErrors.push(refusedSave);
            const box = await openRadioNewsBox(page, postID);
            const textarea = radioTextField(box);
            const save = box.getByRole('button', { name: 'Save text' });
            const opened = await textarea.inputValue();
            const mine = 'Mijn versie, getypt terwijl een collega opslaat.';
            const colleague =
                'Opgeslagen door een collega in een ander venster.';

            await textarea.fill(mine);
            await saveAsColleague(page, postID, colleague, opened);
            await save.click();
            await expect(box).toContainText(
                'The text changed since you opened it.',
            );
            await expect(box.locator('blockquote')).toHaveText(colleague);
            await expect(textarea).toHaveValue(mine);
            const [retry] = await Promise.all([
                page.waitForRequest(radioPath),
                box
                    .getByRole('button', { name: 'Overwrite with my text' })
                    .click(),
            ]);
            expect(retry.postDataJSON()).toEqual({
                text: mine,
                base_text: colleague,
            });
            await expect(box.locator('blockquote')).toHaveCount(0);
            await expect(box).not.toContainText(unsaved);
            expect((await getBabbelStory(storyID)).text).toBe(mine);

            await textarea.fill('Nog een versie van mij.');
            await saveAsColleague(page, postID, colleague, mine);
            await save.click();
            await expect(box.locator('blockquote')).toHaveText(colleague);
            await box
                .getByRole('button', { name: 'Use the current text' })
                .click();
            await expect(textarea).toHaveValue(colleague);
            await expect(box).not.toContainText(unsaved);
            expect((await getBabbelStory(storyID)).text).toBe(colleague);
        });

        test('opslaan over een opgenomen verhaal vraagt eerst', async ({
            page,
            expectedBrowserErrors,
        }) => {
            expectedBrowserErrors.push(refusedSave);
            const box = await openRadioNewsBox(page, postID);
            const textarea = radioTextField(box);
            const save = box.getByRole('button', { name: 'Save text' });
            const opened = await textarea.inputValue();
            const changed = 'Tekst die afwijkt van de opname.';
            await textarea.fill(changed);
            // Suite E2E covers the real recorded check; here the server refuses
            // as for a recorded story, so only the confirmed retry gets through.
            await page.route(
                radioPath,
                (route) =>
                    route.fulfill({
                        status: 409,
                        json: {
                            code: 'knabbel_radio_text_recorded',
                            message: 'The story has been recorded.',
                            data: { status: 409 },
                        },
                    }),
                { times: 2 },
            );

            const [warning] = await Promise.all([
                page.waitForEvent('dialog').then(async (dialog) => {
                    await dialog.dismiss();
                    return dialog.message();
                }),
                save.click(),
            ]);
            expect(warning).toContain('differ from the recording');
            await expect(save).toBeEnabled();
            await expect(textarea).toHaveValue(changed);

            const [retry] = await Promise.all([
                page.waitForRequest(
                    (request) =>
                        radioPath.test(request.url()) &&
                        request.postDataJSON()?.confirm_recorded === true,
                ),
                page.waitForEvent('dialog').then((dialog) => dialog.accept()),
                save.click(),
            ]);
            expect(retry.postDataJSON()).toEqual({
                text: changed,
                base_text: opened,
                confirm_recorded: true,
            });
            await expect(box).not.toContainText(unsaved);
            expect((await getBabbelStory(storyID)).text).toBe(changed);
        });

        test('redacteur genereert een voorstel dat pas bij opslaan naar Babbel gaat', async ({
            page,
        }) => {
            const box = await openRadioNewsBox(page, postID);
            const textarea = radioTextField(box);
            const opened = await textarea.inputValue();
            const regenerate = box.getByRole('button', {
                name: 'Generate again',
            });

            // Generating over typing asks first; declining keeps the typing.
            const own = 'Eigen versie van de redactie.';
            await textarea.fill(own);
            await Promise.all([
                page.waitForEvent('dialog').then((dialog) => dialog.dismiss()),
                regenerate.click(),
            ]);
            await expect(textarea).toHaveValue(own);
            await Promise.all([
                page.waitForEvent('dialog').then((dialog) => dialog.accept()),
                regenerate.click(),
            ]);
            await expect(textarea).toHaveValue(generatedText);
            await expect(box).toContainText(unsaved);
            // Only a suggestion: Babbel keeps the saved text.
            expect((await getBabbelStory(storyID)).text).toBe(opened);

            await box.getByRole('button', { name: 'Save text' }).click();
            await expect(box).not.toContainText(unsaved);
            const story = await getBabbelStory(storyID);
            expect(story.text).toBe(generatedText);
            expect(story.metadata?.original_speech_text).toBe(generatedText);
        });

        test('een tekst op een concept gaat mee bij publicatie en de box toont daarna het verhaal', async ({
            page,
        }) => {
            const box = await openRadioNewsBox(page);
            await page.evaluate(
                ({ content }) => {
                    const { blocks, data } = window.wp;
                    data.dispatch('core/editor').editPost({
                        title: 'Concept met eigen leestekst',
                    });
                    data.dispatch('core/block-editor').insertBlocks(
                        blocks.createBlock('core/paragraph', { content }),
                    );
                },
                { content: originalContent },
            );
            await radioNewsSwitch(box).check();
            await savePost(page);
            const draftID = await currentPostID(page);
            const own = 'Zelf geschreven voor de uitzending.';
            await radioTextField(box).fill(own);
            await box.getByRole('button', { name: 'Save text' }).click();
            await expect(box).not.toContainText(unsaved);

            await page.evaluate(() =>
                window.wp.data
                    .dispatch('core/editor')
                    .editPost({ status: 'publish' }),
            );
            await savePost(page);
            expect(
                (await controlStory(page, draftID, 'run')).state.status,
            ).toBe('sent');
            // The box reads the new story once the run is done, without a reload.
            await expect(box).toContainText('Babbel: Draft');
            await expect(radioTextField(box)).toHaveValue(own);
        });
    });
