<?php
/**
 * Babbel API integration for story synchronization.
 *
 * Handles authentication, session management, and API communication with the Babbel API.
 *
 * @package KnabbelWP
 * @since   0.1.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// One cached session record for the configured credentials, stored with their fingerprint.
const KNABBEL_SESSION_TRANSIENT = 'knabbel_session';

/**
 * Returns the configured Babbel API credentials.
 *
 * @since 0.1.0
 * @return array{base_url: string, username: string, password: string} Array with base_url, username, and password.
 *
 * @phpstan-return BabbelCredentials
 */
function babbel_get_credentials(): array {
	$options = get_plugin_settings();
	return array(
		'base_url' => rtrim( (string) $options['api_base_url'], '/' ),
		'username' => (string) $options['api_username'],
		'password' => (string) $options['api_password'],
	);
}

/**
 * Returns cached or newly created session cookies.
 *
 * @since 0.1.0
 * @since 0.8.0 Caches a single fingerprinted session for 23 hours.
 * @since 1.0.0 Retries a rate-limited login once.
 * @return array<int, \WP_Http_Cookie>|\WP_Error Session cookies array or WP_Error on failure.
 */
function babbel_get_session_cookies(): array|\WP_Error {
	$credentials = babbel_get_credentials();

	if ( empty( $credentials['username'] ) || empty( $credentials['password'] ) ) {
		return new \WP_Error( 'missing_credentials', __( 'Username and password are required', 'zw-knabbel-wp' ) );
	}

	// A keyed hash, so a cached session is never reused for other credentials.
	$fingerprint = wp_hash( implode( "\n", $credentials ), 'auth', 'sha256' );
	$session     = get_transient( KNABBEL_SESSION_TRANSIENT );

	if (
		is_array( $session )
		&& is_string( $session['fingerprint'] ?? null )
		&& hash_equals( $fingerprint, $session['fingerprint'] )
		&& is_array( $session['cookies'] ?? null )
		&& array() !== $session['cookies']
	) {
		return $session['cookies'];
	}

	// Create fresh session.
	$login_endpoint = $credentials['base_url'] . '/sessions';
	$login_data     = wp_json_encode(
		array(
			'username' => $credentials['username'],
			'password' => $credentials['password'],
		)
	);

		$login_args = array(
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => $login_data,
			'timeout' => 30,
		);

		$response = wp_remote_post( $login_endpoint, $login_args );

		// Babbel limits logins from all clients together. Wait as long as it asks, at most 5 seconds, and try once more.
		if ( 429 === wp_remote_retrieve_response_code( $response ) ) {
			sleep( min( absint( wp_remote_retrieve_header( $response, 'retry-after' ) ), 5 ) );
			$response = wp_remote_post( $login_endpoint, $login_args );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		if ( 201 !== $response_code ) {
			$error = babbel_error_message( $response_code, wp_remote_retrieve_body( $response ) );
			return new \WP_Error( 'login_failed', __( 'Login failed: ', 'zw-knabbel-wp' ) . $error, array( 'status' => $response_code ) );
		}

		$cookies = wp_remote_retrieve_cookies( $response );
		if ( empty( $cookies ) ) {
			return new \WP_Error( 'no_cookies', __( 'No session cookies received', 'zw-knabbel-wp' ) );
		}

		// Babbel sessions last 24 hours; renew an hour early. A 401 still forces a new login.
		set_transient(
			KNABBEL_SESSION_TRANSIENT,
			array(
				'fingerprint' => $fingerprint,
				'cookies'     => $cookies,
			),
			DAY_IN_SECONDS - HOUR_IN_SECONDS
		);

		return $cookies;
}

/**
 * Clears cached session cookies, and the voice list read with them.
 *
 * Needs only this file, so uninstall.php can call it.
 *
 * @since 0.1.0
 * @since 0.8.0 Clears the single fingerprinted session.
 * @since 2.4.0 Also clears the cached voice list.
 */
function babbel_clear_session_cache(): void {
	delete_transient( KNABBEL_SESSION_TRANSIENT );
	delete_transient( 'knabbel_voices' );
}

/**
 * Returns the Babbel user the plugin is logged in as.
 *
 * @since 2.2.0
 * @return array<string, mixed>|\WP_Error The user, with at least an integer id and a string username, or WP_Error on failure.
 */
function babbel_current_session(): array|\WP_Error {
	$response = babbel_make_authenticated_request(
		babbel_get_credentials()['base_url'] . '/sessions/current',
		array(
			'method'  => 'GET',
			'timeout' => 30,
		)
	);
	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$status = (int) wp_remote_retrieve_response_code( $response );
	$body   = wp_remote_retrieve_body( $response );
	if ( 200 !== $status ) {
		return new \WP_Error( 'api_error', babbel_error_message( $status, $body ), array( 'status' => $status ) );
	}
	$user = json_decode( $body, true );
	if ( ! is_array( $user ) || ! is_int( $user['id'] ?? null ) || ! is_string( $user['username'] ?? null ) ) {
		return new \WP_Error( 'invalid_response', __( 'Invalid API response', 'zw-knabbel-wp' ) );
	}
	return $user;
}

/**
 * Reports whether a failed Babbel request can succeed when tried again later.
 *
 * @since 2.2.0
 * @param \WP_Error|int $cause The request error, or the HTTP status of the answer.
 * @return bool True without an answer, and for rate limits and server errors.
 */
function babbel_is_transient( \WP_Error|int $cause ): bool {
	if ( $cause instanceof \WP_Error ) {
		if ( 'http_request_failed' === $cause->get_error_code() ) {
			return true;
		}
		$data  = $cause->get_error_data();
		$cause = is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 0;
	}
	return 429 === $cause || $cause >= 500;
}

/**
 * Builds the result of a failed Babbel write.
 *
 * @since 2.2.0
 * @since 2.4.0 Reports the code of each rejected field.
 * @param \WP_Error|int $cause   The request error, or the HTTP status of the answer.
 * @param string        $message Error message for editors.
 * @param string        $body    The answer, for its Problem Details code.
 * @return array{success: false, message: string, transient: bool, code: string, invalid_fields: array<string, string>} The failure, with
 *         the Babbel error code or '', and the code of each rejected field.
 */
function babbel_failure( \WP_Error|int $cause, string $message, string $body = '' ): array {
	$problem = json_decode( $body, true );
	$fields  = array();
	foreach ( is_array( $problem ) ? (array) ( $problem['errors'] ?? array() ) : array() as $error ) {
		if ( is_array( $error ) && is_string( $error['field'] ?? null ) && is_string( $error['code'] ?? null ) ) {
			$fields[ $error['field'] ] = $error['code'];
		}
	}
	return array(
		'success'        => false,
		'message'        => $message,
		'transient'      => babbel_is_transient( $cause ),
		'code'           => is_array( $problem ) && is_string( $problem['code'] ?? null ) ? $problem['code'] : '',
		'invalid_fields' => $fields,
	);
}

/**
 * Formats a Babbel error response.
 *
 * Babbel reports errors as RFC 9457 Problem Details; field errors from
 * `errors[]` follow `detail` in parentheses. Responses Babbel does not shape,
 * such as unknown routes, recovered panics or proxy errors, fall back to the
 * body as plain text or the HTTP status description.
 *
 * @since 0.8.0
 * @since 0.8.1 Tells the editor how to bring back a story deleted in Babbel.
 * @since 2.2.0 No longer has its own message for a deleted story; the reconcile run handles that.
 * @param int    $code HTTP status code.
 * @param string $body Raw response body.
 * @return string Translated error message.
 */
function babbel_error_message( int $code, string $body ): string {
	$problem = json_decode( $body, true );
	if ( is_array( $problem ) && is_string( $problem['detail'] ?? null ) ) {
		$detail       = $problem['detail'];
		$field_errors = array();
		foreach ( (array) ( $problem['errors'] ?? array() ) as $error ) {
			if ( is_array( $error ) && is_string( $error['field'] ?? null ) && is_string( $error['message'] ?? null ) ) {
				$field_errors[] = $error['field'] . ': ' . $error['message'];
			}
		}
		if ( array() !== $field_errors ) {
			$detail .= ' (' . implode( '; ', $field_errors ) . ')';
		}
	} else {
		$text   = wp_html_excerpt( $body, 1000 );
		$detail = '' !== $text ? $text : get_status_header_desc( $code );
	}

	// translators: %1$d is the HTTP status code, %2$s is the error message.
	return sprintf( __( 'API error: HTTP %1$d - %2$s', 'zw-knabbel-wp' ), $code, $detail );
}

/**
 * Sends an authenticated Babbel request.
 * Automatically retries with fresh session on 401 Unauthorized.
 *
 * @since 0.1.0
 * @param string               $url  The API endpoint URL.
 * @param array<string, mixed> $args Request arguments for wp_remote_request().
 * @return array<string, mixed>|\WP_Error HTTP response array or WP_Error on failure.
 *
 * @phpstan-param WpHttpArgs $args
 * @phpstan-return WpHttpResponse|\WP_Error
 */
function babbel_make_authenticated_request( string $url, array $args = array() ): array|\WP_Error {
	$cookies = babbel_get_session_cookies();

	if ( is_wp_error( $cookies ) ) {
		return $cookies;
	}

	// Add cached session cookies to request.
	$args['cookies'] = $args['cookies'] ?? array();
	foreach ( $cookies as $cookie ) {
		$args['cookies'][] = $cookie;
	}

	$response = wp_remote_request( $url, $args );

	// Retry on 401: clear cache and re-authenticate.
	if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 401 ) {
		log( 'info', 'BabbelApi', 'Got 401, clearing session cache and retrying' );
		babbel_clear_session_cache();

		$cookies = babbel_get_session_cookies();
		if ( is_wp_error( $cookies ) ) {
			return $cookies;
		}

		$args['cookies'] = array();
		foreach ( $cookies as $cookie ) {
			$args['cookies'][] = $cookie;
		}

		$response = wp_remote_request( $url, $args );
	}

	return $response;
}

/**
 * Sends a story write to Babbel.
 *
 * @since 2.2.0
 * @param string                    $method   HTTP method.
 * @param string                    $path     Path under the API base URL.
 * @param array<string, mixed>|null $payload  JSON body, or null for none.
 * @param int                       $expected HTTP status of a success.
 * @param array<string, mixed>      $context  Log context, such as the post or story ID.
 * @param string                    $done     Message of a success.
 * @return array{success: bool, message: string, transient?: bool, code?: string, body?: string} The result, with the answer
 *                                                                                              body on success.
 *
 * @phpstan-return BabbelApiResponse
 */
function babbel_write( string $method, string $path, ?array $payload, int $expected, array $context, string $done ): array {
	$context['endpoint'] = babbel_get_credentials()['base_url'] . $path;
	$args                = array(
		'method'  => $method,
		'timeout' => 30,
	);
	if ( null !== $payload ) {
		$json = wp_json_encode( $payload );
		if ( false === $json ) {
			log( 'error', 'BabbelApi', 'Could not encode a Babbel request', $context );
			return array(
				'success' => false,
				'message' => __( 'Could not encode story data', 'zw-knabbel-wp' ),
			);
		}
		$args['headers'] = array( 'Content-Type' => 'application/json' );
		$args['body']    = $json;
	}

	$response = babbel_make_authenticated_request( $context['endpoint'], $args );
	if ( is_wp_error( $response ) ) {
		log( 'error', 'BabbelApi', "Babbel API $method request failed", $context + array( 'error' => $response->get_error_message() ) );
		return babbel_failure( $response, __( 'API connection failed: ', 'zw-knabbel-wp' ) . $response->get_error_message() );
	}

	$status = (int) wp_remote_retrieve_response_code( $response );
	$body   = wp_remote_retrieve_body( $response );
	if ( $expected !== $status ) {
		$context += array(
			'response_code' => $status,
			'response_body' => substr( $body, 0, 500 ),
		);
		log( 'error', 'BabbelApi', "Babbel API $method HTTP error", $context );
		return babbel_failure( $status, babbel_error_message( $status, $body ), $body );
	}

	log( 'info', 'BabbelApi', "Babbel API $method succeeded", $context );
	return array(
		'success' => true,
		'message' => $done,
		'body'    => $body,
	);
}

/**
 * Creates a story through the Babbel API.
 *
 * @since 0.1.0
 * @since 0.8.0 Reports Problem Details errors and requires an integer story ID.
 * @since 1.0.0 Sends the external ID and link, and reports a duplicate external ID.
 * @since 2.1.1 Logs errors with the post ID.
 * @since 2.2.0 Reports whether trying again can help and the Babbel error code instead of a duplicate flag.
 * @param array<string, mixed> $story_data The story data to send.
 * @return array{success: bool, message: string, story_id?: string, transient?: bool, code?: string} Response with success status and message.
 *
 * @phpstan-param StoryData $story_data
 * @phpstan-return BabbelApiResponse
 */
function babbel_create_story( array $story_data ): array {
	$payload = array(
		'title'        => $story_data['title'],
		'text'         => $story_data['text'],
		'start_date'   => $story_data['start_date'],
		'end_date'     => $story_data['end_date'],
		'status'       => $story_data['status'] ?? 'draft',
		'weekdays'     => $story_data['weekdays'] ?? WEEKDAY_ALL,
		'external_id'  => $story_data['external_id'],
		'external_url' => $story_data['external_url'],
	);
	if ( isset( $story_data['metadata'] ) ) {
		$payload['metadata'] = $story_data['metadata'];
	}
	if ( isset( $story_data['voice_id'] ) ) {
		$payload['voice_id'] = $story_data['voice_id'];
	}
	if ( isset( $story_data['is_breaking'] ) ) {
		$payload['is_breaking'] = $story_data['is_breaking'];
	}

	$context = array( 'post_id' => $story_data['external_id'] );
	$result  = babbel_write( 'POST', '/stories', $payload, 201, $context, __( 'Story created successfully', 'zw-knabbel-wp' ) );
	if ( ! $result['success'] ) {
		return $result;
	}

	$id = json_decode( $result['body'] ?? '', true )['id'] ?? null;
	if ( ! is_int( $id ) ) {
		log( 'error', 'BabbelApi', 'No story ID in Babbel API response', $context + array( 'response_body' => substr( $result['body'] ?? '', 0, 500 ) ) );
		return array(
			'success'   => false,
			'message'   => __( 'No story ID received from API', 'zw-knabbel-wp' ),
			// Babbel made the story; a retry finds it by its external ID.
			'transient' => true,
		);
	}

	return array(
		'success'  => true,
		'message'  => $result['message'],
		'story_id' => (string) $id,
	);
}

/**
 * Tests the Babbel API connection.
 * Authenticates and then verifies session by fetching current user info.
 *
 * @since 0.1.0
 * @since 0.8.0 Reports Problem Details errors and validates the returned username.
 * @return array{success: bool, message: string} Response with success status and message.
 */
function babbel_test_connection(): array {
	$credentials = babbel_get_credentials();

	if ( empty( $credentials['username'] ) || empty( $credentials['password'] ) ) {
		return array(
			'success' => false,
			'message' => __( 'Username and password are required', 'zw-knabbel-wp' ),
		);
	}

	// First authenticate.
	$cookies = babbel_get_session_cookies();
	if ( is_wp_error( $cookies ) ) {
		return array(
			'success' => false,
			'message' => $cookies->get_error_message(),
		);
	}

	// Then verify session by getting current user.
	$user = babbel_current_session();
	if ( is_wp_error( $user ) ) {
		return array(
			'success' => false,
			'message' => __( 'Session verification failed: ', 'zw-knabbel-wp' ) . $user->get_error_message(),
		);
	}

	return array(
		'success' => true,
		// translators: %s is the username.
		'message' => sprintf( __( 'Connected as: %s', 'zw-knabbel-wp' ), $user['username'] ),
	);
}

/**
 * Updates an existing Babbel story.
 *
 * @since 0.2.0
 * @since 0.8.0 Reports Problem Details errors.
 * @since 2.1.0 Reports a story deleted in Babbel.
 * @since 2.2.0 Reports whether trying again can help and the Babbel error code instead of a deleted flag.
 * @since 2.4.0 Also sends the speech text, voice, breaking flag and metadata.
 * @param string               $story_id   The Babbel story ID.
 * @param array<string, mixed> $story_data The story data to update.
 * @return array{success: bool, message: string, transient?: bool, code?: string} Success status and message; on failure, whether
 *                                                                                trying again can help and the Babbel error code.
 *
 * @phpstan-param StoryUpdateData $story_data
 * @phpstan-return BabbelApiResponse
 */
function babbel_update_story( string $story_id, array $story_data ): array {
	$context = array( 'story_id' => $story_id );
	return babbel_write( 'PUT', '/stories/' . $story_id, $story_data, 200, $context, __( 'Story updated successfully', 'zw-knabbel-wp' ) );
}

/**
 * Soft-deletes a Babbel story.
 *
 * @since 0.2.0
 * @since 0.8.0 Accepts only HTTP 204 and reports Problem Details errors.
 * @since 2.2.0 Reports whether trying again can help and the Babbel error code.
 * @param string $story_id The Babbel story ID.
 * @return array{success: bool, message: string, transient?: bool, code?: string} Response with success status and message.
 *
 * @phpstan-return BabbelApiResponse
 */
function babbel_delete_story( string $story_id ): array {
	$context = array( 'story_id' => $story_id );
	return babbel_write( 'DELETE', '/stories/' . $story_id, null, 204, $context, __( 'Story deleted successfully', 'zw-knabbel-wp' ) );
}

/**
 * Restores a soft-deleted Babbel story and updates it in one request.
 *
 * @since 0.2.0
 * @since 0.8.0 Reports Problem Details errors.
 * @since 1.0.0 Sends the story fields with the restore.
 * @since 2.2.0 Restores only while the given delete event is the current deletion of the story.
 * @param string               $story_id        The Babbel story ID.
 * @param array<string, mixed> $story_data      The story data to apply.
 * @param int                  $delete_event_id The delete audit event the restore undoes.
 * @return array{success: bool, message: string, transient?: bool, code?: string} Success status and message; on failure, whether
 *                                                                                trying again can help and the Babbel error code.
 *
 * @phpstan-param StoryUpdateData $story_data
 * @phpstan-return BabbelApiResponse
 */
function babbel_restore_story( string $story_id, array $story_data, int $delete_event_id ): array {
	// An empty deleted_at restores the story, but only while that delete event is its current deletion.
	$payload = array(
		'deleted_at'      => '',
		'delete_event_id' => $delete_event_id,
	) + $story_data;
	$context = array( 'story_id' => $story_id );
	return babbel_write( 'PATCH', '/stories/' . $story_id, $payload, 200, $context, __( 'Story restored successfully', 'zw-knabbel-wp' ) );
}

/**
 * Reads one story from Babbel, also when it is deleted.
 *
 * Through the list rather than GET /stories/{id}, which answers 404 for a
 * deleted story; a restore needs the metadata of exactly such a story.
 *
 * @since 2.4.0
 * @param string $story_id The Babbel story ID.
 * @return array<string, mixed>|\WP_Error The story, or WP_Error when it cannot be read or does not exist.
 *
 * @phpstan-return BabbelStory|\WP_Error
 */
function babbel_get_story( string $story_id ): array|\WP_Error {
	$stories = babbel_list(
		'/stories',
		array(
			'filter[id]' => $story_id,
			'trashed'    => 'with',
		)
	);
	if ( is_wp_error( $stories ) ) {
		return $stories;
	}

	$story = $stories[0] ?? null;
	if ( ! is_array( $story ) || ! is_int( $story['id'] ?? null ) || ! is_string( $story['text'] ?? null ) || ! array_key_exists( 'deleted_at', $story ) ) {
		log( 'error', 'BabbelApi', 'No valid story for an ID', array( 'story_id' => $story_id ) );
		return new \WP_Error( 'invalid_response', __( 'Invalid API response', 'zw-knabbel-wp' ) );
	}

	return array(
		'id'          => $story['id'],
		'text'        => $story['text'],
		'voice_id'    => is_int( $story['voice_id'] ?? null ) ? $story['voice_id'] : null,
		'is_breaking' => true === ( $story['is_breaking'] ?? false ),
		'status'      => is_string( $story['status'] ?? null ) ? $story['status'] : '',
		'metadata'    => is_array( $story['metadata'] ?? null ) ? $story['metadata'] : array(),
		'deleted'     => null !== $story['deleted_at'],
		'has_audio'   => is_string( $story['audio_file'] ?? null ) && '' !== $story['audio_file'],
	);
}

/**
 * Lists the voices an editor can assign a story to.
 *
 * Cached for a few minutes: every open radio text panel asks for them, and
 * they rarely change.
 *
 * @since 2.4.0
 * @return array<int, array{id: int, name: string}>|\WP_Error The voices by name, or WP_Error on failure.
 */
function babbel_list_voices(): array|\WP_Error {
	$cached = get_transient( 'knabbel_voices' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$list  = array();
	$limit = 100;
	for ( $offset = 0; ; $offset += $limit ) {
		$voices = babbel_list(
			'/voices',
			array(
				'sort'   => 'name',
				'limit'  => $limit,
				'offset' => $offset,
			)
		);
		if ( is_wp_error( $voices ) ) {
			return $voices;
		}
		foreach ( $voices as $voice ) {
			if ( is_int( $voice['id'] ?? null ) && is_string( $voice['name'] ?? null ) ) {
				$list[] = array(
					'id'   => $voice['id'],
					'name' => $voice['name'],
				);
			}
		}
		if ( count( $voices ) < $limit ) {
			break;
		}
	}

	set_transient( 'knabbel_voices', $list, 5 * MINUTE_IN_SECONDS );
	return $list;
}

/**
 * Returns the items of a Babbel list endpoint that match a query.
 *
 * @since 1.0.0
 * @since 2.2.0 Renamed from babbel_list_stories(), takes the path, and gives the HTTP status of an error answer as error data.
 * @param string                    $path  Path under the API base URL, such as '/stories'.
 * @param array<string, int|string> $query Query parameters, such as filters, sort and limit.
 * @return array<int, array<string, mixed>>|\WP_Error The items, or WP_Error on failure.
 */
function babbel_list( string $path, array $query ): array|\WP_Error {
	$credentials = babbel_get_credentials();

	if ( empty( $credentials['base_url'] ) ) {
		return new \WP_Error( 'missing_config', __( 'Babbel API base URL not configured', 'zw-knabbel-wp' ) );
	}

	// add_query_arg() does not encode values; an unencoded "+" in an offset decodes as a space.
	$endpoint = add_query_arg( rawurlencode_deep( $query ), $credentials['base_url'] . $path );

	$response = babbel_make_authenticated_request(
		$endpoint,
		array(
			'method'  => 'GET',
			'timeout' => 30,
		)
	);

	if ( is_wp_error( $response ) ) {
		log(
			'error',
			'BabbelApi',
			'Babbel API list request failed',
			array(
				'endpoint' => $path,
				'error'    => $response->get_error_message(),
			)
		);
		return $response;
	}

	$response_code = wp_remote_retrieve_response_code( $response );
	$body          = wp_remote_retrieve_body( $response );

	if ( 200 !== $response_code ) {
		log(
			'error',
			'BabbelApi',
			'Babbel API list HTTP error',
			array(
				'endpoint'      => $path,
				'response_code' => $response_code,
				'response_body' => substr( $body, 0, 500 ),
			)
		);
		return new \WP_Error( 'api_error', babbel_error_message( $response_code, $body ), array( 'status' => $response_code ) );
	}

	try {
		$decoded = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
	} catch ( \JsonException $e ) {
		log(
			'error',
			'BabbelApi',
			'Invalid JSON response from a Babbel list',
			array(
				'endpoint'   => $path,
				'json_error' => $e->getMessage(),
			)
		);
		return new \WP_Error( 'json_error', __( 'Invalid API response', 'zw-knabbel-wp' ), array( 'status' => $response_code ) );
	}

	// An item that is not an object makes the whole list unreliable, as a missing story could hide in it.
	if ( ! is_array( $decoded['data'] ?? null ) || ! array_all( $decoded['data'], static fn( mixed $item ): bool => is_array( $item ) ) ) {
		log( 'error', 'BabbelApi', 'Invalid list in Babbel API response', array( 'endpoint' => $path ) );
		return new \WP_Error( 'invalid_response', __( 'Invalid API response', 'zw-knabbel-wp' ), array( 'status' => $response_code ) );
	}

	return array_values( $decoded['data'] );
}

/**
 * Returns recent stories for few-shot examples.
 *
 * Retrieves active and expired stories sorted by last update (most recently
 * edited first), which are most likely to have been reviewed by editors.
 *
 * @since 0.3.0
 * @since 0.7.0 Replaced the `$limit` parameter with `$created_after` and added response validation.
 * @since 0.8.0 Encodes query values and reports Problem Details errors.
 * @param string $created_after Inclusive RFC 3339 creation cutoff.
 * @return array<int, array<string, mixed>>|\WP_Error Array of story objects or WP_Error on failure.
 */
function babbel_fetch_recent_stories( string $created_after ): array|\WP_Error {
	$stories = babbel_list(
		'/stories',
		array(
			'sort'                    => '-updated_at',
			'limit'                   => 100,
			'filter[status][ne]'      => 'draft',
			'filter[created_at][gte]' => $created_after,
		)
	);

	if ( ! is_wp_error( $stories ) ) {
		log(
			'info',
			'BabbelApi',
			'Fetched recent stories for few-shot examples',
			array( 'count' => count( $stories ) )
		);
	}

	return $stories;
}

/**
 * Returns the post IDs of the live stories of this site that can still air.
 *
 * @since 2.3.0
 * @return array<int, int> Post IDs; when a page fails, those found before it.
 */
function babbel_live_story_post_ids(): array {
	$post_ids = array();
	$limit    = 100;
	for ( $offset = 0; ; $offset += $limit ) {
		$stories = babbel_list(
			'/stories',
			array(
				'filter[external_id][null]' => 'false',
				'filter[end_date][gte]'     => wp_date( 'Y-m-d' ),
				'fields'                    => 'external_id,external_url',
				'sort'                      => 'id',
				'limit'                     => $limit,
				'offset'                    => $offset,
			)
		);
		if ( is_wp_error( $stories ) ) {
			// The next sweep reads the list again from the start.
			return $post_ids;
		}
		foreach ( $stories as $story ) {
			// Babbel cannot filter on the link, which tells this site's stories from those of other sites.
			$post_id = (int) ( $story['external_id'] ?? 0 );
			if ( ( $story['external_url'] ?? null ) === story_external_url( $post_id ) ) {
				$post_ids[] = $post_id;
			}
		}
		if ( count( $stories ) < $limit ) {
			return $post_ids;
		}
	}
}

/**
 * Finds the story with an external ID and link, also when it was deleted.
 *
 * @since 1.0.0
 * @since 2.2.0 Returns null when Babbel has no story with the external ID.
 * @param string $external_id  The external ID the story was created with.
 * @param string $external_url The link the story was created with.
 * @return array{story_id: string, deleted: bool}|null|\WP_Error The story ID and whether it is deleted, null when there is
 *                                                               no story, or WP_Error on failure.
 */
function babbel_find_story_by_external_id( string $external_id, string $external_url ): array|null|\WP_Error {
	$stories = babbel_list(
		'/stories',
		array(
			'filter[external_id]' => $external_id,
			'trashed'             => 'with',
		)
	);
	if ( is_wp_error( $stories ) ) {
		return $stories;
	}
	if ( array() === $stories ) {
		return null;
	}

	// The external ID is unique in Babbel, so there is at most one story.
	$story = $stories[0];
	if ( ! is_int( $story['id'] ?? null ) || ! array_key_exists( 'deleted_at', $story ) ) {
		log( 'error', 'BabbelApi', 'Invalid story for an external ID', array( 'post_id' => $external_id ) );
		return new \WP_Error( 'invalid_response', __( 'Invalid API response', 'zw-knabbel-wp' ) );
	}
	// A bare post ID is not unique across sites, but the link includes this site's address.
	if ( ( $story['external_url'] ?? null ) !== $external_url ) {
		$message = __( 'Babbel has a story with this post ID, but its link does not point to this post on this site.', 'zw-knabbel-wp' );
		return new \WP_Error( 'other_link', $message );
	}

	return array(
		'story_id' => (string) $story['id'],
		'deleted'  => null !== $story['deleted_at'],
	);
}

/**
 * Returns the latest delete audit event of a story.
 *
 * @since 2.2.0
 * @param string $story_id The Babbel story ID.
 * @return array{id: int, user_id: int|null}|null|\WP_Error The event ID and its user, null for a story without delete
 *                                                        events, or WP_Error on failure.
 */
function babbel_latest_delete_event( string $story_id ): array|null|\WP_Error {
	$events = babbel_list(
		'/audit-events',
		array(
			'filter[entity_type]' => 'story',
			'filter[entity_id]'   => $story_id,
			'filter[action]'      => 'delete',
			'sort'                => '-id',
			'limit'               => 1,
		)
	);
	if ( is_wp_error( $events ) ) {
		return $events;
	}
	if ( array() === $events ) {
		return null;
	}

	$event = $events[0];
	if ( ! is_int( $event['id'] ?? null ) || ! array_key_exists( 'user_id', $event ) || ! ( null === $event['user_id'] || is_int( $event['user_id'] ) ) ) {
		log( 'error', 'BabbelApi', 'Invalid delete event for a story', array( 'story_id' => $story_id ) );
		return new \WP_Error( 'invalid_response', __( 'Invalid API response', 'zw-knabbel-wp' ) );
	}

	return array(
		'id'      => $event['id'],
		'user_id' => $event['user_id'],
	);
}
