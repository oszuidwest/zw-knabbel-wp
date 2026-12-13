<?php
/**
 * Radio News control in the block editor.
 *
 * Adds a Radio News row to the Summary panel of posts and shows the last
 * Babbel sync error under it and as an editor notice. The script edits the post
 * meta and reads the knabbel_sync_error REST field, both registered in
 * includes/post-hooks.php. With Radio News on, a Radio text panel shows the
 * speech text, the voice and the breaking flag through the routes in
 * includes/radio-text.php. Its styles are in assets/admin.css, loaded by
 * metabox_enqueue_assets().
 *
 * @package KnabbelWP
 * @since   2.0.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the block editor hooks.
 *
 * @since 2.0.0
 */
function block_editor_init(): void {
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\block_editor_enqueue_assets' );
}

/**
 * Loads the Radio News script on the post editor.
 *
 * The strings come from PHP, so the plugin's PO file translates them and no
 * JSON translation files are needed.
 *
 * @since 2.0.0
 */
function block_editor_enqueue_assets(): void {
	$post = get_post();
	if ( ! $post || 'post' !== $post->post_type ) {
		return;
	}

	wp_enqueue_script(
		'zw-knabbel-wp-block-editor',
		KNABBEL_PLUGIN_URL . 'assets/block-editor.js',
		array( 'wp-api-fetch', 'wp-components', 'wp-core-data', 'wp-data', 'wp-editor', 'wp-element', 'wp-notices', 'wp-plugins' ),
		KNABBEL_VERSION,
		true
	);

	wp_localize_script(
		'zw-knabbel-wp-block-editor',
		'knabbelBlockEditor',
		array(
			'label'            => __( 'Radio News', 'zw-knabbel-wp' ),
			'yes'              => __( 'Yes', 'zw-knabbel-wp' ),
			'no'               => __( 'No', 'zw-knabbel-wp' ),
			'syncWarningTitle' => __( 'Babbel was not updated', 'zw-knabbel-wp' ),
			'tryAgain'         => __( 'Try again', 'zw-knabbel-wp' ),
			'radioText'        => array(
				'title'           => __( 'Radio text', 'zw-knabbel-wp' ),
				'loading'         => __( 'Loading the radio text...', 'zw-knabbel-wp' ),
				'textLabel'       => __( 'Speech text', 'zw-knabbel-wp' ),
				'help'            => __( 'The newsreader reads this text. Recording happens in Knabbel.', 'zw-knabbel-wp' ),
				/* translators: 1: number of words, 2: the guideline */
				'words'           => __( '%1$d words (guideline: %2$d)', 'zw-knabbel-wp' ),
				'generate'        => __( 'Generate speech text', 'zw-knabbel-wp' ),
				'regenerate'      => __( 'Generate again', 'zw-knabbel-wp' ),
				'confirmGenerate' => __( 'Generating again replaces the text you changed. Continue?', 'zw-knabbel-wp' ),
				'generating'      => __( 'Generating...', 'zw-knabbel-wp' ),
				'saveFirst'       => __( 'Save the article first; the speech text is made from the saved article.', 'zw-knabbel-wp' ),
				'save'            => __( 'Save text', 'zw-knabbel-wp' ),
				'saving'          => __( 'Saving...', 'zw-knabbel-wp' ),
				'unsaved'         => __( 'The text has changes that are not saved.', 'zw-knabbel-wp' ),
				'voice'           => __( 'Newsreader', 'zw-knabbel-wp' ),
				'noVoice'         => __( 'Not assigned yet', 'zw-knabbel-wp' ),
				'breaking'        => __( 'Breaking news', 'zw-knabbel-wp' ),
				'pending'         => __( 'Waiting to be sent to Babbel.', 'zw-knabbel-wp' ),
				'unpublished'     => __( 'Sent to Babbel once the article is published.', 'zw-knabbel-wp' ),
				/* translators: %s: Babbel story status, such as draft or active */
				'inBabbel'        => __( 'In Babbel, status: %s', 'zw-knabbel-wp' ),
				'statusDraft'     => __( 'draft', 'zw-knabbel-wp' ),
				'statusActive'    => __( 'active', 'zw-knabbel-wp' ),
				'statusExpired'   => __( 'expired', 'zw-knabbel-wp' ),
				'conflict'        => __( 'The text changed since you opened it. This is the current text:', 'zw-knabbel-wp' ),
				'useCurrent'      => __( 'Use the current text', 'zw-knabbel-wp' ),
				'overwrite'       => __( 'Overwrite with my text', 'zw-knabbel-wp' ),
				'parked'          => __( 'The text in Babbel changed before yours was sent, so yours was held back. Babbel has:', 'zw-knabbel-wp' ),
				'useBabbel'       => __( 'Use the Babbel text', 'zw-knabbel-wp' ),
				'sendMine'        => __( 'Send my text anyway', 'zw-knabbel-wp' ),
				'recorded'        => __( 'This story has already been recorded.', 'zw-knabbel-wp' ),
				'audioWarning'    => __( 'The text will then differ from the recording; have the story recorded again. Continue?', 'zw-knabbel-wp' ),
				'deletedInBabbel' => __( 'This story was deleted in Babbel.', 'zw-knabbel-wp' ),
				'voiceMissing'    => __( 'The chosen newsreader no longer exists in Babbel. Choose another one.', 'zw-knabbel-wp' ),
				'reload'          => __( 'Reload', 'zw-knabbel-wp' ),
				'failed'          => __( 'The radio text was not saved', 'zw-knabbel-wp' ),
			),
		)
	);
}
