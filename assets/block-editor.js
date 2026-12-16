/**
 * The last Babbel sync error, under the Radio News row and as an editor notice,
 * and the Radio News meta box when the speech text setting adds one. Strings
 * come from includes/admin/block-editor.php.
 */
(({ apiFetch, components, coreData, data, editor, element, plugins }) => {
    const {
        createElement: el,
        createPortal,
        useCallback,
        useEffect,
        useMemo,
        useState,
    } = element;
    const text = window.knabbelBlockEditor;
    const NOTICE_ID = 'knabbel-sync-warning';
    const SWITCH_META = '_zw_knabbel_send_to_babbel';
    const TEXT_META = '_zw_knabbel_speech_text';
    const BREAKING_META = '_zw_knabbel_breaking';
    // The wait doubles after each check, up to half a minute.
    const POLL_FIRST = 5000;
    const POLL_MAX = 30000;
    // Generating the speech text can take a while.
    const POLL_LIMIT = 3 * 60 * 1000;

    function words(value) {
        const trimmed = value.trim();
        return trimmed === '' ? 0 : trimmed.split(/\s+/u).length;
    }

    // The state of the story in Babbel. A draft with audio is recorded and
    // waits to go on air.
    function storyLabel(story) {
        const labels = text.radioText.statusLabels;
        if (story.deleted) {
            return labels.deleted;
        }
        if (story.status === 'draft' && story.has_audio) {
            return labels.recorded;
        }
        return labels[story.status] ?? story.status;
    }

    /**
     * The speech text and breaking flag. Before the story exists they are post
     * meta, saved with the post, and the run that makes the story uses them.
     * Once it exists they are Babbel's, and the box saves them there at once.
     */
    function RadioText({ postId, syncPending, postSaving, meta, setMeta }) {
        const t = text.radioText;
        const path = `/knabbel/v1/posts/${postId}/radio-text`;
        const [story, setStory] = useState(undefined);
        // What the editor typed over the story's text, and the text it started from.
        const [draft, setDraft] = useState(null);
        const [busy, setBusy] = useState(false);
        const [failure, setFailure] = useState(null);

        useEffect(() => {
            if (!draft) {
                return undefined;
            }
            const warn = (event) => event.preventDefault();
            window.addEventListener('beforeunload', warn);
            return () => window.removeEventListener('beforeunload', warn);
        }, [draft]);

        const load = useCallback(async () => {
            setFailure(null);
            try {
                setStory((await apiFetch({ path })).story);
            } catch (err) {
                setFailure({ message: err.message });
            }
        }, [path]);
        // The box shows the loading state until the story is read again, so nothing is typed over the old one.
        const reload = () => {
            setDraft(null);
            setStory(undefined);
            load();
        };

        // Read the story when the box opens and each time a run ends, as the run may have made, removed or restored it.
        useEffect(() => {
            if (syncPending && story !== undefined) {
                return;
            }
            // The draft fields wait for the answer: once the story exists, they no longer reach it.
            if (story === null) {
                setStory(undefined);
            }
            load();
        }, [syncPending, load]);

        const save = async (fields) => {
            setBusy(true);
            try {
                setStory(
                    (await apiFetch({ path, method: 'PUT', data: fields }))
                        .story,
                );
                if ('text' in fields) {
                    setDraft(null);
                }
                setFailure(null);
            } catch (err) {
                // A recording made meanwhile: the recorded notice says so and offers Reload.
                if (err.code === 'knabbel_radio_text_recorded') {
                    setStory({ ...story, has_audio: true });
                } else {
                    setFailure({
                        message: err.message,
                        refused: err.data?.status === 409,
                    });
                }
            } finally {
                setBusy(false);
            }
        };

        const failureNotice =
            failure &&
            el(
                components.Notice,
                {
                    status: 'error',
                    isDismissible: false,
                    // Reloading drops the typing, so it is offered only when the typing cannot be saved as it is.
                    actions:
                        draft && !failure.refused
                            ? []
                            : [{ label: t.reload, onClick: reload }],
                },
                failure.message,
            );
        if (story === undefined) {
            return failureNotice || el('p', null, t.loading);
        }

        const live = story && !story.deleted;
        const value = story
            ? (draft?.value ?? story.text)
            : (meta?.[TEXT_META] ?? '');
        // The draft fields wait while the post saves or a run runs: either can make the story.
        const waiting = syncPending || postSaving;
        const locked = busy || (story ? !live : waiting);
        // Read-only, not disabled, so the typing can still be selected and copied.
        const recorded = live && story.has_audio;
        const textarea = el(components.TextareaControl, {
            label: t.textLabel,
            value,
            rows: 6,
            maxLength: text.maxLength,
            disabled: locked,
            readOnly: recorded,
            help: [
                t.words
                    .replace('%1$d', String(words(value)))
                    .replace('%2$d', String(text.wordLimit)),
                !story && (syncPending ? t.creating : t.prepared),
                draft && t.unsaved,
            ]
                .filter(Boolean)
                .join(' '),
            onChange: (next) => {
                if (!story) {
                    setMeta({ ...meta, [TEXT_META]: next });
                } else {
                    setDraft(
                        next === story.text
                            ? null
                            : { value: next, base: draft?.base ?? story.text },
                    );
                }
            },
        });

        return el(
            components.Flex,
            { direction: 'column', gap: 4 },
            story &&
                el('p', null, t.babbelStatus.replace('%s', storyLabel(story))),
            failureNotice,
            story?.deleted &&
                el(
                    components.Notice,
                    { status: 'info', isDismissible: false },
                    t.deleted,
                ),
            recorded &&
                el(
                    components.Notice,
                    {
                        status: 'info',
                        isDismissible: false,
                        actions: draft
                            ? [{ label: t.reload, onClick: reload }]
                            : [],
                    },
                    t.recorded,
                ),
            textarea,
            live &&
                el(
                    components.Button,
                    {
                        __next40pxDefaultSize: true,
                        variant: 'primary',
                        disabled:
                            busy ||
                            recorded ||
                            !draft ||
                            words(draft.value) === 0,
                        onClick: () =>
                            save({ text: draft.value, base_text: draft.base }),
                    },
                    t.save,
                ),
            el(components.ToggleControl, {
                label: t.breaking,
                checked: Boolean(
                    story ? story.is_breaking : meta?.[BREAKING_META],
                ),
                disabled: locked,
                onChange: (next) =>
                    story
                        ? save({ is_breaking: next })
                        : setMeta({ ...meta, [BREAKING_META]: next }),
            }),
        );
    }

    function RadioNews() {
        // Every save response carries this field. While a run is running or
        // due it only says so, and the editor checks back below.
        const [syncWarning] = coreData.useEntityProp(
            'postType',
            'post',
            'knabbel_sync_error',
        );
        const [meta, setMeta] = coreData.useEntityProp(
            'postType',
            'post',
            'meta',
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

        // The meta box of the speech text setting, with the Radio News switch.
        const box = document.getElementById('knabbel-radionieuws');
        const enabled = Boolean(meta?.[SWITCH_META]);

        return el(
            element.Fragment,
            null,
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
                ),
            box &&
                postId &&
                createPortal(
                    el(
                        element.Fragment,
                        null,
                        el(components.ToggleControl, {
                            label: text.label,
                            checked: enabled,
                            onChange: (next) =>
                                setMeta({ ...meta, [SWITCH_META]: next }),
                        }),
                        enabled &&
                            el(RadioText, {
                                key: postId,
                                postId,
                                syncPending: pending,
                                postSaving: isSaving,
                                meta,
                                setMeta,
                            }),
                    ),
                    box,
                ),
        );
    }

    plugins.registerPlugin('zw-knabbel-wp-radio-news', { render: RadioNews });
})(window.wp);
