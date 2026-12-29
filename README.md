# ZuidWest Knabbel

Publishes selected WordPress posts as radio stories in the [Babbel API](https://github.com/oszuidwest/zwfm-babbel), with speech text generated through the WordPress AI Client.

## What it does

- adds a **Radionieuws** switch to the block editor and shows the last Babbel sync warning there
- generates provider-independent speech text through the WordPress AI Client
- creates, updates, and deletes the matching Babbel story, and restores a story only when the Babbel account Knabbel uses deleted it
- refreshes a nightly pool of Babbel examples from the last three months and sends the eight most recently updated with each AI request, without texts the editors rewrote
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

The newsroom writes the radio text in WordPress; the newsreader is assigned and records in Knabbel.

With the **Leestekst** setting on (off by default), editors and administrators (`edit_others_posts`) get a meta box under the editor with the Radionieuws switch, the speech text and breaking news. Everyone else keeps the row in the Summary panel.

1. Before the story exists, the text and breaking flag are saved with the post and used when the story is made. Left empty, the text is generated.
2. Once the story exists, **Tekst opslaan** and the breaking switch write to Babbel at once.
3. When someone changed the text in Babbel in the meantime, a new text is refused: copy your text, reload the box, make your changes again and save. The text of a recorded story is changed in Knabbel, where it can be recorded again. A deleted story can be edited again once it is restored.

The box counts the words against the **Woorden** setting, which also fills `{words}` in the prompt.

## Comparison of AI and broadcast texts

With the **Vergelijking** setting on (off by default), the same users get **Berichten > Radioteksten**: the stories of the last 90 days, each rated by the share of words changed from the AI text to the text in Babbel now. Up to 5% is unchanged, up to 40% edited, and above that rewritten, as in the weekly babbel-analyse report. The shares at the top count only expired stories with an AI text. Opening a story shows both texts side by side. The page is cached for five minutes.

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
