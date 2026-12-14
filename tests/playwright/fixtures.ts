import { test as base, expect } from '@playwright/test';

const allowedBrowserErrors = [
    // WordPress admin navigation can skip Chrome View Transitions without affecting the page update.
    /^pageerror: Transition was skipped$/,
];

export { expect };

export const test = base.extend<{
    assertNoBrowserErrors: undefined;
    expectedBrowserErrors: RegExp[];
}>({
    // A test that provokes an error on purpose, such as a refused save, lists it here.
    // biome-ignore lint/correctness/noEmptyPattern: Playwright reads the fixtures from the destructuring.
    expectedBrowserErrors: async ({}, use) => {
        await use([]);
    },
    assertNoBrowserErrors: [
        async ({ page, expectedBrowserErrors }, use) => {
            const errors: string[] = [];
            page.on('pageerror', (error) =>
                errors.push(`pageerror: ${error.message}`),
            );
            page.on('console', (message) => {
                if (message.type() === 'error') {
                    errors.push(
                        `console.error: ${message.text()} (${message.location().url})`,
                    );
                }
            });

            await use(undefined);

            expect(
                errors.filter(
                    (error) =>
                        ![
                            ...allowedBrowserErrors,
                            ...expectedBrowserErrors,
                        ].some((pattern) => pattern.test(error)),
                ),
                'Unexpected browser JavaScript errors must be empty.',
            ).toEqual([]);
        },
        { auto: true },
    ],
});
