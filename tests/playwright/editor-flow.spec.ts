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
    radioNewsButton,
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
            await expect(radioNewsButton(page)).toHaveAttribute(
                'aria-checked',
                'true',
            );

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
            await expect(radioNewsButton(page)).toHaveAttribute(
                'aria-checked',
                'false',
            );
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

        test('redacteur past de radiotekst aan in het paneel en de run stuurt hem naar Babbel', async ({
            page,
        }) => {
            const editedText =
                'De redactie heeft deze radiotekst in het paneel herschreven.';
            await openEditor(page, postID);
            await openSidebar(page);
            const panel = page.locator('.knabbel-radio-text');
            const toggle = panel.getByRole('button', { name: 'Radio text' });
            if ((await toggle.getAttribute('aria-expanded')) === 'false') {
                await toggle.click();
            }
            const textarea = panel.getByLabel('Speech text');
            // The panel reads the story from Babbel.
            await expect(textarea).toHaveValue(generatedText);

            // The newsreader is Knabbel's choice, so the panel offers none.
            await expect(panel.getByLabel('Newsreader')).toHaveCount(0);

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
            // Saving the panel does not make the post itself dirty.
            expect(
                await page.evaluate(() =>
                    window.wp.data.select('core/editor').isEditedPostDirty(),
                ),
            ).toBe(false);

            expect((await controlStory(page, postID, 'run')).state.status).toBe(
                'sent',
            );
            const story = await getBabbelStory(storyID);
            expect(story.text).toBe(editedText);
            expect(story.is_breaking).toBe(true);
            expect(story.metadata?.original_speech_text).toBe(generatedText);
        });

        test('de Radionieuws-regel staat alleen bij berichten', async ({
            page,
        }) => {
            await page.goto('/wp-admin/post-new.php?post_type=page');
            await page.waitForFunction(() =>
                window.wp?.data?.select('core/editor')?.getCurrentPostId(),
            );
            await openSidebar(page);
            // Core's own Summary rows are drawn by then.
            await expect(
                page.locator('.editor-post-panel__row').first(),
            ).toBeVisible();
            // Not by role: a welcome guide can hide the sidebar from the
            // accessibility tree, which would make this pass without checking.
            await expect(page.locator('.knabbel-post-status')).toHaveCount(0);
        });
    });
