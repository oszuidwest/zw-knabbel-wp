# ZuidWest Knabbel

Publishes selected WordPress posts as radio stories in the [Babbel API](https://github.com/oszuidwest/zwfm-babbel), with speech text generated through the WordPress AI Client.

## What it does

- adds a **Radionieuws** row (Ja/Nee) to the Summary panel of the block editor, with the last Babbel sync warning under it; with the **Leestekst** setting on, a meta box under the editor holds the switch, the speech text, breaking news and the story's state in Babbel instead
- generates provider-independent speech text through the WordPress AI Client
- creates, updates, and deletes the matching Babbel story, and restores a story only when the Babbel account Knabbel uses deleted it
- refreshes a nightly pool of Babbel examples from the last three months, then selects eight per AI request: three directly accepted and five editor-adjusted texts when available
- excludes the current WordPress post from its own few-shot examples
- processes publication work asynchronously with Action Scheduler

## Requirements

- WordPress 7.2+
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

The newsroom writes and manages the radio text in WordPress; the newsreader is assigned and records in Knabbel. WordPress never sets or clears a story's voice.

With the **Leestekst** setting on (Instellingen, off by default):

1. Write the article and turn on **Radionieuws** in the meta box under the editor. The speech text appears below the switch.
2. Use **Genereer met AI** to make a suggestion from the saved article; it fills the text field and is not saved yet. Or let the story run generate the text when you publish or schedule the article. The box counts the words against the **Woorden** setting, which also fills `{words}` in the prompt.
3. Click **Tekst opslaan**. For a story that exists, the text goes to Babbel at once; changing the breaking news switch does too. On a draft, the text and breaking flag are kept in WordPress and used when the story is first made at publication or scheduling.
4. In Knabbel the story gets its newsreader, who records it and makes it active.

The box shows the story's state in Babbel: concept, ingesproken (a draft with audio), actief, verlopen or verwijderd. It reads the story from Babbel each time the editor opens. Saving checks Babbel's text first: when it changed since the box loaded, for example in Knabbel, the box shows the current text and asks whether to use it or overwrite it. A story that was already recorded asks for confirmation before its text changes, as the recording then no longer matches. A deleted story can be edited again once it is restored. Generating is limited to a few times a minute per editor and post.

`metadata.original_speech_text` keeps the unedited AI output: saving a suggestion as generated stores it with the text, so a later edit counts as an editor change for the few-shot pool and the edits analysis. A text written by hand has no AI original.

The Radio News switch is saved with the post. Speech text and breaking news use the plugin's REST routes. Save any changes to the article before generating its speech text. The meta box needs the block editor. It is a classic meta box, and the editor canvas stays in an iframe with it. The speech text, generating and breaking news need `edit_others_posts` (editors and administrators), also on the REST routes; other users keep the Summary row. An editor who hides the box under Preferences only stops seeing it: the choices already made stay, and runs go on as before.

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
