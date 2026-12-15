/**
 * Shows the last Babbel sync error in the block editor, under the Radio News
 * row of the Summary panel and as an editor notice. Core draws the row itself,
 * from the field in includes/post-hooks.php. Strings come from
 * includes/admin/block-editor.php.
 */
(({ apiFetch, components, coreData, data, editor, element, plugins }) => {
    const { createElement: el, useEffect, useMemo } = element;
    const text = window.knabbelBlockEditor;
    const NOTICE_ID = 'knabbel-sync-warning';
    // The wait doubles after each check, up to half a minute.
    const POLL_FIRST = 5000;
    const POLL_MAX = 30000;
    // Generating the speech text can take a while.
    const POLL_LIMIT = 3 * 60 * 1000;

    function SyncWarning() {
        // Every save response carries this field. While a run is running or
        // due it only says so, and the editor checks back below.
        const [syncWarning] = coreData.useEntityProp(
            'postType',
            'post',
            'knabbel_sync_error',
        );
        const postId = coreData.useEntityId('postType', 'post');
        const isSaving = data.useSelect((select) => {
            const { isAutosavingPost, isSavingPost } = select('core/editor');
            return isSavingPost() && !isAutosavingPost();
        }, []);
        const { createWarningNotice, removeNotice } =
            data.useDispatch('core/notices');
        const { savePost } = data.useDispatch('core/editor');
        const { receiveEntityRecords } = data.useDispatch('core');
        const pending = Boolean(syncWarning?.pending);
        const message = syncWarning?.message;
        // False when saving again would fail the same way; the message then
        // says what to do instead.
        const canRetry = Boolean(syncWarning?.retry);
        // A published post only saves after a change; savePost() does not need one.
        const actions = useMemo(
            () =>
                canRetry
                    ? [{ label: text.tryAgain, onClick: () => savePost() }]
                    : [],
            [canRetry, savePost],
        );

        // Fetches the field again until the run is done, so its error shows
        // without a reload. A save stops it: its response brings a new value.
        useEffect(() => {
            if (!pending || isSaving) {
                return undefined;
            }
            const until = Date.now() + POLL_LIMIT;
            let stopped = false;
            let timer;
            const poll = (delay) => {
                timer = setTimeout(async () => {
                    const record = await apiFetch({
                        path: `/wp/v2/posts/${postId}?context=edit&_fields=id,knabbel_sync_error`,
                    }).catch(() => null);
                    if (stopped) {
                        return;
                    }
                    // Received, not edited, so the post does not count as changed.
                    if (record) {
                        receiveEntityRecords('postType', 'post', record);
                    }
                    // A failed request is tried again in the next round.
                    const next = Math.min(delay * 2, POLL_MAX);
                    if (Date.now() + next <= until) {
                        poll(next);
                    }
                }, delay);
            };
            poll(POLL_FIRST);
            return () => {
                stopped = true;
                clearTimeout(timer);
            };
        }, [pending, isSaving, postId, receiveEntityRecords]);

        // The sidebar can be closed or covered by the post-publish panel, so
        // the error also shows at the top of the editor.
        useEffect(() => {
            if (message) {
                // Not dismissible: a repeat of the same error would not bring it back.
                createWarningNotice(`${text.syncWarningTitle}: ${message}`, {
                    id: NOTICE_ID,
                    isDismissible: false,
                    actions,
                });
            } else {
                removeNotice(NOTICE_ID);
            }
        }, [message, actions, createWarningNotice, removeNotice]);

        return (
            message &&
            el(
                editor.PluginPostStatusInfo,
                { className: 'knabbel-post-status' },
                el(
                    components.Notice,
                    {
                        className: 'knabbel-sync-notice',
                        status: 'warning',
                        isDismissible: false,
                        actions,
                    },
                    el('strong', null, text.syncWarningTitle),
                    el('div', null, message),
                ),
            )
        );
    }

    plugins.registerPlugin('zw-knabbel-wp-radio-news', { render: SyncWarning });
})(window.wp);
