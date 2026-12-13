<?php
/**
 * REST route to read and replace the speech prompt.
 *
 * An outside job signs in with an application password, reads the prompt and
 * replaces it only when nobody changed it in the meantime.
 *
 * @package KnabbelWP
 * @since   2.4.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SPEECH_PROMPT_CAPABILITY = 'knabbel_manage_speech_prompt';

/**
 * Registers the speech prompt route.
 *
 * The prompt is stored as given, without the settings form sanitizer.
 *
 * @since 2.4.0
 */
function speech_prompt_register_routes(): void {
	// The prompt bot role has only its own capability; people who manage the radio news settings may too.
	$permission = static fn(): bool => current_user_can( SPEECH_PROMPT_CAPABILITY ) || current_user_can( CAP_MANAGE );

	register_rest_route(
		'knabbel/v1',
		'/speech-prompt',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => $permission,
				'callback'            => static function (): array {
					$prompt = (string) get_plugin_settings()['speech_prompt'];
					return array(
						'prompt' => $prompt,
						'sha256' => hash( 'sha256', $prompt ),
					);
				},
			),
			array(
				'methods'             => 'PUT',
				'permission_callback' => $permission,
				'args'                => array(
					'prompt'          => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 20000,
						// A prompt that trim() empties would silently switch generation back to the default prompt.
						'pattern'   => '[^\s\x00]',
					),
					'expected_sha256' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'callback'            => static function ( \WP_REST_Request $request ): array|\WP_Error {
					$settings = get_plugin_settings();
					$current  = hash( 'sha256', (string) $settings['speech_prompt'] );
					if ( ! hash_equals( $current, $request['expected_sha256'] ) ) {
						return new \WP_Error(
							'knabbel_speech_prompt_conflict',
							__( 'The speech prompt changed since it was read.', 'zw-knabbel-wp' ),
							array(
								'status' => 409,
								'sha256' => $current,
							)
						);
					}

					$settings['speech_prompt'] = $request['prompt'];
					$sha256                    = hash( 'sha256', $request['prompt'] );
					// False also means nothing changed, which is only fine when the prompt is the same.
					if ( ! update_option( 'knabbel_settings', $settings ) && $sha256 !== $current ) {
						$message = __( 'The speech prompt could not be saved.', 'zw-knabbel-wp' );
						return new \WP_Error( 'knabbel_speech_prompt_not_saved', $message, array( 'status' => 500 ) );
					}
					log(
						'info',
						'SpeechPrompt',
						'Speech prompt replaced through the REST API',
						array(
							'user_id' => get_current_user_id(),
							'sha256'  => $sha256,
						)
					);

					return array( 'sha256' => $sha256 );
				},
			),
		)
	);
}
