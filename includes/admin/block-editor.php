<?php
/**
 * The Radionieuws meta box in the block editor.
 *
 * A meta box under the editor with the Radio News switch, the last Babbel sync
 * error (also shown as an editor notice) and, with the switch on, the speech
 * text, the breaking flag and the state of the story in Babbel. The script
 * mounts a React root in the box; it edits the post meta and reads the
 * knabbel_sync_error REST field, both registered in includes/post-hooks.php,
 * and changes the text through the routes in includes/radio-text.php. Its
 * styles are in assets/admin.css, loaded by metabox_enqueue_assets().
 *
 * @package KnabbelWP
 * @since   2.0.0
 * @since   2.4.0 A meta box under the editor instead of a Summary row and sidebar panel.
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
	add_action( 'add_meta_boxes_post', __NAMESPACE__ . '\\block_editor_add_meta_box' );
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\block_editor_enqueue_assets' );
}

/**
 * Adds the Radionieuws meta box under the editor of posts.
 *
 * Only in the block editor, which the script needs.
 *
 * @since 2.4.0
 * @param \WP_Post $post The post being edited.
 */
function block_editor_add_meta_box( \WP_Post $post ): void {
	if ( ! use_block_editor_for_post( $post ) ) {
		return;
	}
	add_meta_box(
		'knabbel-radionieuws-box',
		__( 'Radio News', 'zw-knabbel-wp' ),
		__NAMESPACE__ . '\\block_editor_render_meta_box',
		'post',
		'normal',
		'high'
	);
}

/**
 * Renders the element the script mounts the meta box in.
 *
 * @since 2.4.0
 */
function block_editor_render_meta_box(): void {
	echo '<div id="knabbel-radionieuws"><p class="knabbel-radio-state">' . esc_html__( 'Loading the radio text...', 'zw-knabbel-wp' ) . '</p></div>';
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
		array( 'wp-api-fetch', 'wp-components', 'wp-core-data', 'wp-data', 'wp-dom-ready', 'wp-editor', 'wp-element', 'wp-html-entities', 'wp-notices' ),
		KNABBEL_VERSION,
		true
	);

	wp_localize_script(
		'zw-knabbel-wp-block-editor',
		'knabbelBlockEditor',
		array(
			'label'            => __( 'Radio News', 'zw-knabbel-wp' ),
			'syncWarningTitle' => __( 'Babbel was not updated', 'zw-knabbel-wp' ),
			'tryAgain'         => __( 'Try again', 'zw-knabbel-wp' ),
			'canEditText'      => current_user_can( RADIO_TEXT_CAP ),
			'radioText'        => array(
				'title'           => __( 'Speech text', 'zw-knabbel-wp' ),
				'loading'         => __( 'Loading the radio text...', 'zw-knabbel-wp' ),
				'textLabel'       => __( 'Text for the newsreader', 'zw-knabbel-wp' ),
				'help'            => __( 'The newsreader reads this text. Recording happens in Knabbel.', 'zw-knabbel-wp' ),
				/* translators: 1: number of words, 2: the guideline */
				'words'           => __( 'Words: %1$d (guideline: %2$d)', 'zw-knabbel-wp' ),
				'generate'        => __( 'Generate with AI', 'zw-knabbel-wp' ),
				'regenerate'      => __( 'Generate again', 'zw-knabbel-wp' ),
				'confirmGenerate' => __( 'Generating again replaces the text you changed. Continue?', 'zw-knabbel-wp' ),
				'generating'      => __( 'Generating...', 'zw-knabbel-wp' ),
				'saveFirst'       => __( 'Save the article first; the speech text is made from the saved article.', 'zw-knabbel-wp' ),
				'save'            => __( 'Save text', 'zw-knabbel-wp' ),
				'saving'          => __( 'Saving...', 'zw-knabbel-wp' ),
				'unsaved'         => __( 'The text has changes that are not saved.', 'zw-knabbel-wp' ),
				'breaking'        => __( 'Breaking news', 'zw-knabbel-wp' ),
				'pending'         => __( 'Waiting to be sent to Babbel.', 'zw-knabbel-wp' ),
				'unpublished'     => __( 'Sent to Babbel once the article is published or scheduled.', 'zw-knabbel-wp' ),
				'saveSwitch'      => __( 'Save the post to enable Radio News.', 'zw-knabbel-wp' ),
				'notInBabbel'     => __( 'Not in Babbel yet.', 'zw-knabbel-wp' ),
				'statusDraft'     => __( 'Draft', 'zw-knabbel-wp' ),
				'statusRecorded'  => __( 'Recorded', 'zw-knabbel-wp' ),
				'statusActive'    => __( 'Active', 'zw-knabbel-wp' ),
				'statusExpired'   => __( 'Expired', 'zw-knabbel-wp' ),
				'statusDeleted'   => __( 'Deleted', 'zw-knabbel-wp' ),
				'conflict'        => __( 'The text changed since you opened it. This is the current text:', 'zw-knabbel-wp' ),
				'useCurrent'      => __( 'Use the current text', 'zw-knabbel-wp' ),
				'overwrite'       => __( 'Overwrite with my text', 'zw-knabbel-wp' ),
				'forceGenerate'   => __( 'Generate again and overwrite the current text', 'zw-knabbel-wp' ),
				'parked'          => __( 'The text in Babbel changed before yours was sent, so yours was held back. Babbel has:', 'zw-knabbel-wp' ),
				'useBabbel'       => __( 'Use the Babbel text', 'zw-knabbel-wp' ),
				'sendMine'        => __( 'Send my text anyway', 'zw-knabbel-wp' ),
				'recorded'        => __( 'This story has already been recorded.', 'zw-knabbel-wp' ),
				'audioWarning'    => __( 'The text will then differ from the recording; have the story recorded again. Continue?', 'zw-knabbel-wp' ),
				'reload'          => __( 'Reload', 'zw-knabbel-wp' ),
				'failed'          => __( 'The radio text was not saved', 'zw-knabbel-wp' ),
			),
		)
	);
}
