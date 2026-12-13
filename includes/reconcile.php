<?php
/**
 * Story reconciliation: makes Babbel match the post.
 *
 * Saves and Radio News changes only queue a run. A run holds a lock on the
 * post, reads the post and the Babbel story fresh, and makes the story match
 * what the post wants now. So a run never acts on an old save, and a run that
 * fails or is missed is made up by the next one.
 *
 * @package KnabbelWP
 * @since   2.2.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RECONCILE_HOOK = 'knabbel_reconcile_story';
const ACTION_GROUP   = 'zw-knabbel-wp';
const SWEEP_HOOK     = 'knabbel_reconcile_sweep';

// Retries after a failure that can pass: 1, 2, 4, 8 and 16 minutes, then saving the post tries again.
const MAX_ATTEMPTS = 6;

/**
 * Queues a run for a post, unless a pending run will start by then.
 *
 * A running run does not count: it may have read the post before the change.
 * Two requests can both queue a run; a run that finds the post locked queues itself a minute later.
 *
 * @since 2.2.0
 * @param int $post_id Post ID.
 * @param int $delay   Seconds from now.
 * @return bool False when the run could not be queued.
 */
function queue_reconcile( int $post_id, int $delay = 0 ): bool {
	$at      = time() + $delay;
	$pending = \as_get_scheduled_actions(
		array(
			'hook'         => RECONCILE_HOOK,
			'args'         => array( 'post_id' => $post_id ),
			'group'        => ACTION_GROUP,
			'status'       => \ActionScheduler_Store::STATUS_PENDING,
			'date'         => $at,
			'date_compare' => '<=',
			'per_page'     => 1,
		),
		'ids'
	);
	if ( array() !== $pending || \as_schedule_single_action( $at, RECONCILE_HOOK, array( 'post_id' => $post_id ), ACTION_GROUP ) ) {
		return true;
	}
	log( 'error', 'Reconcile', 'Could not queue a story run', array( 'post_id' => $post_id ) );
	return false;
}

/**
 * Runs the reconciliation of a post under its lock.
 *
 * @since 2.2.0
 * @param int $post_id Post ID.
 */
function reconcile_story( int $post_id ): void {
	if ( $post_id > 0 && ! with_post_lock( $post_id, __NAMESPACE__ . '\\reconcile_post' ) ) {
		log( 'info', 'Reconcile', 'Another run holds the post, so this one tries again in a minute', array( 'post_id' => $post_id ) );
		queue_reconcile( $post_id, MINUTE_IN_SECONDS );
	}
}

/**
 * Calls a function with the MySQL lock of a post, unless another request holds it.
 *
 * @since 2.2.0
 * @param int                 $post_id  Post ID.
 * @param callable(int): void $callback Gets the post ID.
 * @return bool False when another request holds the lock, so the callback did not run.
 */
function with_post_lock( int $post_id, callable $callback ): bool {
	return with_lock( reconcile_lock_name( $post_id ), 0, static fn() => $callback( $post_id ) );
}

/**
 * Calls a function with a named MySQL lock.
 *
 * @since 2.4.0
 * @param string           $lock     Lock name, at most 64 characters.
 * @param int              $wait     Seconds to wait for the lock.
 * @param callable(): void $callback The function.
 * @return bool False when the lock was not had within the wait, so the callback did not run.
 */
function with_lock( string $lock, int $wait, callable $callback ): bool {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $wait ) ) ) {
		return false;
	}
	try {
		$callback();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
	return true;
}

/**
 * Returns the name of the MySQL lock a run holds on a post.
 *
 * @since 2.2.0
 * @param int $post_id Post ID.
 * @return string The lock name: per database server, so it includes this site, and at most 64 characters.
 */
function reconcile_lock_name( int $post_id ): string {
	return 'knabbel_' . substr( md5( home_url() ), 0, 12 ) . '_' . $post_id;
}

/**
 * Returns the post as stored now, not as cached earlier in this request.
 *
 * @since 2.2.0
 * @param int $post_id Post ID.
 * @return \WP_Post|null The post, or null when it was deleted.
 */
function fresh_post( int $post_id ): ?\WP_Post {
	wp_cache_delete( $post_id, 'posts' );
	wp_cache_delete( $post_id, 'post_meta' );
	return get_post( $post_id );
}

/**
 * Makes the Babbel story match what the post wants now.
 *
 * @since 2.2.0
 * @param int $post_id Post ID.
 */
function reconcile_post( int $post_id ): void {
	$post = fresh_post( $post_id );
	if ( $post && 'post' !== $post->post_type ) {
		return;
	}
	$state = get_story_state( $post_id );

	$story = babbel_find_story_by_external_id( (string) $post_id, story_external_url( $post_id ) );
	if ( is_wp_error( $story ) ) {
		record_error( $post_id, $state, 'update', $story );
		return;
	}
	$wanted = $post && post_wants_story( $post );
	if ( null === $story && '' !== (string) ( $state['story_id'] ?? '' ) ) {
		// A story from before stories had an external ID. A delete by its ID is safe to repeat; making another story
		// would send the post twice.
		if ( ! $wanted ) {
			remove_story(
				$post_id,
				$post,
				$state,
				array(
					'story_id' => (string) $state['story_id'],
					'deleted'  => false,
				)
			);
			return;
		}
		$message = __( 'Babbel has no story linked to this post, so its old story cannot be updated.', 'zw-knabbel-wp' );
		record_failure( $post_id, $state, $message, 'update', false, false );
		return;
	}

	if ( ! $wanted ) {
		remove_story( $post_id, $post, $state, $story );
	} elseif ( null === $story ) {
		create_story( $post, $state );
	} else {
		sync_story( $post, $state, $story );
	}
}

/**
 * Brings back or updates an existing story of a post that wants one.
 *
 * @since 2.2.0
 * @param \WP_Post                               $post  The post.
 * @param array<string, mixed>                   $state Story state.
 * @param array{story_id: string, deleted: bool} $story The Babbel story.
 *
 * @phpstan-param StoryState $state
 */
function sync_story( \WP_Post $post, array $state, array $story ): void {
	$state['story_id'] = $story['story_id'];
	if ( $story['deleted'] ) {
		restore_story( $post, $state );
	} else {
		update_story( $post, $state );
	}
}

/**
 * Deletes the story of a post that should not have one.
 *
 * @since 2.2.0
 * @param int                                         $post_id Post ID.
 * @param \WP_Post|null                               $post    The post, or null when it was deleted.
 * @param array<string, mixed>                        $state   Story state.
 * @param array{story_id: string, deleted: bool}|null $story   The Babbel story, or null when there is none.
 *
 * @phpstan-param StoryState $state
 */
function remove_story( int $post_id, ?\WP_Post $post, array $state, ?array $story ): void {
	if ( null === $story ) {
		// Nothing in Babbel, so nothing to remember. A deleted post has no state left.
		if ( $post && array() !== $state ) {
			delete_story_state( $post_id );
		}
		return;
	}

	if ( ! $story['deleted'] ) {
		$result = babbel_delete_story( $story['story_id'] );
		if ( ! $result['success'] ) {
			record_failure( $post_id, $state, $result['message'], 'delete', $result['transient'] ?? false );
			return;
		}
	}

	if ( ! $post ) {
		return;
	}
	$message = match ( true ) {
		! get_post_meta( $post_id, '_zw_knabbel_send_to_babbel', true ) => __( 'Story deleted from Babbel', 'zw-knabbel-wp' ),
		'trash' === $post->post_status                       => __( 'Story deleted (post trashed)', 'zw-knabbel-wp' ),
		default                                              => __( 'Story deleted (post unpublished)', 'zw-knabbel-wp' ),
	};
	record_success(
		$post_id,
		$state,
		array(
			'story_id' => $story['story_id'],
			'status'   => StoryStatus::Deleted->value,
			// A story that was already deleted keeps its message.
			'message'  => $story['deleted'] ? ( $state['message'] ?? $message ) : $message,
		)
	);
}

/**
 * Generates the speech text and creates the story of a post.
 *
 * @since 2.2.0
 * @param \WP_Post             $post  The post.
 * @param array<string, mixed> $state Story state.
 *
 * @phpstan-param StoryState $state
 */
function create_story( \WP_Post $post, array $state ): void {
	$post_id = $post->ID;
	$state   = array_merge(
		$state,
		array(
			'status'  => StoryStatus::Processing->value,
			'message' => __( 'Story is being processed...', 'zw-knabbel-wp' ),
		)
	);
	save_story_state( $post_id, $state );

	$article = wp_strip_all_tags( $post->post_content );
	$pending = get_radio_pending( $post_id );
	$texts   = radio_text_for_create( $pending, $article );
	if ( null === $texts ) {
		$generated = ai_generate_content( $article, $post_id );

		// Generating takes a while. A change meanwhile queued another run, which waits for this one; read the post again.
		$post = fresh_post( $post_id );
		if ( ! $post || ! post_wants_story( $post ) ) {
			delete_story_state( $post_id );
			return;
		}
		if ( wp_strip_all_tags( $post->post_content ) !== $article ) {
			// The text was made from the old article; the next run makes it again.
			queue_reconcile( $post_id );
			return;
		}

		if ( is_wp_error( $generated ) ) {
			$state['status'] = StoryStatus::Error->value;
			// Without a working AI setup, trying again fails the same way.
			$available = 'ai_unavailable' !== $generated->get_error_code();
			record_failure( $post_id, $state, $generated->get_error_message(), 'create', $available, $available );
			return;
		}
		$texts = array(
			'text'       => $generated['text'],
			'ai_text'    => $generated['text'],
			'generation' => $generated['generation'],
		);
	}
	$state['status'] = StoryStatus::Error->value;

	// A text written by hand before anything was generated has no AI text to compare with.
	$metadata = array( 'wordpress_id' => $post_id );
	if ( '' !== $texts['ai_text'] ) {
		$metadata['original_speech_text'] = $texts['ai_text'];
		$metadata['generation']           = $texts['generation'];
	}
	$window     = story_window( $post );
	$story_data = array(
		'title'        => $post->post_title,
		'text'         => $texts['text'],
		'start_date'   => $window['start_date'],
		'end_date'     => $window['end_date'],
		'status'       => get_plugin_settings()['default_status'],
		'weekdays'     => $window['weekdays'],
		'metadata'     => $metadata,
		'external_id'  => (string) $post_id,
		'external_url' => story_external_url( $post_id ),
	);
	if ( isset( $pending['voice_id'] ) ) {
		$story_data['voice_id'] = $pending['voice_id'];
	}
	if ( isset( $pending['is_breaking'] ) ) {
		$story_data['is_breaking'] = $pending['is_breaking'];
	}
	$missing_voice = null;
	$result        = babbel_create_story( $story_data );
	if ( ! $result['success'] && isset( $story_data['voice_id'] ) && radio_voice_unknown( $result ) ) {
		// A voice deleted in Babbel since it was picked must not keep the story out.
		$missing_voice = $story_data['voice_id'];
		unset( $story_data['voice_id'] );
		$result = babbel_create_story( $story_data );
	}

	if ( $result['success'] ) {
		record_success(
			$post_id,
			$state,
			array(
				'story_id'              => $result['story_id'],
				'status'                => StoryStatus::Sent->value,
				'message'               => __( 'Story created successfully', 'zw-knabbel-wp' ),
				'generated_speech_text' => $texts['ai_text'],
				'synced'                => synced_values( $post ),
			)
		);
		settle_radio_pending( $post_id, $pending, radio_pending_after_send( $pending, null, $missing_voice ) );
		return;
	}

	if ( 'story.duplicate' === ( $result['code'] ?? '' ) ) {
		// An earlier create went through but its answer was lost. Take over that story instead of making another.
		$story = babbel_find_story_by_external_id( (string) $post_id, story_external_url( $post_id ) );
		if ( is_wp_error( $story ) ) {
			record_error( $post_id, $state, 'create', $story );
		} elseif ( null === $story ) {
			// Gone again since the create said it exists; the retry looks again.
			record_failure( $post_id, $state, $result['message'], 'create', true );
		} else {
			// The values of the create whose answer was lost are in the state, so only later changes are sent.
			sync_story( $post, $state, $story );
		}
		return;
	}

	// A create whose answer was lost may have made the story with these values; the retry finds it by its external ID.
	$state['synced'] = synced_values( $post );
	record_failure( $post_id, $state, $result['message'], 'create', $result['transient'] ?? false );
}

/**
 * Brings back a deleted story, but only when Knabbel deleted it.
 *
 * A story someone deleted in Babbel stays deleted. Babbel checks that the
 * delete event is still the story's current deletion, so a delete made after
 * the event was read is not undone.
 *
 * @since 2.2.0
 * @param \WP_Post             $post  The post.
 * @param array<string, mixed> $state Story state, with the story ID.
 *
 * @phpstan-param StoryState $state
 */
function restore_story( \WP_Post $post, array $state ): void {
	$story_id = (string) $state['story_id'];
	$event    = babbel_latest_delete_event( $story_id );
	if ( is_wp_error( $event ) ) {
		record_error( $post->ID, $state, 'restore', $event );
		return;
	}

	$state['status'] = StoryStatus::Deleted->value;
	// Deletes from before Babbel kept an audit have no event, and nobody can tell who made those.
	$user = null === $event ? null : babbel_current_session();
	if ( is_wp_error( $user ) ) {
		record_error( $post->ID, $state, 'restore', $user );
		return;
	}
	// Only a delete by the account Knabbel uses now counts.
	if ( null === $event || $user['id'] !== $event['user_id'] ) {
		record_failure(
			$post->ID,
			$state,
			__( 'The story for this post was deleted in Babbel, maybe not by Knabbel. To send it again, restore it in Babbel.', 'zw-knabbel-wp' ),
			'restore',
			false,
			false
		);
		return;
	}

	$pending = get_radio_pending( $post->ID );
	$plan    = radio_story_plan( $post->ID, $story_id, $pending, $state, 'restore' );
	if ( null === $plan ) {
		return;
	}
	// The window is worked out again on a restore, even when dates are not updated, as the old one may have passed.
	$fields = array_merge( changed_fields( $post, $state ), story_window( $post ), $plan['fields'] );
	$sent   = radio_write_with_voice_fallback( static fn( array $fields ): array => babbel_restore_story( $story_id, $fields, $event['id'] ), $fields );
	$result = $sent['result'];
	$fields = $sent['fields'];
	if ( 'story.delete_event_mismatch' === ( $result['code'] ?? '' ) ) {
		// Deleted again since the event was read; the next run reads who did that.
		queue_reconcile( $post->ID );
		return;
	}
	if ( ! $result['success'] ) {
		record_failure( $post->ID, unconfirmed( $state, $fields, $result ), $result['message'], 'restore', $result['transient'] ?? false );
		return;
	}

	record_success(
		$post->ID,
		$state,
		array(
			'status'  => StoryStatus::Sent->value,
			'message' => __( 'Story restored in Babbel', 'zw-knabbel-wp' ),
			'synced'  => synced_values( $post ),
		) + radio_state_changes( $fields, $pending )
	);
	settle_radio_pending( $post->ID, $pending, radio_pending_after_send( $pending, $plan['conflict'], $sent['missing_voice'] ) );
}

/**
 * Sends the title and window of a live story when they changed in WordPress.
 *
 * @since 2.2.0
 * @param \WP_Post             $post  The post.
 * @param array<string, mixed> $state Story state, with the story ID.
 *
 * @phpstan-param StoryState $state
 */
function update_story( \WP_Post $post, array $state ): void {
	$pending = get_radio_pending( $post->ID );
	$plan    = radio_story_plan( $post->ID, (string) $state['story_id'], $pending, $state, 'update' );
	if ( null === $plan ) {
		return;
	}
	$fields        = array_merge( changed_fields( $post, $state ), $plan['fields'] );
	$missing_voice = null;
	if ( StoryStatus::Sent->value !== ( $state['status'] ?? '' ) ) {
		// Someone restored it in Babbel, or a run before failed.
		$state['status']  = StoryStatus::Sent->value;
		$state['message'] = __( 'Story is in Babbel', 'zw-knabbel-wp' );
	}
	if ( array() !== $fields ) {
		$story_id      = (string) $state['story_id'];
		$sent          = radio_write_with_voice_fallback( static fn( array $fields ): array => babbel_update_story( $story_id, $fields ), $fields );
		$result        = $sent['result'];
		$fields        = $sent['fields'];
		$missing_voice = $sent['missing_voice'];
		if ( 'story.deleted' === ( $result['code'] ?? '' ) ) {
			// Deleted since the lookup; the next run sees that.
			queue_reconcile( $post->ID );
			return;
		}
		if ( ! $result['success'] ) {
			record_failure( $post->ID, unconfirmed( $state, $fields, $result ), $result['message'], 'update', $result['transient'] ?? false );
			return;
		}
		$state['message'] = __( 'Story updated in Babbel', 'zw-knabbel-wp' );
	}

	// A change of a field that is not updated counts as handled too, so switching its setting on sends only later changes.
	record_success( $post->ID, $state, array( 'synced' => synced_values( $post ) ) + radio_state_changes( $fields, $pending ) );
	settle_radio_pending( $post->ID, $pending, radio_pending_after_send( $pending, $plan['conflict'], $missing_voice ) );
}

/**
 * Works out what a run sends for the editor's pending radio text choices.
 *
 * A pending text is checked against the text Babbel has now, and a new
 * generation needs the story's metadata, which Babbel replaces as a whole; in
 * both cases the story is read first, also when it is deleted.
 *
 * @since 2.4.0
 * @param int                  $post_id   Post ID.
 * @param string               $story_id  The Babbel story ID.
 * @param array<string, mixed> $pending   The pending choices.
 * @param array<string, mixed> $state     Story state, to store a failed read in.
 * @param string               $operation Sync operation for a failed read: update or restore.
 * @return array{fields: array<string, mixed>, conflict: string|null}|null The plan, or null when reading the story failed and was recorded.
 *
 * @phpstan-param RadioPending $pending
 * @phpstan-param StoryState $state
 * @phpstan-return array{fields: StoryUpdateData, conflict: string|null}|null
 */
function radio_story_plan( int $post_id, string $story_id, array $pending, array $state, string $operation ): ?array {
	if ( ! isset( $pending['text'] ) ) {
		return radio_send_plan( $pending, null, null );
	}
	$story = babbel_get_story( $story_id );
	if ( is_wp_error( $story ) ) {
		record_error( $post_id, $state, $operation, $story );
		return null;
	}
	return radio_send_plan( $pending, $story['text'], $story['metadata'] );
}

/**
 * Sends a story write, and once more without the voice when Babbel does not know that voice.
 *
 * A voice deleted in Babbel since it was picked must not hold back the text
 * and the other fields.
 *
 * @since 2.4.0
 * @param callable(array<string, mixed>): array<string, mixed> $write  Sends the fields.
 * @param array<string, mixed>                                 $fields The fields.
 * @return array{result: array<string, mixed>, fields: array<string, mixed>, missing_voice: int|null} The result, the fields that went, and the voice left out.
 *
 * @phpstan-param callable(StoryUpdateData): BabbelApiResponse $write
 * @phpstan-param StoryUpdateData $fields
 * @phpstan-return array{result: BabbelApiResponse, fields: StoryUpdateData, missing_voice: int|null}
 */
function radio_write_with_voice_fallback( callable $write, array $fields ): array {
	$result  = $write( $fields );
	$missing = null;
	if ( ! $result['success'] && isset( $fields['voice_id'] ) && radio_voice_unknown( $result ) ) {
		$missing = $fields['voice_id'];
		unset( $fields['voice_id'] );
		$result = $write( $fields );
	}
	return array(
		'result'        => $result,
		'fields'        => $fields,
		'missing_voice' => $missing,
	);
}

/**
 * Returns the story state values that change when a new generation was sent.
 *
 * @since 2.4.0
 * @param array<string, mixed> $fields  The fields that went to Babbel.
 * @param array<string, mixed> $pending The pending choices they came from.
 * @return array<string, mixed> State values.
 *
 * @phpstan-param StoryUpdateData $fields
 * @phpstan-param RadioPending $pending
 * @phpstan-return StoryState
 */
function radio_state_changes( array $fields, array $pending ): array {
	return isset( $fields['metadata'], $pending['ai_text'] ) ? array( 'generated_speech_text' => $pending['ai_text'] ) : array();
}

/**
 * Returns the fields whose WordPress source changed since they were last sent.
 *
 * A title goes when the post title changed. A window goes when the day of the
 * post date changed; a change of only its status, or of the offset settings,
 * sends nothing, so a date an editor set in Babbel stays. A field whose update
 * setting is off never goes.
 *
 * @since 2.2.0
 * @since 2.3.0 Leaves out the title or the window when its update setting is off.
 * @param \WP_Post             $post  The post.
 * @param array<string, mixed> $state Story state.
 * @return array<string, mixed> Fields for Babbel.
 *
 * @phpstan-param StoryState $state
 * @phpstan-return StoryUpdateData
 */
function changed_fields( \WP_Post $post, array $state ): array {
	$settings = get_plugin_settings();
	$synced   = $state['synced'] ?? array();
	$now      = synced_values( $post );
	$fields   = array();
	if ( $settings['update_title'] && ( $synced['title'] ?? null ) !== $now['title'] ) {
		$fields['title'] = $post->post_title;
	}
	if ( $settings['update_dates'] && ( $synced['day'] ?? null ) !== $now['day'] ) {
		$fields += story_window( $post );
	}
	return $fields;
}

/**
 * Returns the WordPress values a story was last made to match.
 *
 * @since 2.2.0
 * @param \WP_Post $post The post.
 * @return array{title: string, day: string} The title and the day of the post date.
 */
function synced_values( \WP_Post $post ): array {
	return array(
		'title' => $post->post_title,
		'day'   => substr( $post->post_date, 0, 10 ),
	);
}

/**
 * Returns the story window of a post: from its publish day, or from today once that day has passed.
 *
 * @since 2.2.0
 * @param \WP_Post $post The post.
 * @return array{start_date: string, end_date: string, weekdays: int} Story dates and weekdays bitmask.
 */
function story_window( \WP_Post $post ): array {
	return calculate_story_dates( max( substr( $post->post_date, 0, 10 ), wp_date( 'Y-m-d' ) ) );
}

/**
 * Forgets the sent values of a call that may have gone through, so the next run sends them again.
 *
 * Without this, a lost answer followed by a change back in WordPress would
 * leave Babbel with the value that was lost.
 *
 * @since 2.2.0
 * @param array<string, mixed> $state  Story state.
 * @param array<string, mixed> $fields Fields that were sent.
 * @param array<string, mixed> $result Result of the call.
 * @return array<string, mixed> The state.
 *
 * @phpstan-param StoryState $state
 * @phpstan-param StoryUpdateData $fields
 * @phpstan-param BabbelApiResponse $result
 * @phpstan-return StoryState
 */
function unconfirmed( array $state, array $fields, array $result ): array {
	if ( ! ( $result['transient'] ?? false ) ) {
		return $state;
	}
	if ( isset( $fields['title'] ) ) {
		$state['synced']['title'] = null;
	}
	if ( isset( $fields['start_date'] ) ) {
		$state['synced']['day'] = null;
	}
	return $state;
}

/**
 * Stores a run that did what the post wants, which clears the error and the retry count of earlier runs.
 *
 * @since 2.2.0
 * @param int                  $post_id Post ID.
 * @param array<string, mixed> $state   Story state.
 * @param array<string, mixed> $changes State values the run changed.
 *
 * @phpstan-param StoryState $state
 * @phpstan-param StoryState $changes
 */
function record_success( int $post_id, array $state, array $changes = array() ): void {
	unset( $state['last_sync_error'], $state['attempts'] );
	save_story_state( $post_id, array_merge( $state, $changes ) );
}

/**
 * Stores a failed Babbel read and retries it later when trying again can help.
 *
 * @since 2.2.0
 * @param int                  $post_id   Post ID.
 * @param array<string, mixed> $state     Story state to store with the error.
 * @param string               $operation Sync operation: create, update, restore, or delete.
 * @param \WP_Error            $error     The error.
 *
 * @phpstan-param StoryState $state
 */
function record_error( int $post_id, array $state, string $operation, \WP_Error $error ): void {
	// A story of another site stays there, so saving again finds it again.
	record_failure( $post_id, $state, $error->get_error_message(), $operation, babbel_is_transient( $error ), 'other_link' !== $error->get_error_code() );
}

/**
 * Stores a failed run and retries it later when trying again can help.
 *
 * @since 2.2.0
 * @param int                  $post_id   Post ID.
 * @param array<string, mixed> $state     Story state to store with the error.
 * @param string               $message   Error message for editors.
 * @param string               $operation Sync operation: create, update, restore, or delete.
 * @param bool                 $transient Whether the same call can succeed later, such as after a timeout or a server error.
 * @param bool                 $retry     Whether saving the post again can fix the error.
 *
 * @phpstan-param StoryState $state
 */
function record_failure( int $post_id, array $state, string $message, string $operation, bool $transient, bool $retry = true ): void {
	log(
		'error',
		'Reconcile',
		'A story run failed',
		array(
			'post_id'  => $post_id,
			'story_id' => (string) ( $state['story_id'] ?? '' ),
			'context'  => $operation,
			'error'    => $message,
		)
	);
	// A deleted post has no state left to count retries in, so it tries every 10 minutes until Babbel answers.
	if ( ! get_post( $post_id ) ) {
		if ( $transient ) {
			queue_reconcile( $post_id, 10 * MINUTE_IN_SECONDS );
		}
		return;
	}

	$attempts = $transient ? (int) ( $state['attempts'] ?? 0 ) + 1 : 0;
	if ( $transient && $attempts < MAX_ATTEMPTS ) {
		queue_reconcile( $post_id, MINUTE_IN_SECONDS * 2 ** ( $attempts - 1 ) );
	}
	unset( $state['attempts'] );
	if ( $attempts ) {
		$state['attempts'] = $attempts;
	}
	$state['last_sync_error'] = build_story_sync_error( $message, $operation, $retry );
	save_story_state( $post_id, $state );
}

/**
 * Schedules the hourly sweep for missed runs, unless it is scheduled.
 *
 * @since 2.3.0
 */
function schedule_reconcile_sweep(): void {
	if ( false === \as_has_scheduled_action( SWEEP_HOOK, array(), ACTION_GROUP ) ) {
		// Unique, so requests that check at the same time do not each add one.
		\as_schedule_recurring_action( time(), HOUR_IN_SECONDS, SWEEP_HOOK, array(), ACTION_GROUP, true );
	}
}

/**
 * Queues a run for each post whose run was missed.
 *
 * A run is missed when queuing it failed, when deactivating the plugin cleared
 * the queue, or when the post was deleted for good meanwhile. The sweep only
 * queues; the run decides what to do.
 *
 * @since 2.3.0
 */
function sweep_missed_runs(): void {
	global $wpdb;

	$now  = time();
	$last = (int) get_option( 'knabbel_last_sweep' );
	// Changed or gone live since the last sweep; the margin covers a run that was still queued or retrying then. The
	// first sweep has no time bound. Only posts with a state or the switch on can need a run.
	$since = $last ? gmdate( 'Y-m-d H:i:s', $last - HOUR_IN_SECONDS ) : '0000-00-00 00:00:00';
	// A run only matters while a story can still air. Without a live story, that is until the window of the post date
	// ends; a run later would send old news from today. A live story is found through Babbel below. This is the end date
	// of calculate_story_dates() worked back to the first post day whose window has not ended.
	$end_days  = (int) get_plugin_settings()['end_days_offset'];
	$first_day = current_datetime()->modify( "-{$end_days} day" )->format( 'Y-m-d' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One query for the IDs; the posts are loaded below.
	$post_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			WHERE p.post_type = 'post' AND p.post_date >= %s
			AND ( m.meta_key = %s OR ( m.meta_key = %s AND m.meta_value NOT IN ( '', '0' ) ) )
			AND ( p.post_modified_gmt >= %s OR p.post_date_gmt BETWEEN %s AND %s )",
			$first_day,
			'_zw_knabbel_story_state',
			'_zw_knabbel_send_to_babbel',
			$since,
			$since,
			gmdate( 'Y-m-d H:i:s', $now )
		)
	);
	// The next sweep reads these posts again when the query or queuing a run failed.
	$done = '' === $wpdb->last_error;
	// Radio text choices change no post field, so their posts are found by the meta alone, every sweep; a failed read here is
	// made up by the next one.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One query for the IDs; the posts are loaded below.
	$post_ids = array_merge( $post_ids, $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", RADIO_PENDING_META ) ) );
	// A post deleted for good has no state left, so only its live story shows it needs a run.
	$airing   = babbel_live_story_post_ids();
	$post_ids = array_unique( array_map( 'intval', array_merge( $post_ids, $airing ) ) );

	$queued = 0;
	_prime_post_caches( $post_ids, false, true );
	foreach ( $post_ids as $post_id ) {
		$post   = get_post( $post_id );
		$args   = array( 'post_id' => $post_id );
		$behind = ! $post || state_behind_post( $post, in_array( $post_id, $airing, true ) );
		// Also a run that waits for a retry or is running counts, so the run is queued here and not through
		// queue_reconcile(), which only sees runs that are due and would look up the queue again.
		if ( ! $behind || \as_has_scheduled_action( RECONCILE_HOOK, $args, ACTION_GROUP ) ) {
			continue;
		}
		if ( \as_schedule_single_action( time(), RECONCILE_HOOK, $args, ACTION_GROUP ) ) {
			++$queued;
		} else {
			$done = false;
		}
	}
	if ( $done ) {
		update_option( 'knabbel_last_sweep', $now, false );
	}

	if ( $queued ) {
		log(
			'info',
			'Reconcile',
			'The sweep queued missed story runs',
			array(
				'checked' => count( $post_ids ),
				'queued'  => $queued,
			)
		);
	}
}

/**
 * Reports whether the story state of a post is behind what the post wants, judged from WordPress alone.
 *
 * @since 2.3.0
 * @param \WP_Post $post   The post.
 * @param bool     $airing Whether Babbel has a live story of the post that can still air.
 * @return bool True when a run should change the state.
 */
function state_behind_post( \WP_Post $post, bool $airing ): bool {
	// A post from Babbel's list may have become another type, which a run leaves alone; it would be queued every hour.
	if ( 'post' !== $post->post_type ) {
		return false;
	}
	$state    = get_story_state( $post->ID );
	$error    = get_story_sync_error( $state );
	$attempts = $state['attempts'] ?? 0;
	$pending  = get_radio_pending( $post->ID );
	// Radio text choices saved after the last error are new work, which a save of the post would not show.
	if ( post_wants_story( $post ) && radio_pending_waits( $pending ) && ( null === $error || ( $pending['saved_at'] ?? '' ) > $error['occurred_at'] ) ) {
		return true;
	}
	// A run that gave up waits for the next save, unless the post was saved after it and the run of that save was missed.
	if ( null !== $error && ( 0 === $attempts || $attempts >= MAX_ATTEMPTS ) && $post->post_modified <= $error['occurred_at'] ) {
		return false;
	}
	$status = $state['status'] ?? '';
	if ( ! post_wants_story( $post ) ) {
		// A live story without a state was made by a run whose state write failed, so it is not an editor's choice.
		return ( array() !== $state || $airing ) && StoryStatus::Deleted->value !== $status;
	}
	return StoryStatus::Sent->value !== $status || ( $state['synced'] ?? null ) !== synced_values( $post );
}
