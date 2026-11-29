<?php
/**
 * End-to-end tests for the WordPress-to-Babbel synchronization flow.
 *
 * @package KnabbelWP
 */

declare(strict_types=1);

use KnabbelWP\StoryStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'Run this suite through WP-CLI.' );
}

/**
 * Runs stateful scenarios against isolated databases.
 */
final class Knabbel_E2E_Suite {
	private const BABBEL_BASE_URL         = 'http://babbel:8080/api/v1';
	private const STORY_HOOK              = 'knabbel_process_story';
	private const FEW_SHOT_HOOK           = 'knabbel_sync_few_shot_examples';
	private const ACTION_GROUP            = 'zw-knabbel-wp';
	private const SEND_TO_BABBEL_META_KEY = '_zw_knabbel_send_to_babbel';
	// Keep in sync with the AI Client MU plugin and editor-flow.spec.ts.
	private const GENERATED_TEXT = 'Deterministische E2E-radiospreektekst.';

	/**
	 * Cookies for the independent Babbel verification client.
	 *
	 * @var array<int, WP_Http_Cookie>
	 */
	private array $babbel_cookies = array();

	/**
	 * Number of assertions completed by the suite.
	 *
	 * @var int
	 */
	private int $assertion_count = 0;

	/**
	 * Number of scenarios completed successfully.
	 *
	 * @var int
	 */
	private int $case_count = 0;

	/**
	 * WordPress ID of the shared published fixture.
	 *
	 * @var int
	 */
	private int $published_post_id = 0;

	/**
	 * Babbel ID of the shared published fixture.
	 *
	 * @var string
	 */
	private string $published_story_id = '';

	/**
	 * Executes all scenarios in dependency order.
	 */
	public function run(): void {
		$this->run_case( 'E2E-001', 'recurring queue, credential snapshots and Babbel authentication', $this->test_queue_and_authentication( ... ) );
		$this->run_case( 'E2E-002', 'published post creates exactly one complete Babbel story', $this->test_published_story_creation( ... ) );
		$this->run_case( 'E2E-003', 'edits synchronize and recover from an authentication failure', $this->test_update_and_error_recovery( ... ) );
		$this->run_case( 'E2E-004', 'checkbox disable soft-deletes and re-enable restores', $this->test_checkbox_delete_and_restore( ... ) );
		$this->run_case( 'E2E-005', 'scheduled post dates update when scheduled, retried and published', $this->test_scheduled_story_lifecycle( ... ) );
		$this->run_case( 'E2E-006', 'unscheduling cancels pending processing without creating a story', $this->test_pending_schedule_cancellation( ... ) );
		$this->run_case( 'E2E-007', 'untrash keeps the story deleted and scheduling restores it with the new window', $this->test_trash_and_restore( ... ) );
		$this->run_case( 'E2E-008', 'AI provider failure retries without creating a Babbel story', $this->test_ai_failure( ... ) );
		$this->run_case( 'E2E-009', 'Babbel create failure is visible and preserves diagnostics safely', $this->test_babbel_create_failure( ... ) );
		$this->run_case( 'E2E-010', 'few-shot queue learns editor changes', $this->test_few_shot_sync( ... ) );
		$this->run_case( 'E2E-011', 'enabling existing published and future posts schedules one story', $this->test_enable_existing_posts( ... ) );
		$this->run_case( 'E2E-012', 'checkbox and trash cancel pending work', $this->test_pending_work_cancellation( ... ) );
		$this->run_case( 'E2E-013', 'a sent story follows a reschedule and is deleted when the post goes offline', $this->test_sent_story_unscheduling( ... ) );
		$this->run_case( 'E2E-014', 'meta deletion and rapid toggles preserve lifecycle invariants', $this->test_meta_deletion_and_rapid_toggles( ... ) );
		$this->run_case( 'E2E-015', 'processing state blocks rescheduling and follows edits during in-flight work', $this->test_in_flight_state_guards( ... ) );
		$this->run_case( 'E2E-016', 'untrash honors a disabled checkbox', $this->test_untrash_with_checkbox_disabled( ... ) );
		$this->run_case( 'E2E-017', 'delete and restore failures remain retryable', $this->test_delete_and_restore_failures( ... ) );
		$this->run_case( 'E2E-018', 'stored Unix timestamps retain their meaning after serialization', $this->test_stored_datetime_formatting( ... ) );
		$this->run_case( 'E2E-019', 'a story deleted in Babbel tells the editor what to do on update', $this->test_story_deleted_in_babbel( ... ) );
		$this->run_case( 'E2E-021', 'a create whose answer was lost is taken over, unless it was deleted in Babbel', $this->test_lost_create_answer( ... ) );
		$this->run_case( 'E2E-022', 'the sync warning REST field is only in the edit context', $this->test_sync_warning_rest_field( ... ) );
		$this->run_case( 'E2E-023', 'a REST save that changes Radio News calls Babbel once', $this->test_rest_save_syncs_once( ... ) );
		$this->run_case( 'E2E-024', 'writing or clearing the story state keeps a state written meanwhile', $this->test_state_delete_keeps_newer_state( ... ) );
		$this->run_case( 'E2E-025', 'a failed create leaves no error once the post should have no story', $this->test_create_error_cleared_offline( ... ) );
		$this->run_case( 'E2E-020', 'deactivation clears sessions, caches and scheduled actions', $this->test_deactivation_cleanup( ... ) );

		WP_CLI::success( sprintf( '%d E2E scenarios passed with %d assertions.', $this->case_count, $this->assertion_count ) );
	}

	/**
	 * Runs one named case with useful failure context.
	 *
	 * @param string   $id       Stable scenario ID.
	 * @param string   $title    Scenario title.
	 * @param callable $callback Scenario callback.
	 */
	private function run_case( string $id, string $title, callable $callback ): void {
		WP_CLI::log( sprintf( '[%s] %s', $id, $title ) );

		try {
			$callback();
			++$this->case_count;
			WP_CLI::log( sprintf( '[%s] PASS', $id ) );
		} catch ( Throwable $throwable ) {
			WP_CLI::error( sprintf( '[%s] FAIL: %s', $id, $throwable->getMessage() ) );
		}
	}

	/**
	 * Sets deterministic credentials and story defaults.
	 *
	 * @param string $password Babbel password.
	 */
	private function configure_plugin( string $password = 'admin' ): void {
		$settings = get_option( 'knabbel_settings', array() );

		$settings = array_merge(
			$settings,
			array(
				'api_base_url'      => self::BABBEL_BASE_URL,
				'api_username'      => 'admin',
				'api_password'      => $password,
				'ai_model'          => 'openai/gpt-4.1',
				'start_days_offset' => 1,
				'end_days_offset'   => 2,
				'default_status'    => 'draft',
				'weekday_sunday'    => 1,
				'weekday_monday'    => 1,
				'weekday_tuesday'   => 1,
				'weekday_wednesday' => 1,
				'weekday_thursday'  => 1,
				'weekday_friday'    => 1,
				'weekday_saturday'  => 1,
			)
		);

		update_option( 'knabbel_settings', $settings );
	}

	/**
	 * Verifies queue uniqueness and authentication.
	 */
	private function test_queue_and_authentication(): void {
		KnabbelWP\few_shot_schedule_sync();
		$this->assert_same(
			1,
			$this->action_count( self::FEW_SHOT_HOOK, ActionScheduler_Store::STATUS_PENDING ),
			'The recurring few-shot action must be unique.'
		);

		$this->configure_plugin();
		$result = KnabbelWP\babbel_test_connection();
		$this->assert_same( true, $result['success'], 'Valid Babbel credentials must connect.' );
		$this->assert_same( true, str_contains( $result['message'], 'admin' ), 'Connection result must identify the authenticated user.' );

		$this->assert_same( true, ! empty( get_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT )['cookies'] ), 'Successful login must cache session cookies.' );
		$this->assert_session_credential_snapshots();

		$invalid_cookie = new WP_Http_Cookie(
			array(
				'name'   => 'babbel_session',
				'value'  => 'invalid-e2e-session',
				'path'   => '/',
				'domain' => 'babbel',
			)
		);

		$session            = get_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT );
		$session['cookies'] = array( $invalid_cookie );
		set_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT, $session, MINUTE_IN_SECONDS );

		$result = KnabbelWP\babbel_test_connection();
		$this->assert_same( true, $result['success'], 'A 401 response must clear the cache, authenticate again and retry once.' );
		$this->assert_same(
			true,
			'invalid-e2e-session' !== ( get_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT )['cookies'][0]->value ?? null ),
			'The invalid session cookie must be replaced.'
		);
		$this->assert_rate_limited_login_retry();
	}

	/**
	 * Verifies that authentication reads and caches against one credential snapshot.
	 */
	private function assert_session_credential_snapshots(): void {
		$settings                         = get_option( 'knabbel_settings', array() );
		$changed_settings                 = $settings;
		$changed_settings['api_username'] = 'changeduser';
		KnabbelWP\babbel_clear_session_cache();

		$settings_reads  = 0;
		$settings_filter = static function () use ( &$settings_reads, $settings, $changed_settings ): array {
			return 0 === $settings_reads++ ? $settings : $changed_settings;
		};

		add_filter( 'option_knabbel_settings', $settings_filter );
		try {
			$cookies = KnabbelWP\babbel_get_session_cookies();
		} finally {
			remove_filter( 'option_knabbel_settings', $settings_filter );
		}

		$this->assert_same( true, is_array( $cookies ), 'Authentication with the captured credential snapshot must succeed.' );
		$this->assert_same( 1, $settings_reads, 'Authentication must read configured credentials exactly once.' );
		$this->assert_same(
			$cookies[0]->value ?? null,
			KnabbelWP\babbel_get_session_cookies()[0]->value ?? null,
			'The session must be cached for the captured credentials.'
		);

		// Filters bypass the settings hook, so only the fingerprint can reject the session.
		foreach ( array( 'api_username', 'api_password' ) as $field ) {
			$changed_filter = static fn ( array $value ): array => array_merge( $value, array( $field => 'e2e-changed' ) );
			add_filter( 'option_knabbel_settings', $changed_filter );
			try {
				$changed_cookies = KnabbelWP\babbel_get_session_cookies();
			} finally {
				remove_filter( 'option_knabbel_settings', $changed_filter );
			}

			$this->assert_same( true, is_wp_error( $changed_cookies ), 'A session must never be reused when ' . $field . ' changes.' );
		}

		$this->assert_same(
			$cookies[0]->value ?? null,
			KnabbelWP\babbel_get_session_cookies()[0]->value ?? null,
			'A rejected login must keep the valid session.'
		);
	}

	/**
	 * Asserts that only a rate-limited login is retried, once, after the wait Babbel asks for.
	 */
	private function assert_rate_limited_login_retry(): void {
		$response = static fn( int $code, string $detail, string $retry_after = '' ): array => array(
			'headers'  => array( 'retry-after' => $retry_after ),
			'body'     => wp_json_encode( array( 'detail' => $detail ) ),
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);

		list( $result, $logins, $seconds ) = $this->connect_with_login_responses( array( $response( 429, 'Too many login attempts', '2' ) ) );
		$this->assert_same( array( true, 2 ), array( $result['success'], $logins ), 'A rate-limited login must succeed on its retry.' );
		$this->assert_same( true, $seconds >= 2 && $seconds < 5, 'A rate-limited login must wait as long as Babbel asks.' );

		// A third login would reach Babbel and succeed.
		list( $result, $logins, $seconds ) = $this->connect_with_login_responses(
			array( $response( 429, 'Too many login attempts', '30' ), $response( 429, 'Too many login attempts', '30' ) )
		);
		$this->assert_same(
			array( 'Login failed: API error: HTTP 429 - Too many login attempts', 2 ),
			array( $result['message'], $logins ),
			'A login that stays rate limited must fail after one retry.'
		);
		$this->assert_same( true, $seconds < 6, 'A rate-limited login must wait at most 5 seconds.' );

		list( $result, $logins ) = $this->connect_with_login_responses( array( $response( 401, 'Invalid username or password' ) ) );
		$this->assert_same( array( false, 1 ), array( $result['success'], $logins ), 'A rejected login must not be retried.' );
	}

	/**
	 * Tests the Babbel connection with a fresh login whose first responses are replaced.
	 *
	 * @param array<int, array<string, mixed>> $responses Responses for the first login attempts; later attempts reach Babbel.
	 * @return array{0: array{success: bool, message: string}, 1: int, 2: float} Connection result, login attempts and seconds taken.
	 */
	private function connect_with_login_responses( array $responses ): array {
		KnabbelWP\babbel_clear_session_cache();
		$logins  = 0;
		$filter  = static function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$logins, $responses ): false|array|WP_Error {
			return self::BABBEL_BASE_URL . '/sessions' === $url ? $responses[ $logins++ ] ?? $pre : $pre;
		};
		$started = microtime( true );
		add_filter( 'pre_http_request', $filter, 5, 3 );
		try {
			$result = KnabbelWP\babbel_test_connection();
		} finally {
			remove_filter( 'pre_http_request', $filter, 5 );
		}

		return array( $result, $logins, microtime( true ) - $started );
	}

	/**
	 * Verifies the complete publish flow.
	 */
	private function test_published_story_creation(): void {
		$title                   = 'E2E gepubliceerd – één';
		$content                 = 'Dit artikel bevat voldoende woorden om de volledige publicatieketen betrouwbaar te testen.';
		$accepted_example_input  = 'Direct geaccepteerd voorbeeldartikel voor de native AI Client-gespreksgeschiedenis.';
		$accepted_example_output = 'Direct geaccepteerde radiospreektekst.';
		$example_input           = 'Voorbeeldartikel voor de native AI Client-gespreksgeschiedenis.';
		$example_output          = 'Voorbeeld van gecorrigeerde radiospreektekst.';
		$post_id                 = $this->create_enabled_draft( $title, $content );

		update_option(
			'knabbel_few_shot_examples',
			array(
				array(
					'post_id'             => $post_id,
					'input'               => 'Dit huidige artikel mag nooit zijn eigen voorbeeld worden.',
					'output'              => 'Deze uitvoer moet buiten de AI-aanvraag blijven.',
					'edit_score'          => 0.0,
					'original_word_count' => 7,
					'output_word_count'   => 7,
					'sentence_count'      => 1,
					'provenance'          => 'accepted',
				),
				array(
					'post_id'             => $post_id + 1001,
					'input'               => $accepted_example_input,
					'output'              => $accepted_example_output,
					'edit_score'          => 0.0,
					'original_word_count' => 5,
					'output_word_count'   => 4,
					'sentence_count'      => 1,
					'provenance'          => 'accepted',
				),
				array(
					'post_id'             => $post_id + 1000,
					'input'               => $example_input,
					'output'              => $example_output,
					'edit_score'          => 25.0,
					'original_word_count' => 6,
					'output_word_count'   => 5,
					'sentence_count'      => 1,
					'provenance'          => 'edited',
				),
			),
			false
		);

		$this->assert_same( 0, $this->story_action_count( $post_id ), 'Enabling a draft must not schedule processing.' );

		$dates_before = KnabbelWP\calculate_story_dates( 'now' );
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		$this->assert_story_status( $post_id, StoryStatus::Scheduled, 'Publishing must mark the story scheduled.' );

		$this->update_post( $post_id, array( 'post_title' => $title ) );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'Repeated saves must not duplicate the pending action.' );

		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
		$dates_after = KnabbelWP\calculate_story_dates( 'now' );
		$state       = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'The worker must mark a created story sent.' );
		$this->assert_same( self::GENERATED_TEXT, $state['generated_speech_text'] ?? null, 'The generated speech text must be persisted.' );
		$ai_request = get_option( 'knabbel_e2e_ai_last_request', array() );
		$this->assert_same( true, is_array( $ai_request ), 'The native AI provider request must be observable.' );
		$this->assert_same( 2000, $ai_request['max_output_tokens'] ?? null, 'The native AI request must retain the output token limit.' );
		$this->assert_same(
			true,
			str_contains( (string) ( $ai_request['instructions'] ?? '' ), 'Het is ' . wp_date( 'Y' ) . '.' ),
			'The default prompt must state the current year.'
		);
		$this->assert_same( false, array_key_exists( 'temperature', $ai_request ), 'The native AI request must omit optional temperature.' );
		$this->assert_same( 'gpt-4.1', $ai_request['model'] ?? null, 'The native AI request must use the configured model preference.' );
		$request_messages = $ai_request['input'] ?? array();
		$this->assert_same( true, is_array( $request_messages ), 'The native AI request input must contain structured messages.' );
		$this->assert_same( 'user', $request_messages[0]['role'] ?? null, 'The accepted example must start with a user message.' );
		$this->assert_same(
			sprintf( KnabbelWP\AI_EXAMPLE_PROMPT, 'VOORBEELD DAT DE REDACTIE DIRECT HEEFT GEACCEPTEERD' )
				. "\n\n" . sprintf( KnabbelWP\AI_ARTICLE_PROMPT, $accepted_example_input ),
			$request_messages[0]['content'][0]['text'] ?? null,
			'The accepted example label must precede its input.'
		);
		$this->assert_same( 'assistant', $request_messages[1]['role'] ?? null, 'The accepted example output must follow as an assistant message.' );
		$this->assert_same(
			$accepted_example_output,
			$request_messages[1]['content'][0]['text'] ?? null,
			'The accepted example output must immediately follow its input.'
		);
		$this->assert_same( 'user', $request_messages[2]['role'] ?? null, 'The edited example must start with a user message.' );
		$this->assert_same(
			sprintf( KnabbelWP\AI_EXAMPLE_PROMPT, 'VOORBEELD DAT DE REDACTIE HEEFT AANGEPAST' )
				. "\n\n" . sprintf( KnabbelWP\AI_ARTICLE_PROMPT, $example_input ),
			$request_messages[2]['content'][0]['text'] ?? null,
			'The edited example label must precede its input.'
		);
		$this->assert_same( 'assistant', $request_messages[3]['role'] ?? null, 'The edited example output must follow as an assistant message.' );
		$this->assert_same(
			$example_output,
			$request_messages[3]['content'][0]['text'] ?? null,
			'The edited example output must immediately follow its input.'
		);
		$request_input = (string) wp_json_encode( $request_messages );
		$this->assert_same( true, str_contains( $request_input, $example_input ), 'The native AI request must include the few-shot user example.' );
		$this->assert_same( true, str_contains( $request_input, $example_output ), 'The native AI request must include the few-shot model example.' );
		$this->assert_same(
			true,
			! str_contains( $request_input, 'Dit huidige artikel mag nooit zijn eigen voorbeeld worden.' ),
			'The native AI request must exclude the current WordPress post from few-shot examples.'
		);
		$this->assert_same(
			true,
			! str_contains( $request_input, 'Deze uitvoer moet buiten de AI-aanvraag blijven.' ),
			'The native AI request must exclude the current WordPress post output from few-shot examples.'
		);

		$settings = get_option( 'knabbel_settings' );
		// Without a model preference the AI Client picks the model, and the record must name that one.
		update_option(
			'knabbel_settings',
			array_merge(
				$settings,
				array(
					'speech_prompt' => 'Eigen prompt, het is {year}.',
					'ai_model'      => '',
				)
			)
		);
		$custom_generation = KnabbelWP\ai_generate_content( 'Een kort artikel.', 0 );
		update_option( 'knabbel_settings', $settings );
		$custom_request = get_option( 'knabbel_e2e_ai_last_request', array() );
		$this->assert_same(
			'Eigen prompt, het is ' . wp_date( 'Y' ) . '.',
			$custom_request['instructions'] ?? null,
			'A custom prompt must get the current year for {year}.'
		);
		$this->assert_same(
			array( 'custom', $custom_request['instructions'] ?? null, 'openai/' . ( $custom_request['model'] ?? '' ) ),
			array(
				$custom_generation['generation']['prompt_source'] ?? null,
				$custom_generation['generation']['prompt'] ?? null,
				$custom_generation['generation']['model'] ?? null,
			),
			'The generation record must name a custom prompt as sent, after the {year} replacement, and the model that answered.'
		);
		$this->assert_generation_article_limit();
		delete_option( 'knabbel_few_shot_examples' );

		$story = $this->get_babbel_story( (string) $state['story_id'] );
		$this->assert_same( $title, $story['title'] ?? null, 'Babbel must receive the raw WordPress title.' );
		$this->assert_same( self::GENERATED_TEXT, $story['text'] ?? null, 'Babbel must receive the generated speech text.' );
		$this->assert_story_dates_in_window( $story, $dates_before, $dates_after, 'Published story dates must be based on the processing date.' );
		$this->assert_same( 127, $story['weekdays'] ?? null, 'All configured weekdays must produce bitmask 127.' );
		$this->assert_same( 'draft', $story['status'] ?? null, 'Babbel must receive the configured default status.' );
		$this->assert_same( $post_id, (int) ( $story['metadata']['wordpress_id'] ?? 0 ), 'Babbel metadata must link to the WordPress post.' );
		$this->assert_same(
			self::GENERATED_TEXT,
			$story['metadata']['original_speech_text'] ?? null,
			'Babbel metadata must retain the original generated text.'
		);
		$generation   = (array) ( $story['metadata']['generation'] ?? array() );
		$generated_at = DateTimeImmutable::createFromFormat( DATE_ATOM, (string) ( $generation['generated_at'] ?? '' ) );
		$this->assert_same(
			true,
			false !== $generated_at && '+00:00' === $generated_at->format( 'P' ) && abs( time() - $generated_at->getTimestamp() ) < 300,
			'The generation time must be a recent UTC ISO 8601 time.'
		);
		unset( $generation['generated_at'] );
		ksort( $generation ); // Babbel returns metadata keys in its own order.
		$this->assert_same(
			array(
				'article'       => $content,
				'examples'      => array(
					array(
						'post_id'    => $post_id + 1001,
						'provenance' => 'accepted',
					),
					array(
						'post_id'    => $post_id + 1000,
						'provenance' => 'edited',
					),
				),
				'model'         => 'openai/gpt-4.1',
				'prompt'        => $ai_request['instructions'] ?? null,
				'prompt_source' => 'default',
				'version'       => 1,
			),
			$generation,
			'The generation record must hold the prompt and article the provider received and its examples in order.'
		);
		$this->assert_same(
			sprintf( KnabbelWP\AI_ARTICLE_PROMPT, $content ),
			end( $request_messages )['content'][0]['text'] ?? null,
			'The provider must receive the recorded article.'
		);
		$this->assert_same( (string) $post_id, $story['external_id'] ?? null, 'Babbel must receive the post ID as external ID.' );
		$this->assert_same(
			get_option( 'siteurl' ) . '/wp-admin/post.php?post=' . $post_id . '&action=edit',
			$story['external_url'] ?? null,
			'Babbel must receive the edit link, also from a worker without a user.'
		);

		KnabbelWP\process_story_async( $post_id );
		$this->assert_same( 1, $this->count_babbel_stories_by_title( $title ), 'Re-running the worker must not create a duplicate story.' );

		$this->published_post_id  = $post_id;
		$this->published_story_id = (string) $state['story_id'];
	}

	/**
	 * Verifies that the generation record leaves out only an article above the size limit.
	 */
	private function assert_generation_article_limit(): void {
		$at_limit = KnabbelWP\ai_generate_content( str_repeat( 'a', KnabbelWP\AI_GENERATION_ARTICLE_MAX_BYTES ), 0 );
		$this->assert_same(
			KnabbelWP\AI_GENERATION_ARTICLE_MAX_BYTES,
			strlen( $at_limit['generation']['article'] ?? '' ),
			'An article at the size limit must stay in the generation record.'
		);

		$above_limit = KnabbelWP\ai_generate_content( str_repeat( 'a', KnabbelWP\AI_GENERATION_ARTICLE_MAX_BYTES + 1 ), 0 );
		$this->assert_same(
			array( self::GENERATED_TEXT, false ),
			array( $above_limit['text'] ?? null, isset( $above_limit['generation']['article'] ) ),
			'An article above the size limit must be left out of the record without failing the generation.'
		);
	}

	/**
	 * Verifies updates and authentication recovery.
	 */
	private function test_update_and_error_recovery(): void {
		$original_story = $this->get_babbel_story( $this->published_story_id );
		$edited_text    = 'Dit is de door de redactie aangepaste Babbel-speechtekst die behouden moet blijven.';
		$this->babbel_request(
			'PUT',
			'/stories/' . $this->published_story_id,
			array(
				'text'   => $edited_text,
				'status' => $original_story['status'] ?? 'draft',
			)
		);

		$new_content = 'De inhoud verandert, maar bestaand Babbel-speechmateriaal blijft bewust en aantoonbaar ongewijzigd.';
		$this->update_post( $this->published_post_id, array( 'post_content' => $new_content ) );
		$story = $this->get_babbel_story( $this->published_story_id );
		$this->assert_same( $edited_text, $story['text'] ?? null, 'Content-only edits must not overwrite edited Babbel speech text.' );

		$this->update_post( $this->published_post_id, array( 'post_title' => 'E2E titel gesynchroniseerd' ) );
		$story = $this->get_babbel_story( $this->published_story_id );
		$this->assert_same( 'E2E titel gesynchroniseerd', $story['title'] ?? null, 'Title edits must synchronize immediately.' );

		$this->configure_plugin( 'definitely-wrong-password' );
		$this->update_post( $this->published_post_id, array( 'post_title' => 'E2E titel tijdens fout' ) );
		$this->assert_sync_failure_preserved(
			$this->published_post_id,
			$this->published_story_id,
			StoryStatus::Sent,
			'update',
			'API connection failed: Login failed: API error: HTTP 401 - Invalid username or password'
		);
		// A sync without a save makes no HTTP call and keeps the update error.
		$babbel_calls = 0;
		$count_calls  = static function ( false|array|WP_Error $pre ) use ( &$babbel_calls ): false|array|WP_Error {
			++$babbel_calls;
			return $pre;
		};
		add_filter( 'pre_http_request', $count_calls );
		try {
			KnabbelWP\sync_story_state( $this->published_post_id );
		} finally {
			remove_filter( 'pre_http_request', $count_calls );
		}
		$this->assert_same( 0, $babbel_calls, 'A sync without a save must not call Babbel.' );
		$this->assert_sync_failure_preserved( $this->published_post_id, $this->published_story_id, StoryStatus::Sent, 'update' );
		$connection = KnabbelWP\babbel_test_connection();
		$this->assert_same( false, $connection['success'], 'Connection test must fail with wrong credentials.' );
		$this->assert_same(
			'Login failed: API error: HTTP 401 - Invalid username or password',
			$connection['message'],
			'Connection test must report the login problem once.'
		);
		$story = $this->get_babbel_story( $this->published_story_id );
		$this->assert_same( 'E2E titel gesynchroniseerd', $story['title'] ?? null, 'Failed update must leave remote data unchanged.' );

		$recent_errors = get_option( 'knabbel_recent_errors', array() );
		$this->assert_same( true, ! empty( $recent_errors ), 'A synchronization failure must be visible in recent errors.' );
		$error_json = wp_json_encode( $recent_errors );
		$this->assert_same( true, is_string( $error_json ), 'Persistent diagnostics must be JSON-encodable.' );
		$this->assert_same(
			true,
			is_string( $error_json ) && ! str_contains( $error_json, 'definitely-wrong-password' ),
			'Persistent diagnostics must never contain the Babbel password.'
		);

		$this->configure_plugin();
		// Other offsets stand in for a retry on a later day: the retry resends the failed title, not a new window.
		$settings = get_option( 'knabbel_settings' );
		update_option(
			'knabbel_settings',
			array_merge(
				$settings,
				array(
					'start_days_offset' => 5,
					'end_days_offset'   => 6,
				)
			)
		);
		$this->update_post( $this->published_post_id, array( 'post_title' => 'E2E titel hersteld' ) );
		update_option( 'knabbel_settings', $settings );
		$this->assert_story_window( $this->published_story_id, 'now', 'Retrying a failed title edit must keep the window.' );
		$state = KnabbelWP\get_story_state( $this->published_post_id );
		$this->assert_same( true, ! isset( $state['last_sync_error'] ), 'A successful retry must clear the previous sync error.' );
		$story = $this->get_babbel_story( $this->published_story_id );
		$this->assert_same( 'E2E titel hersteld', $story['title'] ?? null, 'Remote title must synchronize after credential recovery.' );
	}

	/**
	 * Verifies checkbox-driven deletion and restoration.
	 */
	private function test_checkbox_delete_and_restore(): void {
		update_post_meta( $this->published_post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_story_status( $this->published_post_id, StoryStatus::Deleted, 'Disabling the checkbox must mark the story deleted.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $this->published_story_id );

		$this->update_post( $this->published_post_id, array( 'post_title' => 'E2E titel na verwijderen' ) );
		update_post_meta( $this->published_post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$state = KnabbelWP\get_story_state( $this->published_post_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'Re-enabling must restore the story.' );
		$this->assert_same( $this->published_story_id, (string) ( $state['story_id'] ?? '' ), 'Restore must reuse the original story ID.' );
		$story = $this->get_babbel_story( $this->published_story_id );
		$this->assert_same( 'E2E titel na verwijderen', $story['title'] ?? null, 'Restore must synchronize the current title.' );
	}

	/**
	 * Verifies scheduled-story date changes.
	 */
	private function test_scheduled_story_lifecycle(): void {
		$post_id = $this->create_enabled_draft( 'E2E gepland', 'Een gepland artikel doorloopt dezelfde betrouwbare asynchrone integratieketen.' );

		$first_date = $this->future_post_date( 10 );
		$this->schedule_post( $post_id, $first_date );
		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );

		$state    = KnabbelWP\get_story_state( $post_id );
		$story_id = (string) ( $state['story_id'] ?? '' );
		$story    = $this->get_babbel_story( $story_id );
		$dates    = KnabbelWP\calculate_story_dates( $first_date );
		$this->assert_same( $dates['start_date'], $this->date_only( $story['start_date'] ?? '' ), 'Scheduled start date must use post_date.' );
		$this->assert_same( $dates['end_date'], $this->date_only( $story['end_date'] ?? '' ), 'Scheduled end date must use post_date.' );

		$second_date = $this->future_post_date( 12 );
		$this->update_post(
			$post_id,
			array(
				'post_title'    => 'E2E opnieuw gepland',
				'post_date'     => $second_date,
				'post_date_gmt' => get_gmt_from_date( $second_date ),
			)
		);
		$story = $this->get_babbel_story( $story_id );
		$dates = KnabbelWP\calculate_story_dates( $second_date );
		$this->assert_same( 'E2E opnieuw gepland', $story['title'] ?? null, 'Rescheduling must synchronize the title.' );
		$this->assert_same( $dates['start_date'], $this->date_only( $story['start_date'] ?? '' ), 'Rescheduling must recalculate story dates.' );

		$this->configure_plugin( 'wrong-reschedule-password' );
		$third_date = $this->future_post_date( 14 );
		$this->schedule_post( $post_id, $third_date );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'update' );
		$this->assert_story_window( $story_id, $second_date, 'A failed reschedule must leave the remote window unchanged.' );
		$this->configure_plugin();
		$this->update_post( $post_id, array( 'post_title' => 'E2E titel na mislukte planning' ) );
		$this->assert_story_window( $story_id, $third_date, 'A title edit after a failed reschedule must also send the new window.' );

		$dates_before = KnabbelWP\calculate_story_dates( 'now' );
		$this->update_post(
			$post_id,
			array(
				'post_status'   => 'publish',
				'post_date'     => current_time( 'mysql' ),
				'post_date_gmt' => current_time( 'mysql', true ),
			)
		);
		$story       = $this->get_babbel_story( $story_id );
		$dates_after = KnabbelWP\calculate_story_dates( 'now' );
		$this->assert_story_dates_in_window( $story, $dates_before, $dates_after, 'Publishing a scheduled post must recalculate from the processing date.' );
	}

	/**
	 * Verifies cancellation after reverting to draft.
	 */
	private function test_pending_schedule_cancellation(): void {
		$title   = 'E2E planning geannuleerd';
		$post_id = $this->create_enabled_draft( $title, 'Deze geplande verwerking wordt geannuleerd voordat een externe story ontstaat.' );
		$this->schedule_post( $post_id, $this->future_post_date( 15 ) );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'Future post must have one pending action before cancellation.' );

		$this->update_post( $post_id, array( 'post_status' => 'draft' ) );
		$this->assert_same( 0, $this->story_action_count( $post_id ), 'Returning to draft must cancel pending work.' );
		$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), 'Cancellation before processing must clear local story state.' );
		$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), 'Canceled work must never create a Babbel story.' );
	}

	/**
	 * Verifies trash and untrash synchronization.
	 */
	private function test_trash_and_restore(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E prullenbak', 'Een gepubliceerd artikel wordt verwijderd en daarna veilig teruggezet.' );
		$this->assert_story_status( $post_id, StoryStatus::Sent, 'Published fixture must reach sent state.' );

		wp_trash_post( $post_id );
		$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Trashing must mark the remote story deleted.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );

		wp_untrash_post( $post_id );
		$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Untrash returns a draft, so the story must stay deleted.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );

		$date = $this->future_post_date( 10 );
		$this->schedule_post( $post_id, $date );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'Scheduling the untrashed post must restore the remote story.' );
		$this->assert_same( $story_id, (string) ( $state['story_id'] ?? '' ), 'Restore must retain the story ID.' );
		$this->assert_story_window( $story_id, $date, 'A restored story must get the window of the new date.' );

		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$date = $this->future_post_date( 12 );
		$this->schedule_post( $post_id, $date );
		// An end date before the start date, which Babbel rejects.
		$settings = get_option( 'knabbel_settings' );
		update_option( 'knabbel_settings', array_merge( $settings, array( 'end_days_offset' => 0 ) ) );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		update_option( 'knabbel_settings', $settings );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Deleted, 'restore' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
		$this->update_post( $post_id, array() );
		$this->assert_story_window( $story_id, $date, 'A save after a rejected restore must restore the story with the new window.' );
	}

	/**
	 * Verifies retry behavior without remote side effects.
	 */
	private function test_ai_failure(): void {
		$title = 'E2E AI-providerfout';
		update_option( 'knabbel_e2e_ai_call_count', 0, false );
		$post_id = $this->create_enabled_draft( $title . ' niet beschikbaar', 'Zonder werkende AI-instelling helpt opnieuw opslaan niet.' );
		add_filter( 'wp_supports_ai', '__return_false' );
		try {
			$this->publish_and_process( $post_id );
		} finally {
			remove_filter( 'wp_supports_ai', '__return_false' );
		}
		$this->assert_story_status( $post_id, StoryStatus::Error, 'Unsupported text generation must mark processing as error.' );
		$this->assert_same( 0, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), 'Unsupported text generation must not call the provider.' );
		$error = KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same(
			'Speech text generation is not available. Ask an administrator to check the AI settings.',
			$error['message'] ?? null,
			'Unsupported text generation must tell the editor that it is not available, not that it failed.'
		);
		$this->assert_same( false, $error['retry'] ?? null, 'Without a working AI setup, saving again cannot fix it.' );

		// Failed support checks (a short outage) are retried; only when all of them fail is it "not available".
		// Each attempt runs the filter for its support check and, if supported, for its request.
		$post_id = $this->create_enabled_draft( $title . ' even weg', 'Een korte storing bij de support-check moet opnieuw geprobeerd worden.' );
		$checks  = 0;
		$block   = static function ( bool $prevent ) use ( &$checks ): bool {
			return ++$checks <= 2 ? true : $prevent;
		};
		update_option( 'knabbel_e2e_ai_mode', 'success', false );
		add_filter( 'wp_ai_client_prevent_prompt', $block );
		try {
			$this->publish_and_process( $post_id );
		} finally {
			remove_filter( 'wp_ai_client_prevent_prompt', $block );
		}
		$this->assert_story_status( $post_id, StoryStatus::Sent, 'Two failed support checks must be retried.' );
		$this->assert_same( 1, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), 'The retry after failed support checks must call the provider once.' );
		$this->assert_same( 4, $checks, 'Two blocked checks, then one check and one request.' );

		// One support check passed, so the error is a failed request, even if the checks before and after it fail.
		$post_id = $this->create_enabled_draft( $title . ' eerst mislukt', 'Een mislukte aanvraag gevolgd door een storing is geen ontbrekende instelling.' );
		$checks  = 0;
		$block   = static function ( bool $prevent ) use ( &$checks ): bool {
			$call = ++$checks;
			return 1 === $call || $call >= 4 ? true : $prevent;
		};
		update_option( 'knabbel_e2e_ai_mode', 'error', false );
		update_option( 'knabbel_e2e_ai_call_count', 0, false );
		add_filter( 'wp_ai_client_prevent_prompt', $block );
		try {
			$this->publish_and_process( $post_id );
		} finally {
			remove_filter( 'wp_ai_client_prevent_prompt', $block );
		}
		$this->assert_same( 1, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), 'Only the second attempt may reach the provider.' );
		$this->assert_same( 4, $checks, 'A blocked check, a check and a failed request, then a blocked check.' );
		$this->assert_same(
			'Could not generate speech text',
			KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) )['message'] ?? null,
			'A failed request followed by failed support checks must not say "not available".'
		);

		update_option( 'knabbel_e2e_ai_mode', 'error', false );
		update_option( 'knabbel_e2e_ai_call_count', 0, false );

		$post_id = $this->create_enabled_draft( $title, 'De AI-provider faalt deterministisch zodat foutafhandeling en retries aantoonbaar blijven.' );
		$this->publish_and_process( $post_id );

		$this->assert_story_status( $post_id, StoryStatus::Error, 'AI provider exhaustion must mark processing as error.' );
		$this->assert_same( 3, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), 'The AI provider must be attempted exactly three times.' );
		$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), 'AI provider failure must not create a Babbel story.' );
		$error = KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same( 'create', $error['operation'] ?? null, 'AI provider failure must identify the operation.' );
		$this->assert_same( 'Could not generate speech text', $error['message'] ?? null, 'The sync error must carry the AI failure message.' );
		$this->assert_same( true, $error['retry'] ?? null, 'Saving again can fix a failed AI request.' );
		$this->assert_same( 'Could not generate speech text', $this->get_sync_warning_field( $post_id ), 'An editor must get the AI failure warning.' );

		// While a retry is queued or running the old warning is hidden, but it stays stored.
		$this->update_post( $post_id, array() );
		$this->assert_story_status( $post_id, StoryStatus::Scheduled, 'A save after an AI failure must queue a retry.' );
		$this->assert_same( null, $this->get_sync_warning_field( $post_id ), 'A queued retry must hide the old warning.' );
		$error = KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same( 'Could not generate speech text', $error['message'] ?? null, 'A queued retry must keep the stored error.' );
		// The retry succeeds; the capture runs before the AI stub answers.
		update_option( 'knabbel_e2e_ai_mode', 'success', false );
		$during_retry = array();
		$capture      = function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$during_retry, $post_id ): false|array|WP_Error {
			if ( 'https://api.openai.com/v1/responses' === $url ) {
				$during_retry[] = array( KnabbelWP\get_story_state( $post_id )['status'] ?? null, $this->get_sync_warning_field( $post_id ) );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $capture, 5, 3 );
		try {
			$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
		} finally {
			remove_filter( 'pre_http_request', $capture, 5 );
		}
		$this->assert_same( array( StoryStatus::Processing->value, null ), $during_retry[0] ?? null, 'A running retry must hide the old warning.' );
		$this->assert_story_status( $post_id, StoryStatus::Sent, 'A save after an AI failure must retry the story.' );
		$error = KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same( null, $error, 'A successful retry must clear the AI failure warning.' );

		// A scheduled or processing state without a pending or running action is stale (a dead worker), so its error shows.
		$args = array( 'post_id' => $post_id );
		foreach ( array( StoryStatus::Scheduled, StoryStatus::Processing ) as $stale_status ) {
			KnabbelWP\update_story_state(
				$post_id,
				array(
					'status'          => $stale_status->value,
					'last_sync_error' => KnabbelWP\build_story_sync_error( 'E2E stale failure', 'create' ),
				)
			);
			$this->assert_same( false, as_has_scheduled_action( self::STORY_HOOK, $args, self::ACTION_GROUP ), 'Precondition: no action.' );
			$this->assert_same( 'E2E stale failure', $this->get_sync_warning_field( $post_id ), "A stale {$stale_status->value} state must show its error." );
		}

		// A retry more than 10 minutes late means a stalled queue, so the error shows.
		as_schedule_single_action( time() - HOUR_IN_SECONDS, self::STORY_HOOK, $args, self::ACTION_GROUP );
		try {
			$this->assert_same( 'E2E stale failure', $this->get_sync_warning_field( $post_id ), 'A retry that is an hour late must show the error.' );
		} finally {
			as_unschedule_all_actions( self::STORY_HOOK, $args, self::ACTION_GROUP );
		}

		// Only a retry hides the error: a sent story with an error and a pending action still shows it.
		KnabbelWP\update_story_state( $post_id, array( 'status' => StoryStatus::Sent->value ) );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, self::STORY_HOOK, $args, self::ACTION_GROUP );
		try {
			$this->assert_same( 'E2E stale failure', $this->get_sync_warning_field( $post_id ), 'A sent story must show its error with an action queued.' );
		} finally {
			as_unschedule_all_actions( self::STORY_HOOK, $args, self::ACTION_GROUP );
		}

		// Radio News switched off during the AI step: a failure then leaves no state, so no warning.
		update_option( 'knabbel_e2e_ai_mode', 'error', false );
		update_option( 'knabbel_e2e_ai_call_count', 0, false );
		try {
			$switch_off = fn( int $id ) => update_post_meta( $id, self::SEND_TO_BABBEL_META_KEY, 0 );
			$post_id    = $this->process_with_edit_during_request( $title . ' uitgezet', $switch_off );
		} finally {
			update_option( 'knabbel_e2e_ai_mode', 'success', false );
		}
		$this->assert_same( 3, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), 'The AI step must fail after Radio News was switched off.' );
		$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), 'An AI failure after Radio News was switched off must leave no state.' );
	}

	/**
	 * Verifies diagnostics after a login failure.
	 */
	private function test_babbel_create_failure(): void {
		$title = 'E2E Babbel fout';
		$this->configure_plugin( 'wrong-create-password' );

		$post_id = $this->create_enabled_draft( $title, 'Babbel weigert authenticatie en WordPress bewaart een begrensde foutstatus.' );
		$this->publish_and_process( $post_id );

		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Error->value, $state['status'] ?? null, 'Babbel create failure must mark lifecycle error.' );
		$this->assert_same( 'create', $state['last_sync_error']['operation'] ?? null, 'Babbel create failure must identify the operation.' );
		$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), 'Rejected authentication must not create a story.' );
		$error_json = wp_json_encode( get_option( 'knabbel_recent_errors', array() ) );
		$this->assert_same( true, is_string( $error_json ), 'Recent errors must be JSON-encodable.' );
		$this->assert_same(
			true,
			is_string( $error_json ) && ! str_contains( $error_json, 'wrong-create-password' ),
			'Recent errors must exclude failed credentials.'
		);

		$this->configure_plugin();
	}

	/**
	 * Verifies learning from an editor change.
	 */
	private function test_few_shot_sync(): void {
		$edited_text = 'Dit is een aantoonbaar door de redactie aangepaste radiospreektekst voor het nieuws. '
			. 'De tweede zin maakt de tekst geschikt als recent voorbeeld.';
		$this->babbel_request(
			'PUT',
			'/stories/' . $this->published_story_id,
			array(
				'text'   => $edited_text,
				'status' => 'active',
			)
		);

		// The created_at cutoff carries a "+00:00" offset; unencoded, Babbel would read the "+" as a space (#97).
		$list_urls = array();
		$capture   = static function ( $preempt, array $args, string $url ) use ( &$list_urls ) {
			if ( str_starts_with( $url, self::BABBEL_BASE_URL . '/stories?' ) ) {
				$list_urls[] = $url;
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $capture, 1, 3 );
		try {
			as_enqueue_async_action( self::FEW_SHOT_HOOK, array(), self::ACTION_GROUP );
			$this->run_action_scheduler( self::FEW_SHOT_HOOK );
		} finally {
			remove_filter( 'pre_http_request', $capture, 1 );
		}
		$this->assert_same( 1, count( $list_urls ), 'The few-shot sync must list stories once.' );
		parse_str( (string) wp_parse_url( $list_urls[0], PHP_URL_QUERY ), $query );
		$cutoff = $query['filter']['created_at']['gte'] ?? '';
		$this->assert_same(
			true,
			str_ends_with( $cutoff, '+00:00' ) && false !== strtotime( $cutoff ),
			'The created_at cutoff must reach Babbel with its UTC offset intact, got ' . $cutoff . '.'
		);

		$examples = get_option( 'knabbel_few_shot_examples', array() );
		$this->assert_same( 1, count( $examples ), 'Few-shot sync must cache the available candidate.' );
		$this->assert_same( $edited_text, $examples[0]['output'] ?? null, 'Few-shot output must use editor-corrected Babbel text.' );
		$this->assert_same( 'edited', $examples[0]['provenance'] ?? null, 'Few-shot sync must mark editor-corrected stories as edited.' );
		$this->assert_same( true, (float) ( $examples[0]['edit_score'] ?? 0 ) > 0, 'Edited few-shot examples must have a positive edit score.' );
		$this->assert_same(
			wp_strip_all_tags( get_post_field( 'post_content', $this->published_post_id ) ),
			$examples[0]['input'] ?? null,
			'Few-shot input must use current WordPress content.'
		);
	}

	/**
	 * Verifies metadata hooks for existing posts.
	 */
	private function test_enable_existing_posts(): void {
		$published_title = 'E2E bestaand gepubliceerd';
		$published_id    = $this->create_draft(
			$published_title,
			'Een bestaand gepubliceerd bericht krijgt radionieuws pas na publicatie ingeschakeld.'
		);
		$this->update_post( $published_id, array( 'post_status' => 'publish' ) );
		update_post_meta( $published_id, self::SEND_TO_BABBEL_META_KEY, 0 );

		$this->assert_same( array(), KnabbelWP\get_story_state( $published_id ), 'Publishing while disabled must not create story state.' );
		$this->assert_same( 0, $this->story_action_count( $published_id ), 'Publishing while disabled must not queue processing.' );

		update_post_meta( $published_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_story_status( $published_id, StoryStatus::Scheduled, 'Enabling an existing published post must schedule processing.' );
		$this->assert_same( 1, $this->story_action_count( $published_id ), 'Published enable must queue exactly one action.' );
		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $published_id ) );
		$this->assert_story_status( $published_id, StoryStatus::Sent, 'The enabled published post must reach sent state.' );
		$this->assert_same( 1, $this->count_babbel_stories_by_title( $published_title ), 'Published enable must create exactly one story.' );

		$future_title = 'E2E bestaand gepland';
		$future_id    = $this->create_draft(
			$future_title,
			'Een bestaand gepland bericht krijgt radionieuws pas na het plannen ingeschakeld.'
		);
		$future_date  = $this->future_post_date( 18 );
		$this->schedule_post( $future_id, $future_date );

		$this->assert_same( array(), KnabbelWP\get_story_state( $future_id ), 'Scheduling while disabled must not create story state.' );
		$this->assert_same( 0, $this->story_action_count( $future_id ), 'Scheduling while disabled must not queue processing.' );

		add_post_meta( $future_id, self::SEND_TO_BABBEL_META_KEY, 1, true );
		$this->assert_story_status( $future_id, StoryStatus::Scheduled, 'Adding enabled meta to an existing future post must schedule processing.' );
		$this->assert_same( 1, $this->story_action_count( $future_id ), 'Future enable must queue exactly one action.' );
		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $future_id ) );

		$state = KnabbelWP\get_story_state( $future_id );
		$story = $this->get_babbel_story( (string) ( $state['story_id'] ?? '' ) );
		$dates = KnabbelWP\calculate_story_dates( $future_date );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'The enabled future post must reach sent state.' );
		$this->assert_same( $dates['start_date'], $this->date_only( $story['start_date'] ?? '' ), 'Future enable must retain scheduled dates.' );
		$this->assert_same( 1, $this->count_babbel_stories_by_title( $future_title ), 'Future enable must create exactly one story.' );
	}

	/**
	 * Verifies cancellation in eligible states.
	 */
	private function test_pending_work_cancellation(): void {
		foreach ( array( 'checkbox', 'trash' ) as $cancel_via ) {
			$title   = 'E2E annulering ' . $cancel_via;
			$post_id = $this->create_enabled_draft(
				$title,
				'Een nog niet uitgevoerde storyactie moet zonder externe bijwerking worden geannuleerd.'
			);
			$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
			$this->assert_same( 1, $this->story_action_count( $post_id ), 'Precondition: one story action must be pending.' );

			if ( 'trash' === $cancel_via ) {
				wp_trash_post( $post_id );
			} else {
				update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
			}

			$this->assert_same( 0, $this->story_action_count( $post_id ), $cancel_via . ' must cancel pending processing.' );
			$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), $cancel_via . ' must clear transient story state.' );
			$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), $cancel_via . ' must not create a remote story.' );
		}

		// Offline as the worker starts: the save sees the running action and leaves the scheduled state to the worker.
		foreach ( $this->offline_edits() as $offline_via => $edit ) {
			$title   = 'E2E annulering bij start ' . $offline_via;
			$post_id = $this->create_enabled_draft( $title, 'Een worker die het bericht offline vindt, ruimt de geplande state op zonder fout.' );
			$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
			$left     = null;
			$at_start = static function ( int $id ) use ( &$left, $edit ): void {
				$edit( $id );
				$left = KnabbelWP\get_story_state( $id )['status'] ?? null;
			};
			update_option( 'knabbel_e2e_ai_call_count', 0, false );
			add_action( self::STORY_HOOK, $at_start, 5 );
			try {
				$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
			} finally {
				remove_action( self::STORY_HOOK, $at_start, 5 );
			}
			$this->assert_same( StoryStatus::Scheduled->value, $left, 'Precondition: the save must leave the scheduled state to the worker: ' . $offline_via );
			$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), $offline_via . ' at the start must clear the state, not write an error.' );
			$this->assert_same( 0, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), $offline_via . ' at the worker start must stop before the AI step.' );
			$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), $offline_via . ' at the worker start must not create a remote story.' );
		}
	}

	/**
	 * Verifies rescheduling a sent story, and deletion after leaving publish or future status.
	 */
	private function test_sent_story_unscheduling(): void {
		list( $post_id, $story_id ) = $this->create_sent_story(
			'E2E verzonden en offline gehaald',
			'Een gepubliceerd artikel met een verzonden story gaat terug naar concept.'
		);
		$this->configure_plugin( 'wrong-unpublish-password' );
		$this->update_post( $post_id, array( 'post_status' => 'draft' ) );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'delete' );
		$this->configure_plugin();
		$this->update_post( $post_id, array() );
		$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Saving an unpublished post must retry the failed delete.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );

		list( $post_id, $story_id ) = $this->create_sent_story(
			'E2E verzonden planning geannuleerd',
			'Een reeds verzonden story wordt opnieuw ingepland en daarna verwijderd.'
		);

		$date = $this->future_post_date( 20 );
		$this->schedule_post( $post_id, $date );
		$this->assert_same(
			KnabbelWP\calculate_story_dates( $date )['start_date'],
			$this->date_only( $this->get_babbel_story( $story_id )['start_date'] ?? '' ),
			'Rescheduling a published post must recalculate story dates.'
		);

		$this->update_post( $post_id, array( 'post_status' => 'draft' ) );
		$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Returning a sent future post to draft must mark the story deleted.' );
		$this->assert_same( 0, $this->story_action_count( $post_id ), 'Returning to draft must leave no pending action.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
	}

	/**
	 * Verifies rapid metadata changes.
	 */
	private function test_meta_deletion_and_rapid_toggles(): void {
		$delete_title = 'E2E checkboxmeta verwijderd';

		list( $delete_id, $story_id ) = $this->create_sent_story(
			$delete_title,
			'Het volledig verwijderen van de checkboxmeta moet hetzelfde werken als uitschakelen.'
		);

		delete_post_meta( $delete_id, self::SEND_TO_BABBEL_META_KEY );
		$this->assert_story_status( $delete_id, StoryStatus::Deleted, 'Deleting enabled checkbox meta must delete the story.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );

		add_post_meta( $delete_id, self::SEND_TO_BABBEL_META_KEY, 1, true );
		$state = KnabbelWP\get_story_state( $delete_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'Re-adding checkbox meta must restore the story.' );
		$this->assert_same( $story_id, (string) ( $state['story_id'] ?? '' ), 'Meta restore must reuse the original story ID.' );
		$this->assert_babbel_response_code( 200, 'GET', '/stories/' . $story_id );

		$toggle_title = 'E2E snelle checkboxwissel';
		$toggle_id    = $this->create_draft(
			$toggle_title,
			'Snel in- en uitschakelen mag nooit dubbele storyacties of externe stories veroorzaken.'
		);
		$this->update_post( $toggle_id, array( 'post_status' => 'publish' ) );

		update_post_meta( $toggle_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_same( 1, $this->story_action_count( $toggle_id ), 'First enable must queue one action.' );
		update_post_meta( $toggle_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_same( 0, $this->story_action_count( $toggle_id ), 'Disable must cancel the queued action.' );
		$this->assert_same( array(), KnabbelWP\get_story_state( $toggle_id ), 'Disable must clear the queued lifecycle state.' );
		update_post_meta( $toggle_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		KnabbelWP\sync_story_state( $toggle_id );
		$this->assert_same( 1, $this->story_action_count( $toggle_id ), 'A duplicate enable event must retain exactly one action.' );

		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $toggle_id ) );
		$this->assert_same( 1, $this->count_babbel_stories_by_title( $toggle_title ), 'Rapid toggles must create exactly one story.' );
	}

	/**
	 * Verifies duplicate-work prevention.
	 */
	private function test_in_flight_state_guards(): void {
		$processing_id = $this->create_draft(
			'E2E guard processing',
			'Een processing-state met een lopende actie mag bij het inschakelen geen nieuwe actie krijgen.'
		);
		$this->update_post( $processing_id, array( 'post_status' => 'publish' ) );
		$run_at = time();
		$worker = as_schedule_single_action( $run_at, self::STORY_HOOK, array( 'post_id' => $processing_id ), self::ACTION_GROUP );

		// Action Scheduler gives a pending action's timestamp but true for a running one.
		require_once KNABBEL_PLUGIN_DIR . 'includes/admin/metabox.php';
		$metabox = static function () use ( $processing_id ): string {
			ob_start();
			KnabbelWP\metabox_render_status( get_post( $processing_id ) );
			return (string) ob_get_clean();
		};
		$pending = $metabox();
		$this->assert_same( true, str_contains( $pending, 'Scheduled:' ), 'The debug metabox must show a pending action.' );
		$this->assert_same( true, str_contains( $pending, KnabbelWP\format_stored_datetime( $run_at ) ), 'The debug metabox must show the pending date.' );
		$this->assert_same( false, str_contains( $pending, 'Story action is running' ), 'The debug metabox must not call a pending action running.' );

		ActionScheduler_Store::instance()->log_execution( $worker );
		KnabbelWP\update_story_state( $processing_id, array( 'status' => StoryStatus::Processing->value ) );
		$running = $metabox();
		$this->assert_same( true, str_contains( $running, 'Story action is running' ), 'The debug metabox must say the story action is running.' );
		$this->assert_same( false, str_contains( $running, 'Scheduled:' ), 'The debug metabox must not show a date for a running action.' );

		update_post_meta( $processing_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_same( 0, $this->story_action_count( $processing_id ), 'Enabling processing state must not queue another action.' );
		$this->assert_story_status( $processing_id, StoryStatus::Processing, 'Enabling processing state must preserve its lifecycle status.' );
		ActionScheduler_Store::instance()->mark_failure( $worker );
		$this->assert_same( false, str_contains( $metabox(), 'Scheduled:' ), 'The debug metabox must not show a date without an action.' );
		update_post_meta( $processing_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_same( array(), KnabbelWP\get_story_state( $processing_id ), 'Disabling must clear a processing state without a running action.' );

		// A worker that stopped, or one that died after writing Processing.
		foreach ( array( StoryStatus::Scheduled, StoryStatus::Processing ) as $stale_status ) {
			$stale_id = $this->create_draft(
				'E2E guard verlopen ' . $stale_status->value,
				'Een state zonder actie moet bij de volgende opslag weer een actie krijgen.'
			);
			$this->update_post( $stale_id, array( 'post_status' => 'publish' ) );
			KnabbelWP\update_story_state( $stale_id, array( 'status' => $stale_status->value ) );
			update_post_meta( $stale_id, self::SEND_TO_BABBEL_META_KEY, 1 );
			$this->assert_same( 1, $this->story_action_count( $stale_id ), 'A ' . $stale_status->value . ' state without an action must queue one.' );
			as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $stale_id ), self::ACTION_GROUP );
			// An ordinary save, usually within the second the state above was written, so the state does not change.
			$this->update_post( $stale_id, array() );
			$this->assert_same( 1, $this->story_action_count( $stale_id ), 'A save must requeue an unchanged stale state: ' . $stale_status->value );
			as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $stale_id ), self::ACTION_GROUP );

			// A worker in another process writes Sent after this request cached the stale state.
			KnabbelWP\update_story_state( $stale_id, array( 'status' => $stale_status->value ) );
			KnabbelWP\get_story_state( $stale_id );
			$sent = array(
				'status'   => StoryStatus::Sent->value,
				'story_id' => 'e2e-finished-' . $stale_status->value,
			);
			$GLOBALS['wpdb']->update(
				$GLOBALS['wpdb']->postmeta,
				array( 'meta_value' => maybe_serialize( $sent ) ),
				array(
					'post_id'  => $stale_id,
					'meta_key' => '_zw_knabbel_story_state',
				)
			);
			KnabbelWP\sync_story_state( $stale_id );
			$this->assert_same( $sent, KnabbelWP\get_story_state( $stale_id ), 'A stale requeue must keep a finished state: ' . $stale_status->value );
			$this->assert_same( 0, $this->story_action_count( $stale_id ), 'A stale ' . $stale_status->value . ' requeue must not queue finished work.' );
		}

		// A disable in another process removes the state after this request cached it.
		KnabbelWP\update_story_state( $stale_id, array( 'status' => StoryStatus::Processing->value ) );
		KnabbelWP\get_story_state( $stale_id );
		$GLOBALS['wpdb']->delete(
			$GLOBALS['wpdb']->postmeta,
			array(
				'post_id'  => $stale_id,
				'meta_key' => '_zw_knabbel_story_state',
			)
		);
		KnabbelWP\sync_story_state( $stale_id );
		$this->assert_same( array(), KnabbelWP\get_story_state( $stale_id ), 'A stale requeue must not bring back a removed state.' );
		$this->assert_same( 0, $this->story_action_count( $stale_id ), 'A stale requeue must not queue work for a removed state.' );

		$unique_id    = $this->create_enabled_draft( 'E2E guard unieke planning', 'Twee gelijktijdige opslagen mogen samen maar één actie inplannen.' );
		$unique_flags = array();
		// Records the $unique argument without short-circuiting the scheduler.
		$capture = static function ( $pre, $timestamp, $hook, $args, $group, $priority, $unique ) use ( &$unique_flags ) {
			$unique_flags[] = $unique;
			return $pre;
		};
		add_filter( 'pre_as_schedule_single_action', $capture, 10, 7 );
		try {
			$this->update_post( $unique_id, array( 'post_status' => 'publish' ) );
		} finally {
			remove_filter( 'pre_as_schedule_single_action', $capture, 10 );
		}
		$this->assert_same( array( true ), $unique_flags, 'Processing must be scheduled as a unique action.' );
		as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $unique_id ), self::ACTION_GROUP );

		// A worker in another process writes Sent right after the insert; this request must not overwrite it.
		KnabbelWP\update_story_state( $unique_id, array( 'status' => StoryStatus::Error->value ) );
		$sent = static fn() => $GLOBALS['wpdb']->update(
			$GLOBALS['wpdb']->postmeta,
			array(
				'meta_value' => maybe_serialize(
					array(
						'status'   => StoryStatus::Sent->value,
						'story_id' => 'e2e-raced',
					)
				),
			),
			array(
				'post_id'  => $unique_id,
				'meta_key' => '_zw_knabbel_story_state',
			)
		);
		add_action( 'action_scheduler_stored_action', $sent );
		try {
			$this->update_post( $unique_id, array( 'post_title' => 'E2E guard unieke planning opnieuw' ) );
		} finally {
			remove_action( 'action_scheduler_stored_action', $sent );
		}
		clean_post_cache( $unique_id );
		$this->assert_story_status( $unique_id, StoryStatus::Sent, 'Scheduling must not overwrite Sent written by a worker that started at once.' );

		$running_id = $this->create_draft( 'E2E guard lopende actie', 'Een lopende actie mag bij het inschakelen geen tweede actie krijgen.' );
		$this->update_post( $running_id, array( 'post_status' => 'publish' ) );
		$running = as_schedule_single_action( time(), self::STORY_HOOK, array( 'post_id' => $running_id ), self::ACTION_GROUP );
		ActionScheduler_Store::instance()->log_execution( $running );
		update_post_meta( $running_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_same( 0, $this->story_action_count( $running_id ), 'A running action must not get a second one.' );
		KnabbelWP\update_story_state( $running_id, array( 'status' => StoryStatus::Processing->value ) );
		as_schedule_single_action( time(), self::STORY_HOOK, array( 'post_id' => $running_id ), self::ACTION_GROUP );
		update_post_meta( $running_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_same( 0, $this->story_action_count( $running_id ), 'Disabling must cancel a pending action next to a running one.' );
		$this->assert_story_status( $running_id, StoryStatus::Processing, 'Disabling must leave the state of a running worker alone.' );

		// A worker in another process finishes while the save is checking the queue.
		$finished_id = $this->create_draft( 'E2E guard net klaar', 'Een worker die net klaar is, mag zijn story-ID niet kwijtraken.' );
		$this->update_post( $finished_id, array( 'post_status' => 'publish' ) );
		update_post_meta( $finished_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_same( 1, $this->story_action_count( $finished_id ), 'Enabling must queue one action.' );
		$finish = static fn() => $GLOBALS['wpdb']->update(
			$GLOBALS['wpdb']->postmeta,
			array(
				'meta_value' => maybe_serialize(
					array(
						'status'   => StoryStatus::Sent->value,
						'story_id' => 'e2e-finished',
					)
				),
			),
			array(
				'post_id'  => $finished_id,
				'meta_key' => '_zw_knabbel_story_state',
			)
		);
		add_action( 'action_scheduler_canceled_action', $finish );
		try {
			update_post_meta( $finished_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		} finally {
			remove_action( 'action_scheduler_canceled_action', $finish );
		}
		$story_id = KnabbelWP\get_story_state( $finished_id )['story_id'] ?? null;
		$this->assert_same( 'e2e-finished', $story_id, 'A save must not delete the state of a worker that just finished.' );

		// Another request changes the row; this request's post cache stays stale, as in a separate worker.
		$date     = $this->future_post_date( 10 );
		$post_id  = $this->process_with_edit_during_request(
			'E2E herpland tijdens generatie',
			static fn( int $id ) => $GLOBALS['wpdb']->update(
				$GLOBALS['wpdb']->posts,
				array(
					'post_status'   => 'future',
					'post_date'     => $date,
					'post_date_gmt' => get_gmt_from_date( $date ),
					'post_title'    => 'E2E herpland met nieuwe titel',
				),
				array( 'ID' => $id )
			)
		);
		$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );
		$story    = $this->get_babbel_story( $story_id );
		$this->assert_same(
			KnabbelWP\calculate_story_dates( $date )['start_date'],
			$this->date_only( $story['start_date'] ?? '' ),
			'A post rescheduled during generation must get the window of its new date.'
		);
		$this->assert_same( 'E2E herpland met nieuwe titel', $story['title'] ?? null, 'A story must get the title the post has after generation.' );

		$title = 'E2E offline gehaald tijdens generatie';
		$this->process_with_edit_during_request( $title, fn( int $id ) => $this->update_post( $id, array( 'post_status' => 'draft' ) ) );
		$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), 'A post unpublished during generation must not get a story.' );

		// A change the reconciler never sees, like one saved just before this run wrote Processing.
		$title   = 'E2E stil offline tijdens generatie';
		$post_id = $this->process_with_edit_during_request(
			$title,
			static fn( int $id ) => $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'draft' ), array( 'ID' => $id ) )
		);
		$this->assert_same( null, KnabbelWP\get_story_state( $post_id )['status'] ?? null, 'A worker that stops must not leave a processing state behind.' );

		$title = 'E2E uitgeschakeld tijdens generatie';
		$this->process_with_edit_during_request( $title, fn( int $id ) => update_post_meta( $id, self::SEND_TO_BABBEL_META_KEY, 0 ) );
		$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), 'A post disabled during generation must not get a story.' );

		$create_url = self::BABBEL_BASE_URL . '/stories';
		// A separate process, so this request's caches stay stale as in a real worker.
		$wp_cli  = static function ( string ...$args ): void {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Test-only editor.
			exec( 'wp ' . implode( ' ', array_map( 'escapeshellarg', $args ) ), $output, $code );
			if ( 0 !== $code ) {
				throw new RuntimeException( 'WP-CLI edit failed: ' . implode( ' ', $args ) );
			}
		};
		$post_id = $this->process_with_edit_during_request(
			'E2E offline gehaald tijdens aanmaken',
			static fn( int $id ) => $wp_cli( 'post', 'update', (string) $id, '--post_status=draft' ),
			$create_url
		);
		$state   = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Deleted->value, $state['status'] ?? null, 'A post unpublished during the create call must end deleted.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $state['story_id'] );

		$title    = 'E2E herpland na aanmaken';
		$post_id  = $this->process_with_edit_during_request(
			'E2E herpland tijdens aanmaken',
			static fn( int $id ) => $wp_cli(
				'post',
				'update',
				(string) $id,
				'--post_status=future',
				"--post_title=$title",
				"--post_date=$date",
				'--post_date_gmt=' . get_gmt_from_date( $date )
			),
			$create_url
		);
		$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );
		$this->assert_same( $title, $this->get_babbel_story( $story_id )['title'] ?? null, 'A title changed during the create call must reach the story.' );
		$this->assert_story_window( $story_id, $date, 'A post rescheduled during the create call must get the window of its new date.' );
	}

	/**
	 * Publishes and processes a post while an editor changes it during one of the worker's requests.
	 *
	 * @param string   $title  Post title.
	 * @param callable $edit   Receives the post ID while that request is in flight.
	 * @param string   $during URL of the request during which the editor changes the post.
	 * @return int Post ID.
	 */
	private function process_with_edit_during_request( string $title, callable $edit, string $during = 'https://api.openai.com/v1/responses' ): int {
		$post_id = $this->create_enabled_draft( $title, 'Een redacteur past dit artikel aan terwijl de spreektekst wordt gemaakt.' );
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );

		$filter = static function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$filter, $edit, $post_id, $during ): false|array|WP_Error {
			if ( $during === $url ) {
				remove_filter( 'pre_http_request', $filter, 5 );
				$edit( $post_id );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $filter, 5, 3 );
		try {
			$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
		} finally {
			remove_filter( 'pre_http_request', $filter, 5 );
		}

		return $post_id;
	}

	/**
	 * Verifies disabled-story restoration behavior.
	 */
	private function test_untrash_with_checkbox_disabled(): void {
		list( $post_id, $story_id ) = $this->create_sent_story(
			'E2E prullenbak checkbox uit',
			'Een story blijft verwijderd als radionieuws in de prullenbak is uitgeschakeld.'
		);

		wp_trash_post( $post_id );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		wp_untrash_post( $post_id );

		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Deleted->value, $state['status'] ?? null, 'Untrash with checkbox disabled must preserve deleted state.' );
		$this->assert_same( $story_id, (string) ( $state['story_id'] ?? '' ), 'Disabled untrash must retain the deleted story ID.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
	}

	/**
	 * Verifies retryable failure state.
	 */
	private function test_delete_and_restore_failures(): void {
		list( $post_id, $story_id ) = $this->create_sent_story(
			'E2E verwijder- en herstelfout',
			'Mislukte synchronisatieovergangen moeten zonder verlies van lifecycle-state opnieuw uitvoerbaar blijven.'
		);

		// A failed update leaves a pending update; a failed delete then replaces its error.
		$pending_title = 'E2E verwijder- en herstelfout bijgewerkt';
		$this->configure_plugin( 'wrong-update-password' );
		$this->update_post( $post_id, array( 'post_title' => $pending_title ) );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'update' );
		$this->configure_plugin( 'wrong-delete-password' );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'delete' );
		$this->assert_babbel_response_code( 200, 'GET', '/stories/' . $story_id );

		// Switching on again: the pending update still has to go, so the error stays until a save sends it.
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'delete' );
		$this->configure_plugin();
		$this->update_post( $post_id, array() );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( true, ! isset( $state['last_sync_error'] ), 'The save that sends the pending update must clear the error.' );
		$this->assert_same( true, ! isset( $state['pending_update'] ), 'The save must send the pending update.' );
		$this->assert_same( $pending_title, $this->get_babbel_story( $story_id )['title'] ?? null, 'The save must send the pending title.' );

		// Without a pending update, switching on clears the delete error once Babbel confirms the story is still there.
		$this->configure_plugin( 'wrong-delete-password' );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'delete' );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'delete' );
		$this->configure_plugin();
		// A delete whose answer was lost but that went through: Babbel has it deleted, so the error stays.
		$this->assert_babbel_response_code( 204, 'DELETE', '/stories/' . $story_id );
		KnabbelWP\sync_story_state( $post_id );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'delete' );
		$this->restore_babbel_story( $story_id );
		// Babbel's story for this post has another ID than the stored one, so the error stays.
		KnabbelWP\update_story_state( $post_id, array( 'story_id' => '999999' ) );
		KnabbelWP\sync_story_state( $post_id );
		$this->assert_sync_failure_preserved( $post_id, '999999', StoryStatus::Sent, 'delete' );
		KnabbelWP\update_story_state( $post_id, array( 'story_id' => $story_id ) );
		// Another save stores a pending update during the lookup, so this sync starts again and sends both changes.
		// Without an answer from Babbel the sync writes nothing, so only the state check sees the change.
		$this->save_with_update_during_lookup( $post_id, $story_id, 'E2E titel zonder antwoord', '2030-01-01', true );
		KnabbelWP\update_story_state( $post_id, array( 'last_sync_error' => KnabbelWP\build_story_sync_error( 'E2E verwijderfout', 'delete' ) ) );
		$this->save_with_update_during_lookup( $post_id, $story_id, 'E2E titel tijdens het opzoeken', '2030-02-01', false );
		// Without a pending update, a confirming lookup clears the delete error by itself.
		KnabbelWP\update_story_state( $post_id, array( 'last_sync_error' => KnabbelWP\build_story_sync_error( 'E2E verwijderfout', 'delete' ) ) );
		KnabbelWP\sync_story_state( $post_id );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'Switching on must keep the story sent.' );
		$this->assert_same( true, ! isset( $state['last_sync_error'] ), 'Switching on must clear a delete error.' );
		// Only a delete error goes: an update error stored without a pending update (older data) stays.
		KnabbelWP\update_story_state( $post_id, array( 'last_sync_error' => KnabbelWP\build_story_sync_error( 'E2E oude updatefout', 'update' ) ) );
		KnabbelWP\sync_story_state( $post_id );
		$kept = KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same( 'update', $kept['operation'] ?? null, 'A sync must keep an update error.' );
		KnabbelWP\update_story_state( $post_id, array( 'last_sync_error' => null ) );

		$this->configure_plugin();
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_story_status( $post_id, StoryStatus::Deleted, 'A delete after the cleared error must reach deleted state.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );

		$this->configure_plugin( 'wrong-restore-password' );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Deleted, 'restore' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
		// Switching off leaves nothing to restore, so the error goes once Babbel confirms the story is still deleted.
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Deleted, 'restore' );
		$this->configure_plugin();
		// A restore whose answer was lost but that went through: Babbel has it back, so the error stays.
		$this->restore_babbel_story( $story_id );
		KnabbelWP\sync_story_state( $post_id );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Deleted, 'restore' );
		$this->assert_babbel_response_code( 204, 'DELETE', '/stories/' . $story_id );
		KnabbelWP\sync_story_state( $post_id );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Deleted->value, $state['status'] ?? null, 'Switching off must keep the story deleted.' );
		$this->assert_same( true, ! isset( $state['last_sync_error'] ), 'Switching off must clear a restore error.' );
		// Switching on again fails the restore again.
		$this->configure_plugin( 'wrong-restore-password' );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Deleted, 'restore' );

		$this->configure_plugin();
		$retry_title = 'E2E verwijder- en herstelfout hersteld';
		$this->update_post( $post_id, array( 'post_title' => $retry_title ) );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'A retried restore must reach sent state.' );
		$this->assert_same( true, ! isset( $state['last_sync_error'] ), 'Successful restore retry must clear its previous error.' );
		$story = $this->get_babbel_story( $story_id );
		$this->assert_same( $retry_title, $story['title'] ?? null, 'Successful restore retry must synchronize the current title.' );
	}

	/**
	 * Verifies integer timestamps survive WordPress option serialization.
	 */
	private function test_stored_datetime_formatting(): void {
		$timestamp  = 1_700_000_000;
		$serialized = maybe_unserialize( maybe_serialize( (string) $timestamp ) );

		$this->assert_same(
			KnabbelWP\format_stored_datetime( $timestamp ),
			KnabbelWP\format_stored_datetime( $serialized ),
			'Integer and serialized-string timestamps must render identically.'
		);
	}

	/**
	 * Verifies an update to a story deleted outside WordPress.
	 */
	private function test_story_deleted_in_babbel(): void {
		list( $post_id, $story_id ) = $this->create_sent_story(
			'E2E buiten WordPress verwijderd',
			'Een redacteur verwijdert het verhaal in Babbel terwijl het bericht in WordPress gepubliceerd blijft.'
		);
		$this->assert_babbel_response_code( 204, 'DELETE', '/stories/' . $story_id );

		$this->update_post( $post_id, array( 'post_title' => 'E2E bewerking na verwijdering' ) );
		$this->assert_sync_failure_preserved(
			$post_id,
			$story_id,
			StoryStatus::Sent,
			'update',
			'This story was deleted in Babbel. If you want it back, turn off Radio News, save, turn it on and save again.'
		);
		$error = KnabbelWP\get_story_state( $post_id )['last_sync_error'] ?? array();
		$this->assert_same( false, $error['retry'] ?? null, 'Saving again cannot fix an update to a deleted story.' );

		// Another HTTP error on the same update can go away, so saving again can fix it.
		$story_url = self::BABBEL_BASE_URL . '/stories/' . $story_id;
		$gone      = static fn( false|array|WP_Error $pre, array $args, string $url ): false|array|WP_Error => $story_url === $url && 'PUT' === $args['method']
			? array(
				'headers'  => array(),
				'body'     => '{"detail":"Gone"}',
				'response' => array(
					'code'    => 410,
					'message' => 'Gone',
				),
				'cookies'  => array(),
				'filename' => null,
			)
			: $pre;
		add_filter( 'pre_http_request', $gone, 10, 3 );
		try {
			$this->update_post( $post_id, array( 'post_title' => 'E2E bewerking na verwijdering' ) );
		} finally {
			remove_filter( 'pre_http_request', $gone, 10 );
		}
		$error = KnabbelWP\get_story_state( $post_id )['last_sync_error'] ?? array();
		$this->assert_same( 'API error: HTTP 410 - Gone', $error['message'] ?? null, 'Precondition: the update must fail with the plain 410.' );
		$this->assert_same( true, $error['retry'] ?? null, 'Only story.deleted makes saving again useless.' );

		// The way back the message describes, which also deletes the already deleted story again.
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		$this->assert_same( 'E2E bewerking na verwijdering', $this->get_babbel_story( $story_id )['title'] ?? null, 'The toggle must restore the story.' );
		$this->assert_story_window( $story_id, 'now', 'The toggle must give the story the current window.' );
	}

	/**
	 * Verifies that switching off, unpublishing or trashing clears the error of a failed create, also during the create.
	 *
	 * During the create the save sees the running action, so the worker must clear the state itself and log the dropped error.
	 */
	private function test_create_error_cleared_offline(): void {
		// Fails only the create call. A wrong password would fail logins too, and Babbel locks the account after five.
		$fail_create = static fn( false|array|WP_Error $pre, array $args, string $url ): false|array|WP_Error => self::BABBEL_BASE_URL . '/stories' === $url
			&& 'POST' === $args['method'] ? new WP_Error( 'http_request_failed', 'E2E create failure' ) : $pre;
		foreach ( $this->offline_edits() as $offline_via => $edit ) {
			$this->configure_plugin( 'wrong-create-password' );
			$post_id = $this->create_enabled_draft(
				'E2E mislukte create ' . $offline_via,
				'Een story die Babbel niet aanmaakte, laat geen fout achter als het bericht offline gaat.'
			);
			$this->publish_and_process( $post_id );
			$state = KnabbelWP\get_story_state( $post_id );
			$this->assert_same( StoryStatus::Error->value, $state['status'] ?? null, 'Precondition: the create must fail.' );
			$this->assert_same( 'create', $state['last_sync_error']['operation'] ?? null, 'Precondition: the create failure must leave a sync error.' );
			$edit( $post_id );
			$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), $offline_via . ' must clear the error state and its sync error.' );

			$this->configure_plugin();
			add_filter( 'pre_http_request', $fail_create, 6, 3 );
			try {
				$post_id = $this->process_with_edit_during_request( 'E2E mislukte create tijdens ' . $offline_via, $edit, self::BABBEL_BASE_URL . '/stories' );
			} finally {
				remove_filter( 'pre_http_request', $fail_create, 6 );
			}
			$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), $offline_via . ' during a failed create must leave no error state.' );
			$dropped = array_filter(
				get_option( 'knabbel_recent_errors', array() ),
				static fn( array $entry ): bool => 'The create failed after the post went offline, so its error was dropped' === ( $entry['message'] ?? null )
					&& ( $entry['context']['post_id'] ?? null ) === $post_id
			);
			$this->assert_same( 1, count( $dropped ), $offline_via . ' during a failed create must log the dropped error for this post.' );
		}
	}

	/**
	 * Returns the edits that take a post offline: Radio News off, unpublish and trash.
	 *
	 * @return array<string, callable(int): mixed> Edits keyed by name, each taking the post ID.
	 */
	private function offline_edits(): array {
		return array(
			'checkbox'  => static fn( int $id ) => update_post_meta( $id, self::SEND_TO_BABBEL_META_KEY, 0 ),
			'unpublish' => fn( int $id ) => $this->update_post( $id, array( 'post_status' => 'draft' ) ),
			'trash'     => static fn( int $id ) => wp_trash_post( $id ),
		);
	}

	/**
	 * Verifies that the sync error is only in the edit context: an editor gets it, the view context and a visitor do not.
	 */
	private function test_sync_warning_rest_field(): void {
		$post_id = $this->create_draft( 'E2E syncfout in REST', 'Het blokeditorveld toont de laatste syncfout.' );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		KnabbelWP\update_story_state(
			$post_id,
			array(
				'last_sync_error' => KnabbelWP\build_story_sync_error( 'E2E REST failure', 'update' ),
				'pending_update'  => array( 'title' => 'E2E syncfout in REST' ),
			)
		);

		$get = static function ( string $context ) use ( $post_id ): WP_REST_Response {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
			$request->set_param( 'context', $context );
			return rest_do_request( $request );
		};

		$previous_user = get_current_user_id();
		try {
			wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
			$warning = array(
				'message' => 'E2E REST failure',
				'retry'   => true,
			);
			$this->assert_same( $warning, $get( 'edit' )->get_data()['knabbel_sync_error'] ?? null, 'An editor must get the error and its retry flag.' );
			$only = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
			$only->set_param( 'context', 'edit' );
			$only->set_param( '_fields', 'knabbel_sync_error' );
			$only_data = rest_get_server()->response_to_data( rest_do_request( $only ), false );
			$this->assert_same( $warning, $only_data['knabbel_sync_error'] ?? null, 'Only asking for the field must still give the error.' );
			$view = $get( 'view' )->get_data();
			$this->assert_same( false, array_key_exists( 'knabbel_sync_error', $view ), 'The view context must not show the sync error.' );

			// An error stored before 2.1.0 has no flag; saving again can fix most of those.
			$legacy = KnabbelWP\build_story_sync_error( 'E2E old failure', 'update' );
			unset( $legacy['retry'] );
			KnabbelWP\update_story_state( $post_id, array( 'last_sync_error' => $legacy ) );
			$legacy_warning = $get( 'edit' )->get_data()['knabbel_sync_error'] ?? array();
			$this->assert_same( true, $legacy_warning['retry'] ?? null, 'An error stored without a flag must count as fixable by saving again.' );
			// Without a pending update, a save that changes nothing sends no update, so it cannot fix an update error.
			KnabbelWP\update_story_state( $post_id, array( 'pending_update' => null ) );
			$legacy_warning = $get( 'edit' )->get_data()['knabbel_sync_error'] ?? array();
			$this->assert_same( false, $legacy_warning['retry'] ?? null, 'An update error without a pending update must not count as fixable.' );

			wp_set_current_user( 0 );
			$view = $get( 'view' )->get_data();
			$this->assert_same( false, array_key_exists( 'knabbel_sync_error', $view ), 'A visitor must not see the sync error.' );
			$this->assert_same( 401, $get( 'edit' )->get_status(), 'A visitor must not get the edit context.' );
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Verifies that a REST save of Radio News syncs once: a save that fails after the meta update, a request that never
	 * finishes, a restore with a title change, and a delete while Babbel is down.
	 */
	private function test_rest_save_syncs_once(): void {
		list( $post_id, $story_id ) = $this->create_sent_story(
			'E2E REST-opslag synchroniseert eenmaal',
			'Een opslag in de blokeditor die Radio News wijzigt, roept Babbel maar een keer aan.'
		);

		$calls  = 0;
		$down   = false;
		$babbel = static function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$calls, &$down ): false|array|WP_Error {
			if ( ! str_starts_with( $url, self::BABBEL_BASE_URL ) ) {
				return $pre;
			}
			++$calls;
			return $down ? new WP_Error( 'http_request_failed', 'E2E Babbel is down' ) : $pre;
		};
		// One REST save of the Radio News meta and the given extra fields; $calls counts its Babbel calls.
		$save = static function ( bool $enabled, array $fields = array() ) use ( $post_id, &$calls ): WP_REST_Response {
			$request = new WP_REST_Request( 'PUT', '/wp/v2/posts/' . $post_id );
			$request->set_body_params( array_merge( array( 'meta' => array( self::SEND_TO_BABBEL_META_KEY => $enabled ) ), $fields ) );
			$calls = 0;
			return rest_do_request( $request );
		};

		$previous_user = get_current_user_id();
		wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
		add_filter( 'pre_http_request', $babbel, 1, 3 );
		try {
			// A save that fails after the meta update never reaches wp_after_insert_post.
			register_rest_field(
				'post',
				'knabbel_e2e_fail',
				array( 'update_callback' => static fn(): WP_Error => new WP_Error( 'knabbel_e2e_fail', 'E2E field failure', array( 'status' => 500 ) ) )
			);
			try {
				$failed = $save( false, array( 'knabbel_e2e_fail' => 1 ) );
				$this->assert_same( 500, $failed->get_status(), 'The failing REST save must return the field error.' );
			} finally {
				unset( $GLOBALS['wp_rest_additional_fields']['post']['knabbel_e2e_fail'] );
			}
			$this->assert_same( 1, $calls, 'A failed REST save must still sync its meta change once.' );
			$this->assert_story_status( $post_id, StoryStatus::Deleted, 'A failed REST save must still delete the story.' );

			// The failed save must not leave the post skipped: a direct meta write syncs at once.
			update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
			$this->assert_story_status( $post_id, StoryStatus::Sent, 'A direct meta write after a failed REST save must restore the story.' );

			// Switch off directly, then on with a new title in one REST save: one restore that carries the title.
			update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
			$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Precondition: the story must be deleted before the restoring save.' );
			$title = 'E2E REST-opslag nieuwe titel';
			$this->assert_same( 200, $save( true, array( 'title' => $title ) )->get_status(), 'The REST save that enables Radio News must succeed.' );
			$this->assert_same( 1, $calls, 'A REST save that restores the story must make one Babbel request.' );
			$this->assert_same( $title, $this->get_babbel_story( $story_id )['title'] ?? null, 'The restore must carry the new title.' );

			// A request stopped with exit or die reaches neither hook; shutdown syncs its mark.
			$this->assert_same( 10, has_action( 'shutdown', 'KnabbelWP\\sync_marked_rest_saves' ), 'Leftover marks must sync on shutdown.' );
			KnabbelWP\handle_rest_insert_post( get_post( $post_id ), new WP_REST_Request( 'PUT', '/wp/v2/posts/' . $post_id ) );
			update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
			$this->assert_story_status( $post_id, StoryStatus::Sent, 'A marked save must leave the sync to its end.' );
			KnabbelWP\sync_marked_rest_saves();
			$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Syncing the leftover marks must delete the story.' );
			update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
			$this->assert_story_status( $post_id, StoryStatus::Sent, 'A direct meta write after the shutdown sync must restore the story.' );

			$down = true;
			$this->assert_same( 200, $save( false )->get_status(), 'The REST save that disables Radio News must succeed.' );
			$this->assert_same( 1, $calls, 'A REST save must make one delete request while Babbel is down.' );
			$this->assert_sync_failure_preserved( $post_id, $story_id, StoryStatus::Sent, 'delete' );
		} finally {
			remove_filter( 'pre_http_request', $babbel, 1 );
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Verifies that clearing the story state keeps a state another request wrote after it was read, in a save and in the
	 * worker, still clears a state with a backslash in its message, and refreshes cached post queries. A merge write
	 * also keeps such a state and backslashes.
	 */
	private function test_state_delete_keeps_newer_state(): void {
		$target = 0;
		$armed  = null;
		// Once armed, the next read of the target's state sees the old state while another request writes a sent one.
		$write_after_read = static function ( mixed $value, int $object_id, string $meta_key ) use ( &$target, &$armed ): mixed {
			if ( ! $armed || $target !== $object_id || '_zw_knabbel_story_state' !== $meta_key ) {
				return $value;
			}
			$armed = false;
			$read  = get_post_meta( $object_id, $meta_key, true );
			$GLOBALS['wpdb']->update(
				$GLOBALS['wpdb']->postmeta,
				array(
					'meta_value' => maybe_serialize(
						array(
							'status'   => StoryStatus::Sent->value,
							'story_id' => 'e2e-written-meanwhile',
						)
					),
				),
				array(
					'post_id'  => $object_id,
					'meta_key' => $meta_key,
				)
			);
			return array( $read );
		};

		$arm = static function () use ( &$armed ): void {
			$armed = true;
		};

		add_filter( 'get_post_metadata', $write_after_read, 10, 3 );
		try {
			// A save that switches off a scheduled story reads the state again after it cancels the action.
			$target = $this->create_draft( 'E2E opruimen na nieuwe state', 'Een state die een worker net schreef, blijft staan als een opslag opruimt.' );
			$this->update_post( $target, array( 'post_status' => 'publish' ) );
			update_post_meta( $target, self::SEND_TO_BABBEL_META_KEY, 1 );
			$this->assert_story_status( $target, StoryStatus::Scheduled, 'Precondition: enabling must schedule the story.' );
			add_action( 'action_scheduler_canceled_action', $arm );
			try {
				update_post_meta( $target, self::SEND_TO_BABBEL_META_KEY, 0 );
			} finally {
				remove_action( 'action_scheduler_canceled_action', $arm );
			}
			$this->assert_same( false, $armed, 'Precondition: the save must read the state again after canceling the action.' );
			$this->assert_same(
				'e2e-written-meanwhile',
				KnabbelWP\get_story_state( $target )['story_id'] ?? null,
				'A save must keep a state written after it read the state.'
			);

			// The worker's freshness check after generating, for a post that went offline meanwhile.
			$armed   = null;
			$post_id = $this->process_with_edit_during_request(
				'E2E worker ruimt op na nieuwe state',
				static function ( int $id ) use ( &$target, &$armed ): void {
					$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'draft' ), array( 'ID' => $id ) );
					$target = $id;
					$armed  = true;
				}
			);
			$this->assert_same( false, $armed, 'Precondition: the worker must read the state after generating.' );
			$this->assert_same(
				'e2e-written-meanwhile',
				KnabbelWP\get_story_state( $post_id )['story_id'] ?? null,
				'The worker must keep a state written after it read the state.'
			);
		} finally {
			remove_filter( 'get_post_metadata', $write_after_read, 10 );
		}

		// update_story_state() with $expected stores the backslashes as is; delete_post_meta() would unslash the value and
		// match nothing.
		$post_id = $this->create_draft( 'E2E opruimen met backslash', 'Een state met een backslash in de melding wordt ook opgeruimd.' );
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		KnabbelWP\update_story_state( $post_id, array( 'message' => 'E2E fout in C:\knabbel\babbel' ), KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same(
			'E2E fout in C:\knabbel\babbel',
			KnabbelWP\get_story_state( $post_id )['message'] ?? null,
			'Precondition: the message must keep its backslashes.'
		);
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), 'Switching off must delete a state with a backslash in its message.' );

		// A merge write stores the same bytes, so its backslashes stay too.
		KnabbelWP\update_story_state( $post_id, array( 'message' => 'E2E fout in C:\knabbel\babbel' ) );
		$this->assert_same(
			'E2E fout in C:\knabbel\babbel',
			KnabbelWP\get_story_state( $post_id )['message'] ?? null,
			'A merge write must keep the backslashes in a message.'
		);

		// Another request writes a story ID right before the merge writes its status; the merge must keep both.
		$armed           = true;
		$write_before_us = static function ( string $query ) use ( &$armed, $post_id ): string {
			global $wpdb;
			if ( ! $armed || ! str_starts_with( ltrim( $query ), 'UPDATE' ) || ! str_contains( $query, $wpdb->postmeta ) ) {
				return $query;
			}
			$armed = false;
			$state = KnabbelWP\get_story_state( $post_id );
			$wpdb->update(
				$wpdb->postmeta,
				array( 'meta_value' => maybe_serialize( array_merge( $state, array( 'story_id' => 'e2e-written-meanwhile' ) ) ) ),
				array(
					'post_id'  => $post_id,
					'meta_key' => '_zw_knabbel_story_state',
				)
			);
			return $query;
		};
		add_filter( 'query', $write_before_us );
		try {
			KnabbelWP\update_story_state( $post_id, array( 'status' => StoryStatus::Processing->value ) );
		} finally {
			remove_filter( 'query', $write_before_us );
		}
		$this->assert_same( false, $armed, 'Precondition: another write must land before the merge writes.' );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( 'e2e-written-meanwhile', StoryStatus::Processing->value, 'E2E fout in C:\knabbel\babbel' ),
			array( $state['story_id'] ?? null, $state['status'] ?? null, $state['message'] ?? null ),
			'A merge write must keep a state written after it read the state.'
		);

		// Another request inserts a state right before the merge inserts its own; the merge must write into that row.
		$post_id       = $this->create_draft( 'E2E state tegelijk aangemaakt', 'Een state die een ander verzoek net aanmaakte, krijgt de status erbij.' );
		$armed         = true;
		$insert_before = static function ( string $query ) use ( &$armed, $post_id ): string {
			global $wpdb;
			if ( ! $armed || ! str_starts_with( $query, "INSERT INTO {$wpdb->postmeta} " ) ) {
				return $query;
			}
			$armed = false;
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $post_id,
					'meta_key'   => '_zw_knabbel_story_state',
					'meta_value' => maybe_serialize( array( 'story_id' => 'e2e-inserted-meanwhile' ) ),
				)
			);
			return $query;
		};
		add_filter( 'query', $insert_before );
		try {
			$written = KnabbelWP\update_story_state( $post_id, array( 'status' => StoryStatus::Scheduled->value ) );
		} finally {
			remove_filter( 'query', $insert_before );
		}
		$this->assert_same( false, $armed, 'Precondition: another insert must land before the merge inserts.' );
		$state = KnabbelWP\get_story_state( $post_id );
		$rows  = (int) $GLOBALS['wpdb']->get_var(
			$GLOBALS['wpdb']->prepare(
				"SELECT COUNT(*) FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id = %d AND meta_key = %s",
				$post_id,
				'_zw_knabbel_story_state'
			)
		);
		$this->assert_same(
			array( true, 1, 'e2e-inserted-meanwhile', StoryStatus::Scheduled->value ),
			array( $written, $rows, $state['story_id'] ?? null, $state['status'] ?? null ),
			'A merge after a concurrent insert must write into that one row.'
		);

		// Another request writes before every try; the merge must give up after its tries and log that.
		$collisions = 0;
		$write_each = static function ( string $query ) use ( &$collisions, $post_id ): string {
			global $wpdb;
			if ( ! str_starts_with( $query, "UPDATE {$wpdb->postmeta} SET meta_value" ) ) {
				return $query;
			}
			++$collisions;
			$wpdb->update(
				$wpdb->postmeta,
				array( 'meta_value' => maybe_serialize( array( 'story_id' => 'e2e-collision-' . $collisions ) ) ),
				array(
					'post_id'  => $post_id,
					'meta_key' => '_zw_knabbel_story_state',
				)
			);
			return $query;
		};
		add_filter( 'query', $write_each );
		try {
			$written = KnabbelWP\update_story_state( $post_id, array( 'status' => StoryStatus::Processing->value ) );
		} finally {
			remove_filter( 'query', $write_each );
		}
		$errors = get_option( 'knabbel_recent_errors', array() );
		$last   = is_array( $errors ) ? end( $errors ) : false;
		$this->assert_same(
			array( false, 3, 'StoryState', 'Story state could not be written', $post_id ),
			array( $written, $collisions, $last['component'] ?? null, $last['message'] ?? null, (int) ( $last['context']['post_id'] ?? 0 ) ),
			'A merge that keeps colliding must stop after three tries and log the failure.'
		);

		// With two identical rows, a merge writes the first one, which reads see.
		$post_id = $this->create_draft( 'E2E dubbele state', 'Twee gelijke state-rijen: de eerste krijgt de nieuwe status.' );
		$twin    = maybe_serialize(
			array(
				'status'   => StoryStatus::Sent->value,
				'story_id' => 'e2e-twin',
			)
		);
		foreach ( array( 1, 2 ) as $copy ) {
			$GLOBALS['wpdb']->insert(
				$GLOBALS['wpdb']->postmeta,
				array(
					'post_id'    => $post_id,
					'meta_key'   => '_zw_knabbel_story_state',
					'meta_value' => $twin,
				)
			);
		}
		wp_cache_delete( $post_id, 'post_meta' );
		$written = KnabbelWP\update_story_state( $post_id, array( 'status' => StoryStatus::Processing->value ) );
		$state   = KnabbelWP\get_story_state( $post_id );
		$rows    = $GLOBALS['wpdb']->get_col(
			$GLOBALS['wpdb']->prepare(
				"SELECT meta_value FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id",
				$post_id,
				'_zw_knabbel_story_state'
			)
		);
		$this->assert_same(
			array( true, StoryStatus::Processing->value, 'e2e-twin', $twin ),
			array( $written, $state['status'] ?? null, $state['story_id'] ?? null, $rows[1] ?? null ),
			'A merge must write the first of two identical rows and leave the other.'
		);

		// An insert and a delete refresh cached queries on the meta key, as the added_post_meta and deleted_post_meta hooks do.
		$post_id    = $this->create_draft( 'E2E opruimen in query-cache', 'Een opgeruimde state verdwijnt ook uit een gecachete query.' );
		$with_state = static fn(): array => ( new WP_Query(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'meta_query'     => array(
					array(
						'key'     => '_zw_knabbel_story_state',
						'compare' => 'EXISTS',
					),
				), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		) )->posts;
		$this->assert_same( false, in_array( $post_id, $with_state(), true ), 'Precondition: the query must not list a post without state.' );
		KnabbelWP\update_story_state( $post_id, array( 'status' => StoryStatus::Scheduled->value ) );
		$this->assert_same( true, in_array( $post_id, $with_state(), true ), 'A cached query must list the post after its state is added.' );
		KnabbelWP\delete_story_state( $post_id, KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same( false, in_array( $post_id, $with_state(), true ), 'A cached query must not list the post after its state is deleted.' );
	}

	/**
	 * Verifies that a story created by a create whose answer was lost is taken over, or left deleted.
	 */
	private function test_lost_create_answer(): void {
		$post_id = $this->create_enabled_draft( 'E2E antwoord kwijt', 'Babbel maakt het verhaal aan, maar het antwoord komt nooit aan.' );
		$this->schedule_post( $post_id, $this->future_post_date( 3 ) );
		$story_id = $this->process_with_lost_create_answer( $post_id );

		$date = $this->future_post_date( 6 );
		$this->schedule_post( $post_id, $date );
		// The same post ID from another WordPress site.
		$other_site = static fn( false|array|WP_Error $pre, array $args, string $url ): false|array|WP_Error => str_contains( $url, 'filter[external_id]' )
			? array(
				'headers'  => array(),
				'body'     => wp_json_encode(
					array(
						'data' => array(
							array(
								'id'           => (int) $story_id,
								'external_id'  => (string) $post_id,
								'external_url' => 'https://other.example/wp-admin/post.php?post=' . $post_id . '&action=edit',
								'deleted_at'   => null,
							),
						),
					)
				),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			)
			: $pre;
		add_filter( 'pre_http_request', $other_site, 10, 3 );
		try {
			$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
		} finally {
			remove_filter( 'pre_http_request', $other_site, 10 );
		}
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Error->value, $state['status'] ?? null, 'A story of another site must leave the post in error.' );
		$this->assert_same( null, $state['story_id'] ?? null, 'A story of another site must not be taken over.' );
		$this->assert_same( false, $state['last_sync_error']['retry'] ?? null, 'Saving again cannot fix a story of another site.' );

		$this->update_post( $post_id, array() );
		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'The next save must take over the existing story.' );
		$this->assert_same( $story_id, $state['story_id'] ?? null, 'The existing story must be taken over.' );
		$this->assert_story_window( $story_id, $date, 'A story taken over must get the current window.' );

		$post_id  = $this->create_enabled_draft( 'E2E antwoord kwijt en verwijderd', 'Babbel maakt het verhaal aan en een redacteur verwijdert het daar.' );
		$story_id = $this->process_with_lost_create_answer( $post_id, 'publish' );
		$this->assert_babbel_response_code( 204, 'DELETE', '/stories/' . $story_id );
		$this->update_post( $post_id, array() );
		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Error->value, $state['status'] ?? null, 'A story deleted in Babbel must leave the post in error.' );
		$this->assert_same( null, $state['story_id'] ?? null, 'A story deleted in Babbel must not be stored, or the next save restores it.' );
		$this->assert_same(
			'The story for this post was deleted in Babbel. To send it again, restore it in Babbel first and then save the post.',
			$state['last_sync_error']['message'] ?? null,
			'The editor must learn how to get the deleted story back.'
		);
		$this->assert_same( false, $state['last_sync_error']['retry'] ?? null, 'Saving again cannot fix a create that finds its story deleted.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
	}

	/**
	 * Runs the worker while the answer to its create call is lost after Babbel created the story.
	 *
	 * @param int         $post_id     Post ID.
	 * @param string|null $post_status Status to save the post with first, if any.
	 * @return string ID of the one story Babbel has for the post.
	 */
	private function process_with_lost_create_answer( int $post_id, ?string $post_status = null ): string {
		if ( null !== $post_status ) {
			$this->update_post( $post_id, array( 'post_status' => $post_status ) );
		}

		$lose = static fn( array|WP_Error $response, array $args, string $url ): array|WP_Error => self::BABBEL_BASE_URL . '/stories' === $url
			&& 201 === wp_remote_retrieve_response_code( $response )
			? array(
				'headers'  => array(),
				'body'     => 'Bad Gateway',
				'response' => array(
					'code'    => 502,
					'message' => 'Bad Gateway',
				),
				'cookies'  => array(),
				'filename' => null,
			)
			: $response;
		add_filter( 'http_response', $lose, 10, 3 );
		try {
			$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
		} finally {
			remove_filter( 'http_response', $lose, 10 );
		}

		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Error->value, $state['status'] ?? null, 'Precondition: a lost create answer must leave the post in error.' );
		$path    = '/stories?' . http_build_query(
			array(
				'filter'  => array( 'external_id' => (string) $post_id ),
				'trashed' => 'with',
			)
		);
		$stories = $this->babbel_get_json( $path, 'Babbel stories must be searchable by external ID.' )['data'] ?? null;
		$this->assert_same( 1, is_array( $stories ) ? count( $stories ) : null, 'Precondition: Babbel must have created the story.' );

		return (string) $stories[0]['id'];
	}

	/**
	 * Verifies plugin lifecycle cleanup.
	 */
	private function test_deactivation_cleanup(): void {
		$this->configure_plugin();
		$result = KnabbelWP\babbel_test_connection();
		$this->assert_same( true, $result['success'], 'Precondition: session cache must exist before deactivation.' );
		update_option(
			'knabbel_few_shot_examples',
			array(
				array(
					'input'  => 'x',
					'output' => 'y',
				),
			),
			false
		);

		$pending_id = $this->create_enabled_draft(
			'E2E deactivatie wachtrij',
			'Een nog wachtende geparametriseerde storyactie moet bij deactivatie worden opgeruimd.'
		);
		$this->update_post( $pending_id, array( 'post_status' => 'publish' ) );
		$this->assert_same( 1, $this->story_action_count( $pending_id ), 'Precondition: a parameterized story action must be pending.' );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( 'zw-knabbel-wp/zw-knabbel-wp.php' );

		$this->assert_same( true, ! is_plugin_active( 'zw-knabbel-wp/zw-knabbel-wp.php' ), 'The plugin must be inactive after deactivation.' );
		$this->assert_same( 0, $this->action_count( self::STORY_HOOK, ActionScheduler_Store::STATUS_PENDING ), 'Deactivation must clear story actions.' );
		$this->assert_same(
			0,
			$this->action_count( self::FEW_SHOT_HOOK, ActionScheduler_Store::STATUS_PENDING ),
			'Deactivation must clear the recurring few-shot action.'
		);
		$this->assert_same( false, get_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT ), 'Deactivation must clear Babbel sessions.' );
		$this->assert_same( false, get_option( 'knabbel_few_shot_examples', false ), 'Deactivation must clear few-shot data.' );
	}

	/**
	 * Creates an enabled draft or fails on WordPress errors.
	 *
	 * @param string $title   Post title.
	 * @param string $content Post content.
	 * @return int Post ID.
	 * @throws RuntimeException When WordPress cannot create the post.
	 */
	private function create_enabled_draft( string $title, string $content ): int {
		$post_id = $this->create_draft( $title, $content );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );

		return $post_id;
	}

	/**
	 * Creates a plain draft or fails on WordPress errors.
	 *
	 * @param string $title   Post title.
	 * @param string $content Post content.
	 * @return int Post ID.
	 * @throws RuntimeException When WordPress cannot create the post.
	 */
	private function create_draft( string $title, string $content ): int {
		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => $content,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			throw new RuntimeException( 'Could not create test post: ' . $post_id->get_error_message() );
		}

		return $post_id;
	}

	/**
	 * Updates a post or fails on WordPress errors.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $updates Post fields.
	 * @throws RuntimeException When WordPress cannot update the post.
	 */
	private function update_post( int $post_id, array $updates ): void {
		$result = wp_update_post( array_merge( array( 'ID' => $post_id ), $updates ), true );
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( 'Could not update test post: ' . $result->get_error_message() );
		}
	}

	/**
	 * Returns the sync error message an editor gets from the REST API.
	 *
	 * @param int $post_id Post ID.
	 * @return mixed The message of the knabbel_sync_error field, or null when the field is null.
	 */
	private function get_sync_warning_field( int $post_id ): mixed {
		$previous_user = get_current_user_id();
		wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
		try {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
			$request->set_param( 'context', 'edit' );
			$response = rest_do_request( $request );
			$this->assert_same( 200, $response->get_status(), 'The editor must be able to read the post.' );
			$data = $response->get_data();
			$this->assert_same( true, array_key_exists( 'knabbel_sync_error', $data ), 'The edit context must have the sync warning field.' );
			return $data['knabbel_sync_error']['message'] ?? null;
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Publishes and processes a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private function publish_and_process( int $post_id ): void {
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		$this->run_action_scheduler( self::STORY_HOOK, 1, array( 'post_id' => $post_id ) );
	}

	/**
	 * Creates and processes a story to sent status.
	 *
	 * @param string $title   Post title.
	 * @param string $content Post content.
	 * @return array{0: int, 1: string} Post ID and Babbel story ID.
	 */
	private function create_sent_story( string $title, string $content ): array {
		$post_id = $this->create_enabled_draft( $title, $content );
		$this->publish_and_process( $post_id );
		$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );

		return array( $post_id, $story_id );
	}

	/**
	 * Moves a post to a future publication date.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $date    Local MySQL datetime.
	 */
	private function schedule_post( int $post_id, string $date ): void {
		$this->update_post(
			$post_id,
			array(
				'post_status'   => 'publish',
				'post_date'     => $date,
				'post_date_gmt' => get_gmt_from_date( $date ),
				'edit_date'     => true,
			)
		);
	}

	/**
	 * Runs due actions through the queue runner.
	 *
	 * Delegates to the shared helper in the knabbel-e2e-control MU plugin.
	 *
	 * @param string                    $hook           Hook to execute.
	 * @param int                       $expected_count Expected number of actions to process.
	 * @param array<string, mixed>|null $args           Optional exact action arguments.
	 * @throws RuntimeException When an action does not complete successfully.
	 */
	private function run_action_scheduler( string $hook, int $expected_count = 1, ?array $args = null ): void {
		if ( ! function_exists( 'knabbel_e2e_run_due_actions' ) ) {
			throw new RuntimeException( 'The Knabbel E2E control MU plugin is required. Check the tests/e2e/compose.yml mount.' );
		}

		$processed = knabbel_e2e_run_due_actions( $hook, self::ACTION_GROUP, $args );
		$this->assert_same( $expected_count, $processed, sprintf( 'Expected %d due action(s) for hook %s.', $expected_count, $hook ) );
	}

	/**
	 * Counts actions by hook, status, and arguments.
	 *
	 * @param string                    $hook   Action hook.
	 * @param string                    $status Action Scheduler status.
	 * @param array<string, mixed>|null $args   Optional exact action arguments.
	 * @return int Action count.
	 */
	private function action_count( string $hook, string $status, ?array $args = null ): int {
		$query = array(
			'hook'     => $hook,
			'group'    => self::ACTION_GROUP,
			'status'   => $status,
			'per_page' => -1,
		);

		if ( null !== $args ) {
			$query['args'] = $args;
		}

		return count( as_get_scheduled_actions( $query, 'ids' ) );
	}

	/**
	 * Counts pending story actions for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int Action count.
	 */
	private function story_action_count( int $post_id ): int {
		return $this->action_count( self::STORY_HOOK, ActionScheduler_Store::STATUS_PENDING, array( 'post_id' => $post_id ) );
	}

	/**
	 * Sends a request through the independent test client.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   API path below /api/v1.
	 * @param array<string, mixed>|null $body   Optional JSON body.
	 * @return array<string, mixed> WordPress HTTP response.
	 * @throws RuntimeException When the HTTP request fails.
	 */
	private function babbel_request( string $method, string $path, ?array $body = null ): array {
		if ( array() === $this->babbel_cookies ) {
			$this->babbel_login();
		}

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'cookies' => $this->babbel_cookies,
		);

		if ( null !== $body ) {
			$args['headers'] = array( 'Content-Type' => 'application/json' );
			$args['body']    = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::BABBEL_BASE_URL . $path, $args );
		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Independent Babbel request failed: ' . $response->get_error_message() );
		}

		return $response;
	}

	/**
	 * Authenticates the independent verification client.
	 *
	 * @throws RuntimeException When the HTTP request fails.
	 */
	private function babbel_login(): void {
		// Keep the Babbel fixture credentials in sync with tests/playwright/utils.ts.
		$response = wp_remote_post(
			self::BABBEL_BASE_URL . '/sessions',
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'username' => 'admin',
						'password' => 'admin',
					)
				),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Independent Babbel login failed: ' . $response->get_error_message() );
		}

		$this->assert_same( 201, wp_remote_retrieve_response_code( $response ), 'Independent Babbel client must authenticate.' );
		$this->babbel_cookies = wp_remote_retrieve_cookies( $response );
		$this->assert_same( true, ! empty( $this->babbel_cookies ), 'Independent Babbel login must return a cookie.' );
	}

	/**
	 * Sends a GET request and decodes its JSON body.
	 *
	 * @param string $path    API path.
	 * @param string $message Failure message for a non-200 response.
	 * @return array<string, mixed> Decoded response.
	 */
	private function babbel_get_json( string $path, string $message ): array {
		$response = $this->babbel_request( 'GET', $path );
		$this->assert_same( 200, wp_remote_retrieve_response_code( $response ), $message );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true, 512, JSON_THROW_ON_ERROR );
		$this->assert_same( true, is_array( $decoded ), 'Babbel response must decode to an object.' );

		return $decoded;
	}

	/**
	 * Fetches and decodes one Babbel story.
	 *
	 * @param string $story_id Story ID.
	 * @return array<string, mixed> Story response.
	 */
	private function get_babbel_story( string $story_id ): array {
		$this->assert_same( true, '' !== $story_id, 'Story ID is required for remote verification.' );

		return $this->babbel_get_json( '/stories/' . rawurlencode( $story_id ), 'Expected Babbel story to be readable.' );
	}

	/**
	 * Counts stories with an exact title.
	 *
	 * @param string $title Story title.
	 * @return int Matching count.
	 */
	private function count_babbel_stories_by_title( string $title ): int {
		$path    = '/stories?' . http_build_query(
			array(
				'filter' => array( 'title' => $title ),
				'limit'  => 100,
			)
		);
		$decoded = $this->babbel_get_json( $path, 'Babbel story list must be readable.' );
		$stories = $decoded['data'] ?? null;
		$this->assert_same( true, is_array( $stories ), 'Babbel story list data must be an array.' );
		// The filter is applied server-side, so a full page means results were truncated.
		$this->assert_same( true, count( $stories ) < 100, 'Babbel story list must not fill the verification page.' );

		return count(
			array_filter(
				$stories,
				static fn( array $story ): bool => ( $story['title'] ?? null ) === $title
			)
		);
	}

	/**
	 * Saves a new title while another save stores a pending update during the Babbel lookup.
	 *
	 * @param int    $post_id     Post ID with a delete error on a sent story.
	 * @param string $story_id    Story ID.
	 * @param string $title       Title of this save.
	 * @param string $start_date  Start date in the other save's pending update.
	 * @param bool   $fail_lookup Whether the lookup gets no answer from Babbel.
	 */
	private function save_with_update_during_lookup( int $post_id, string $story_id, string $title, string $start_date, bool $fail_lookup ): void {
		$pending = array(
			'start_date' => $start_date,
			'end_date'   => gmdate( 'Y-m-d', strtotime( $start_date . ' +1 day' ) ),
		);
		$lookup  = static function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$lookup, $post_id, $pending, $fail_lookup ) {
			if ( ! str_contains( $url, 'external_id' ) ) {
				return $pre;
			}
			remove_filter( 'pre_http_request', $lookup, 5 );
			KnabbelWP\update_story_state( $post_id, array( 'pending_update' => $pending ) );
			return $fail_lookup ? new WP_Error( 'http_request_failed', 'E2E timeout' ) : $pre;
		};
		add_filter( 'pre_http_request', $lookup, 5, 3 );
		try {
			$this->update_post( $post_id, array( 'post_title' => $title ) );
		} finally {
			remove_filter( 'pre_http_request', $lookup, 5 );
		}
		$story = $this->get_babbel_story( $story_id );
		$this->assert_same( $title, $story['title'] ?? null, 'The restarted sync must send the title of this save.' );
		$this->assert_same( $start_date, $this->date_only( $story['start_date'] ?? '' ), 'The restarted sync must send the other pending update.' );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( true, ! isset( $state['pending_update'] ), 'The restarted sync must clear the pending update it sent.' );
	}

	/**
	 * Restores a deleted story in Babbel, outside the plugin.
	 *
	 * @param string $story_id Story ID.
	 */
	private function restore_babbel_story( string $story_id ): void {
		$response = $this->babbel_request( 'PATCH', '/stories/' . $story_id, array( 'deleted_at' => '' ) );
		$this->assert_same( 200, wp_remote_retrieve_response_code( $response ), 'Babbel must restore the story.' );
	}

	/**
	 * Asserts a response status.
	 *
	 * @param int    $expected Expected status.
	 * @param string $method   HTTP method.
	 * @param string $path     API path.
	 */
	private function assert_babbel_response_code( int $expected, string $method, string $path ): void {
		$response = $this->babbel_request( $method, $path );
		$this->assert_same(
			$expected,
			wp_remote_retrieve_response_code( $response ),
			sprintf( 'Babbel %s %s returned an unexpected status.', $method, $path )
		);
	}

	/**
	 * Returns a stable future local timestamp.
	 *
	 * @param int $days Days from now.
	 * @return string MySQL datetime.
	 */
	private function future_post_date( int $days ): string {
		return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( sprintf( '+%d days', $days ) )->setTime( 12, 0 )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Normalizes an API date or datetime to Y-m-d.
	 *
	 * @param mixed $value API value.
	 * @return string Date portion.
	 */
	private function date_only( mixed $value ): string {
		return is_string( $value ) ? substr( $value, 0, 10 ) : '';
	}

	/**
	 * Asserts the persisted lifecycle status.
	 *
	 * @param int         $post_id  Post ID.
	 * @param StoryStatus $expected Expected status.
	 * @param string      $message  Failure message.
	 */
	private function assert_story_status( int $post_id, StoryStatus $expected, string $message ): void {
		$this->assert_same( $expected->value, KnabbelWP\get_story_state( $post_id )['status'] ?? null, $message );
	}

	/**
	 * Asserts retryable lifecycle state.
	 *
	 * @param int         $post_id       Post ID.
	 * @param string      $story_id      Expected Babbel story ID.
	 * @param StoryStatus $status        Expected preserved lifecycle status.
	 * @param string      $operation     Expected failed sync operation.
	 * @param string|null $error_message Expected sync error message, when asserted.
	 */
	private function assert_sync_failure_preserved(
		int $post_id,
		string $story_id,
		StoryStatus $status,
		string $operation,
		?string $error_message = null
	): void {
		$state          = KnabbelWP\get_story_state( $post_id );
		$message_prefix = ucfirst( $operation ) . ' failure must ';
		$this->assert_same( $status->value, $state['status'] ?? null, $message_prefix . 'preserve ' . $status->value . ' state.' );
		$this->assert_same( $story_id, (string) ( $state['story_id'] ?? '' ), $message_prefix . 'preserve the story ID.' );
		$this->assert_same( $operation, $state['last_sync_error']['operation'] ?? null, $message_prefix . 'identify its operation.' );
		if ( null !== $error_message ) {
			$this->assert_same( $error_message, $state['last_sync_error']['message'] ?? null, $message_prefix . 'report the Babbel problem detail.' );
		}
	}

	/**
	 * Asserts that a story's start and end date match a base date.
	 *
	 * @param string $story_id  Story ID.
	 * @param string $base_date Base date for calculate_story_dates().
	 * @param string $message   Failure message.
	 */
	private function assert_story_window( string $story_id, string $base_date, string $message ): void {
		$dates = KnabbelWP\calculate_story_dates( $base_date );
		$story = $this->get_babbel_story( $story_id );
		$this->assert_same(
			array( $dates['start_date'], $dates['end_date'] ),
			array( $this->date_only( $story['start_date'] ?? '' ), $this->date_only( $story['end_date'] ?? '' ) ),
			$message
		);
	}

	/**
	 * Asserts dates within a processing window.
	 *
	 * @param array<string, mixed>  $story   Babbel story.
	 * @param array<string, string> $before  Expected dates captured before processing.
	 * @param array<string, string> $after   Expected dates captured after processing.
	 * @param string                $message Failure message prefix.
	 */
	private function assert_story_dates_in_window( array $story, array $before, array $after, string $message ): void {
		$actual   = array(
			'start_date' => $this->date_only( $story['start_date'] ?? '' ),
			'end_date'   => $this->date_only( $story['end_date'] ?? '' ),
		);
		$expected = array(
			array(
				'start_date' => $before['start_date'],
				'end_date'   => $before['end_date'],
			),
			array(
				'start_date' => $after['start_date'],
				'end_date'   => $after['end_date'],
			),
		);

		$this->assert_same(
			true,
			in_array( $actual, $expected, true ),
			$message
		);
	}

	/**
	 * Asserts strict equality.
	 *
	 * @param mixed  $expected Expected value.
	 * @param mixed  $actual   Actual value.
	 * @param string $message  Failure message.
	 * @throws RuntimeException When the values differ.
	 */
	private function assert_same( mixed $expected, mixed $actual, string $message ): void {
		++$this->assertion_count;
		if ( $expected !== $actual ) {
			throw new RuntimeException( sprintf( '%s Expected %s, got %s.', $message, wp_json_encode( $expected ), wp_json_encode( $actual ) ) );
		}
	}
}

( new Knabbel_E2E_Suite() )->run();
