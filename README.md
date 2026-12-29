# ZuidWest Knabbel

Publishes selected WordPress posts as radio stories in the [Babbel API](https://github.com/oszuidwest/zwfm-babbel), with speech text generated through the WordPress AI Client.

## What it does

- adds a **Radionieuws** row (Ja/Nee) to the Summary panel of the block editor, with the last Babbel sync warning under it; with the **Leestekst** setting on, a meta box under the editor holds the switch, the speech text and breaking news instead
- generates provider-independent speech text through the WordPress AI Client
- creates, updates, and deletes the matching Babbel story, and restores a story only when the Babbel account Knabbel uses deleted it
- refreshes a nightly pool of Babbel examples from the last three months, then selects the newest eight per AI request: three directly accepted and five editor-adjusted texts when available, without texts the editors rewrote
- excludes the current WordPress post from its own few-shot examples
- processes publication work asynchronously with Action Scheduler

## Requirements

- WordPress 7.2+
- PHP 8.4 or 8.5
- Posts edited in the block editor; the Classic Editor is not supported
- A compatible AI provider configured under **Settings > Connectors**, to generate the speech text
- A running instance of the [Babbel API](https://github.com/oszuidwest/zwfm-babbel) v1.1.0 or later

## Setup

1. Install the latest ZIP from [GitHub Releases](https://github.com/oszuidwest/zw-knabbel-wp/releases).
2. Activate the plugin. To generate the speech text, configure an AI provider under **Settings > Connectors**.
3. Configure Babbel and story defaults under **Settings > ZuidWest Knabbel**.
4. Enable **Radionieuws** on a post; publishing queues the story for generation and delivery.

## Radio text workflow

The newsroom writes the radio text in WordPress; the newsreader is assigned and records in Knabbel. WordPress never sets or clears a story's voice.

With the **Leestekst** setting on (Instellingen, off by default), editors and administrators (`edit_others_posts`) get a meta box under the editor with the Radio News switch, the speech text and breaking news. Everyone else keeps the Summary row.

1. Before the story exists, the text and breaking flag are saved with the post. When the story is made at publication or scheduling, it gets that text; left empty, the text is generated as before. While the story is being made, the box waits.
2. Once the story exists, the box shows Babbel's text and the story's state (concept, ingesproken, actief, verlopen or verwijderd). **Tekst opslaan** and the breaking switch write to Babbel at once.
3. A new text is refused when someone changed the text in Babbel since the box loaded it, for example in Knabbel: copy your text, reload the box, then make your changes again and save. Breaking news can still be changed. Once a story is recorded, its text is changed in Knabbel, where it can be recorded again. A deleted story can be edited again once it is restored.

The box counts the words against the **Woorden** setting, which also fills `{words}` in the prompt. `metadata.original_speech_text` keeps the AI output the story was made with; a text written before the story existed has none. The meta box needs the block editor.

## Comparison of AI and broadcast texts

With the **Vergelijking** setting on (off by default), editors and administrators (`edit_others_posts`) get **Berichten > Radioteksten**. It lists this site's stories from the last 90 days, 50 per page, and rates each one by the share of words changed from `metadata.original_speech_text` to the text in Babbel now: unchanged up to 5%, edited up to 40%, rewritten above that. Words are matched as the weekly babbel-analyse report matches them (Python's `SequenceMatcher`), and the shares at the top count only expired stories with an AI text, as the report does. Opening a story shows the changes from the AI text side by side. Babbel, which also holds other sites' stories, is read in at most ten list calls of a hundred and cached for five minutes; when all ten are full, the page says older stories may be missing.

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

Run the isolated WordPress 7.2 and Babbel regression suite with:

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
