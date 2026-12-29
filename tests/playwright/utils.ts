import {
    type APIRequestContext,
    type APIResponse,
    expect,
    type Locator,
    type Page,
    request,
} from '@playwright/test';

export interface StoryState {
    status?: string;
    story_id?: string;
}

export interface ControlResult {
    pending: number;
    state: StoryState;
}

export interface BabbelStory {
    title: string;
    text: string;
    status?: string;
    is_breaking?: boolean;
    metadata?: {
        wordpress_id?: number;
    };
}

// Keep these credentials in sync with tests/e2e/run.sh and suite.php.
export const WP_ADMIN = { username: 'admin', password: 'e2e-admin-password' };
export const BABBEL_ADMIN = { username: 'admin', password: 'admin' };

const babbelURL = process.env.PLAYWRIGHT_BABBEL_URL;
let babbelContextPromise: Promise<APIRequestContext> | undefined;

/**
 * Assert a response succeeded, using its body as the failure message.
 *
 * Redirect responses have no readable body, so fall back to the label.
 */
async function expectResponseOk(
    response: { status(): number; text(): Promise<string> },
    label: string,
): Promise<void> {
    const status = response.status();
    const detail =
        status < 400 ? label : await response.text().catch(() => label);
    expect(status, detail).toBeLessThan(400);
}

export async function login(page: Page): Promise<void> {
    await page.goto('/wp-login.php');
    const loginResponse = page.waitForResponse(
        (response) =>
            response.request().method() === 'POST' &&
            new URL(response.url()).pathname === '/wp-login.php',
    );
    const [response] = await Promise.all([
        loginResponse,
        page
            .locator('#loginform')
            .evaluate((form: HTMLFormElement, credentials) => {
                const username = form.elements.namedItem('log');
                const password = form.elements.namedItem('pwd');
                if (
                    !(username instanceof HTMLInputElement) ||
                    !(password instanceof HTMLInputElement)
                ) {
                    throw new Error('The login fields are unavailable.');
                }

                username.value = credentials.username;
                password.value = credentials.password;
                form.submit();
            }, WP_ADMIN),
    ]);
    await expectResponseOk(response, 'Login failed.');
    await expect(page).toHaveURL(/\/wp-admin\//);
}

declare global {
    interface Window {
        // biome-ignore lint/suspicious/noExplicitAny: WordPress script globals.
        wp: any;
    }
}

/**
 * Open a post, or a new one of a post type without an ID, in the block editor
 * and wait until it is ready.
 */
export async function openEditor(
    page: Page,
    postID?: number,
    postType = 'post',
): Promise<void> {
    await page.goto(
        postID
            ? `/wp-admin/post.php?post=${postID}&action=edit`
            : `/wp-admin/post-new.php?post_type=${postType}`,
    );
    await page.waitForFunction(() =>
        window.wp?.data?.select('core/editor')?.getCurrentPostId(),
    );
    // The welcome guide covers the editor on the first visit.
    await page.evaluate(() =>
        window.wp.data
            .dispatch('core/preferences')
            .set('core/edit-post', 'welcomeGuide', false),
    );
}

/** Open the speech text box, including the pane core folds by default. */
export async function openRadioNewsBox(
    page: Page,
    postID?: number,
): Promise<Locator> {
    await openEditor(page, postID);
    const metaBoxes = page.getByRole('button', {
        name: 'Meta Boxes',
        exact: true,
    });
    if ((await metaBoxes.getAttribute('aria-expanded')) === 'false') {
        // The resize handle lies over the middle of the button.
        await metaBoxes.press('Enter');
    }
    const box = radioNewsBox(page);
    await expect(box).toBeVisible();
    return box;
}

/**
 * Save the post through the editor store, as the Publish and Save buttons do.
 */
export async function savePost(page: Page): Promise<void> {
    const result = await page.evaluate(async () => {
        const { dispatch, select } = window.wp.data;
        await dispatch('core/editor').savePost();
        const editor = select('core/editor');
        return {
            failed: editor.didPostSaveRequestFail(),
            // savePost() returns without a request when there is nothing to save.
            dirty: editor.isEditedPostDirty(),
        };
    });
    expect(result, 'Post save failed.').toEqual({
        failed: false,
        dirty: false,
    });
}

export async function currentPostID(page: Page): Promise<number> {
    const postID = await page.evaluate(() =>
        window.wp.data.select('core/editor').getCurrentPostId(),
    );
    expect(postID).toBeGreaterThan(0);

    return postID;
}

export async function setBabbelEnabled(
    page: Page,
    enabled: boolean,
): Promise<void> {
    await radioNewsButton(page).click();
    await page
        .getByRole('radiogroup', { name: 'Radio News' })
        .getByRole('radio', { name: enabled ? 'Yes' : 'No' })
        .click();
    await page.keyboard.press('Escape');
    await expectBabbelEnabled(page, enabled);
}

/** Core describes the edit button with the value. */
export async function expectBabbelEnabled(
    page: Page,
    enabled: boolean,
): Promise<void> {
    await expect(radioNewsButton(page)).toHaveAccessibleDescription(
        enabled ? 'Yes' : 'No',
    );
}

/**
 * Open the editor's settings sidebar and wait until core has drawn the Summary
 * rows. The choice is stored per user, so it carries over to the next editor
 * that opens.
 */
export async function openSidebar(page: Page): Promise<Locator> {
    await page.evaluate(() => {
        window.wp.data
            .dispatch('core/interface')
            .enableComplementaryArea('core', 'edit-post/document');
    });
    const summary = page.locator('.editor-post-summary');
    await expect(summary.getByText('Status', { exact: true })).toBeVisible();
    return summary;
}

export function radioNewsButton(page: Page): Locator {
    return page.getByRole('button', { name: 'Edit Radio News', exact: true });
}

/** The meta box the speech text setting adds under the editor. */
export function radioNewsBox(page: Page): Locator {
    return page.locator('#knabbel-radionieuws-box');
}

export function radioNewsSwitch(box: Locator): Locator {
    return box.getByRole('checkbox', {
        name: 'Radio News',
        exact: true,
    });
}

export async function controlStory(
    page: Page,
    postID: number,
    operation: 'inspect' | 'run',
): Promise<ControlResult> {
    const nonce = await page.evaluate(
        () => window.wp.apiFetch.nonceMiddleware.nonce,
    );
    const response = await page.request.post('/wp-admin/admin-ajax.php', {
        form: {
            action: 'knabbel_e2e_control',
            nonce,
            operation,
            post_id: String(postID),
        },
    });

    expect(response.status(), await response.text()).toBe(200);
    const body = (await response.json()) as {
        success: boolean;
        data: ControlResult;
    };
    expect(body.success).toBe(true);

    return body.data;
}

/**
 * Read a story that must exist. Fails the test when it does not.
 */
export async function getBabbelStory(storyID: string): Promise<BabbelStory> {
    const response = await babbelRequest(
        `/stories/${encodeURIComponent(storyID)}`,
    );
    expect(response.status(), await response.text()).toBe(200);

    return (await response.json()) as BabbelStory;
}

/**
 * Read only the status code, for assertions about a story's absence.
 */
export async function babbelStoryStatus(storyID: string): Promise<number> {
    const response = await babbelRequest(
        `/stories/${encodeURIComponent(storyID)}`,
    );

    return response.status();
}

export async function disposeBabbelContext(): Promise<void> {
    const contextPromise = babbelContextPromise;
    babbelContextPromise = undefined;
    const context = await contextPromise?.catch(() => undefined);
    await context?.dispose();
}

async function babbelRequest(
    path: string,
    options?: Parameters<APIRequestContext['fetch']>[1],
): Promise<APIResponse> {
    if (!babbelURL) {
        throw new Error('PLAYWRIGHT_BABBEL_URL is required.');
    }

    // Memoize the in-flight promise, not the resolved context: a single worker does
    // not stop two concurrent callers from both entering this branch, which would
    // leak a context and let one request run before the shared login completed.
    if (!babbelContextPromise) {
        babbelContextPromise = (async () => {
            const context = await request.newContext();
            try {
                const session = await context.post(`${babbelURL}/sessions`, {
                    data: BABBEL_ADMIN,
                });
                expect(session.status(), await session.text()).toBe(201);

                return context;
            } catch (error) {
                await context.dispose();
                throw error;
            }
        })();
    }

    // Reset on failure so a later call retries the login instead of reusing a
    // rejected promise, but only if nothing else replaced it in the meantime.
    const contextPromise = babbelContextPromise;
    let babbelContext: APIRequestContext;
    try {
        babbelContext = await contextPromise;
    } catch (error) {
        if (babbelContextPromise === contextPromise) {
            babbelContextPromise = undefined;
        }
        throw error;
    }

    return babbelContext.fetch(`${babbelURL}${path}`, options);
}
