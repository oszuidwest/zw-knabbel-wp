<?php
/**
 * The radio text of a post: what the newsreader reads, written and managed in WordPress.
 *
 * The editor reads and changes the speech text and the breaking flag in the
 * block editor; which newsreader reads it is set in Knabbel, never here. A
 * change to a live story goes to Babbel in the save request, and only when the
 * editor started from the text Babbel has now. Before the story exists, the
 * choices are kept in post meta and the run that creates the story uses them.
 * Babbel takes no condition with an update, so a change in Knabbel within the
 * milliseconds between the read and the write is overwritten.
 *
 * metadata.original_speech_text keeps the unedited AI output. An edit only
 * changes the text, so the edits analysis compares the AI text with what was
 * broadcast; saving a generated text replaces both.
 *
 * @package KnabbelWP
 * @since   2.4.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RADIO_PENDING_META = '_zw_knabbel_radio_pending';
// Who may write the radio text of a post they can edit: editors and administrators.
const RADIO_TEXT_CAP = 'edit_others_posts';
// Generous for a radio item; it keeps a pasted article out of Babbel.
const RADIO_TEXT_MAX_LENGTH = 5000;
// Generating costs an AI call, so each editor gets a few per post per minute.
const RADIO_GENERATE_LIMIT = 5;

/**
 * Whether this user gets the speech text meta box, which then also holds the
 * Radio News switch instead of the Summary row.
 *
 * @since 2.4.0
 * @return bool True when the setting is on and the user may edit the text.
 */
function speech_text_box_enabled(): bool {
	return get_plugin_settings()['speech_text_box'] && current_user_can( RADIO_TEXT_CAP );
}

/**
 * Returns the radio text choices saved for a post that has no story yet.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return array<string, mixed> The choices, or an empty array.
 *
 * @phpstan-return RadioPending
 */
function get_radio_pending( int $post_id ): array {
	$pending = get_post_meta( $post_id, RADIO_PENDING_META, true );
	return is_array( $pending ) ? $pending : array();
}

/**
 * Compares two texts the way an editor reads them.
 *
 * Entities and line endings can differ between what the editor saw and what
 * Babbel stores, without the text being different.
 *
 * @since 2.4.0
 * @param string|null $a A text, or null for none.
 * @param string|null $b Another text, or null for none.
 * @return bool True when they are the same text.
 */
function radio_same_text( ?string $a, ?string $b ): bool {
	$normalize = static fn( string $text ): string => trim( str_replace( "\r\n", "\n", html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	return $a === $b || ( null !== $a && null !== $b && $normalize( $a ) === $normalize( $b ) );
}

/**
 * Registers the radio text routes.
 *
 * @since 2.4.0
 */
function radio_text_register_routes(): void {
	// The routes belong to the meta box, so they follow its setting too.
	$permission = static fn( \WP_REST_Request $request ): bool => speech_text_box_enabled() && current_user_can( 'edit_post', (int) $request['id'] );
	$post_arg   = array(
		'type'     => 'integer',
		'required' => true,
		'minimum'  => 1,
	);

	register_rest_route(
		'knabbel/v1',
		'/posts/(?P<id>\d+)/radio-text',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $permission,
				'args'                => array( 'id' => $post_arg ),
				'callback'            => __NAMESPACE__ . '\\radio_text_get',
			),
			array(
				'methods'             => 'PUT',
				'permission_callback' => $permission,
				'args'                => array(
					'id'               => $post_arg,
					'text'             => array(
						'type'      => 'string',
						// Babbel refuses a blank text.
						'pattern'   => '[^\s]',
						'maxLength' => RADIO_TEXT_MAX_LENGTH,
					),
					'is_breaking'      => array( 'type' => 'boolean' ),
					// The text the editor started from; null when there was none.
					'base_text'        => array( 'type' => array( 'string', 'null' ) ),
					'confirm_recorded' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'callback'            => __NAMESPACE__ . '\\radio_text_save',
			),
		)
	);

	register_rest_route(
		'knabbel/v1',
		'/posts/(?P<id>\d+)/radio-text/generate',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => $permission,
			'args'                => array( 'id' => $post_arg ),
			'callback'            => __NAMESPACE__ . '\\radio_text_generate',
		)
	);
}

/**
 * Returns the post a radio text route is for, or an error for anything that is not a post.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return \WP_Post|\WP_Error The post, or a 404.
 */
function radio_text_post( int $post_id ): \WP_Post|\WP_Error {
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type ) {
		return new \WP_Error( 'knabbel_radio_text_post', __( 'This is not a post.', 'zw-knabbel-wp' ), array( 'status' => 404 ) );
	}
	return $post;
}

/**
 * Answers the panel's read of a post's radio text.
 *
 * @since 2.4.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error The panel data, or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_get( \WP_REST_Request $request ): array|\WP_Error {
	$post = radio_text_post( (int) $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$story = radio_text_story( $post->ID );
	if ( is_wp_error( $story ) && 'knabbel_radio_text_unreachable' === $story->get_error_code() ) {
		return $story;
	}
	return radio_text_response( $post, $story );
}

/**
 * Returns what the radio text panel shows for a post.
 *
 * @since 2.4.0
 * @param \WP_Post                            $post  The post.
 * @param array<string, mixed>|null|\WP_Error $story The story as radio_text_story() read it.
 * @return array<string, mixed> The story as Babbel has it and the choices waiting for it.
 */
function radio_text_response( \WP_Post $post, array|null|\WP_Error $story ): array {
	$wants = post_wants_story( $post );
	// The metadata holds the whole article and prompt, which the panel does not need.
	$pending = array_diff_key( get_radio_pending( $post->ID ), array( 'metadata' => true ) );
	return array(
		'story'        => is_array( $story ) ? array_diff_key( $story, array( 'metadata' => true ) ) : null,
		'pending'      => (object) $pending,
		'story_error'  => is_wp_error( $story ) ? $story->get_error_message() : null,
		'wants_story'  => $wants,
		'awaiting_run' => $wants && null === $story && array() !== $pending,
		'word_limit'   => get_plugin_settings()['word_limit'],
		'max_length'   => RADIO_TEXT_MAX_LENGTH,
	);
}

/**
 * Reads the story of a post from Babbel, also when it is deleted there.
 *
 * Babbel's own error text stays in the log; editors get a plain message.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return array<string, mixed>|null|\WP_Error The story, null when Babbel has none for the post, or WP_Error on failure.
 *
 * @phpstan-return BabbelStory|null|\WP_Error
 */
function radio_text_story( int $post_id ): array|null|\WP_Error {
	$story = babbel_find_story_by_external_id( (string) $post_id, story_external_url( $post_id ) );
	if ( is_wp_error( $story ) && 'other_link' !== $story->get_error_code() ) {
		$message = __( 'Babbel could not be reached. Try again in a moment.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_unreachable', $message, array( 'status' => 503 ) );
	}
	if ( null === $story && '' !== (string) ( get_story_state( $post_id )['story_id'] ?? '' ) ) {
		// A story from before stories had an external ID, which a run cannot update; see reconcile_post().
		$message = __( 'Babbel has no story linked to this post, so its old story cannot be updated.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_unlinked', $message, array( 'status' => 409 ) );
	}
	return $story;
}

/**
 * Returns the refusal of a text written from a text that is no longer the current one.
 *
 * @since 2.4.0
 * @param string|null $base_text The text the editor started from.
 * @param string|null $current   The current text, or null for none.
 * @return \WP_Error|null A 409 with the current text, or null when the change may go ahead.
 */
function radio_text_conflict( ?string $base_text, ?string $current ): ?\WP_Error {
	if ( radio_same_text( $base_text, $current ) ) {
		return null;
	}
	return new \WP_Error(
		'knabbel_radio_text_conflict',
		__( 'The text changed since you opened it.', 'zw-knabbel-wp' ),
		array(
			'status' => 409,
			'text'   => $current ?? '',
		)
	);
}

/**
 * Returns the AI text and generation record of the editor's last generated
 * text for a post, when this is that text.
 *
 * @since 2.4.0
 * @param int    $post_id Post ID.
 * @param string $text    The text being saved.
 * @return array<string, mixed>|null The metadata keys, or null.
 *
 * @phpstan-return RadioProvenance|null
 */
function radio_text_suggestion( int $post_id, string $text ): ?array {
	$suggestion = get_transient( 'knabbel_suggestion_' . get_current_user_id() . '_' . $post_id );
	return is_array( $suggestion ) && $text === $suggestion['original_speech_text'] ? $suggestion : null;
}

/**
 * Saves the editor's text or breaking flag.
 *
 * A live story gets the change in Babbel at once. Before the story exists, the
 * choices wait in post meta for the run that creates it.
 *
 * @since 2.4.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error The panel data, or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_save( \WP_REST_Request $request ): array|\WP_Error {
	$post = radio_text_post( (int) $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$story = radio_text_story( $post->ID );
	if ( is_wp_error( $story ) ) {
		return $story;
	}
	if ( null === $story ) {
		return radio_text_prepare( $post, $request );
	}
	if ( $story['deleted'] ) {
		$message = __( 'The story is deleted in Babbel. Editing resumes once it is restored.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_deleted', $message, array( 'status' => 409 ) );
	}

	$fields = array();
	if ( $request->has_param( 'text' ) ) {
		$text    = (string) $request['text'];
		$refused = radio_text_conflict( $request['base_text'], $story['text'] );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! radio_same_text( $text, $story['text'] ) ) {
			if ( $story['has_audio'] && ! $request['confirm_recorded'] ) {
				$message = __( 'This story has already been recorded.', 'zw-knabbel-wp' );
				return new \WP_Error( 'knabbel_radio_text_recorded', $message, array( 'status' => 409 ) );
			}
			$fields['text'] = $text;
		}
		$suggestion = radio_text_suggestion( $post->ID, $text );
		if ( null !== $suggestion ) {
			// Babbel replaces the whole metadata object.
			$fields['metadata'] = $suggestion + $story['metadata'];
		}
	}
	if ( $request->has_param( 'is_breaking' ) && (bool) $request['is_breaking'] !== $story['is_breaking'] ) {
		$fields['is_breaking'] = (bool) $request['is_breaking'];
	}

	if ( array() !== $fields ) {
		$result = babbel_update_story( $story['story_id'], $fields );
		if ( ! $result['success'] ) {
			$message = __( 'Babbel did not take the change. Try again in a moment.', 'zw-knabbel-wp' );
			return new \WP_Error( 'knabbel_radio_text_not_saved', $message, array( 'status' => 502 ) );
		}
		$story = array_merge( $story, $fields );
	}
	return radio_text_response( $post, $story );
}

/**
 * Stores the editor's choices for a post that has no story yet, and queues a
 * run when the post wants one.
 *
 * A run that creates the story holds the post lock and reads the choices, so a
 * save waits until it is done, and is refused when that run made the story.
 *
 * @since 2.4.0
 * @param \WP_Post         $post    The post.
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error The panel data, or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_prepare( \WP_Post $post, \WP_REST_Request $request ): array|\WP_Error {
	$result = null;
	$store  = static function () use ( $post, $request, &$result ): void {
		wp_cache_delete( $post->ID, 'post_meta' );
		if ( '' !== (string) ( get_story_state( $post->ID )['story_id'] ?? '' ) ) {
			return;
		}
		$pending = get_radio_pending( $post->ID );
		$next    = $pending;
		if ( $request->has_param( 'text' ) ) {
			$result = radio_text_conflict( $request['base_text'], $pending['text'] ?? null );
			if ( null !== $result ) {
				return;
			}
			$next['text'] = (string) $request['text'];
			$suggestion   = radio_text_suggestion( $post->ID, $next['text'] );
			if ( null !== $suggestion ) {
				$next['metadata'] = $suggestion;
			}
		}
		if ( $request->has_param( 'is_breaking' ) ) {
			$next['is_breaking'] = (bool) $request['is_breaking'];
		}
		// update_post_meta() unslashes the value, which would drop backslashes from the text.
		if ( $next !== $pending && false === update_post_meta( $post->ID, RADIO_PENDING_META, wp_slash( $next ) ) ) {
			$message = __( 'WordPress could not store your radio choices. Try again.', 'zw-knabbel-wp' );
			$result  = new \WP_Error( 'knabbel_radio_text_not_saved', $message, array( 'status' => 500 ) );
			return;
		}
		if ( post_wants_story( $post ) ) {
			queue_reconcile( $post->ID );
		}
		$result = radio_text_response( $post, null );
	};

	if ( ! with_post_lock( $post->ID, $store ) || null === $result ) {
		$message = __( 'The story is being made in Babbel. Try again in a moment.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_busy', $message, array( 'status' => 409 ) );
	}
	return $result;
}

/**
 * Generates a speech text from the saved article, for the editor to save or not.
 *
 * Nothing is written. The AI text and its generation record stay with the
 * editor for an hour, so saving that text keeps them for the analyses.
 *
 * @since 2.4.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error The text, or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_generate( \WP_REST_Request $request ): array|\WP_Error {
	$post = radio_text_post( (int) $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$article = wp_strip_all_tags( $post->post_content );
	// An empty paragraph can still hold a non-breaking space.
	if ( ! preg_match( '/\S/u', html_entity_decode( $article, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
		$message = __( 'Save the article first; there is no text to make a speech text from.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_empty', $message, array( 'status' => 400 ) );
	}

	$editor   = get_current_user_id() . '_' . $post->ID;
	$throttle = 'knabbel_gen_times_' . $editor;
	$now      = time();
	$recent   = get_transient( $throttle );
	$recent   = is_array( $recent ) ? array_filter( $recent, static fn( int $at ): bool => $at > $now - MINUTE_IN_SECONDS ) : array();
	if ( count( $recent ) >= RADIO_GENERATE_LIMIT ) {
		$message = __( 'You generated this text several times in a row. Wait a minute and try again.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_rate_limited', $message, array( 'status' => 429 ) );
	}
	$recent[] = $now;
	set_transient( $throttle, $recent, MINUTE_IN_SECONDS );

	$generated = ai_generate_content( $article, $post->ID );
	if ( is_wp_error( $generated ) ) {
		return new \WP_Error( $generated->get_error_code(), $generated->get_error_message(), array( 'status' => 502 ) );
	}
	$suggestion = array(
		'original_speech_text' => $generated['text'],
		'generation'           => $generated['generation'],
	);
	set_transient( 'knabbel_suggestion_' . $editor, $suggestion, HOUR_IN_SECONDS );
	return array( 'text' => $generated['text'] );
}
