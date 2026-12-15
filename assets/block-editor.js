/**
 * Radio News in the block editor. Core draws the Radio News row in the Summary
 * panel (includes/post-hooks.php). This script adds the last Babbel sync error
 * and fills the Radio News meta box, when there is one. Strings come from
 * includes/admin/block-editor.php.
 */
(({ apiFetch, components, data, editor, element, htmlEntities, plugins }) => {
    const {
        createElement: el,
        createPortal,
        Fragment,
        useCallback,
        useEffect,
        useMemo,
        useState,
    } = element;
    const text = window.knabbelBlockEditor;
    const META_KEY = '_zw_knabbel_send_to_babbel';
    const NOTICE_ID = 'knabbel-sync-warning';
    const BOX_ID = 'knabbel-radionieuws';
    // The wait doubles after each check, up to half a minute.
    const POLL_FIRST = 5000;
    const POLL_MAX = 30000;
    // Generating the speech text can take a while.
    const POLL_LIMIT = 3 * 60 * 1000;

    function words(value) {
        const trimmed = value.trim();
        return trimmed === '' ? 0 : trimmed.split(/\s+/u).length;
    }

    // Fetches while active, waiting twice as long each round, until the limit,
    // and hands each answer to deliver unless the poll stopped meanwhile. A
    // failed fetch is tried again in the next round.
    function usePoll(active, fetch, deliver) {
        useEffect(() => {
            if (!active) {
                return undefined;
            }
            const until = Date.now() + POLL_LIMIT;
            let stopped = false;
            let timer;
            const poll = (delay) => {
                timer = setTimeout(async () => {
                    const answer = await fetch().catch(() => null);
                    if (stopped) {
                        return;
                    }
                    if (answer) {
                        deliver(answer);
                    }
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
        }, [active, fetch, deliver]);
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
     * The speech text and breaking flag of the post's story. Babbel keeps the
     * story; the box reads it from Babbel and its changes go out with the next
     * run, like any other change of the post.
     */
    function RadioText({ postId, enabled, refreshSync }) {
        const t = text.radioText;
        const path = `/knabbel/v1/posts/${postId}/radio-text`;
        const [info, setInfo] = useState(null);
        // The text as typed with the text it started from, or null while it is
        // the saved one. A newer text from someone else, read meanwhile, does not
        // move that base, so it cannot pass the conflict check.
        const [draft, setDraft] = useState(null);
        const [busy, setBusy] = useState(null);
        const [conflict, setConflict] = useState(null);
        const [failure, setFailure] = useState(null);
        const { isDirty, published, switchSaved } = data.useSelect((select) => {
            const editor = select('core/editor');
            return {
                isDirty: editor.isEditedPostDirty(),
                published: ['publish', 'future'].includes(
                    editor.getCurrentPostAttribute('status'),
                ),
                switchSaved: Boolean(
                    editor.getCurrentPostAttribute('meta')?.[META_KEY],
                ),
            };
        }, []);

        const hasDraft = draft !== null;
        useEffect(() => {
            if (!hasDraft) {
                return undefined;
            }
            const warn = (event) => event.preventDefault();
            window.addEventListener('beforeunload', warn);
            return () => window.removeEventListener('beforeunload', warn);
        }, [hasDraft]);

        const fetchInfo = useCallback(() => apiFetch({ path }), [path]);
        const load = useCallback(async () => {
            setFailure(null);
            try {
                const response = await fetchInfo();
                setInfo(response);
                return !response.story_error;
            } catch (err) {
                setFailure(err.message);
                return false;
            }
        }, [fetchInfo]);

        useEffect(() => {
            if (enabled) {
                load();
            } else {
                setInfo(null);
                setConflict(null);
            }
        }, [enabled, load]);

        const pendingChoices = info?.pending ?? {};
        const awaitingRun = Boolean(info?.awaiting_run);
        // Look again until the run took the choices, unless the editor is typing.
        usePoll(enabled && awaitingRun && !hasDraft, fetchInfo, setInfo);
        if (!enabled) {
            return null;
        }

        const reload =
            busy === null &&
            el(components.Button, { variant: 'link', onClick: load }, t.reload);
        if (!info) {
            return el(
                'p',
                null,
                failure || t.loading,
                failure && ' ',
                failure && reload,
            );
        }

        const story = info.story;
        const parked = pendingChoices.conflict_text;
        // The text the editor sees as current: the one waiting to be sent, or Babbel's.
        const current = pendingChoices.text ?? story?.text ?? null;
        const saved = current ?? '';
        const value = draft?.value ?? saved;
        const baseText = hasDraft ? draft.base : current;
        const guard = { base_text: baseText, seen_conflict: parked };
        const aiText = pendingChoices.ai_text ?? story?.original_speech_text;
        const textLocked = Boolean(info.story_error) || busy !== null;
        const count = words(value);
        const canSendText = !textLocked && count > 0;

        const send = async (kind, fields) => {
            setBusy(kind);
            const generating = kind === 'generate';
            try {
                const response = await apiFetch({
                    path: generating ? `${path}/generate` : path,
                    method: generating ? 'POST' : 'PUT',
                    data: fields,
                });
                setInfo(response);
                if (kind !== 'breaking') {
                    setDraft(null);
                }
                setConflict(null);
                setFailure(null);
                if (response.awaiting_run) {
                    refreshSync();
                }
            } catch (err) {
                if (err.code === 'knabbel_radio_text_conflict') {
                    const currentText = err.data.text;
                    setConflict({
                        kind,
                        text: currentText,
                        retry: () =>
                            send(kind, { ...fields, base_text: currentText }),
                    });
                } else {
                    setFailure(`${t.failed}: ${err.message}`);
                }
            } finally {
                setBusy(null);
            }
        };

        // A recorded story read from the old text no longer matches it; saying so is enough.
        const confirmRecorded = () =>
            !story?.has_audio || window.confirm(t.audioWarning);

        const saveText = () => {
            if (!confirmRecorded()) {
                return;
            }
            send('save', { text: value, ...guard });
        };

        const generate = () => {
            const normalized = (input) =>
                htmlEntities
                    .decodeEntities(input)
                    .replace(/\r\n/g, '\n')
                    .trim();
            const edited =
                value !== '' && normalized(value) !== normalized(aiText ?? '');
            if (edited && !window.confirm(t.confirmGenerate)) {
                return;
            }
            if (!confirmRecorded()) {
                return;
            }
            send('generate', guard);
        };

        let state = null;
        if (!published) {
            state = t.unpublished;
        } else if (!switchSaved) {
            state = t.saveSwitch;
        } else if (
            awaitingRun ||
            (!info.story_error && (!story || !info.wants_story))
        ) {
            state = el(
                Fragment,
                null,
                awaitingRun ? t.pending : info.wants_story && t.notInBabbel,
                ' ',
                !info.story_error && reload,
            );
        }

        const retry = {
            label:
                conflict?.kind === 'generate' ? t.forceGenerate : t.overwrite,
            onClick: conflict?.retry,
        };
        const notice = (status, body, actions = []) =>
            el(
                components.Notice,
                {
                    status,
                    isDismissible: false,
                    actions: busy === null ? actions : [],
                },
                ...body,
            );

        const countLabel = t.words
            .replace('%1$d', String(count))
            .replace('%2$d', String(info.word_limit));

        return el(
            Fragment,
            null,
            story &&
                el('p', null, t.babbelStatus.replace('%s', storyLabel(story))),
            el(
                components.Flex,
                { direction: 'column', gap: 4 },
                info.story_error &&
                    notice(
                        'warning',
                        [info.story_error],
                        [{ label: t.reload, onClick: load }],
                    ),
                failure &&
                    el(
                        components.Notice,
                        { status: 'error', onRemove: () => setFailure(null) },
                        failure,
                    ),
                conflict &&
                    notice(
                        'warning',
                        [
                            el('p', { key: 'p' }, t.conflict),
                            el('blockquote', { key: 'q' }, conflict.text),
                        ],
                        [
                            {
                                label: t.useCurrent,
                                onClick: async () => {
                                    setBusy('load');
                                    if (await load()) {
                                        setDraft(null);
                                        setConflict(null);
                                    }
                                    setBusy(null);
                                },
                            },
                            ...(conflict.kind === 'generate' && isDirty
                                ? []
                                : [retry]),
                        ],
                    ),
                parked !== undefined &&
                    !conflict &&
                    notice(
                        'warning',
                        [
                            el('p', { key: 'p' }, t.parked),
                            el('blockquote', { key: 'q' }, parked),
                        ],
                        [
                            {
                                label: t.useBabbel,
                                onClick: () =>
                                    send('save', {
                                        discard_text: true,
                                        ...guard,
                                    }),
                            },
                            ...(canSendText
                                ? [{ label: t.sendMine, onClick: saveText }]
                                : []),
                        ],
                    ),
                story?.has_audio && notice('info', [t.recorded]),
                el(components.TextareaControl, {
                    label: t.textLabel,
                    value,
                    rows: 6,
                    maxLength: info.max_length,
                    disabled: textLocked,
                    help: hasDraft ? `${countLabel} ${t.unsaved}` : countLabel,
                    onChange: (next) => {
                        // An overwrite offered for the text before this change would send that text.
                        setConflict(null);
                        setDraft(
                            next === saved
                                ? null
                                : { value: next, base: baseText },
                        );
                    },
                }),
                el(
                    components.Flex,
                    { justify: 'flex-start', wrap: true },
                    el(
                        components.Button,
                        {
                            __next40pxDefaultSize: true,
                            variant: 'primary',
                            disabled: !canSendText || !hasDraft,
                            isBusy: busy === 'save',
                            onClick: saveText,
                        },
                        busy === 'save' ? t.saving : t.save,
                    ),
                    el(
                        components.Button,
                        {
                            __next40pxDefaultSize: true,
                            variant: 'secondary',
                            disabled: textLocked || isDirty,
                            isBusy: busy === 'generate',
                            onClick: generate,
                        },
                        // isBusy is only a style, so the label says it too.
                        busy === 'generate'
                            ? t.generating
                            : value === ''
                              ? t.generate
                              : t.regenerate,
                    ),
                ),
                isDirty && el('p', null, t.saveFirst),
                el(components.ToggleControl, {
                    label: t.breaking,
                    checked: Boolean(
                        pendingChoices.is_breaking ?? story?.is_breaking,
                    ),
                    disabled: busy !== null,
                    onChange: (next) => send('breaking', { is_breaking: next }),
                }),
                state && el('p', null, state),
            ),
        );
    }

    function RadioNews() {
        const { postId, enabled, syncWarning, isSaving } = data.useSelect(
            (select) => {
                const editorStore = select('core/editor');
                return {
                    postId: editorStore.getCurrentPostId(),
                    enabled: Boolean(
                        editorStore.getEditedPostAttribute('meta')?.[META_KEY],
                    ),
                    // Every save response carries this field. While a run is
                    // running or due it only says so, and the editor checks back below.
                    syncWarning:
                        editorStore.getEditedPostAttribute(
                            'knabbel_sync_error',
                        ),
                    isSaving:
                        editorStore.isSavingPost() &&
                        !editorStore.isAutosavingPost(),
                };
            },
            [],
        );
        const { createWarningNotice, removeNotice } =
            data.useDispatch('core/notices');
        const { editPost, savePost } = data.useDispatch('core/editor');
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
        // Received, not edited, so the post does not count as changed.
        const syncPath = `/wp/v2/posts/${postId}?context=edit&_fields=id,knabbel_sync_error`;
        const fetchSync = useCallback(
            () => apiFetch({ path: syncPath }),
            [syncPath],
        );
        const receiveSync = useCallback(
            (record) => receiveEntityRecords('postType', 'post', record),
            [receiveEntityRecords],
        );
        const refreshSync = () =>
            fetchSync()
                .then(receiveSync)
                .catch(() => null);
        usePoll(
            pending && !isSaving && Boolean(postId),
            fetchSync,
            receiveSync,
        );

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

        if (!postId) {
            return null;
        }
        // The meta box of the speech text setting, with the Radio News switch.
        const box = document.getElementById(BOX_ID);

        return el(
            Fragment,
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
                createPortal(
                    el(
                        Fragment,
                        null,
                        el(components.ToggleControl, {
                            label: text.label,
                            checked: enabled,
                            onChange: (next) =>
                                editPost({ meta: { [META_KEY]: next } }),
                        }),
                        el(RadioText, {
                            key: postId,
                            postId,
                            enabled,
                            refreshSync,
                        }),
                    ),
                    box,
                ),
        );
    }

    plugins.registerPlugin('zw-knabbel-wp-radio-news', { render: RadioNews });
})(window.wp);
