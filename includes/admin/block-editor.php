<?php
/**
 * Babbel sync warning in the block editor.
 *
 * Shows the last Babbel sync error under the Radio News row of the Summary
 * panel of posts, and as an editor notice. Core draws the row from the field
 * registered in includes/post-hooks.php. The script reads the
 * knabbel_sync_error REST field, also registered there. Its styles are in
 * assets/admin.css, loaded by metabox_enqueue_assets().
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
 * Loads the sync error script on the post editor.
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
			'syncWarningTitle' => __( 'Babbel was not updated', 'zw-knabbel-wp' ),
			'tryAgain'         => __( 'Try again', 'zw-knabbel-wp' ),
		)
	);
}
