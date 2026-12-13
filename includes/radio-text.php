<?php
/**
 * The radio text of a post: what the newsreader reads, written and managed in WordPress.
 *
 * The editor reads and changes the speech text, the voice that should read it
 * and the breaking flag in the block editor. Those choices are kept in post meta
 * until a reconcile run sends them, so a request never writes to Babbel and a
 * failed send is tried again like any other run. Babbel stays the source of the
 * story: the panel always reads the story from Babbel, and a text changed there
 * since the editor loaded it is not overwritten without asking.
 *
 * metadata.original_speech_text keeps the unedited AI output. An edit only
 * changes the text, so the edits analysis compares the AI text with what was
 * broadcast; generating again replaces both.
 *
 * @package KnabbelWP
 * @since   2.5.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RADIO_PENDING_META = '_zw_knabbel_radio_pending';
// The length the default speech prompt asks for; the panel shows it as a guide, not a limit.
const RADIO_WORD_GUIDELINE = 65;

/**
 * Returns the radio text choices of a post that Babbel does not have yet.
 *
 * @since 2.5.0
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
 * @since 2.5.0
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
 * Forgets the pending choices a run sent, unless the editor changed them meanwhile.
 *
 * A run holds the post lock but a save from the editor does not, so a newer
 * choice may have arrived while Babbel was called. That one stays and gets a
 * run of its own.
 *
 * @since 2.5.0
 * @param int                  $post_id Post ID.
 * @param array<string, mixed> $sent    The pending choices the run read and sent.
 *
 * @phpstan-param RadioPending $sent
 */
function clear_radio_pending( int $post_id, array $sent ): void {
	wp_cache_delete( $post_id, 'post_meta' );
	if ( get_radio_pending( $post_id ) === $sent ) {
		save_radio_pending( $post_id, array() );
		return;
	}
	queue_reconcile( $post_id );
}

/**
 * Returns the story fields the pending choices change.
 *
 * Text and generation go together: a generated text replaces the AI text in
 * the metadata as well, an edited text only the text.
 *
 * @since 2.5.0
 * @param array<string, mixed>      $pending  The pending choices.
 * @param array<string, mixed>|null $metadata The story's current metadata, needed only for a new generation.
 * @return array<string, mixed> Fields for Babbel.
 *
 * @phpstan-param RadioPending $pending
 * @phpstan-return StoryUpdateData
 */
function radio_pending_fields( array $pending, ?array $metadata ): array {
	$fields = array();
	if ( isset( $pending['text'] ) ) {
		$fields['text'] = $pending['text'];
	}
	if ( isset( $pending['voice_id'] ) ) {
		$fields['voice_id'] = $pending['voice_id'];
	}
	if ( isset( $pending['is_breaking'] ) ) {
		$fields['is_breaking'] = $pending['is_breaking'];
	}
	if ( isset( $pending['ai_text'], $pending['generation'] ) && null !== $metadata ) {
		// Babbel replaces the metadata as a whole, so the other keys are sent back as they were.
		$fields['metadata'] = radio_generated_metadata( $metadata, $pending['ai_text'], $pending['generation'] );
	}
	return $fields;
}

/**
 * Returns story metadata with a new AI text and the record of how it was made.
 *
 * @since 2.5.0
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
 * @since 2.5.0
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
	if ( ! $edited && ( $pending['generation']['article'] ?? null ) !== $article ) {
		return null;
	}
	return array(
		'text'       => $text,
		'ai_text'    => $pending['ai_text'],
		'generation' => $pending['generation'],
	);
}

/**
 * Counts the words of a speech text the way the panel shows them.
 *
 * @since 2.5.0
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
 * @since 2.5.0
 */
function radio_text_register_routes(): void {
	$permission = static fn( \WP_REST_Request $request ): bool => current_user_can( 'edit_post', (int) $request['id'] );
	$post_arg   = array(
		'type'     => 'integer',
		'required' => true,
		'minimum'  => 1,
	);
	$guard_args = array(
		// The Babbel text the editor started from; null when there was no story.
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
					'id'          => $post_arg,
					'text'        => array(
						'type'     => 'string',
						'required' => false,
						// Babbel refuses a blank text.
						'pattern'  => '[^\s]',
					),
					'voice_id'    => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
					),
					'is_breaking' => array(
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
 * Returns what the radio text panel shows for a post.
 *
 * @since 2.5.0
 * @param int $post_id Post ID.
 * @return array<string, mixed>|\WP_Error The story as Babbel has it, the pending choices and the voices.
 */
function radio_text_response( int $post_id ): array|\WP_Error {
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type ) {
		return new \WP_Error( 'knabbel_radio_text_post', __( 'This is not a post.', 'zw-knabbel-wp' ), array( 'status' => 404 ) );
	}

	$story  = radio_text_story( $post_id );
	$voices = babbel_list_voices();
	$error  = is_wp_error( $story ) ? $story : ( is_wp_error( $voices ) ? $voices : null );

	return array(
		'story'       => is_wp_error( $story ) ? null : $story,
		'pending'     => (object) get_radio_pending( $post_id ),
		'voices'      => is_wp_error( $voices ) ? array() : $voices,
		// The panel cannot tell whether saving would overwrite a newer text, so it offers no saving.
		'error'       => $error?->get_error_message(),
		'wants_story' => post_wants_story( $post ),
		'word_limit'  => RADIO_WORD_GUIDELINE,
	);
}

/**
 * Reads the live story of a post from Babbel.
 *
 * @since 2.5.0
 * @param int $post_id Post ID.
 * @return array<string, mixed>|null|\WP_Error The story, null when Babbel has no live story for the post, or WP_Error on failure.
 */
function radio_text_story( int $post_id ): array|null|\WP_Error {
	$found = babbel_find_story_by_external_id( (string) $post_id, story_external_url( $post_id ) );
	if ( is_wp_error( $found ) ) {
		return $found;
	}
	if ( null === $found || $found['deleted'] ) {
		return null;
	}

	$story = babbel_get_story( $found['story_id'] );
	if ( is_wp_error( $story ) ) {
		return $story;
	}
	return array(
		'id'                   => $story['id'],
		'text'                 => $story['text'],
		'original_speech_text' => is_string( $story['metadata']['original_speech_text'] ?? null ) ? $story['metadata']['original_speech_text'] : null,
		'voice_id'             => $story['voice_id'],
		'is_breaking'          => $story['is_breaking'],
		'status'               => $story['status'],
	);
}

/**
 * Refuses a change of the text when Babbel's text is no longer the one the editor started from.
 *
 * @since 2.5.0
 * @param int              $post_id Post ID.
 * @param \WP_REST_Request $request The request, with base_text and force.
 * @return \WP_Error|null A 409 with Babbel's text, a read error, or null when the change may go ahead.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_conflict( int $post_id, \WP_REST_Request $request ): ?\WP_Error {
	if ( $request['force'] ) {
		return null;
	}
	$story = radio_text_story( $post_id );
	if ( is_wp_error( $story ) ) {
		return new \WP_Error( 'knabbel_radio_text_unreadable', $story->get_error_message(), array( 'status' => 502 ) );
	}
	$current = null === $story ? null : $story['text'];
	// Besides the text the editor started from, the texts WordPress itself sent or is about to send are no news.
	$own = array( $request['base_text'], get_story_state( $post_id )['sent_text'] ?? null, get_radio_pending( $post_id )['text'] ?? null );
	if ( in_array( $current, $own, true ) ) {
		return null;
	}
	return new \WP_Error(
		'knabbel_radio_text_conflict',
		__( 'The text in Babbel changed since you opened it.', 'zw-knabbel-wp' ),
		array(
			'status' => 409,
			'text'   => $current,
		)
	);
}

/**
 * Stores the editor's text, voice or breaking flag for the next run.
 *
 * @since 2.5.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error The panel data, or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_save( \WP_REST_Request $request ): array|\WP_Error {
	$post_id = (int) $request['id'];
	$pending = get_radio_pending( $post_id );

	if ( $request->has_param( 'text' ) ) {
		$conflict = radio_text_conflict( $post_id, $request );
		if ( null !== $conflict ) {
			return $conflict;
		}
		$pending['text'] = (string) $request['text'];
	}
	if ( $request->has_param( 'voice_id' ) ) {
		$pending['voice_id'] = (int) $request['voice_id'];
	}
	if ( $request->has_param( 'is_breaking' ) ) {
		$pending['is_breaking'] = (bool) $request['is_breaking'];
	}

	save_radio_pending( $post_id, $pending );
	radio_text_queue( $post_id );
	return radio_text_response( $post_id );
}

/**
 * Generates the speech text from the saved article and stores it for the next run.
 *
 * The AI call happens in the request, so the editor sees the text straight
 * away; the story itself is written by the run.
 *
 * @since 2.5.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error The panel data, or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_generate( \WP_REST_Request $request ): array|\WP_Error {
	$post_id  = (int) $request['id'];
	$conflict = radio_text_conflict( $post_id, $request );
	if ( null !== $conflict ) {
		return $conflict;
	}

	$article = wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) );
	if ( '' === trim( $article ) ) {
		$message = __( 'Save the article first; there is no text to make a speech text from.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_empty', $message, array( 'status' => 400 ) );
	}

	$generated = ai_generate_content( $article, $post_id );
	if ( is_wp_error( $generated ) ) {
		return new \WP_Error( $generated->get_error_code(), $generated->get_error_message(), array( 'status' => 502 ) );
	}

	$pending               = get_radio_pending( $post_id );
	$pending['text']       = $generated['text'];
	$pending['ai_text']    = $generated['text'];
	$pending['generation'] = $generated['generation'];
	save_radio_pending( $post_id, $pending );
	radio_text_queue( $post_id );
	return radio_text_response( $post_id );
}

/**
 * Queues a run when the post can have a story; otherwise the choices wait for publication.
 *
 * @since 2.5.0
 * @param int $post_id Post ID.
 */
function radio_text_queue( int $post_id ): void {
	$post = get_post( $post_id );
	if ( $post && post_wants_story( $post ) ) {
		queue_reconcile( $post_id );
	}
}
