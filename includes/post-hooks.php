<?php
/**
 * Global post hooks for story synchronization.
 *
 * These hooks run in all contexts (admin, REST API, CLI, cron) and only queue
 * a run of includes/reconcile.php; no Babbel call happens in the request.
 *
 * @package KnabbelWP
 * @since   0.2.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers post and metadata hooks.
 *
 * @since 0.2.0
 * @since 2.0.0 Registers the Radio News meta for REST and the sync warning REST field.
 * @since 2.1.0 Syncs a REST save once.
 * @since 2.2.0 Queues a reconcile run instead of syncing in the request.
 * @since 2.3.0 Registers the sweep for missed runs.
 * @since 2.4.0 Registers the Radio News field of the block editor.
 */
function register_post_hooks(): void {
	// The Radio News switch. The block editor saves it through REST.
	register_post_meta(
		'post',
		'_zw_knabbel_send_to_babbel',
		array(
			'type'              => 'boolean',
			'single'            => true,
			'default'           => false,
			'show_in_rest'      => true,
			'sanitize_callback' => static fn( mixed $value ): int => (int) filter_var( $value, FILTER_VALIDATE_BOOLEAN ),
			'auth_callback'     => static fn( $allowed, $meta_key, $post_id ): bool => current_user_can( 'edit_post', $post_id ),
		)
	);

	// Core draws the Radio News row in the block editor's Summary panel from this field.
	add_action( 'wp_entity_fields_api_init', __NAMESPACE__ . '\\register_radio_news_field' );
	add_filter( 'get_entity_view_config_posttype_post', __NAMESPACE__ . '\\add_radio_news_to_summary' );

	// The block editor shows the last sync error; it comes back with every save response, and says when a run is running or due.
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_sync_warning_field' );

	// Not wp_after_insert_post: a REST save skips that hook when a later field fails, after the post was written.
	add_action( 'wp_insert_post', __NAMESPACE__ . '\\handle_post_saved', 10, 2 );
	add_action( 'before_delete_post', __NAMESPACE__ . '\\handle_post_deleting', 10, 2 );
	add_action( 'deleted_post', __NAMESPACE__ . '\\handle_post_deleted', 10, 1 );

	// The switch, also when it changes outside a post save, for example from WP-CLI or code.
	add_action( 'updated_post_meta', __NAMESPACE__ . '\\handle_checkbox_meta_changed', 10, 3 );
	add_action( 'added_post_meta', __NAMESPACE__ . '\\handle_checkbox_meta_changed', 10, 3 );
	add_action( 'deleted_post_meta', __NAMESPACE__ . '\\handle_checkbox_meta_changed', 10, 3 );

	add_action( RECONCILE_HOOK, __NAMESPACE__ . '\\reconcile_story', 10, 1 );
	add_action( SWEEP_HOOK, __NAMESPACE__ . '\\sweep_missed_runs' );
	// Runs queued by an older version.
	add_action( 'knabbel_process_story', __NAMESPACE__ . '\\reconcile_story', 10, 1 );
}

/**
 * Adds the last Babbel sync error of a post to its REST response.
 *
 * Only in the edit context, so the message is not public.
 *
 * @since 2.0.0
 * @since 2.1.0 Leaves out the error while a retry is running or queued and not more than 10 minutes late.
 * @since 2.1.0 Renamed from knabbel_sync_warning; gives the message and whether saving the post again can fix the error.
 * @since 2.2.0 Shows the error while the next retry waits.
 * @since 2.3.0 Says when a run is running or due, so the block editor knows to check back.
 */
function register_sync_warning_field(): void {
	register_rest_field(
		'post',
		// A new name, so an editor tab opened before the update, which expects a string, finds nothing instead.
		'knabbel_sync_error',
		array(
			'get_callback' => static function (): ?array {
				// The controller sets up the global post, also for a request whose _fields leave out the id.
				$post = get_post();
				// Only a post that wants a story or has state can have a run, so other posts cost no queue lookup.
				if ( ! $post || ! post_needs_run( $post ) ) {
					return null;
				}
				// A run that is running or due has not failed yet, so the old error is hidden and the editor waits for the
				// outcome; the error stays stored for the metabox and settings page. A run more than 10 minutes late is not
				// happening (a stalled queue), so the error shows.
				$next = \as_next_scheduled_action( RECONCILE_HOOK, array( 'post_id' => $post->ID ), ACTION_GROUP );
				if ( true === $next || ( is_int( $next ) && $next <= time() && $next > time() - 10 * MINUTE_IN_SECONDS ) ) {
					return array( 'pending' => true );
				}
				$error = get_story_sync_error( get_story_state( $post->ID ) );
				return null === $error ? null : array(
					'message' => $error['message'],
					'retry'   => $error['retry'],
				);
			},
			'schema'       => array(
				'description' => __( 'Last Babbel sync error of the post.', 'zw-knabbel-wp' ),
				'type'        => array( 'object', 'null' ),
				'properties'  => array(
					'message' => array( 'type' => 'string' ),
					'retry'   => array(
						'description' => __( 'Whether saving the post again can fix the error.', 'zw-knabbel-wp' ),
						'type'        => 'boolean',
					),
					'pending' => array(
						'description' => __( 'Whether a run is running or due, so the outcome is not known yet.', 'zw-knabbel-wp' ),
						'type'        => 'boolean',
					),
				),
				'context'     => array( 'edit' ),
				'readonly'    => true,
			),
		)
	);
}

/**
 * Queues a run when a post may need its story created, changed or deleted.
 *
 * @since 0.2.0
 * @since 2.2.0 Queues a reconcile run instead of syncing.
 *
 * @param int      $post_id Post ID.
 * @param \WP_Post $post    Post object.
 */
function handle_post_saved( int $post_id, \WP_Post $post ): void {
	if ( post_needs_run( $post ) ) {
		queue_reconcile( $post_id );
	}
}

/**
 * Reports whether a post may need its story created, changed or deleted.
 *
 * A post that wants no story and has no state is left alone, so ordinary posts
 * cost no Babbel call.
 *
 * @since 2.2.0
 * @param \WP_Post $post The post.
 * @return bool True when a run should check the post.
 */
function post_needs_run( \WP_Post $post ): bool {
	// Revisions and autosaves have post type 'revision', so this also excludes them.
	return 'post' === $post->post_type && ( post_wants_story( $post ) || array() !== get_story_state( $post->ID ) );
}

/**
 * Returns the IDs of posts being deleted for good that need a run once they are gone.
 *
 * @since 2.2.0
 * @return array<int, true> Post IDs as keys.
 */
function &deleting_posts(): array {
	static $post_ids = array();
	return $post_ids;
}

/**
 * Notes a post that is being deleted for good while its state still exists.
 *
 * The run is queued after the delete: queued now, it could run while the post
 * still exists and find nothing to do.
 *
 * @since 2.2.0
 * @param int      $post_id Post ID.
 * @param \WP_Post $post    Post object.
 */
function handle_post_deleting( int $post_id, \WP_Post $post ): void {
	if ( post_needs_run( $post ) ) {
		$post_ids             = &deleting_posts();
		$post_ids[ $post_id ] = true;
	}
}

/**
 * Queues a run for a post that was deleted for good, so its story is deleted too.
 *
 * @since 2.2.0
 * @param int $post_id Post ID.
 */
function handle_post_deleted( int $post_id ): void {
	$post_ids = &deleting_posts();
	if ( isset( $post_ids[ $post_id ] ) ) {
		unset( $post_ids[ $post_id ] );
		queue_reconcile( $post_id );
	}
}

/**
 * Queues a run after a Radio News change.
 *
 * @since 0.5.0
 * @since 2.2.0 Queues a reconcile run instead of syncing.
 *
 * @param int|int[] $meta_id  Meta ID, or deleted meta IDs.
 * @param int       $post_id  Post ID.
 * @param string    $meta_key Meta key.
 */
function handle_checkbox_meta_changed( $meta_id, $post_id, $meta_key ): void {
	if ( '_zw_knabbel_send_to_babbel' !== $meta_key ) {
		return;
	}
	$post = get_post( $post_id );
	if ( $post ) {
		handle_post_saved( (int) $post_id, $post );
	}
}

/**
 * Describes the Radio News meta as a post field. Core draws its row in the
 * Summary panel and saves it through the REST meta of register_post_hooks().
 * Without the elements the popover has no Yes and No buttons.
 *
 * @since 2.4.0
 */
function register_radio_news_field(): void {
	wp_register_entity_fields(
		'zw-knabbel-wp',
		'postType',
		'post',
		array(
			array(
				'id'       => 'meta._zw_knabbel_send_to_babbel',
				'type'     => 'boolean',
				'label'    => __( 'Radio News', 'zw-knabbel-wp' ),
				'Edit'     => 'toggleGroup',
				'elements' => array(
					array(
						'value' => true,
						'label' => __( 'Yes', 'zw-knabbel-wp' ),
					),
					array(
						'value' => false,
						'label' => __( 'No', 'zw-knabbel-wp' ),
					),
				),
			),
		)
	);
}

/**
 * Puts the Radio News field at the end of the Summary panel of posts. merge()
 * adds it to core's list of fields; 1 is the version of the config format.
 *
 * @since 2.4.0
 *
 * @param \WP_View_Config_Data $data The view configuration of posts.
 * @return \WP_View_Config_Data The configuration with the field.
 */
function add_radio_news_to_summary( \WP_View_Config_Data $data ): \WP_View_Config_Data {
	return $data->merge( array( 'form' => array( 'fields' => array( 'meta._zw_knabbel_send_to_babbel' ) ) ), 1 );
}
