# ZuidWest Knabbel

Publishes selected WordPress posts as radio stories in the [Babbel API](https://github.com/oszuidwest/zwfm-babbel), with speech text generated through the WordPress AI Client.

## What it does

- adds a **Radionieuws** meta box under the block editor: a switch, the last Babbel sync warning, and the speech text the newsroom writes, with breaking news and the story's state in Babbel
- adds a **Radionieuws** admin menu with a comparison of AI and broadcast texts, and the settings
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
3. Configure Babbel and story defaults under **Radionieuws > Instellingen**. The old address under **Settings** redirects there.
4. Enable **Radionieuws** on a post; publishing queues the story for generation and delivery.

## Radio text workflow

The newsroom writes and manages the radio text in WordPress; the newsreader is assigned and records in Knabbel. WordPress never sets or clears a story's voice.

1. Write the article and turn on **Radionieuws** in the meta box under the editor. The speech text appears below the switch.
2. Use **Genereer met AI** to make the speech text from the saved article, or wait for publication, which generates it as before. The box counts the words against the 65-word guideline of the default prompt.
3. Edit the text and set breaking news if needed. These choices wait in the post until the next story run sends them, like any other change of the post; a draft sends them once it is published.
4. In Knabbel the story gets its newsreader, who records it and makes it active.

The box shows the story's state in Babbel: concept, ingesproken (a draft with audio), actief, verlopen or verwijderd. It reads the story from Babbel each time the editor opens. A text is only saved from the text the editor saw: the one still waiting to be sent, or else Babbel's. When it changed meanwhile, for example by another editor or in Knabbel, the box shows the current text and asks whether to use it or overwrite it. The run checks again before it sends: when Babbel's text changed after the first save that is still waiting, however often the editor saved since, the run holds the text back and the box shows both, so the editor decides; the breaking flag still goes. Generating checks again once the AI is done, so a text another editor saved meanwhile is kept and shown as a conflict.

A story that was already recorded says so, and changing its text asks for confirmation, as the recording then no longer matches. Generating is limited to a few times a minute per editor and post.

`metadata.original_speech_text` keeps the unedited AI output, so an edit in the box counts as an editor change for the few-shot pool and the edits analysis. **Opnieuw genereren** replaces the text and the AI text together, and asks first when the text was edited.

The text, the breaking flag and generating go through the plugin's REST routes, not the post form, so they never wait for the post to be saved. The meta box needs the block editor. It is a classic meta box; in WordPress 7.1 the editor canvas stays in an iframe with it. Whoever lacks `edit_radionieuws` does not get the box, so they cannot turn on Radionieuws or see the text; an editor does that for them. An editor who hides the box under Preferences only stops seeing it: the choices already made stay, and runs go on as before.

## Comparison of AI and broadcast texts

**Radionieuws > Vergelijking** lists the radio stories of the last 90 days with the AI text (`metadata.original_speech_text`) next to the text in Babbel now, which the newsroom or a newsreader may have changed. A story opens as a word diff, with a link to its post.

Each story is rated by the share of words changed: the words outside the longest common sequence of words, over the length of the longer text. The thresholds are those of the weekly edits analysis, so both tell the same story:

| Status | Words changed |
| --- | --- |
| Ongewijzigd | 5% or less |
| Aangepast | over 5%, up to 40% |
| Herschreven | over 40% |
| Geen AI | no AI text, because the newsroom wrote the text itself |

The percentages at the top count the stories that aired with an AI text, the ones the weekly analysis counts; the list shows every story. The page shows this site's 300 most recent stories, read in at most ten list calls of a hundred and cached for five minutes, and says so when older ones are left out. It asks Babbel only for the fields it shows, and caches only what it shows. When Babbel cannot be reached it says so and caches nothing.

## Capabilities

The plugin adds three capabilities, granted once: on the first activation, or on the first request after an update to a version that adds them:

| Capability | Gives | Administrator | Editor |
| --- | --- | --- | --- |
| `manage_radionieuws` | Settings and the speech prompt | yes | no |
| `edit_radionieuws` | The meta box: switch, generating, text and breaking news | yes | yes |
| `read_radionieuws` | The comparison page | yes | yes |

Authors, contributors and subscribers get none. They can still save their posts: the block editor sends the Radionieuws switch with every save, and an unchanged switch is left out of that save; changing it needs `edit_radionieuws`. The meta box and its routes also need the right to edit the post itself. A capability taken away from a role, for example with a role editor plugin, stays away, also when the plugin is activated again. The `knabbel_prompt_bot` role keeps its own `knabbel_manage_speech_prompt`, which still opens the speech prompt route. Uninstalling removes the capabilities from every role, on every site of a network.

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
