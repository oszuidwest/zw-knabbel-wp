<?php
/**
 * The radio text of a post: what the newsreader reads, managed in WordPress.
 *
 * Before the story exists, the speech text and breaking flag are post meta,
 * saved with the post; the run that creates the story uses them. Once the
 * story exists, Babbel has them and the meta box reads and writes them there.
 * Which newsreader reads the text is set in Knabbel, never here.
 *
 * @package KnabbelWP
 * @since   2.4.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SPEECH_TEXT_META = '_zw_knabbel_speech_text';
const BREAKING_META    = '_zw_knabbel_breaking';
// Generous for a radio item; it keeps a pasted article out of Babbel.
const RADIO_TEXT_MAX_LENGTH = 5000;

/**
 * Whether this user gets the speech text meta box, which then also holds the
 * Radio News switch instead of the Summary row.
 *
 * @since 2.4.0
 * @return bool True when the setting is on and the user may edit the text.
 */
function speech_text_box_enabled(): bool {
	// Editors and administrators.
	return get_plugin_settings()['speech_text_box'] && current_user_can( 'edit_others_posts' );
}

/**
 * Registers the speech text and breaking flag a post keeps until its story exists.
 *
 * Only those who get the meta box write them. The block editor sends every
 * meta value it got back with any meta change, so anyone else does not get
 * them, and their saves leave them alone. Only the edit context shows them,
 * so readers of a published post do not.
 *
 * @since 2.4.0
 */
function register_radio_text_meta(): void {
	// Core also asks for edit_post.
	$auth = __NAMESPACE__ . '\\speech_text_box_enabled';
	register_post_meta(
		'post',
		SPEECH_TEXT_META,
		array(
			'type'          => 'string',
			'single'        => true,
			'default'       => '',
			'show_in_rest'  => array(
				'schema' => array(
					'maxLength' => RADIO_TEXT_MAX_LENGTH,
					'context'   => array( 'edit' ),
				),
			),
			'auth_callback' => $auth,
		)
	);
	register_post_meta(
		'post',
		BREAKING_META,
		array(
			'type'          => 'boolean',
			'single'        => true,
			'default'       => false,
			'show_in_rest'  => array( 'schema' => array( 'context' => array( 'edit' ) ) ),
			'auth_callback' => $auth,
		)
	);
	$hide = static function ( \WP_REST_Response $response ): \WP_REST_Response {
		$data = $response->get_data();
		if ( isset( $data['meta'][ SPEECH_TEXT_META ] ) && ! speech_text_box_enabled() ) {
			unset( $data['meta'][ SPEECH_TEXT_META ], $data['meta'][ BREAKING_META ] );
			$response->set_data( $data );
		}
		return $response;
	};
	// An autosave answers with the post's meta too, and the block editor takes it over.
	add_filter( 'rest_prepare_post', $hide );
	add_filter( 'rest_prepare_autosave', $hide );
}

/**
 * Registers the routes that read and write the radio text of a story in Babbel.
 *
 * @since 2.4.0
 */
function radio_text_register_routes(): void {
	// Whoever may write the text on the post; core refuses other post types, as only posts have this meta.
	$permission = static fn( \WP_REST_Request $request ): bool => current_user_can( 'edit_post_meta', (int) $request['id'], SPEECH_TEXT_META );

	register_rest_route(
		'knabbel/v1',
		'/posts/(?P<id>\d+)/radio-text',
		array(
			'args' => array(
				'id' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $permission,
				'callback'            => __NAMESPACE__ . '\\radio_text_get',
			),
			array(
				'methods'             => 'PUT',
				'permission_callback' => $permission,
				'callback'            => __NAMESPACE__ . '\\radio_text_save',
				'args'                => array(
					'text'        => array(
						'type'      => 'string',
						// Babbel refuses a blank text.
						'pattern'   => '[^\s]',
						'maxLength' => RADIO_TEXT_MAX_LENGTH,
					),
					// The text the editor started from.
					'base_text'   => array( 'type' => 'string' ),
					'is_breaking' => array( 'type' => 'boolean' ),
				),
			),
		)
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
	$story = babbel_find_story( $post_id );
	if ( is_wp_error( $story ) && 'other_link' !== $story->get_error_code() ) {
		$message = __( 'WordPress could not look up the story in Babbel. Try again in a moment.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_unreachable', $message, array( 'status' => 503 ) );
	}
	return $story;
}

/**
 * Answers the meta box's read of the story of a post.
 *
 * @since 2.4.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error An array whose `story` is the story, or null when there is none yet; or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_get( \WP_REST_Request $request ): array|\WP_Error {
	$story = radio_text_story( (int) $request['id'] );
	if ( is_wp_error( $story ) ) {
		return $story;
	}
	// Only a save uses the revision, the one of its own read; the box never sends it back.
	unset( $story['revision'] );
	return array( 'story' => $story );
}

/**
 * Writes the editor's text or breaking flag to the story in Babbel.
 *
 * A text is refused when Babbel's text is no longer the one the editor started
 * from, and when the story has been recorded: the newsreader changes that text
 * in Knabbel and records it again. A text write sends the revision of the
 * read, so Babbel refuses it when Knabbel changed the story in between; a
 * Babbel without revisions writes regardless. A breaking-only write sends no revision.
 *
 * @since 2.4.0
 * @param \WP_REST_Request $request The request.
 * @return array<string, mixed>|\WP_Error An array whose `story` is the story as it is now, or WP_Error.
 *
 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
 */
function radio_text_save( \WP_REST_Request $request ): array|\WP_Error {
	$story = radio_text_story( (int) $request['id'] );
	if ( is_wp_error( $story ) ) {
		return $story;
	}
	if ( null === $story || $story['deleted'] ) {
		$message = __( 'This post has no story in Babbel to change. Reload the box.', 'zw-knabbel-wp' );
		return new \WP_Error( 'knabbel_radio_text_no_story', $message, array( 'status' => 409 ) );
	}

	$fields = array();
	if ( $request->has_param( 'text' ) && $request['text'] !== $story['text'] ) {
		if ( $story['has_audio'] ) {
			$message = __( 'This story has been recorded. Change its text in Knabbel.', 'zw-knabbel-wp' );
			return new \WP_Error( 'knabbel_radio_text_recorded', $message, array( 'status' => 409 ) );
		}
		if ( $request['base_text'] !== $story['text'] ) {
			return radio_text_conflict();
		}
		$fields['text'] = $request['text'];
	}
	if ( $request->has_param( 'is_breaking' ) && $request['is_breaking'] !== $story['is_breaking'] ) {
		$fields['is_breaking'] = $request['is_breaking'];
	}

	if ( array() !== $fields ) {
		$result = babbel_update_story( $story['story_id'], $fields, isset( $fields['text'] ) ? $story['revision'] : null );
		if ( 'story.modified' === ( $result['code'] ?? '' ) ) {
			return radio_text_conflict();
		}
		if ( ! $result['success'] ) {
			$message = __( 'WordPress could not confirm that Babbel saved the change. Try again in a moment.', 'zw-knabbel-wp' );
			return new \WP_Error( 'knabbel_radio_text_not_saved', $message, array( 'status' => 502 ) );
		}
	}
	unset( $story['revision'] );
	return array( 'story' => array_merge( $story, $fields ) );
}

/**
 * Refuses a save made over a story that changed since the editor read it.
 *
 * @since 2.4.0
 * @return \WP_Error The refusal; the box keeps the typing and offers a reload.
 */
function radio_text_conflict(): \WP_Error {
	$message = __( 'The text was changed in the meantime. Copy your text, reload the box, then make your changes again and save.', 'zw-knabbel-wp' );
	return new \WP_Error( 'knabbel_radio_text_conflict', $message, array( 'status' => 409 ) );
}
