<?php
/**
 * Radio News in the block editor.
 *
 * Core draws the Radio News row (includes/post-hooks.php). The script shows the
 * last Babbel sync error and, when the speech text setting is on, a meta box
 * with the Radio News switch and the speech text (includes/radio-text.php).
 *
 * @package KnabbelWP
 * @since   2.0.0
 * @since   2.4.0 The speech text meta box.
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
 * Adds the Radio News meta box with the speech text. Only in the block editor,
 * which the script needs.
 *
 * @since 2.4.0
 */
function block_editor_add_meta_box(): void {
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
	echo '<div id="knabbel-radionieuws"></div>';
}

/**
 * Loads the editor script on posts.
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
		array( 'wp-api-fetch', 'wp-components', 'wp-core-data', 'wp-data', 'wp-editor', 'wp-element', 'wp-html-entities', 'wp-notices', 'wp-plugins' ),
		KNABBEL_VERSION,
		true
	);

	$strings = array(
		'syncWarningTitle' => __( 'Babbel was not updated', 'zw-knabbel-wp' ),
		'tryAgain'         => __( 'Try again', 'zw-knabbel-wp' ),
	);
	if ( speech_text_box_enabled() ) {
		// The post editor collects its meta boxes after enqueue_block_editor_assets.
		add_action( 'add_meta_boxes_post', __NAMESPACE__ . '\\block_editor_add_meta_box' );
		$strings['label']     = __( 'Radio News', 'zw-knabbel-wp' );
		$strings['radioText'] = array(
			/* translators: %s: the state of the story in Babbel */
			'babbelStatus'    => __( 'Babbel: %s', 'zw-knabbel-wp' ),
			'loading'         => __( 'Loading the radio text...', 'zw-knabbel-wp' ),
			'textLabel'       => __( 'Text for the newsreader', 'zw-knabbel-wp' ),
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
			'statusLabels'    => array(
				'draft'    => __( 'Draft', 'zw-knabbel-wp' ),
				'recorded' => __( 'Recorded', 'zw-knabbel-wp' ),
				'active'   => __( 'Active', 'zw-knabbel-wp' ),
				'expired'  => __( 'Expired', 'zw-knabbel-wp' ),
				'deleted'  => __( 'Deleted', 'zw-knabbel-wp' ),
			),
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
		);
	}
	wp_localize_script( 'zw-knabbel-wp-block-editor', 'knabbelBlockEditor', $strings );
}
