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
 *
 * @phpstan-param RadioPending $pending
 */
function save_radio_pending( int $post_id, array $pending ): void {
	if ( array() === $pending ) {
		delete_post_meta( $post_id, RADIO_PENDING_META );
		return;
	}
	// update_post_meta() unslashes the value, which would drop backslashes from the text.
	update_post_meta( $post_id, RADIO_PENDING_META, wp_slash( $pending ) );
}

/**
 * Changes the pending choices of a post under a short lock.
 *
 * The REST save and the run both read, change and write the meta; the lock
 * keeps one from undoing the other. It is not the run's post lock, which is
 * held for as long as an AI call takes.
 *
 * @since 2.4.0
 * @param int                                                         $post_id Post ID.
 * @param callable(array<string, mixed>): (array<string, mixed>|null) $change Gets the current choices and returns the new ones, or null to leave them.
 * @return bool False when the lock was not had in time.
 */
function update_radio_pending( int $post_id, callable $change ): bool {
	return with_lock(
		'knabbel_rp_' . substr( md5( home_url() ), 0, 12 ) . '_' . $post_id,
		5,
		static function () use ( $post_id, $change ): void {
			wp_cache_delete( $post_id, 'post_meta' );
			$next = $change( get_radio_pending( $post_id ) );
			if ( null !== $next ) {
				save_radio_pending( $post_id, $next );
			}
		}
	);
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
	$changed = false;
	$locked  = update_radio_pending(
		$post_id,
		static function ( array $current ) use ( $sent, $remaining, &$changed ): ?array {
			if ( $current !== $sent ) {
				$changed = true;
				return null;
			}
			return $remaining;
		}
	);
	if ( $changed || ! $locked ) {
		queue_reconcile( $post_id );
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
	if ( null === $a || null === $b ) {
		return $a === $b;
	}
	$normalize = static fn( string $text ): string => trim( str_replace( "\r\n", "\n", html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	return $normalize( $a ) === $normalize( $b );
}

/**
 * Returns the text an editor sees as current: the one waiting to be sent, or else Babbel's.
 *
 * @since 2.4.0
 * @param array<string, mixed> $pending     The pending choices.
 * @param string|null          $babbel_text The story text in Babbel, or null without a story.
 * @return string|null The current text.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_current_text( array $pending, ?string $babbel_text ): ?string {
	return $pending['text'] ?? $babbel_text;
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
 * @param array<string, mixed> $pending     The pending choices before the save.
 * @param string|null          $babbel_text The story text in Babbel now, or null without a story.
 * @return string|null The base text.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_base_for_save( array $pending, ?string $babbel_text ): ?string {
	if ( isset( $pending['conflict_text'] ) ) {
		return $pending['conflict_text'];
	}
	if ( isset( $pending['text'] ) && array_key_exists( 'base_text', $pending ) ) {
		return $pending['base_text'];
	}
	return $babbel_text;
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
	if ( isset( $pending['is_breaking'] ) ) {
		return true;
	}
	return isset( $pending['text'] ) && ! isset( $pending['conflict_text'] );
}

/**
 * Works out what a run sends for the pending choices of an existing story.
 *
 * A text goes only while Babbel still has the text it was written against, or
 * already has this text. Otherwise someone changed it in Babbel after the
 * editor saved, and the text is parked as a conflict for the editor to settle.
 *
 * @since 2.4.0
 * @param array<string, mixed>      $pending  The pending choices.
 * @param string|null               $current  The story text in Babbel now, or null when it was not read.
 * @param array<string, mixed>|null $metadata The story's metadata, needed only for a new generation.
 * @return array{fields: array<string, mixed>, conflict: string|null} Fields for Babbel, and Babbel's text when the text conflicts.
 *
 * @phpstan-param RadioPending $pending
 * @phpstan-return array{fields: StoryUpdateData, conflict: string|null}
 */
function radio_send_plan( array $pending, ?string $current, ?array $metadata ): array {
	$fields   = array();
	$conflict = null;
	if ( isset( $pending['text'] ) ) {
		$base = $pending['base_text'] ?? null;
		if ( isset( $pending['conflict_text'] ) || ( ! radio_same_text( $current, $base ) && ! radio_same_text( $current, $pending['text'] ) ) ) {
			$conflict = $current ?? '';
		} else {
			$fields['text'] = $pending['text'];
			if ( isset( $pending['ai_text'], $pending['generation'] ) && null !== $metadata ) {
				// Babbel replaces the metadata as a whole, so the other keys are sent back as they were.
				$fields['metadata'] = radio_generated_metadata( $metadata, $pending['ai_text'], $pending['generation'] );
			}
		}
	}
	if ( isset( $pending['is_breaking'] ) ) {
		$fields['is_breaking'] = $pending['is_breaking'];
	}
	return array(
		'fields'   => $fields,
		'conflict' => $conflict,
	);
}

/**
 * Returns what stays pending after a run sent the choices.
 *
 * @since 2.4.0
 * @param array<string, mixed> $pending       The choices the run read.
 * @param string|null          $conflict Babbel's text when the text was parked as a conflict.
 * @return array<string, mixed> The choices that stay.
 *
 * @phpstan-param RadioPending $pending
 * @phpstan-return RadioPending
 */
function radio_pending_after_send( array $pending, ?string $conflict ): array {
	if ( null === $conflict ) {
		return array();
	}
	$remaining                  = array_intersect_key( $pending, array_flip( RADIO_TEXT_KEYS ) );
	$remaining['conflict_text'] = $conflict;
	return $remaining;
}

/**
 * Returns story metadata with a new AI text and the record of how it was made.
 *
 * @since 2.4.0
 * @param array<string, mixed> $metadata   The current metadata.
 * @param string               $ai_text    The unedited AI output.
 * @param array<string, mixed> $generation The generation record.
 * @return array<string, mixed> The metadata to send.
 */
function radio_generated_metadata( array $metadata, string $ai_text, array $generation ): array {
	$metadata['original_speech_text'] = $ai_text;
	$metadata['generation']           = $generation;
	return $metadata;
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
 * @return array{text: string, ai_text: string, generation: array<string, mixed>}|null The texts and generation record, or null to generate.
 *
 * @phpstan-param RadioPending $pending
 */
function radio_text_for_create( array $pending, string $article ): ?array {
	if ( ! isset( $pending['ai_text'], $pending['generation'] ) ) {
		if ( ! isset( $pending['text'] ) ) {
			return null;
		}
		// Written by hand before anything was generated; there is no AI text to compare it with.
		return array(
			'text'       => $pending['text'],
			'ai_text'    => '',
			'generation' => array(),
		);
	}

	$text   = $pending['text'] ?? $pending['ai_text'];
	$edited = $text !== $pending['ai_text'];
	// The generation record leaves out a very long article, so the hash tells whether it is the same one.
	$same_article = isset( $pending['article_hash'] )
		? hash_equals( $pending['article_hash'], radio_article_hash( $article ) )
		: ( $pending['generation']['article'] ?? null ) === $article;
	if ( ! $edited && ! $same_article ) {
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
 * Counts the words of a speech text the way the panel shows them.
 *
 * @since 2.4.0
 * @param string $text The text.
 * @return int The number of words.
 */
function radio_word_count( string $text ): int {
	$words = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
	return is_array( $words ) ? count( $words ) : 0;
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
		'base_text' => array(
			'type'     => array( 'string', 'null' ),
			'required' => false,
		),
		'force'     => array(
			'type'    => 'boolean',
			'default' => false,
		),
	);

	register_rest_route(
		'knabbel/v1',
		'/posts/(?P<id>\d+)/radio-text',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $permission,
				'args'                => array( 'id' => $post_arg ),
				'callback'            => static fn( \WP_REST_Request $request ): array|\WP_Error => radio_text_response( (int) $request['id'] ),
			),
			array(
				'methods'             => 'PUT',
				'permission_callback' => $permission,
				'args'                => array(
					'id'           => $post_arg,
					'text'         => array(
						'type'      => 'string',
						'required'  => false,
						// Babbel refuses a blank text.
						'pattern'   => '[^\s]',
						'maxLength' => RADIO_TEXT_MAX_LENGTH,
					),
					'discard_text' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'is_breaking'  => array(
						'type'     => 'boolean',
						'required' => false,
					),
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
 * Returns what the radio text panel shows for a post.
 *
 * Babbel's own error text stays in the log; editors get a plain message.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return array<string, mixed>|\WP_Error The story as Babbel has it and the pending choices.
 */
function radio_text_response( int $post_id ): array|\WP_Error {
	$post = radio_text_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}

	$story = radio_text_story( $post_id );

	return array(
		'story'       => is_wp_error( $story ) ? null : $story,
		'pending'     => (object) array_intersect_key( get_radio_pending( $post_id ), array_flip( RADIO_PENDING_SHOWN ) ),
		// Without the story the panel cannot tell whether saving would overwrite a newer text, so it offers no saving.
		'story_error' => is_wp_error( $story ) ? radio_text_unreachable() : null,
		'wants_story' => post_wants_story( $post ),
		'word_limit'  => RADIO_WORD_GUIDELINE,
		'max_length'  => RADIO_TEXT_MAX_LENGTH,
	);
}

/**
 * Returns the message editors see when Babbel cannot be read.
 *
 * @since 2.4.0
 * @return string The message.
 */
function radio_text_unreachable(): string {
	return __( 'Babbel could not be reached. Try again in a moment.', 'zw-knabbel-wp' );
}

/**
 * Reads the story of a post from Babbel, also when it is deleted there.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return array<string, mixed>|null|\WP_Error The story, null when Babbel has none for the post, or WP_Error on failure.
 */
function radio_text_story( int $post_id ): array|null|\WP_Error {
	$found = babbel_find_story_by_external_id( (string) $post_id, story_external_url( $post_id ) );
	if ( is_wp_error( $found ) || null === $found ) {
		return $found;
	}

	$story = babbel_get_story( $found['story_id'] );
	if ( is_wp_error( $story ) ) {
		return $story;
	}
	return array(
		'id'                   => $story['id'],
		'text'                 => $story['text'],
		'original_speech_text' => is_string( $story['metadata']['original_speech_text'] ?? null ) ? $story['metadata']['original_speech_text'] : null,
		'is_breaking'          => $story['is_breaking'],
		'status'               => $story['status'],
		'deleted'              => $story['deleted'],
		'has_audio'            => $story['has_audio'],
	);
}

/**
 * Returns Babbel's text of a post's story, for a save to compare with.
 *
 * A deleted story counts with its text, as a restore brings it back with it.
 *
 * @since 2.4.0
 * @param int $post_id Post ID.
 * @return string|null|\WP_Error The text, null without a story, or a 503 for editors.
 */
function radio_text_babbel_text( int $post_id ): string|null|\WP_Error {
	$story = radio_text_story( $post_id );
	if ( is_wp_error( $story ) ) {
		return new \WP_Error( 'knabbel_radio_text_unreachable', radio_text_unreachable(), array( 'status' => 503 ) );
	}
	return null === $story ? null : $story['text'];
}

/**
 * Returns the refusal of a change made from a text that is no longer the current one.
 *
 * @since 2.4.0
 * @param string|null $current The text the editor would see now.
 * @return \WP_Error A 409 with that text.
 */
function radio_text_conflict( ?string $current ): \WP_Error {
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
	$post_id = (int) $request['id'];
	$post    = radio_text_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}

	$touches_text = $request->has_param( 'text' ) || $request['discard_text'];
	$babbel_text  = $touches_text ? radio_text_babbel_text( $post_id ) : null;
	if ( is_wp_error( $babbel_text ) ) {
		return $babbel_text;
	}

	$refused = null;
	$locked  = update_radio_pending(
		$post_id,
		static function ( array $pending ) use ( $request, $babbel_text, &$refused ): ?array {
			if ( $request['discard_text'] ) {
				$pending = array_diff_key( $pending, array_flip( RADIO_TEXT_KEYS ) );
			} elseif ( $request->has_param( 'text' ) ) {
				$current = radio_current_text( $pending, $babbel_text );
				if ( ! $request['force'] && ! radio_same_text( $request['base_text'], $current ) ) {
					$refused = radio_text_conflict( $current );
					return null;
				}
				$pending['base_text'] = radio_base_for_save( $pending, $babbel_text );
				$pending['text']      = (string) $request['text'];
				unset( $pending['conflict_text'] );
			}
			if ( $request->has_param( 'is_breaking' ) ) {
				$pending['is_breaking'] = (bool) $request['is_breaking'];
			}
			$pending['saved_at'] = current_time( 'mysql' );
			return $pending;
		}
	);
	if ( null !== $refused ) {
		return $refused;
	}
	if ( ! $locked ) {
		return radio_text_busy();
	}

	radio_text_queue( $post );
	return radio_text_response( $post_id );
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
	$post_id = (int) $request['id'];
	$post    = radio_text_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}

	$babbel_text = radio_text_babbel_text( $post_id );
	if ( is_wp_error( $babbel_text ) ) {
		return $babbel_text;
	}
	$current = radio_current_text( get_radio_pending( $post_id ), $babbel_text );
	if ( ! $request['force'] && ! radio_same_text( $request['base_text'], $current ) ) {
		return radio_text_conflict( $current );
	}

	$article = wp_strip_all_tags( $post->post_content );
	if ( '' === trim( $article ) ) {
		$message = __( 'Save the article first; there is no text to make a speech text from.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_empty', $message, array( 'status' => 400 ) );
	}

	$throttle = 'knabbel_gen_' . get_current_user_id() . '_' . $post_id;
	$count    = (int) get_transient( $throttle );
	if ( $count >= RADIO_GENERATE_LIMIT ) {
		$message = __( 'You generated this text several times in a row. Wait a minute and try again.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_rate_limited', $message, array( 'status' => 429 ) );
	}
	set_transient( $throttle, $count + 1, MINUTE_IN_SECONDS );

	$generated = ai_generate_content( $article, $post_id );
	if ( is_wp_error( $generated ) ) {
		return new \WP_Error( $generated->get_error_code(), $generated->get_error_message(), array( 'status' => 502 ) );
	}

	$refused = null;
	$locked  = update_radio_pending(
		$post_id,
		static function ( array $pending ) use ( $request, $generated, $article, $babbel_text, &$refused ): ?array {
			// Another editor may have saved while the AI was writing.
			$current = radio_current_text( $pending, $babbel_text );
			if ( ! $request['force'] && ! radio_same_text( $request['base_text'], $current ) ) {
				$refused = radio_text_conflict( $current );
				return null;
			}
			$pending['base_text']    = radio_base_for_save( $pending, $babbel_text );
			$pending['text']         = $generated['text'];
			$pending['ai_text']      = $generated['text'];
			$pending['generation']   = $generated['generation'];
			$pending['article_hash'] = radio_article_hash( $article );
			$pending['saved_at']     = current_time( 'mysql' );
			unset( $pending['conflict_text'] );
			return $pending;
		}
	);
	if ( null !== $refused ) {
		return $refused;
	}
	if ( ! $locked ) {
		return radio_text_busy();
	}

	radio_text_queue( $post );
	return radio_text_response( $post_id );
}

/**
 * Returns the error of a save that could not get the pending choices in time.
 *
 * @since 2.4.0
 * @return \WP_Error A 503.
 */
function radio_text_busy(): \WP_Error {
	$message = __( 'The radio text is being saved by someone else. Try again in a moment.', 'zw-knabbel-wp' );
	return new \WP_Error( 'knabbel_radio_text_busy', $message, array( 'status' => 503 ) );
}

/**
 * Queues a run when the post can have a story; otherwise the choices wait for publication.
 *
 * @since 2.4.0
 * @param \WP_Post $post The post.
 */
function radio_text_queue( \WP_Post $post ): void {
	if ( post_wants_story( $post ) ) {
		queue_reconcile( $post->ID );
	}
}
