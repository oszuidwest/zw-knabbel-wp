<?php
/**
 * The radio text of a post: what the newsreader reads, written and managed in WordPress.
 *
 * The editor reads and changes the speech text and the breaking flag in the
 * block editor; which newsreader reads it is set in Knabbel, never here. Those choices are kept in post meta
 * until a reconcile run sends them, so a request never writes to Babbel and a
 * failed send is tried again like any other run. Babbel stays the source of the
 * story: the panel reads the story from Babbel, and a text changed there is not
 * overwritten without asking, neither when the editor saves nor when the run
 * sends.
 *
 * metadata.original_speech_text keeps the unedited AI output. An edit only
 * changes the text, so the edits analysis compares the AI text with what was
 * broadcast; generating again replaces both.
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
// The length the default speech prompt asks for; the panel shows it as a guide, not a limit.
const RADIO_WORD_GUIDELINE = 65;
// Generous for a radio item; it keeps a pasted article out of Babbel.
const RADIO_TEXT_MAX_LENGTH = 5000;
// Generating costs an AI call, so each editor gets a few per post per minute.
const RADIO_GENERATE_LIMIT = 5;
// The pending keys that belong to a text, kept together when a run parks a conflict.
const RADIO_TEXT_KEYS = array( 'text', 'ai_text', 'generation', 'article_hash', 'base_text', 'conflict_text' );
// What the meta box reads of the pending choices; the generation record holds the whole article and prompt.
const RADIO_PENDING_SHOWN = array( 'text', 'ai_text', 'conflict_text', 'is_breaking' );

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
 * Returns the radio text choices of a post that Babbel does not have yet.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return array<string, mixed> The pending choices, or an empty array.
 *
 * @phpstan-return RadioPending
 */
function get_radio_pending( int $post_id ): array {
	$pending = get_post_meta( $post_id, RADIO_PENDING_META, true );
	return is_array( $pending ) ? $pending : array();
}

/**
 * Stores the radio text choices of a post that Babbel does not have yet.
 *
 * @since 2.4.0
 * @param int                  $post_id Post ID.
 * @param array<string, mixed> $pending The pending choices; an empty array removes them.
 * @return bool Whether the requested choices are stored.
 *
 * @phpstan-param RadioPending $pending
 */
function save_radio_pending( int $post_id, array $pending ): bool {
	if ( get_radio_pending( $post_id ) === $pending ) {
		return true;
	}
	if ( array() === $pending ) {
		return delete_post_meta( $post_id, RADIO_PENDING_META );
	}
	// update_post_meta() unslashes the value, which would drop backslashes from the text.
	return false !== update_post_meta( $post_id, RADIO_PENDING_META, wp_slash( $pending ) );
}

/**
 * Returns the pending choices of a post as stored now, not as cached earlier.
 *
 * The REST save and the run both read, change and write the meta, each right
 * before writing; two writes within the same milliseconds can still undo one
 * another.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return array<string, mixed> The pending choices, or an empty array.
 *
 * @phpstan-return RadioPending
 */
function fresh_radio_pending( int $post_id ): array {
	wp_cache_delete( $post_id, 'post_meta' );
	return get_radio_pending( $post_id );
}

/**
 * Stores what is left of the choices a run sent, unless the editor changed them meanwhile.
 *
 * A changed set stays as it is and gets a run of its own.
 *
 * @since 2.4.0
 * @param int                  $post_id   Post ID.
 * @param array<string, mixed> $sent      The choices the run read.
 * @param array<string, mixed> $remaining What stays pending after the run, such as a parked conflict.
 *
 * @phpstan-param RadioPending $sent
 * @phpstan-param RadioPending $remaining
 */
function settle_radio_pending( int $post_id, array $sent, array $remaining ): void {
	$current = fresh_radio_pending( $post_id );
	if ( $current !== $sent ) {
		queue_reconcile( $post_id );
	} elseif ( $current !== $remaining ) {
		save_radio_pending( $post_id, $remaining );
	}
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
 * Returns the Babbel text a saved or generated text counts as written against.
 *
 * A text that already waits keeps the base it was first saved against, so a
 * change in Babbel since then still shows at the run, however often the
 * editor saves. A parked conflict is settled from the Babbel text the editor
 * was shown. Otherwise it is Babbel's text now.
 *
 * @since 2.4.0
 * @param array<string, mixed> $pending       The pending choices before the save.
 * @param string|null          $babbel_text   The story text in Babbel now, or null without a story.
 * @param string|null          $seen_conflict The held-back Babbel text shown to the editor, if any.
 * @return string|null The base text.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_base_for_save( array $pending, ?string $babbel_text, ?string $seen_conflict = null ): ?string {
	if ( isset( $pending['conflict_text'], $seen_conflict ) ) {
		return $seen_conflict;
	}
	return isset( $pending['text'] ) ? $pending['base_text'] ?? null : $babbel_text;
}

/**
 * Reports whether the pending choices still wait for a run.
 *
 * A text parked as a conflict waits for the editor instead.
 *
 * @since 2.4.0
 * @param array<string, mixed> $pending The pending choices.
 * @return bool True when a run has something to send.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_pending_waits( array $pending ): bool {
	return isset( $pending['is_breaking'] ) || ( isset( $pending['text'] ) && ! isset( $pending['conflict_text'] ) );
}

/**
 * Works out what a run sends for the pending choices of an existing story.
 *
 * A text goes only while Babbel still has the text it was written against, or
 * already has this text. Otherwise someone changed it in Babbel after the
 * editor saved, and the text is parked as a conflict for the editor to settle.
 *
 * @since 2.4.0
 * @param array<string, mixed> $pending  The pending choices.
 * @param string               $current  The text of the existing Babbel story.
 * @param array<string, mixed> $metadata The existing story's metadata.
 * @return array{fields: array<string, mixed>, remaining: array<string, mixed>} Fields for Babbel and the choices left after success.
 *
 * @phpstan-param RadioPending $pending
 * @phpstan-return array{fields: StoryUpdateData, remaining: RadioPending}
 */
function radio_send_plan( array $pending, string $current, array $metadata ): array {
	$fields    = array();
	$remaining = array();
	if ( isset( $pending['text'] ) ) {
		$base = $pending['base_text'] ?? null;
		if ( isset( $pending['conflict_text'] ) || ( ! radio_same_text( $current, $base ) && ! radio_same_text( $current, $pending['text'] ) ) ) {
			$remaining                  = array_intersect_key( $pending, array_flip( RADIO_TEXT_KEYS ) );
			$remaining['conflict_text'] = $current;
		} else {
			$fields['text'] = $pending['text'];
			if ( isset( $pending['ai_text'], $pending['generation'] ) ) {
				// Babbel replaces the whole metadata object.
				$metadata['original_speech_text'] = $pending['ai_text'];
				$metadata['generation']           = $pending['generation'];
				$fields['metadata']               = $metadata;
			}
		}
	}
	if ( isset( $pending['is_breaking'] ) ) {
		$fields['is_breaking'] = $pending['is_breaking'];
	}
	return array(
		'fields'    => $fields,
		'remaining' => $remaining,
	);
}

/**
 * Returns the speech text a new story is created with, when the editor already made or wrote one.
 *
 * A text the editor changed is used as it is. A text that was only generated
 * is used while the article is the one it was made from; otherwise the run
 * generates again, as it would without the panel.
 *
 * @since 2.4.0
 * @param array<string, mixed> $pending The pending choices.
 * @param string               $article The article as it is now, without tags.
 * @return array{text: string, ai_text?: string, generation?: array<string, mixed>}|null The texts and generation record, or null to generate.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_text_for_create( array $pending, string $article ): ?array {
	if ( ! isset( $pending['ai_text'], $pending['generation'] ) ) {
		return isset( $pending['text'] ) ? array( 'text' => $pending['text'] ) : null;
	}

	$text = $pending['text'] ?? $pending['ai_text'];
	// The generation record leaves out a very long article, so the hash tells whether it is the same one.
	if ( radio_same_text( $text, $pending['ai_text'] ) && ( $pending['article_hash'] ?? '' ) !== radio_article_hash( $article ) ) {
		return null;
	}
	return array(
		'text'       => $text,
		'ai_text'    => $pending['ai_text'],
		'generation' => $pending['generation'],
	);
}

/**
 * Returns the fingerprint of the article a text was generated from.
 *
 * @since 2.4.0
 * @param string $article The article without tags.
 * @return string The hash.
 */
function radio_article_hash( string $article ): string {
	return hash( 'sha256', $article );
}

/**
 * Registers the radio text routes.
 *
 * @since 2.4.0
 */
function radio_text_register_routes(): void {
	$permission = static fn( \WP_REST_Request $request ): bool => current_user_can( RADIO_TEXT_CAP ) && current_user_can( 'edit_post', (int) $request['id'] );
	$post_arg   = array(
		'type'     => 'integer',
		'required' => true,
		'minimum'  => 1,
	);
	$guard_args = array(
		// The text the editor started from: the pending one, or Babbel's; null when there was none.
		'base_text'     => array( 'type' => array( 'string', 'null' ) ),
		'seen_conflict' => array( 'type' => 'string' ),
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
					'id'           => $post_arg,
					'text'         => array(
						'type'      => 'string',
						// Babbel refuses a blank text.
						'pattern'   => '[^\s]',
						'maxLength' => RADIO_TEXT_MAX_LENGTH,
					),
					'discard_text' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'is_breaking'  => array( 'type' => 'boolean' ),
				) + $guard_args,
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
			'args'                => array( 'id' => $post_arg ) + $guard_args,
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
 * @return array<string, mixed>|\WP_Error The panel data, or a 404.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_get( \WP_REST_Request $request ): array|\WP_Error {
	$post = radio_text_post( (int) $request['id'] );
	return is_wp_error( $post ) ? $post : radio_text_response( $post, radio_text_story( $post->ID ), get_radio_pending( $post->ID ) );
}

/**
 * Returns what the radio text panel shows for a post.
 *
 * Babbel's own error text stays in the log; editors get a plain message.
 *
 * @since 2.4.0
 * @param \WP_Post                            $post    The post.
 * @param array<string, mixed>|null|\WP_Error $story   The story as radio_text_story() read it.
 * @param array<string, mixed>                $pending The saved radio choices.
 * @return array<string, mixed> The story as Babbel has it and the pending choices.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_text_response( \WP_Post $post, array|null|\WP_Error $story, array $pending ): array {
	$wants = post_wants_story( $post );
	if ( isset( $pending['conflict_text'] ) && is_array( $story ) ) {
		$pending['conflict_text'] = $story['text'];
	}
	return array(
		'story'        => is_wp_error( $story ) ? null : $story,
		'pending'      => (object) array_intersect_key( $pending, array_flip( RADIO_PENDING_SHOWN ) ),
		'story_error'  => is_wp_error( $story ) ? $story->get_error_message() : null,
		'wants_story'  => $wants,
		// A draft keeps its choices until publication, so only a post that can have a story waits for a run.
		'awaiting_run' => $wants && radio_pending_waits( $pending ),
		'word_limit'   => RADIO_WORD_GUIDELINE,
		'max_length'   => RADIO_TEXT_MAX_LENGTH,
	);
}

/**
 * Reads the story of a post from Babbel, also when it is deleted there.
 *
 * A request never writes to Babbel, so one read serves the whole request.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return array<string, mixed>|null|\WP_Error The story without its metadata, null when Babbel has none for the post, or
 *                                             WP_Error on failure.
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
	if ( ! is_array( $story ) ) {
		return $story;
	}
	$ai_text = $story['metadata']['original_speech_text'] ?? null;
	// The metadata holds the whole article and prompt; the panel needs only the AI text.
	unset( $story['metadata'] );
	return $story + array( 'original_speech_text' => is_string( $ai_text ) ? $ai_text : null );
}

/**
 * Returns the refusal of a change made from a text that is no longer the current one.
 *
 * The current text is the one still waiting to be sent, or else Babbel's.
 *
 * @since 2.4.0
 * @param string|null          $base_text   The text the editor started from.
 * @param array<string, mixed> $pending     The pending choices.
 * @param string|null          $babbel_text The story text in Babbel, or null without a story.
 * @return \WP_Error|null A 409 with the current text, or null when the change may go ahead.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_text_refusal( ?string $base_text, array $pending, ?string $babbel_text ): ?\WP_Error {
	$current = $pending['text'] ?? $babbel_text;
	if ( radio_same_text( $base_text, $current ) ) {
		return null;
	}
	return new \WP_Error(
		'knabbel_radio_text_conflict',
		__( 'The text changed since you opened it.', 'zw-knabbel-wp' ),
		array(
			'status' => 409,
			'text'   => $current,
		)
	);
}

/**
 * Changes the pending choices of a post for the next run, and answers with the panel data.
 *
 * @since 2.4.0
 * @param \WP_Post                            $post  The post.
 * @param array<string, mixed>|null|\WP_Error $story The story as read at the start of the request.
 * @param array<string, mixed>                $next  The choices to store.
 * @return array<string, mixed>|\WP_Error The panel data or a storage error.
 *
 * @phpstan-param RadioPending $next
 */
function radio_text_store( \WP_Post $post, array|null|\WP_Error $story, array $next ): array|\WP_Error {
	unset( $next['saved_at'] );
	if ( array() !== $next ) {
		$next['saved_at'] = current_time( 'mysql' );
	}
	if ( ! save_radio_pending( $post->ID, $next ) ) {
		$message = __( 'WordPress could not store your radio choices. Try again.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_not_saved', $message, array( 'status' => 500 ) );
	}

	$response = radio_text_response( $post, $story, $next );
	if ( $response['awaiting_run'] ) {
		queue_reconcile( $post->ID );
	}
	return $response;
}

/**
 * Stores the editor's text or breaking flag for the next run.
 *
 * A text is only taken when the editor started from the current one: the text
 * still waiting to be sent, or else Babbel's. With it goes the Babbel text it
 * was written against, so the run can tell whether Babbel changed meanwhile.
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
	// The breaking flag needs no comparison, so it can wait while Babbel is away; no run can send it to a story Babbel
	// does not link to the post.
	$outage = is_wp_error( $story ) && 'knabbel_radio_text_unreachable' === $story->get_error_code();
	if ( is_wp_error( $story ) && ( $request->has_param( 'text' ) || ( $request->has_param( 'is_breaking' ) && ! $outage ) ) ) {
		return $story;
	}
	$babbel_text = is_array( $story ) ? $story['text'] : null;

	$pending = fresh_radio_pending( $post->ID );
	if ( $request['discard_text'] ) {
		// The box shows the held-back Babbel text as Babbel has it now; see radio_text_response().
		$shown = isset( $pending['conflict_text'], $pending['text'] ) && ( $babbel_text ?? $pending['conflict_text'] ) === $request['seen_conflict'];
		if ( $shown && $pending['text'] === $request['base_text'] ) {
			$pending = array_diff_key( $pending, array_flip( RADIO_TEXT_KEYS ) );
		} elseif ( ! $request->has_param( 'is_breaking' ) ) {
			return radio_text_response( $post, $story, $pending );
		}
	} elseif ( $request->has_param( 'text' ) ) {
		$refused = radio_text_refusal( $request['base_text'], $pending, $babbel_text );
		if ( null !== $refused ) {
			return $refused;
		}
		$pending['base_text'] = radio_base_for_save( $pending, $babbel_text, $request['seen_conflict'] );
		$pending['text']      = (string) $request['text'];
		unset( $pending['conflict_text'] );
	}
	if ( $request->has_param( 'is_breaking' ) ) {
		$pending['is_breaking'] = (bool) $request['is_breaking'];
	}
	return radio_text_store( $post, $story, $pending );
}

/**
 * Generates the speech text from the saved article and stores it for the next run.
 *
 * The AI call happens in the request, so the editor sees the text straight
 * away; the story itself is written by the run.
 *
 * @since 2.4.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error The panel data, or WP_Error.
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

	$story = radio_text_story( $post->ID );
	if ( is_wp_error( $story ) ) {
		return $story;
	}
	$babbel_text = $story['text'] ?? null;
	$before      = get_radio_pending( $post->ID );
	$refused     = radio_text_refusal( $request['base_text'], $before, $babbel_text );
	if ( null !== $refused ) {
		return $refused;
	}

	$throttle = 'knabbel_gen_times_' . get_current_user_id() . '_' . $post->ID;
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

	// Another editor may have saved while the AI was writing.
	$pending = fresh_radio_pending( $post->ID );
	// A run may have sent the waiting text during generation. The next run checks that base in Babbel.
	if ( ! isset( $pending['text'] ) && isset( $before['text'] ) && ! isset( $before['conflict_text'] ) ) {
		$babbel_text = $before['text'];
	}
	$refused = radio_text_refusal( $request['base_text'], $pending, $babbel_text );
	if ( null !== $refused ) {
		return $refused;
	}
	$pending['base_text']    = radio_base_for_save( $pending, $babbel_text, $request['seen_conflict'] );
	$pending['text']         = $generated['text'];
	$pending['ai_text']      = $generated['text'];
	$pending['generation']   = $generated['generation'];
	$pending['article_hash'] = radio_article_hash( $article );
	unset( $pending['conflict_text'] );
	return radio_text_store( $post, $story, $pending );
}
