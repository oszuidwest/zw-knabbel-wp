/**
 * The Radionieuws meta box under the block editor: the Radio News switch, the
 * last Babbel sync error, and with the switch on the speech text the newsroom
 * writes, the breaking flag and the state of the story in Babbel. Newsreaders
 * record in Knabbel. The box is a React root inside the meta box that
 * includes/admin/block-editor.php registers, and it changes the text through
 * the routes in includes/radio-text.php, not through the post form. Strings
 * come from includes/admin/block-editor.php.
 */
(({ apiFetch, components, data, domReady, element }) => {
    const {
        createElement: el,
        createRoot,
        useCallback,
        useEffect,
        useMemo,
        useRef,
        useState,
    } = element;
    const text = window.knabbelBlockEditor;
    const META_KEY = '_zw_knabbel_send_to_babbel';
    const NOTICE_ID = 'knabbel-sync-warning';
    const ROOT_ID = 'knabbel-radionieuws';
    // The wait doubles after each check, up to half a minute.
    const POLL_FIRST = 5000;
    const POLL_MAX = 30000;
    // Generating the speech text can take a while.
    const POLL_LIMIT = 3 * 60 * 1000;
    // How often the box looks whether its choices reached Babbel.
    const RADIO_POLL = 10000;

    function words(value) {
        const trimmed = value.trim();
        return trimmed === '' ? 0 : trimmed.split(/\s+/u).length;
    }

    function syncErrorPath(postId) {
        return `/wp/v2/posts/${postId}?context=edit&_fields=id,knabbel_sync_error`;
    }

    /**
     * The state of the story in Babbel as a badge. A draft with audio is
     * recorded and waits to go on air.
     */
    function StoryBadge({ story }) {
        const t = text.radioText;
        let kind = story.status;
        if (story.deleted) {
            kind = 'deleted';
        } else if (story.status === 'draft' && story.has_audio) {
            kind = 'recorded';
        }
        const label =
            {
                draft: t.statusDraft,
                recorded: t.statusRecorded,
                active: t.statusActive,
                expired: t.statusExpired,
                deleted: t.statusDeleted,
            }[kind] ?? story.status;
        return el(
            'span',
            { className: `knabbel-story-badge is-${kind}` },
            label,
        );
    }

    /**
     * The speech text and breaking flag of the post's story. Babbel keeps the
     * story; the box reads it from Babbel and its changes go out with the next
     * run, like any other change of the post.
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
        // Read by responses that arrive later, such as a poll or the breaking flag.
        const draftRef = useRef(draft);
        draftRef.current = draft;

        // While the editor types, the base stays the text they started from, or a
        // newer text from someone else would pass the conflict check. The editor's
        // own save, or choosing the current text, moves the base on.
        const receive = useCallback((response, rebase = false) => {
            setInfo(response);
            if (rebase || draftRef.current === null) {
                setBaseText(
                    response.pending.text ?? response.story?.text ?? null,
                );
            }
        }, []);

        const load = useCallback(
            (rebase = false) =>
                apiFetch({ path })
                    .then((response) => receive(response, rebase))
                    .catch((err) => setFailure(err.message)),
            [path, receive],
        );

        useEffect(() => {
            load(true);
        }, [load]);

        const pendingChoices = info?.pending ?? {};
        // As radio_pending_waits(): a parked conflict waits for the editor, not for a run.
        const waits =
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
                    .then((response) => receive(response))
                    .catch(() => null);
            }, RADIO_POLL);
            return () => clearInterval(timer);
        }, [awaitingRun, draft, path, receive]);

        if (!info) {
            return el(
                'p',
                { className: 'knabbel-radio-state' },
                failure ? `${t.failed}: ${failure}` : t.loading,
            );
        }

        const story = info.story;
        const parked = pendingChoices.conflict_text;
        const saved = pendingChoices.text ?? story?.text ?? '';
        const value = draft ?? saved;
        const aiText = pendingChoices.ai_text ?? story?.original_speech_text;
        const textLocked = Boolean(info.story_error) || busy !== null;
        const count = words(value);

        // A run picks up the choices; the switch above then shows its outcome.
        const afterChange = (response, keepDraft) => {
            receive(response, !keepDraft);
            if (!keepDraft) {
                setDraft(null);
            }
            setConflict(null);
            setFailure(null);
            apiFetch({ path: syncErrorPath(postId) })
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

        // Keeps a text being typed: the breaking flag is a separate choice.
        const setChoice = (choice) =>
            send('choice', { path, method: 'PUT', data: choice }, true);

        let state = null;
        if (!info.wants_story) {
            state = t.unpublished;
        } else if (waits) {
            state = t.pending;
        } else if (!story) {
            state = t.notInBabbel;
        }

        const notice = (status, body, actions = []) =>
            el(
                components.Notice,
                { status, isDismissible: false, actions },
                ...body,
            );

        return el(
            'section',
            {
                className: 'knabbel-radio-text',
                'aria-labelledby': 'knabbel-radio-text-title',
            },
            el(
                'div',
                { className: 'knabbel-panel-header' },
                el(
                    'h3',
                    { id: 'knabbel-radio-text-title' },
                    t.title,
                    story && ' ',
                    story && el(StoryBadge, { story }),
                ),
                el(
                    'div',
                    { className: 'knabbel-ai-section' },
                    el(
                        'button',
                        {
                            type: 'button',
                            className: 'button',
                            disabled: textLocked || isDirty,
                            onClick: generate,
                        },
                        busy === 'generate'
                            ? t.generating
                            : value === ''
                              ? t.generate
                              : t.regenerate,
                    ),
                ),
            ),
            isDirty &&
                el('p', { className: 'knabbel-radio-hint' }, t.saveFirst),
            info.story_error &&
                notice(
                    'warning',
                    [info.story_error],
                    [{ label: t.reload, onClick: () => load() }],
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
                                load(true);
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
            el(
                'label',
                {
                    htmlFor: 'knabbel-radio-text',
                    className: 'knabbel-section-label',
                },
                t.textLabel,
            ),
            // No name: the meta box form that the editor posts on save must not carry it.
            el('textarea', {
                id: 'knabbel-radio-text',
                className: 'large-text',
                value,
                rows: 6,
                maxLength: info.max_length,
                disabled: textLocked,
                'aria-describedby': 'knabbel-radio-help',
                onChange: (event) =>
                    setDraft(
                        event.target.value === saved
                            ? null
                            : event.target.value,
                    ),
            }),
            el(
                'div',
                { className: 'knabbel-editor-footer' },
                el(
                    'span',
                    { id: 'knabbel-radio-help', className: 'description' },
                    draft !== null ? t.unsaved : t.help,
                ),
                el(
                    'span',
                    {
                        className:
                            count > info.word_limit
                                ? 'knabbel-wordcount is-over'
                                : 'knabbel-wordcount',
                    },
                    t.words
                        .replace('%1$d', String(count))
                        .replace('%2$d', String(info.word_limit)),
                ),
            ),
            el(
                'div',
                { className: 'knabbel-radio-actions' },
                el(
                    'button',
                    {
                        type: 'button',
                        className: 'button button-primary',
                        disabled:
                            textLocked || draft === null || value.trim() === '',
                        onClick: saveText,
                    },
                    busy === 'save' ? t.saving : t.save,
                ),
                el(components.ToggleControl, {
                    __nextHasNoMarginBottom: true,
                    label: t.breaking,
                    checked: Boolean(
                        pendingChoices.is_breaking ?? story?.is_breaking,
                    ),
                    disabled: busy !== null,
                    onChange: (next) => setChoice({ is_breaking: next }),
                }),
            ),
            state && el('p', { className: 'knabbel-radio-state' }, state),
        );
    }

    function RadioNews() {
        const { postId, enabled, syncWarning, isSaving } = data.useSelect(
            (select) => {
                const editor = select('core/editor');
                return {
                    postId: editor.getCurrentPostId(),
                    enabled: Boolean(
                        editor.getEditedPostAttribute('meta')?.[META_KEY],
                    ),
                    // Every save response carries this field. While a run is
                    // running or due it only says so, and the box checks back below.
                    syncWarning:
                        editor.getEditedPostAttribute('knabbel_sync_error'),
                    isSaving:
                        editor.isSavingPost() && !editor.isAutosavingPost(),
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
        useEffect(() => {
            if (!pending || isSaving || !postId) {
                return undefined;
            }
            const until = Date.now() + POLL_LIMIT;
            let stopped = false;
            let timer;
            const poll = (delay) => {
                timer = setTimeout(async () => {
                    const record = await apiFetch({
                        path: syncErrorPath(postId),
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

        // The meta box can be collapsed or out of view, so the error also
        // shows at the top of the editor.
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

        // The editor fills its store after this root mounts.
        if (!postId) {
            return null;
        }

        return el(
            'div',
            { className: 'knabbel-meta-box' },
            el(
                'div',
                { className: 'knabbel-toggle-bar' },
                el(
                    'label',
                    { className: 'knabbel-toggle-control' },
                    // A post edit like the title, so it is stored with the next save.
                    el('input', {
                        type: 'checkbox',
                        role: 'switch',
                        className: 'screen-reader-text',
                        checked: enabled,
                        onChange: () =>
                            editPost({ meta: { [META_KEY]: !enabled } }),
                    }),
                    el('span', {
                        className: 'knabbel-toggle-switch',
                        'aria-hidden': true,
                    }),
                    el(
                        'span',
                        { className: 'knabbel-toggle-title' },
                        text.label,
                    ),
                ),
            ),
            message &&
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
            enabled &&
                text.canEditText &&
                el(
                    'div',
                    { className: 'knabbel-fields' },
                    el(RadioText, { postId }),
                ),
        );
    }

    domReady(() => {
        const node = document.getElementById(ROOT_ID);
        if (node) {
            createRoot(node).render(el(RadioNews));
        }
    });
})(window.wp);
