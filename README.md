# ZuidWest Knabbel

Publishes selected WordPress posts as radio stories in the [Babbel API](https://github.com/oszuidwest/zwfm-babbel), with speech text generated through the WordPress AI Client.

## What it does

- adds a **Radionieuws** switch to the Summary panel of the block editor, with the last Babbel sync warning under it
- adds a **Radiotekst** panel where the newsroom edits the speech text, picks the newsreader and sets breaking news
- generates provider-independent speech text through the WordPress AI Client
- creates, updates, and deletes the matching Babbel story, and restores a story only when the Babbel account Knabbel uses deleted it
- refreshes a nightly pool of Babbel examples from the last three months, then selects eight per AI request: three directly accepted and five editor-adjusted texts when available
- excludes the current WordPress post from its own few-shot examples
- processes publication work asynchronously with Action Scheduler

## Requirements

- WordPress 7.0+
- PHP 8.4 or 8.5
- Posts edited in the block editor; the Classic Editor is not supported
- A compatible AI provider configured under **Settings > Connectors**
- A running instance of the [Babbel API](https://github.com/oszuidwest/zwfm-babbel) v1.1.0 or later

## Setup

1. Install the latest ZIP from [GitHub Releases](https://github.com/oszuidwest/zw-knabbel-wp/releases).
2. Activate the plugin and configure an AI provider under **Settings > Connectors**.
3. Configure Babbel and story defaults under **Settings > ZuidWest Knabbel**.
4. Enable **Radionieuws** on a post; publishing queues the story for generation and delivery.

## Radio text workflow

The newsroom writes and manages the radio text in WordPress; newsreaders only record it in Knabbel.

1. Write the article and turn on **Radionieuws**. The **Radiotekst** panel appears in the post sidebar.
2. Generate the speech text from the saved article, or wait for publication, which generates it as before. The panel counts the words against the 65-word guideline of the default prompt.
3. Edit the text, pick the newsreader and set breaking news if needed. These choices wait in the post until the next story run sends them, like any other change of the post; a draft sends them once it is published.
4. The newsreader opens the story in Knabbel, records it and makes it active.

The panel reads the story from Babbel each time it opens. A text is only saved from the text the editor saw: the one still waiting to be sent, or else Babbel's. When it changed meanwhile, for example by another editor or in Knabbel, the panel shows the current text and asks whether to use it or overwrite it. The run checks again before it sends: when Babbel's text changed after the save, the run holds the text back and the panel shows both, so the editor decides; the newsreader and breaking flag still go.

A story that was already recorded says so, and changing its text asks for confirmation, as the recording then no longer matches. A newsreader deleted in Babbel is left out of the run while the rest goes, and the panel asks for another one. Generating is limited to a few times a minute per editor and post.

`metadata.original_speech_text` keeps the unedited AI output, so an edit in the panel counts as an editor change for the few-shot pool and the edits analysis. **Opnieuw genereren** replaces the text and the AI text together. Babbel keeps a newsreader once one is assigned; the panel can change it but not clear it.

## Development

```bash
composer install
npm install
composer test
vendor/bin/phpcs
composer stan
npm run lint
shellcheck tests/e2e/run.sh
```

Run the isolated WordPress 7.1 and Babbel regression suite with:

```bash
BABBEL_PATH=../zwfm-babbel tests/e2e/run.sh
```

## Translations

```bash
wp i18n make-pot . languages/zw-knabbel-wp.pot --slug=zw-knabbel-wp --domain=zw-knabbel-wp
msgfmt -o languages/zw-knabbel-wp-nl_NL.mo languages/zw-knabbel-wp-nl_NL.po
```

## Release

The release workflow reads the version from `zw-knabbel-wp.php`, builds `zw-knabbel-wp-{version}.zip`, and attaches it to the GitHub Release.

## License

MIT
