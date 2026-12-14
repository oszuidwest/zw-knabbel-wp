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
			// The switch is part of the radio news features, besides the right to edit the post. Asked for the user
			// being checked, which need not be the current one.
			'auth_callback'     => static fn( $allowed, $key, $id, $user ): bool => user_can( $user, CAP_EDIT ) && user_can( $user, 'edit_post', $id ),
		)
	);

	// The block editor sends every registered meta value with each save, the switch included.
	add_filter( 'rest_pre_insert_post', __NAMESPACE__ . '\\keep_unchanged_switch', 10, 2 );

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
 * Leaves an unchanged Radio News switch out of a REST save of a post.
 *
 * The block editor sends the switch with every save once any meta changes,
 * also when it stays as it is, and core asks for the right to edit it when no
 * value is stored yet. Without this, someone who may edit the post but not the
 * radio news could not save it at all. A change still needs that right.
 *
 * @since 2.4.0
 * @param mixed            $prepared The post about to be stored.
 * @param \WP_REST_Request $request  The request.
 * @return mixed The post, unchanged.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function keep_unchanged_switch( mixed $prepared, \WP_REST_Request $request ): mixed {
	$meta = $request['meta'];
	$key  = '_zw_knabbel_send_to_babbel';
	if ( ! is_array( $meta ) || ! array_key_exists( $key, $meta ) || current_user_can( CAP_EDIT ) ) {
		return $prepared;
	}
	$post_id = $prepared instanceof \stdClass && isset( $prepared->ID ) ? (int) $prepared->ID : 0;
	$stored  = $post_id > 0 && (bool) get_post_meta( $post_id, $key, true );
	if ( filter_var( $meta[ $key ], FILTER_VALIDATE_BOOLEAN ) === $stored ) {
		unset( $meta[ $key ] );
		$request->set_param( 'meta', $meta );
	}
	return $prepared;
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
