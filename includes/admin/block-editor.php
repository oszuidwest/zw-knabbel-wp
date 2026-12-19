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
		array( 'wp-api-fetch', 'wp-components', 'wp-core-data', 'wp-data', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-notices', 'wp-plugins' ),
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
		$strings['wordLimit'] = get_plugin_settings()['word_limit'];
		$strings['maxLength'] = RADIO_TEXT_MAX_LENGTH;
		$strings['radioText'] = array(
			/* translators: %s: the state of the story in Babbel */
			'babbelStatus' => __( 'Babbel: %s', 'zw-knabbel-wp' ),
			'loading'      => __( 'Loading the radio text...', 'zw-knabbel-wp' ),
			'textLabel'    => __( 'Text for the newsreader', 'zw-knabbel-wp' ),
			/* translators: 1: number of words, 2: the guideline */
			'words'        => __( 'Words: %1$d (guideline: %2$d)', 'zw-knabbel-wp' ),
			'prepared'     => __( 'Saved with the post and used when the story is made; left empty, the text is generated.', 'zw-knabbel-wp' ),
			'creating'     => __( 'The story is being made in Babbel.', 'zw-knabbel-wp' ),
			'save'         => __( 'Save text', 'zw-knabbel-wp' ),
			'unsaved'      => __( 'The text has changes that are not saved.', 'zw-knabbel-wp' ),
			'breaking'     => __( 'Breaking news', 'zw-knabbel-wp' ),
			'statusLabels' => story_state_labels(),
			'deleted'      => __( 'The story is deleted in Babbel. Editing resumes once it is restored.', 'zw-knabbel-wp' ),
			'recorded'     => __( 'This story has been recorded. Change its text in Knabbel.', 'zw-knabbel-wp' ),
			'reload'       => __( 'Reload', 'zw-knabbel-wp' ),
		);
	}
	wp_localize_script( 'zw-knabbel-wp-block-editor', 'knabbelBlockEditor', $strings );
}

/**
 * Returns the labels of a story's state in Babbel, for the meta box and the comparison page.
 *
 * @since 2.4.0
 * @return array<string, string> Label per state.
 */
function story_state_labels(): array {
	return array(
		'draft'    => __( 'Draft', 'zw-knabbel-wp' ),
		'recorded' => __( 'Recorded', 'zw-knabbel-wp' ),
		'active'   => __( 'Active', 'zw-knabbel-wp' ),
		'expired'  => __( 'Expired', 'zw-knabbel-wp' ),
		'deleted'  => __( 'Deleted', 'zw-knabbel-wp' ),
	);
}
