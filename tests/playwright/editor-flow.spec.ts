import type { Locator, Page } from '@playwright/test';
import { expect, test } from './fixtures';
import {
    BABBEL_ADMIN,
    babbelStoryStatus,
    controlStory,
    currentPostID,
    disposeBabbelContext,
    getBabbelStory,
    openEditor,
    openSidebar,
    radioNewsBox,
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

const settingsURL = '/wp-admin/admin.php?page=zw-knabbel-wp-settings';

async function submitSettings(page: Page): Promise<void> {
    await Promise.all([
        page.waitForURL(/\/wp-admin\/admin\.php\?page=zw-knabbel-wp-settings/),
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
        // Core's notice at the top of the editor, outside the meta box.
        top: page
            .locator('.components-notice:not(.knabbel-sync-notice)')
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
            await expect(radioNewsSwitch(page)).toBeChecked();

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
            await expect(radioNewsSwitch(page)).not.toBeChecked();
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

        test('redacteur past de radiotekst aan in de meta box en de run stuurt hem naar Babbel', async ({
            page,
        }) => {
            const editedText =
                'De redactie heeft deze radiotekst in de meta box herschreven.';
            await openEditor(page, postID);
            const box = radioNewsBox(page);
            const panel = box.locator('.knabbel-radio-text');
            const textarea = panel.getByLabel('Text for the newsreader');
            // The box reads the story from Babbel.
            await expect(textarea).toHaveValue(generatedText);
            await expect(panel.locator('.knabbel-story-badge')).toHaveText(
                'Draft',
            );
            await expect(panel).toContainText('2 words (guideline: 65)');

            // The newsreader is Knabbel's choice, so the box offers none.
            await expect(
                box.getByLabel('Newsreader', { exact: true }),
            ).toHaveCount(0);

            // Setting the breaking flag while typing keeps the text being typed.
            await textarea.fill(editedText);
            // The toggle shows the saved state, so it turns on once the choice is stored.
            await panel.getByLabel('Breaking news').click();
            await expect(panel.getByLabel('Breaking news')).toBeChecked();
            await expect(panel).toContainText('Waiting to be sent to Babbel.');
            await expect(textarea).toHaveValue(editedText);
            await expect(panel).toContainText(
                'The text has changes that are not saved.',
            );

            await panel.getByRole('button', { name: 'Save text' }).click();
            await expect(panel).toContainText('Waiting to be sent to Babbel.');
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
            expect(story.text).toBe(editedText);
            expect(story.is_breaking).toBe(true);
            expect(story.metadata?.original_speech_text).toBe(generatedText);
        });

        test('redacteur genereert de tekst in de meta box voordat het bericht live staat', async ({
            page,
        }) => {
            await openEditor(page);
            await page.evaluate(() =>
                window.wp.data.dispatch('core/editor').editPost({
                    title: 'Browser E2E concept met radiotekst',
                    content:
                        '<!-- wp:paragraph --><p>Een concept waarvan de radiotekst vooraf klaarstaat.</p><!-- /wp:paragraph -->',
                }),
            );
            await setBabbelEnabled(page, true);
            const panel = radioNewsBox(page).locator('.knabbel-radio-text');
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
                'Sent to Babbel once the article is published.',
            );

            // Generating again over an edit asks first; declining keeps the edit.
            await textarea.fill('Eigen versie van de redactie.');
            await panel.getByRole('button', { name: 'Save text' }).click();
            await expect(panel).not.toContainText(
                'The text has changes that are not saved.',
            );
            page.once('dialog', (dialog) => dialog.dismiss());
            await panel.getByRole('button', { name: 'Generate again' }).click();
            await expect(textarea).toHaveValue('Eigen versie van de redactie.');
            page.once('dialog', (dialog) => dialog.accept());
            await panel.getByRole('button', { name: 'Generate again' }).click();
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
            await openEditor(page, draftID);
            await expect(panel.locator('.knabbel-story-badge')).toHaveText(
                'Draft',
            );
            await expect(textarea).toHaveValue(generatedText);
        });

        test('de vergelijking zet de AI-tekst naast de tekst in Babbel', async ({
            page,
        }) => {
            // No cross-fade between admin pages in the screenshots.
            await page.emulateMedia({ reducedMotion: 'reduce' });
            await page.goto('/wp-admin/admin.php?page=knabbel-radionieuws');
            await expect(
                page.getByRole('heading', { name: 'AI and broadcast texts' }),
            ).toBeVisible();
            // The text the meta box rewrote shares no word with the AI text.
            const row = page
                .locator('.knabbel-audit-table tr')
                .filter({ hasText: 'Browser E2E titel tijdens fout' });
            await expect(row.locator('.knabbel-audit-badge')).toHaveText(
                'Rewritten',
            );
            await page.screenshot({
                path: test.info().outputPath('comparison.png'),
                fullPage: true,
            });

            await page
                .locator('.knabbel-audit-filter')
                .getByRole('link', { name: /^Rewritten/ })
                .click();
            await expect(row).toBeVisible();
            await expect(
                page
                    .locator('.knabbel-audit-table tr')
                    .filter({ hasText: 'Browser E2E concept met radiotekst' }),
            ).toHaveCount(0);

            await row.getByRole('link', { name: 'View' }).click();
            const diff = page.locator('table.diff');
            await expect(diff).toContainText(generatedText);
            await expect(diff).toContainText('in de meta box herschreven');
            await page.screenshot({
                path: test.info().outputPath('comparison-detail.png'),
                fullPage: true,
            });
            await page.getByRole('link', { name: 'Edit post' }).click();
            await expect(page).toHaveURL(
                new RegExp(`post=${postID}&action=edit`),
            );
        });

        test('een collega slaat op terwijl de redacteur typt; breaking omzetten verschuift de basis niet en opslaan geeft een conflict', async ({
            page,
            expectedBrowserErrors,
        }) => {
            // The refused save is the point of this test; Chrome logs every 409.
            expectedBrowserErrors.push(
                /^console\.error: Failed to load resource: the server responded with a status of 409 \(Conflict\) \(.*knabbel%2Fv1%2Fposts%2F\d+%2Fradio-text/,
            );
            await openEditor(page, postID);
            const panel = radioNewsBox(page).locator('.knabbel-radio-text');
            const textarea = panel.getByLabel('Text for the newsreader');
            await expect(textarea).not.toHaveValue('');
            const opened = await textarea.inputValue();
            const breaking = panel.getByLabel('Breaking news');
            const wasBreaking = await breaking.isChecked();

            const mine = 'Mijn versie, getypt terwijl een collega opslaat.';
            const colleague =
                'Opgeslagen door een collega in een ander venster.';
            await textarea.fill(mine);
            // The colleague's panel opened on the same text and saves first.
            await page.evaluate(
                ({ id, base, text }) =>
                    window.wp.apiFetch({
                        path: `/knabbel/v1/posts/${id}/radio-text`,
                        method: 'PUT',
                        data: { text, base_text: base },
                    }),
                { id: postID, base: opened, text: colleague },
            );

            // Changing the flag while typing must not take the colleague's text as the base of the typed one.
            await breaking.click();
            if (wasBreaking) {
                await expect(breaking).not.toBeChecked();
            } else {
                await expect(breaking).toBeChecked();
            }
            await expect(textarea).toHaveValue(mine);

            await panel.getByRole('button', { name: 'Save text' }).click();
            await expect(panel).toContainText(
                'The text changed since you opened it.',
            );
            await expect(panel.locator('blockquote')).toHaveText(colleague);
            await expect(textarea).toHaveValue(mine);

            await panel
                .getByRole('button', { name: 'Use the current text' })
                .click();
            await expect(textarea).toHaveValue(colleague);
        });

        test('het Radionieuws-menu vervangt de pagina onder Instellingen', async ({
            page,
        }) => {
            // An old bookmark still reaches the settings.
            await page.goto(
                '/wp-admin/options-general.php?page=zw-knabbel-wp-settings',
            );
            await expect(page).toHaveURL(
                /\/wp-admin\/admin\.php\?page=zw-knabbel-wp-settings$/,
            );
            const menu = page.locator('#toplevel_page_knabbel-radionieuws');
            await expect(
                menu.getByRole('link', { name: 'Comparison' }),
            ).toBeAttached();
            await expect(
                menu.getByRole('link', { name: 'Settings' }),
            ).toBeAttached();
            await expect(
                page.locator(
                    '#menu-settings a[href*="zw-knabbel-wp-settings"]',
                ),
            ).toHaveCount(0);
        });

        test('de Radionieuws-meta box staat alleen bij berichten', async ({
            page,
        }) => {
            await page.goto('/wp-admin/post-new.php?post_type=page');
            await page.waitForFunction(() =>
                window.wp?.data?.select('core/editor')?.getCurrentPostId(),
            );
            // Core's meta box area is drawn by then.
            await openSidebar(page);
            await expect(
                page.locator('.editor-post-panel__row').first(),
            ).toBeVisible();
            await expect(radioNewsBox(page)).toHaveCount(0);
        });
    });
