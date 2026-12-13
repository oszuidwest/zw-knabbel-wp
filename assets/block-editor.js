/**
 * Radio News row in the block editor's Summary panel, and the last Babbel sync
 * error under it and as an editor notice. With Radio News on, a Radio text
 * panel where the newsroom writes the speech text and picks the newsreader;
 * recording happens in Knabbel. Strings come from includes/admin/block-editor.php.
 */
(({ apiFetch, components, coreData, data, editor, element, plugins }) => {
    const {
        createElement: el,
        Fragment,
        useCallback,
        useEffect,
        useMemo,
        useState,
    } = element;
    const text = window.knabbelBlockEditor;
    const META_KEY = '_zw_knabbel_send_to_babbel';
    const NOTICE_ID = 'knabbel-sync-warning';
    // The wait doubles after each check, up to half a minute.
    const POLL_FIRST = 5000;
    const POLL_MAX = 30000;
    // Generating the speech text can take a while.
    const POLL_LIMIT = 3 * 60 * 1000;
    // How often the Radio text panel looks whether its choices reached Babbel.
    const RADIO_POLL = 10000;

    function words(value) {
        const trimmed = value.trim();
        return trimmed === '' ? 0 : trimmed.split(/\s+/u).length;
    }

    /**
     * The speech text, newsreader and breaking flag of the post's story. Babbel
     * keeps the story; the panel reads it from Babbel and its changes go out
     * with the next run, like any other change of the post.
     */
    function RadioText({ postId }) {
        const t = text.radioText;
        const path = `/knabbel/v1/posts/${postId}/radio-text`;
        const [info, setInfo] = useState(null);
        // The text as typed, or null while it is the saved one.
        const [draft, setDraft] = useState(null);
        // The text the editor started from: the one waiting to be sent, or Babbel's.
        const [baseText, setBaseText] = useState(null);
        const [busy, setBusy] = useState(null);
        const [conflict, setConflict] = useState(null);
        const [failure, setFailure] = useState(null);
        const isDirty = data.useSelect(
            (select) => select('core/editor').isEditedPostDirty(),
            [],
        );
        const { receiveEntityRecords } = data.useDispatch('core');

        const receive = useCallback((response) => {
            setInfo(response);
            setBaseText(response.pending.text ?? response.story?.text ?? null);
        }, []);

        const load = useCallback(
            () =>
                apiFetch({ path })
                    .then(receive)
                    .catch((err) => setFailure(err.message)),
            [path, receive],
        );

        useEffect(() => {
            load();
        }, [load]);

        const pendingChoices = info?.pending ?? {};
        // As radio_pending_waits(): a parked conflict waits for the editor, not for a run.
        const waits =
            pendingChoices.voice_id !== undefined ||
            pendingChoices.is_breaking !== undefined ||
            (pendingChoices.text !== undefined &&
                pendingChoices.conflict_text === undefined);
        // A draft keeps its choices until publication, so only a post that can have a story waits for a run.
        const awaitingRun = waits && Boolean(info?.wants_story);
        // Look again until the run took the choices, unless the editor is typing.
        useEffect(() => {
            if (!awaitingRun || draft !== null) {
                return undefined;
            }
            const until = Date.now() + POLL_LIMIT;
            const timer = setInterval(() => {
                if (Date.now() > until) {
                    clearInterval(timer);
                    return;
                }
                apiFetch({ path })
                    .then(receive)
                    .catch(() => null);
            }, RADIO_POLL);
            return () => clearInterval(timer);
        }, [awaitingRun, draft, path, receive]);

        if (!info) {
            return el(
                'p',
                null,
                failure ? `${t.failed}: ${failure}` : t.loading,
            );
        }

        const story = info.story;
        const parked = pendingChoices.conflict_text;
        const saved = pendingChoices.text ?? story?.text ?? '';
        const value = draft ?? saved;
        const aiText = pendingChoices.ai_text ?? story?.original_speech_text;
        const textLocked = Boolean(info.story_error) || busy !== null;

        // A run picks up the choices; the Summary row then shows its outcome.
        const afterChange = (response, keepDraft) => {
            receive(response);
            if (!keepDraft) {
                setDraft(null);
            }
            setConflict(null);
            setFailure(null);
            apiFetch({
                path: `/wp/v2/posts/${postId}?context=edit&_fields=id,knabbel_sync_error`,
            })
                .then((record) =>
                    receiveEntityRecords('postType', 'post', record),
                )
                .catch(() => null);
        };

        const send = (kind, request, keepDraft = false) => {
            setBusy(kind);
            return apiFetch(request)
                .then((response) => afterChange(response, keepDraft))
                .catch((err) => {
                    if (err.code === 'knabbel_radio_text_conflict') {
                        setConflict({
                            text: err.data?.text ?? '',
                            retry: () =>
                                send(kind, {
                                    ...request,
                                    data: { ...request.data, force: true },
                                }),
                        });
                    } else {
                        setFailure(err.message);
                    }
                })
                .finally(() => setBusy(null));
        };

        // A recorded story read from the old text no longer matches it; saying so is enough.
        const confirmRecorded = () =>
            !story?.has_audio || window.confirm(t.audioWarning);

        const saveText = () => {
            if (!confirmRecorded()) {
                return;
            }
            send('save', {
                path,
                method: 'PUT',
                data: { text: value, base_text: baseText },
            });
        };

        const generate = () => {
            const edited = value !== '' && value !== aiText;
            if (edited && !window.confirm(t.confirmGenerate)) {
                return;
            }
            if (!confirmRecorded()) {
                return;
            }
            send('generate', {
                path: `${path}/generate`,
                method: 'POST',
                data: { base_text: baseText },
            });
        };

        // Keeps a text being typed: a voice or the breaking flag is a separate choice.
        const setChoice = (choice) =>
            send('choice', { path, method: 'PUT', data: choice }, true);

        const statusLabel =
            {
                draft: t.statusDraft,
                active: t.statusActive,
                expired: t.statusExpired,
            }[story?.status] ?? story?.status;
        let state = null;
        if (story?.deleted) {
            state = t.deletedInBabbel;
        } else if (!info.wants_story) {
            state = t.unpublished;
        } else if (waits) {
            state = t.pending;
        } else if (story) {
            state = t.inBabbel.replace('%s', statusLabel);
        }

        const notice = (status, body, actions = []) =>
            el(
                components.Notice,
                { status, isDismissible: false, actions },
                ...body,
            );

        return el(
            Fragment,
            null,
            info.story_error &&
                notice(
                    'warning',
                    [info.story_error],
                    [{ label: t.reload, onClick: load }],
                ),
            failure &&
                el(
                    components.Notice,
                    {
                        status: 'error',
                        onRemove: () => setFailure(null),
                    },
                    `${t.failed}: ${failure}`,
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
                            onClick: () => {
                                setDraft(null);
                                setConflict(null);
                                load();
                            },
                        },
                        { label: t.overwrite, onClick: conflict.retry },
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
                                    path,
                                    method: 'PUT',
                                    data: { discard_text: true },
                                }),
                        },
                        {
                            label: t.sendMine,
                            onClick: () =>
                                send('save', {
                                    path,
                                    method: 'PUT',
                                    data: {
                                        text: pendingChoices.text,
                                        base_text: pendingChoices.text,
                                    },
                                }),
                        },
                    ],
                ),
            story?.has_audio && notice('info', [t.recorded]),
            pendingChoices.voice_missing !== undefined &&
                notice('warning', [t.voiceMissing]),
            el(components.TextareaControl, {
                __nextHasNoMarginBottom: true,
                label: t.textLabel,
                help: t.help,
                value,
                rows: 8,
                maxLength: info.max_length,
                disabled: textLocked,
                onChange: (next) => setDraft(next === saved ? null : next),
            }),
            el(
                'p',
                {
                    className:
                        words(value) > info.word_limit
                            ? 'knabbel-radio-words is-over'
                            : 'knabbel-radio-words',
                },
                t.words
                    .replace('%1$d', String(words(value)))
                    .replace('%2$d', String(info.word_limit)),
            ),
            draft !== null &&
                el('p', { className: 'knabbel-radio-unsaved' }, t.unsaved),
            el(
                'div',
                { className: 'knabbel-radio-actions' },
                el(
                    components.Button,
                    {
                        variant: 'primary',
                        size: 'compact',
                        disabled:
                            textLocked || draft === null || value.trim() === '',
                        isBusy: busy === 'save',
                        onClick: saveText,
                    },
                    busy === 'save' ? t.saving : t.save,
                ),
                el(
                    components.Button,
                    {
                        variant: 'secondary',
                        size: 'compact',
                        disabled: textLocked || isDirty,
                        isBusy: busy === 'generate',
                        onClick: generate,
                    },
                    busy === 'generate'
                        ? t.generating
                        : value === ''
                          ? t.generate
                          : t.regenerate,
                ),
            ),
            isDirty &&
                el('p', { className: 'knabbel-radio-hint' }, t.saveFirst),
            info.voices_error && notice('warning', [info.voices_error]),
            el(components.SelectControl, {
                __next40pxDefaultSize: true,
                __nextHasNoMarginBottom: true,
                label: t.voice,
                value: String(pendingChoices.voice_id ?? story?.voice_id ?? ''),
                disabled: busy !== null || Boolean(info.voices_error),
                options: [
                    // Babbel keeps a voice once set, so there is no going back to none.
                    {
                        label: t.noVoice,
                        value: '',
                        disabled: Boolean(story?.voice_id),
                    },
                    ...info.voices.map((voice) => ({
                        label: voice.name,
                        value: String(voice.id),
                    })),
                ],
                onChange: (next) =>
                    next !== '' && setChoice({ voice_id: Number(next) }),
            }),
            el(components.ToggleControl, {
                __nextHasNoMarginBottom: true,
                label: t.breaking,
                checked: Boolean(
                    pendingChoices.is_breaking ?? story?.is_breaking,
                ),
                disabled: busy !== null,
                onChange: (next) => setChoice({ is_breaking: next }),
            }),
            state && el('p', { className: 'knabbel-radio-state' }, state),
        );
    }

    function RadioNews() {
        const [meta, setMeta] = coreData.useEntityProp(
            'postType',
            'post',
            'meta',
        );
        // Every save response carries this field. While a run is running or
        // due it only says so, and the editor checks back below.
        const [syncWarning] = coreData.useEntityProp(
            'postType',
            'post',
            'knabbel_sync_error',
        );
        const [postId] = coreData.useEntityProp('postType', 'post', 'id');
        const isSaving = data.useSelect((select) => {
            const { isAutosavingPost, isSavingPost } = select('core/editor');
            return isSavingPost() && !isAutosavingPost();
        }, []);
        const { createWarningNotice, removeNotice } =
            data.useDispatch('core/notices');
        const { savePost } = data.useDispatch('core/editor');
        const { receiveEntityRecords } = data.useDispatch('core');
        const enabled = Boolean(meta?.[META_KEY]);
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

        return el(
            Fragment,
            null,
            // Same row markup as core's Summary rows (Status, Slug).
            el(
                editor.PluginPostStatusInfo,
                { className: 'knabbel-post-status' },
                el(
                    'div',
                    { className: 'editor-post-panel__row' },
                    el(
                        'div',
                        { className: 'editor-post-panel__row-label' },
                        text.label,
                    ),
                    el(
                        'div',
                        { className: 'editor-post-panel__row-control' },
                        el(
                            components.Button,
                            {
                                size: 'compact',
                                variant: 'tertiary',
                                // Not aria-pressed: that turns the button black.
                                role: 'switch',
                                'aria-label': text.label,
                                'aria-checked': enabled,
                                onClick: () =>
                                    setMeta({ [META_KEY]: !enabled }),
                            },
                            enabled ? text.yes : text.no,
                        ),
                    ),
                ),
            ),
            enabled &&
                el(
                    editor.PluginDocumentSettingPanel,
                    {
                        name: 'zw-knabbel-radio-text',
                        title: text.radioText.title,
                        className: 'knabbel-radio-text',
                    },
                    el(RadioText, { postId }),
                ),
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
        );
    }

    plugins.registerPlugin('zw-knabbel-wp-radio-news', { render: RadioNews });
})(window.wp);
