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
	private const STORY_HOOK              = 'knabbel_reconcile_story';
	private const LEGACY_STORY_HOOK       = 'knabbel_process_story';
	private const FEW_SHOT_HOOK           = 'knabbel_sync_few_shot_examples';
	private const SWEEP_HOOK              = 'knabbel_reconcile_sweep';
	private const ACTION_GROUP            = 'zw-knabbel-wp';
	private const SEND_TO_BABBEL_META_KEY = '_zw_knabbel_send_to_babbel';
	private const STATE_META_KEY          = '_zw_knabbel_story_state';
	// Keep in sync with the AI Client MU plugin and editor-flow.spec.ts.
	private const GENERATED_TEXT = 'Deterministische E2E-radiospreektekst.';
	// Marks the requests of the independent test client, so the Babbel call recorder skips them.
	private const CLIENT_HEADER = 'X-Knabbel-E2E-Client';
	// A second Babbel account: "someone else" who deletes or restores a story in Babbel.
	private const OTHER_USER        = array(
		'username' => 'knabbelother',
		'password' => 'AndereRedacteur1',
	);
	private const DELETED_ELSEWHERE = 'The story for this post was deleted in Babbel, maybe not by Knabbel. To send it again, restore it in Babbel.';

	/**
	 * Session cookies of the independent Babbel clients, keyed by 'admin' and 'other'.
	 *
	 * @var array<string, array<int, WP_Http_Cookie>>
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
		$this->run_case(
			'E2E-001',
			'recurring queue, credential snapshots, Babbel authentication and the plugin Babbel user',
			$this->test_queue_and_authentication( ... )
		);
		$this->run_case( 'E2E-002', 'a save only queues a run; publishing creates exactly one complete story', $this->test_published_story_creation( ... ) );
		$this->run_case(
			'E2E-003',
			'a title edit sends the title, a same-day date edit sends nothing, a new day sends a new window',
			$this->test_edits( ... )
		);
		$this->run_case( 'E2E-004', 'a scheduled post published by cron keeps a date edited in Babbel', $this->test_cron_publish_keeps_babbel_date( ... ) );
		$this->run_case(
			'E2E-005',
			'switching off deletes the story; switching on restores it with a recomputed window',
			$this->test_switch_off_and_on( ... )
		);
		$this->run_case(
			'E2E-006',
			'a story someone else deleted in Babbel stays deleted until it is restored there',
			$this->test_deleted_by_someone_else( ... )
		);
		$this->run_case( 'E2E-007', 'a restore does not undo a delete made after its delete event was read', $this->test_restore_delete_event_mismatch( ... ) );
		$this->run_case( 'E2E-008', 'trash deletes the story, untrash keeps it deleted, publishing again restores it', $this->test_trash_and_restore( ... ) );
		$this->run_case( 'E2E-009', 'deleting a post for good deletes its story', $this->test_hard_delete( ... ) );
		$this->run_case( 'E2E-010', 'AI failures retry with backoff, except when AI is not available', $this->test_ai_failure( ... ) );
		$this->run_case(
			'E2E-011',
			'a create whose answer was lost is adopted without a second story; a story of another site is not',
			$this->test_lost_create_answer( ... )
		);
		$this->run_case(
			'E2E-012',
			'a transient Babbel failure stores the error and retries with backoff until it passes',
			$this->test_transient_failure( ... )
		);
		$this->run_case( 'E2E-013', 'a run that cannot get the post lock requeues itself', $this->test_lock_conflict( ... ) );
		$this->run_case( 'E2E-014', 'a run honours an edit or a switch-off made during the AI call', $this->test_edit_during_ai_call( ... ) );
		$this->run_case(
			'E2E-015',
			'the sync error REST field is edit-only and says pending while a run is due; the metabox shows the queue',
			$this->test_sync_error_visibility( ... )
		);
		$this->run_case(
			'E2E-016',
			'legacy states and queued actions are migrated without calling Babbel; a legacy story ID is still deleted',
			$this->test_legacy_migration( ... )
		);
		$this->run_case( 'E2E-017', 'a title with a backslash survives', $this->test_backslash_title( ... ) );
		$this->run_case( 'E2E-018', 'few-shot queue learns editor changes', $this->test_few_shot_sync( ... ) );
		$this->run_case(
			'E2E-020',
			'with its update setting off, a title or date change in WordPress is not sent; a restore still gets a new window',
			$this->test_update_settings( ... )
		);
		$this->run_case( 'E2E-022', 'the speech prompt REST route reads and replaces only an unchanged prompt', $this->test_speech_prompt_rest( ... ) );
		$this->run_case(
			'E2E-023',
			'a text and breaking flag set in the radio text panel reach Babbel with the next run, and keep the AI text',
			$this->test_radio_text_edits( ... )
		);
		$this->run_case(
			'E2E-024',
			'saving the radio text over a newer Babbel text is refused until the editor overwrites it',
			$this->test_radio_text_conflict( ... )
		);
		$this->run_case(
			'E2E-025',
			'a speech text generated before publication creates the story, and generating again replaces the AI text',
			$this->test_radio_text_generate( ... )
		);
		$this->run_case(
			'E2E-026',
			'a text Babbel changed after the save is held back by the run until the editor settles it; two editors cannot overwrite each other',
			$this->test_radio_text_run_conflict( ... )
		);
		$this->run_case(
			'E2E-027',
			'a story deleted by switching off is restored with the text generated and edited meanwhile',
			$this->test_radio_text_restore( ... )
		);
		$this->run_case(
			'E2E-028',
			'a recording is flagged, generating is limited, pages are refused and the sweep finds a missed choice',
			$this->test_radio_text_edge_cases( ... )
		);
		$this->run_case(
			'E2E-029',
			'roles get the radio news capabilities once, and the routes, the meta box, the post meta and the prompt each ask for theirs',
			$this->test_capabilities( ... )
		);
		$this->run_case(
			'E2E-030',
			'the comparison reads this site\'s stories in one cached list call, rates each one, and says so when Babbel is down',
			$this->test_comparison( ... )
		);
		// Deactivation comes after the scenarios that need the plugin active; the sweep scenario activates it again.
		$this->run_case( 'E2E-019', 'deactivation clears sessions, caches and scheduled actions', $this->test_deactivation_cleanup( ... ) );
		$this->run_case(
			'E2E-021',
			'the hourly sweep queues the runs that were missed, also of a post deleted for good, and no others',
			$this->test_reconcile_sweep( ... )
		);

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
		KnabbelWP\babbel_clear_session_cache();
		$result = KnabbelWP\babbel_test_connection();
		$this->assert_same( true, $result['success'], 'Valid Babbel credentials must connect.' );
		$this->assert_same( true, str_contains( $result['message'], 'admin' ), 'Connection result must identify the authenticated user.' );
		$this->assert_same(
			$this->babbel_user_id( 'admin' ),
			KnabbelWP\babbel_current_session()['id'] ?? null,
			'The plugin must know its Babbel user, so its own deletes can be undone.'
		);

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
		$response = fn( int $code, string $detail, string $retry_after = '' ): array
			=> $this->http_response( $code, (string) wp_json_encode( array( 'detail' => $detail ) ), array( 'retry-after' => $retry_after ) );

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
	 * Verifies that saves only queue a run, and the complete publish flow.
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

		$this->assert_same( 0, $this->story_action_count( $post_id ), 'An enabled draft must not queue a run.' );
		$plain_id = $this->create_draft( 'E2E zonder radionieuws', 'Een gewoon bericht zonder radionieuws kost geen Babbel-aanroep.' );
		$this->update_post( $plain_id, array( 'post_status' => 'publish' ) );
		$this->assert_same( 0, $this->story_action_count( $plain_id ), 'A published post without Radio News must not queue a run.' );

		$calls = $this->babbel_calls(
			function () use ( $post_id, $title ): void {
				$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
				$this->update_post( $post_id, array( 'post_title' => $title ) );
			}
		);
		$this->assert_same( array(), $calls, 'A save must not call Babbel.' );
		$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), 'A save must not write the story state.' );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'Publishing must queue one run, also after repeated saves.' );

		$dates_before = KnabbelWP\calculate_story_dates( 'now' );
		$this->run_story( $post_id );
		$dates_after = KnabbelWP\calculate_story_dates( 'now' );
		$state       = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( StoryStatus::Sent->value, $state['status'] ?? null, 'The run must mark a created story sent.' );
		$this->assert_same( self::GENERATED_TEXT, $state['generated_speech_text'] ?? null, 'The generated speech text must be persisted.' );
		$ai_request = get_option( 'knabbel_e2e_ai_last_request', array() );
		$this->assert_same( 2000, $ai_request['max_output_tokens'] ?? null, 'The native AI request must retain the output token limit.' );
		$this->assert_same(
			true,
			str_contains( (string) ( $ai_request['instructions'] ?? '' ), 'Het is ' . wp_date( 'Y' ) . '.' ),
			'The default prompt must state the current year.'
		);
		$this->assert_same( 'gpt-4.1', $ai_request['model'] ?? null, 'The native AI request must use the configured model preference.' );
		$request_messages = $ai_request['input'] ?? array();
		$this->assert_same( true, is_array( $request_messages ), 'The native AI request input must contain structured messages.' );
		$this->assert_same(
			array(
				array(
					'user',
					sprintf( KnabbelWP\AI_EXAMPLE_PROMPT, 'VOORBEELD DAT DE REDACTIE DIRECT HEEFT GEACCEPTEERD' )
						. "\n\n" . sprintf( KnabbelWP\AI_ARTICLE_PROMPT, $accepted_example_input ),
				),
				array( 'assistant', $accepted_example_output ),
				array(
					'user',
					sprintf( KnabbelWP\AI_EXAMPLE_PROMPT, 'VOORBEELD DAT DE REDACTIE HEEFT AANGEPAST' )
						. "\n\n" . sprintf( KnabbelWP\AI_ARTICLE_PROMPT, $example_input ),
				),
				array( 'assistant', $example_output ),
				array( 'user', sprintf( KnabbelWP\AI_ARTICLE_PROMPT, $content ) ),
			),
			array_map(
				static fn( array $message ): array => array( $message['role'] ?? null, $message['content'][0]['text'] ?? null ),
				$request_messages
			),
			'The AI request must hold the labeled examples in order, without the current post, and then the article.'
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
		$this->assert_same( (string) $post_id, $story['external_id'] ?? null, 'Babbel must receive the post ID as external ID.' );
		$this->assert_same(
			get_option( 'siteurl' ) . '/wp-admin/post.php?post=' . $post_id . '&action=edit',
			$story['external_url'] ?? null,
			'Babbel must receive the edit link, also from a run without a user.'
		);

		$this->assert_same(
			array(),
			$this->babbel_writes( fn() => KnabbelWP\reconcile_story( $post_id ) ),
			'A run without a change must not write to Babbel.'
		);
		$this->assert_same( 1, $this->count_babbel_stories_by_title( $title ), 'Running again must not create a second story.' );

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
	 * Verifies which post edits reach Babbel.
	 */
	private function test_edits(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E bewerkingen', 'Een gepubliceerd artikel dat de redactie daarna nog aanpast.' );
		$edited_text                = 'Dit is de door de redactie aangepaste Babbel-speechtekst die behouden moet blijven.';
		$this->update_in_babbel( $story_id, array( 'text' => $edited_text ) );

		$this->update_post( $post_id, array( 'post_content' => 'De inhoud verandert, maar de spreektekst in Babbel blijft.' ) );
		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_story( $post_id ) ), 'A content edit must not write to Babbel.' );
		$this->assert_same( $edited_text, $this->get_babbel_story( $story_id )['text'] ?? null, 'A content edit must keep the edited speech text.' );

		$this->update_post( $post_id, array( 'post_title' => 'E2E bewerkingen nieuwe titel' ) );
		$this->assert_same(
			array( array( 'PUT /stories/' . $story_id, array( 'title' => 'E2E bewerkingen nieuwe titel' ) ) ),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'A title edit must send only the title.'
		);
		$this->assert_same( 'E2E bewerkingen nieuwe titel', $this->get_babbel_story( $story_id )['title'] ?? null, 'Babbel must get the new title.' );

		$same_day = substr( (string) get_post_field( 'post_date', $post_id ), 0, 10 ) . ' 00:00:01';
		$this->update_post(
			$post_id,
			array(
				'post_date'     => $same_day,
				'post_date_gmt' => get_gmt_from_date( $same_day ),
				'edit_date'     => true,
			)
		);
		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_story( $post_id ) ), 'A new time on the same day must not write to Babbel.' );

		$date = $this->future_post_date( 5 );
		$this->schedule_post( $post_id, $date );
		$window = KnabbelWP\calculate_story_dates( $date );
		$this->assert_same(
			array( array( 'PUT /stories/' . $story_id, $this->sorted( $window ) ) ),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'A new day must send only the window of that day.'
		);
		$this->assert_story_window( $story_id, $date, 'Babbel must get the window of the new day.' );
	}

	/**
	 * Verifies that publishing a scheduled post sends nothing, so a date an editor set in Babbel stays.
	 */
	private function test_cron_publish_keeps_babbel_date(): void {
		$post_id = $this->create_enabled_draft( 'E2E gepland door cron', 'Een gepland artikel dat cron later publiceert.' );
		$date    = $this->future_post_date( 10 );
		$this->schedule_post( $post_id, $date );
		$this->assert_same( 'future', get_post_status( $post_id ), 'Precondition: the post must be scheduled.' );
		$this->run_story( $post_id );
		$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );
		$this->assert_story_window( $story_id, $date, 'A scheduled story must get the window of its publish day.' );

		$editor_window = KnabbelWP\calculate_story_dates( $this->future_post_date( 20 ) );
		$this->update_in_babbel( $story_id, array_intersect_key( $editor_window, array_flip( array( 'start_date', 'end_date' ) ) ) );

		wp_publish_post( $post_id );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'Publishing by cron must queue a run.' );
		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_story( $post_id ) ), 'Publishing a scheduled post must not write to Babbel.' );
		$this->assert_story_window( $story_id, $this->future_post_date( 20 ), 'The date an editor set in Babbel must stay.' );
		$this->assert_story_status( $post_id, StoryStatus::Sent, 'The story must stay sent.' );
	}

	/**
	 * Verifies switching Radio News off and on, through the meta hooks of a delete and an add.
	 */
	private function test_switch_off_and_on(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E uit- en aanzetten', 'Radionieuws gaat uit en weer aan.' );
		// Published days ago, so a restore that took the post day would send a window in the past.
		$this->schedule_post( $post_id, wp_date( 'Y-m-d H:i:s', strtotime( '-4 days' ) ) );
		$this->run_story( $post_id );
		// As if the story was made days ago: its window has passed, so a restore must work it out again.
		$this->update_in_babbel(
			$story_id,
			array(
				'start_date' => wp_date( 'Y-m-d', strtotime( '-4 days' ) ),
				'end_date'   => wp_date( 'Y-m-d', strtotime( '-3 days' ) ),
			)
		);

		$calls = $this->babbel_calls( fn() => delete_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY ) );
		$this->assert_same( array( array(), 1 ), array( $calls, $this->story_action_count( $post_id ) ), 'Switching off must only queue a run.' );
		$this->run_story( $post_id );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Deleted->value, 'Story deleted from Babbel', $story_id ),
			array( $state['status'] ?? null, $state['message'] ?? null, $state['story_id'] ?? null ),
			'Switching off must delete the story and keep its ID.'
		);
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
		$event = $this->latest_delete_event( $story_id );
		$this->assert_same( $this->babbel_user_id( 'admin' ), $event['user_id'] ?? null, 'Precondition: the plugin account must have made the delete.' );

		add_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1, true );
		$before = KnabbelWP\calculate_story_dates( 'now' );
		$writes = $this->babbel_writes( fn() => $this->run_story( $post_id ) );
		$after  = KnabbelWP\calculate_story_dates( 'now' );
		// Midnight can pass during the run; the window of either day is right.
		$window = ( $writes[0][1]['start_date'] ?? null ) === $after['start_date'] ? $after : $before;
		$this->assert_same(
			array(
				array(
					'PATCH /stories/' . $story_id,
					$this->sorted(
						array(
							'deleted_at'      => '',
							'delete_event_id' => $event['id'] ?? null,
						) + $window
					),
				),
			),
			$writes,
			'Switching on must restore the own delete, checked against its delete event, with the window of today.'
		);
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Sent->value, 'Story restored in Babbel', null ),
			array( $state['status'] ?? null, $state['message'] ?? null, $state['last_sync_error'] ?? null ),
			'The restored story must be sent without an error.'
		);
		$this->assert_story_dates_in_window( $this->get_babbel_story( $story_id ), $before, $after, 'The restored story must get the window of today.' );
	}

	/**
	 * Verifies that the plugin leaves a story alone that another Babbel user deleted.
	 */
	private function test_deleted_by_someone_else(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E elders verwijderd', 'Een redacteur verwijdert het verhaal in Babbel.' );
		$this->delete_in_babbel( $story_id, 'other' );

		$this->update_post( $post_id, array( 'post_title' => 'E2E elders verwijderd bijgewerkt' ) );
		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_story( $post_id ) ), 'A story someone else deleted must not be restored.' );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Deleted->value, 'restore', self::DELETED_ELSEWHERE, false ),
			array( $state['status'] ?? null, ...$this->error_fields( $state, 'operation', 'message', 'retry' ) ),
			'The editor must learn the story was deleted elsewhere, without a retry.'
		);
		$this->assert_same( 0, $this->story_action_count( $post_id ), 'A delete by someone else must not be retried.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );

		$this->restore_in_babbel( $story_id, 'other' );
		$this->update_post( $post_id, array() );
		$this->run_story( $post_id );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Sent->value, null ),
			array( $state['status'] ?? null, $state['last_sync_error'] ?? null ),
			'Once restored in Babbel, the next run must mark the story sent again.'
		);
		$this->assert_same( 'E2E elders verwijderd bijgewerkt', $this->get_babbel_story( $story_id )['title'] ?? null, 'The title edit must follow.' );
	}

	/**
	 * Verifies that Babbel refuses a restore whose delete event is no longer the current deletion.
	 */
	private function test_restore_delete_event_mismatch(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E herstel te laat', 'Een ander verwijdert het verhaal opnieuw tijdens het herstel.' );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->run_story( $post_id );
		$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Precondition: the plugin must have deleted the story.' );

		// Between the audit read and the restore, another user restores the story and deletes it again.
		$url     = self::BABBEL_BASE_URL . '/stories/' . $story_id;
		$between = function ( false|array|WP_Error $pre, array $args, string $request_url ) use ( &$between, $url, $story_id ): false|array|WP_Error {
			if ( $url === $request_url && 'PATCH' === ( $args['method'] ?? '' ) && empty( $args['headers'][ self::CLIENT_HEADER ] ) ) {
				remove_filter( 'pre_http_request', $between, 5 );
				$this->restore_in_babbel( $story_id, 'other' );
				$this->delete_in_babbel( $story_id, 'other' );
			}
			return $pre;
		};
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
		add_filter( 'pre_http_request', $between, 5, 3 );
		try {
			$this->run_story( $post_id );
		} finally {
			remove_filter( 'pre_http_request', $between, 5 );
		}
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
		$this->assert_same( $this->babbel_user_id( 'other' ), $this->latest_delete_event( $story_id )['user_id'] ?? null, 'The later delete must stay.' );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'A refused restore must queue a run that reads the new delete.' );

		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_story( $post_id ) ), 'The next run must not restore the later delete.' );
		$this->assert_same(
			self::DELETED_ELSEWHERE,
			KnabbelWP\get_story_state( $post_id )['last_sync_error']['message'] ?? null,
			'The next run must report the delete by someone else.'
		);
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
	}

	/**
	 * Verifies trash and untrash synchronization.
	 */
	private function test_trash_and_restore(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E prullenbak', 'Een gepubliceerd artikel wordt verwijderd en daarna veilig teruggezet.' );

		wp_trash_post( $post_id );
		$this->run_story( $post_id );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Deleted->value, 'Story deleted (post trashed)' ),
			array( $state['status'] ?? null, $state['message'] ?? null ),
			'Trashing must delete the story.'
		);
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );

		wp_untrash_post( $post_id );
		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_story( $post_id ) ), 'Untrash returns a draft, so the story must stay deleted.' );
		$this->assert_story_status( $post_id, StoryStatus::Deleted, 'Untrash must keep the story deleted.' );

		$date = $this->future_post_date( 10 );
		$this->schedule_post( $post_id, $date );
		$this->run_story( $post_id );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Sent->value, $story_id ),
			array( $state['status'] ?? null, $state['story_id'] ?? null ),
			'Scheduling must restore the same story.'
		);
		$this->assert_story_window( $story_id, $date, 'A restored story must get the window of the new date.' );
	}

	/**
	 * Verifies that deleting a post for good deletes its story.
	 */
	private function test_hard_delete(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E definitief verwijderd', 'Een bericht dat voorgoed verdwijnt, neemt zijn verhaal mee.' );
		$this->assert_same( array(), $this->babbel_calls( fn() => wp_delete_post( $post_id, true ) ), 'Deleting a post must not call Babbel in the request.' );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'Deleting a post with a story must queue one run.' );
		$this->run_story( $post_id );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
		$this->assert_same( $this->babbel_user_id( 'admin' ), $this->latest_delete_event( $story_id )['user_id'] ?? null, 'The plugin must delete the story.' );
	}

	/**
	 * Verifies AI failures without remote side effects.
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
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Error->value, 'Speech text generation is not available. Ask an administrator to check the AI settings.', false, 0 ),
			array( $state['status'] ?? null, ...$this->error_fields( $state, 'message', 'retry' ), $this->story_action_count( $post_id ) ),
			'Without a working AI setup, the error must say so and nothing may retry.'
		);
		$this->assert_same( 0, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), 'Unsupported text generation must not call the provider.' );

		// Failed support checks (a short outage) are retried; only when all of them fail is it "not available".
		// Each attempt runs the filter for its support check and, if supported, for its request.
		$post_id = $this->create_enabled_draft( $title . ' even weg', 'Een korte storing bij de support-check moet opnieuw geprobeerd worden.' );
		$checks  = 0;
		$block   = static function ( bool $prevent ) use ( &$checks ): bool {
			return ++$checks <= 2 ? true : $prevent;
		};
		add_filter( 'wp_ai_client_prevent_prompt', $block );
		try {
			$this->publish_and_process( $post_id );
		} finally {
			remove_filter( 'wp_ai_client_prevent_prompt', $block );
		}
		$this->assert_story_status( $post_id, StoryStatus::Sent, 'Two failed support checks must be retried.' );
		$this->assert_same(
			array( 1, 4 ),
			array( (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), $checks ),
			'Two blocked checks, then one check and one request.'
		);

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
		$this->assert_same(
			array( 1, 4 ),
			array( (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), $checks ),
			'Only the second attempt may reach the provider.'
		);
		$this->assert_same(
			'Could not generate speech text',
			KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) )['message'] ?? null,
			'A failed request followed by failed support checks must not say "not available".'
		);

		update_option( 'knabbel_e2e_ai_call_count', 0, false );
		$post_id = $this->create_enabled_draft( $title, 'De AI-provider faalt deterministisch zodat foutafhandeling en retries aantoonbaar blijven.' );
		try {
			$this->publish_and_process( $post_id );
		} finally {
			update_option( 'knabbel_e2e_ai_mode', 'success', false );
		}
		$this->assert_same( 3, (int) get_option( 'knabbel_e2e_ai_call_count', 0 ), 'The AI provider must be attempted exactly three times.' );
		$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), 'AI provider failure must not create a Babbel story.' );
		$error = KnabbelWP\get_story_sync_error( KnabbelWP\get_story_state( $post_id ) );
		$this->assert_same(
			array( StoryStatus::Error->value, 'create', 'Could not generate speech text', true ),
			array( KnabbelWP\get_story_state( $post_id )['status'] ?? null, $error['operation'] ?? null, $error['message'] ?? null, $error['retry'] ?? null ),
			'A failed AI request must store a create error that trying again can fix.'
		);
		$this->assert_same(
			'Could not generate speech text',
			$this->get_sync_warning_field( $post_id ),
			'The editor must see the AI failure while the retry waits.'
		);

		$this->run_retry( $post_id, MINUTE_IN_SECONDS );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Sent->value, null ),
			array( $state['status'] ?? null, $state['last_sync_error'] ?? null ),
			'The retry must create the story and clear the error.'
		);
		$this->assert_same( 1, $this->count_babbel_stories_by_title( $title ), 'The retry must create one story.' );
	}

	/**
	 * Verifies that a story made by a create whose answer was lost is adopted, and one of another site is not.
	 */
	private function test_lost_create_answer(): void {
		$post_id = $this->create_enabled_draft( 'E2E antwoord kwijt', 'Babbel maakt het verhaal aan, maar het antwoord komt nooit aan.' );
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		$lose = fn( array|WP_Error $response, array $args, string $url ): array|WP_Error => self::BABBEL_BASE_URL . '/stories' === $url
			&& 201 === wp_remote_retrieve_response_code( $response ) ? $this->http_response( 502, 'Bad Gateway' ) : $response;
		add_filter( 'http_response', $lose, 10, 3 );
		try {
			$this->run_story( $post_id );
		} finally {
			remove_filter( 'http_response', $lose, 10 );
		}
		$this->assert_same( 'create', KnabbelWP\get_story_state( $post_id )['last_sync_error']['operation'] ?? null, 'Precondition: the create must fail.' );
		$story_ids = $this->story_ids_by_external_id( $post_id );
		$this->assert_same( 1, count( $story_ids ), 'Precondition: Babbel must have created the story.' );

		// The title changes before the retry. The retry's lookup misses the story, so its create hits the duplicate.
		$this->update_post( $post_id, array( 'post_title' => 'E2E antwoord kwijt bijgewerkt' ) );
		$misses = 1;
		$miss   = function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$misses ): false|array|WP_Error {
			return str_contains( $url, 'filter[external_id]' ) && $misses-- > 0 ? $this->http_response( 200, '{"data":[]}' ) : $pre;
		};
		add_filter( 'pre_http_request', $miss, 5, 3 );
		try {
			$writes = $this->babbel_writes( fn() => $this->run_story( $post_id ) );
		} finally {
			remove_filter( 'pre_http_request', $miss, 5 );
		}
		$this->assert_same(
			array( 'POST /stories', 'PUT /stories/' . $story_ids[0] ),
			array_column( $writes, 0 ),
			'The retry must adopt the existing story after the duplicate.'
		);
		$this->assert_same(
			array( 'title' => 'E2E antwoord kwijt bijgewerkt' ),
			$writes[1][1] ?? null,
			'Only the title changed since the lost create may be sent.'
		);
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( StoryStatus::Sent->value, $story_ids[0], null ),
			array( $state['status'] ?? null, $state['story_id'] ?? null, $state['last_sync_error'] ?? null ),
			'The adopted story must be sent without an error.'
		);
		$this->assert_same( $story_ids, $this->story_ids_by_external_id( $post_id ), 'Babbel must still have one story for the post.' );
		as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $post_id ), self::ACTION_GROUP );

		// The same post ID from another WordPress site.
		$post_id    = $this->create_enabled_draft( 'E2E andere site', 'Een verhaal met dit bericht-ID hoort bij een andere site.' );
		$other_site = fn( false|array|WP_Error $pre, array $args, string $url ): false|array|WP_Error => str_contains( $url, 'filter[external_id]' )
			? $this->http_response(
				200,
				(string) wp_json_encode(
					array(
						'data' => array(
							array(
								'id'           => (int) $story_ids[0],
								'external_id'  => (string) $post_id,
								'external_url' => 'https://other.example/wp-admin/post.php?post=' . $post_id . '&action=edit',
								'deleted_at'   => null,
							),
						),
					)
				)
			)
			: $pre;
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		add_filter( 'pre_http_request', $other_site, 5, 3 );
		try {
			$writes = $this->babbel_writes( fn() => $this->run_story( $post_id ) );
		} finally {
			remove_filter( 'pre_http_request', $other_site, 5 );
		}
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( array(), null, false, 0 ),
			array( $writes, $state['story_id'] ?? null, $state['last_sync_error']['retry'] ?? null, $this->story_action_count( $post_id ) ),
			'A story of another site must not be taken over or retried.'
		);
	}

	/**
	 * Verifies backoff retries after transient failures, the retry cap, and that a retry resends an unconfirmed title.
	 */
	private function test_transient_failure(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E tijdelijke fout', 'Babbel is even onbereikbaar terwijl de titel verandert.' );
		$story_url                  = self::BABBEL_BASE_URL . '/stories/' . $story_id;
		$failures                   = array();
		$fail                       = function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$failures, $story_url ): false|array|WP_Error {
			if ( $story_url !== $url || 'PUT' !== ( $args['method'] ?? '' ) || ! empty( $args['headers'][ self::CLIENT_HEADER ] ) || array() === $failures ) {
				return $pre;
			}
			return array_shift( $failures );
		};
		add_filter( 'pre_http_request', $fail, 5, 3 );
		try {
			$failures = array( $this->http_response( 503, '{"detail":"E2E down"}' ) );
			$this->update_post( $post_id, array( 'post_title' => 'E2E tijdelijke fout nieuw' ) );
			$this->run_story( $post_id );
			$state = KnabbelWP\get_story_state( $post_id );
			$this->assert_same(
				array( 'update', 'API error: HTTP 503 - E2E down', true, 1 ),
				array( ...$this->error_fields( $state, 'operation', 'message', 'retry' ), $state['attempts'] ?? null ),
				'A 503 must store the error and count the attempt.'
			);
			$this->assert_same(
				'API error: HTTP 503 - E2E down',
				$this->get_sync_warning_field( $post_id ),
				'The editor must see the error while the retry waits.'
			);

			$this->assert_retry_delay( $post_id, MINUTE_IN_SECONDS );

			// The title goes back in WordPress while the failed update may have reached Babbel, so the retry sends it.
			$this->update_post( $post_id, array( 'post_title' => 'E2E tijdelijke fout' ) );
			$this->assert_same( 2, $this->story_action_count( $post_id ), 'A save must queue a run now next to the waiting retry.' );
			as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $post_id ), self::ACTION_GROUP );
			KnabbelWP\queue_reconcile( $post_id, MINUTE_IN_SECONDS );

			$failures = array( new WP_Error( 'http_request_failed', 'E2E no answer' ) );
			$this->run_retry( $post_id, MINUTE_IN_SECONDS );
			$this->assert_same( 2, KnabbelWP\get_story_state( $post_id )['attempts'] ?? null, 'No answer must count as a transient failure.' );

			// The last attempt queues no more retries.
			$state             = KnabbelWP\get_story_state( $post_id );
			$state['attempts'] = KnabbelWP\MAX_ATTEMPTS - 1;
			KnabbelWP\save_story_state( $post_id, $state );
			$failures = array( $this->http_response( 503, '{"detail":"E2E down"}' ) );
			$this->run_retry( $post_id, 2 * MINUTE_IN_SECONDS );
			$this->assert_same( 0, $this->story_action_count( $post_id ), 'The last attempt must not queue another retry.' );

			// A rejected update cannot pass by waiting, so it is not retried.
			$failures = array( $this->http_response( 422, '{"detail":"E2E rejected"}' ) );
			$this->update_post( $post_id, array() );
			$this->run_story( $post_id );
			$state = KnabbelWP\get_story_state( $post_id );
			$this->assert_same(
				array( 'API error: HTTP 422 - E2E rejected', null, 0 ),
				array( $state['last_sync_error']['message'] ?? null, $state['attempts'] ?? null, $this->story_action_count( $post_id ) ),
				'A 422 must store the error without a retry.'
			);
		} finally {
			remove_filter( 'pre_http_request', $fail, 5 );
		}

		$this->update_post( $post_id, array() );
		$this->assert_same(
			array( array( 'PUT /stories/' . $story_id, array( 'title' => 'E2E tijdelijke fout' ) ) ),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'The next run must send the title the failed update left unconfirmed.'
		);
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( null, null ),
			array( $state['last_sync_error'] ?? null, $state['attempts'] ?? null ),
			'A run that passes must clear the error and the count.'
		);
		$this->assert_same( 'E2E tijdelijke fout', $this->get_babbel_story( $story_id )['title'] ?? null, 'Babbel must have the current title.' );

		// A wrong password does not pass by waiting either.
		$this->configure_plugin( 'wrong-e2e-password' );
		try {
			$this->update_post( $post_id, array() );
			$this->run_story( $post_id );
		} finally {
			$this->configure_plugin();
		}
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same(
			array( 'Login failed: API error: HTTP 401 - Invalid username or password', null, 0 ),
			array( $state['last_sync_error']['message'] ?? null, $state['attempts'] ?? null, $this->story_action_count( $post_id ) ),
			'Wrong credentials must store the error without a retry.'
		);
		$this->assert_same(
			false,
			str_contains( (string) wp_json_encode( get_option( 'knabbel_recent_errors', array() ) ), 'wrong-e2e-password' ),
			'Persistent diagnostics must never contain the Babbel password.'
		);
	}

	/**
	 * Verifies that a run requeues itself while another run holds the post.
	 */
	private function test_lock_conflict(): void {
		global $wpdb;

		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E slot bezet', 'Twee runs voor hetzelfde bericht wachten op elkaar.' );
		$this->update_post( $post_id, array( 'post_title' => 'E2E slot bezet nieuw' ) );

		// Another run, on its own database connection.
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = KnabbelWP\reconcile_lock_name( $post_id );
		$this->assert_same(
			'1',
			(string) $other->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ),
			'Precondition: the other run must hold the lock.'
		);
		try {
			$this->assert_same( array(), $this->babbel_calls( fn() => $this->run_story( $post_id ) ), 'A run without the lock must not call Babbel.' );
		} finally {
			$other->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		$this->run_retry( $post_id, MINUTE_IN_SECONDS );
		$this->assert_same( 'E2E slot bezet nieuw', $this->get_babbel_story( $story_id )['title'] ?? null, 'The requeued run must send the change.' );
	}

	/**
	 * Verifies that a run reads the post again after the AI call.
	 */
	private function test_edit_during_ai_call(): void {
		$title   = 'E2E uitgezet tijdens generatie';
		$post_id = $this->process_with_edit_during_ai_call( $title, fn( int $id ) => update_post_meta( $id, self::SEND_TO_BABBEL_META_KEY, 0 ) );
		$this->assert_same( array(), KnabbelWP\get_story_state( $post_id ), 'A post switched off during generation must have no state.' );
		$this->assert_same( 0, $this->count_babbel_stories_by_title( $title ), 'A post switched off during generation must not get a story.' );
		$this->assert_same(
			array(),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'The run queued by the switch-off must have nothing to do.'
		);

		$title   = 'E2E artikel herschreven tijdens generatie';
		$post_id = $this->process_with_edit_during_ai_call(
			$title,
			fn( int $id ) => $this->update_post( $id, array( 'post_content' => 'Het artikel is herschreven.' ) )
		);
		$this->assert_same(
			array( 0, StoryStatus::Processing->value ),
			array( $this->count_babbel_stories_by_title( $title ), KnabbelWP\get_story_state( $post_id )['status'] ?? null ),
			'A post whose article changed during generation must not get a story from the old article.'
		);
		$this->run_story( $post_id );
		$this->assert_same( 1, $this->count_babbel_stories_by_title( $title ), 'The next run must make the story from the new article.' );

		$date     = $this->future_post_date( 10 );
		$post_id  = $this->process_with_edit_during_ai_call(
			'E2E herpland tijdens generatie',
			fn( int $id ) => $this->update_post(
				$id,
				array(
					'post_title'    => 'E2E herpland met nieuwe titel',
					'post_date'     => $date,
					'post_date_gmt' => get_gmt_from_date( $date ),
					'edit_date'     => true,
				)
			)
		);
		$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );
		$this->assert_same(
			'E2E herpland met nieuwe titel',
			$this->get_babbel_story( $story_id )['title'] ?? null,
			'The story must get the title the post has after generation.'
		);
		$this->assert_story_window( $story_id, $date, 'A post rescheduled during generation must get the window of its new date.' );
		$this->assert_same(
			array(),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'The run queued by the edit must have nothing left to send.'
		);
	}

	/**
	 * Publishes and processes a post while an editor changes it during the AI call.
	 *
	 * @param string   $title Post title.
	 * @param callable $edit  Receives the post ID while the AI request is in flight.
	 * @return int Post ID.
	 */
	private function process_with_edit_during_ai_call( string $title, callable $edit ): int {
		$post_id = $this->create_enabled_draft( $title, 'Een redacteur past dit artikel aan terwijl de spreektekst wordt gemaakt.' );
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );

		$filter = static function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$filter, $edit, $post_id ): false|array|WP_Error {
			if ( 'https://api.openai.com/v1/responses' === $url ) {
				remove_filter( 'pre_http_request', $filter, 5 );
				$edit( $post_id );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $filter, 5, 3 );
		try {
			$this->run_story( $post_id );
		} finally {
			remove_filter( 'pre_http_request', $filter, 5 );
		}
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'The edit during the run must queue another run.' );

		return $post_id;
	}

	/**
	 * Verifies when an editor sees the sync error, and the queue status in the debug metabox.
	 */
	private function test_sync_error_visibility(): void {
		$post_id = $this->create_draft( 'E2E syncfout in REST', 'Het blokeditorveld toont de laatste syncfout.' );
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		KnabbelWP\save_story_state(
			$post_id,
			array(
				'status'          => StoryStatus::Sent->value,
				'story_id'        => '999999',
				'last_sync_error' => KnabbelWP\build_story_sync_error( 'E2E REST failure', 'update' ),
			)
		);

		$get = fn( string $context, string $fields = '' ): array => $this->rest_post_data( $post_id, $context, $fields );

		$previous_user = get_current_user_id();
		wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
		$args = array( 'post_id' => $post_id );
		try {
			$warning = array(
				'message' => 'E2E REST failure',
				'retry'   => true,
			);
			$this->assert_same( $warning, $get( 'edit' )['knabbel_sync_error'] ?? null, 'An editor must get the error and its retry flag.' );
			$this->assert_same(
				$warning,
				$get( 'edit', 'knabbel_sync_error' )['knabbel_sync_error'] ?? null,
				'Only asking for the field must still give the error.'
			);
			$this->assert_same( false, array_key_exists( 'knabbel_sync_error', $get( 'view' ) ), 'The view context must not show the sync error.' );

			// A run that is due, or running, has not failed yet; one more than 10 minutes late is not happening.
			$pending = array( 'pending' => true );
			$cases   = array(
				'due now'          => array( time(), false, $pending ),
				'running'          => array( time(), true, $pending ),
				'15 minutes late'  => array( time() - 15 * MINUTE_IN_SECONDS, false, $warning ),
				'waiting a minute' => array( time() + MINUTE_IN_SECONDS, false, $warning ),
			);
			foreach ( $cases as $name => list( $at, $running, $expected ) ) {
				$action_id = as_schedule_single_action( $at, self::STORY_HOOK, $args, self::ACTION_GROUP );
				if ( $running ) {
					ActionScheduler_Store::instance()->log_execution( $action_id );
				}
				try {
					$this->assert_same( $expected, $get( 'edit' )['knabbel_sync_error'] ?? null, 'Sync error with a run ' . $name . '.' );
					$metabox = $this->render_metabox( $post_id );
					$this->assert_same(
						$running ? array( true, false ) : array( false, true ),
						array( str_contains( $metabox, 'Story action is running' ), str_contains( $metabox, 'Scheduled:' ) ),
						'The debug metabox must show a run ' . $name . '.'
					);
				} finally {
					as_unschedule_all_actions( self::STORY_HOOK, $args, self::ACTION_GROUP );
					ActionScheduler_Store::instance()->mark_failure( $action_id );
				}
			}
			$this->assert_same(
				false,
				str_contains( $this->render_metabox( $post_id ), 'Scheduled:' ),
				'The debug metabox must not show a date without a run.'
			);

			// A change queues a run; the editor gets told to wait for it, then gets its outcome.
			update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );
			$this->assert_same( $pending, $get( 'edit', 'knabbel_sync_error' )['knabbel_sync_error'] ?? null, 'A queued run must say the outcome is coming.' );
			$this->run_story( $post_id );
			$this->assert_same(
				array(
					'message' => 'Babbel has no story linked to this post, so its old story cannot be updated.',
					'retry'   => false,
				),
				$get( 'edit', 'knabbel_sync_error' )['knabbel_sync_error'] ?? null,
				'After the failed run, the editor must get its error.'
			);

			// A post without a story has no run to wait for, so even a stray run is not looked up.
			$plain = $this->create_draft( 'E2E syncfout zonder verhaal', 'Een gewoon bericht zonder Radionieuws.' );
			as_schedule_single_action( time(), self::STORY_HOOK, array( 'post_id' => $plain ), self::ACTION_GROUP );
			try {
				$data = $this->rest_post_data( $plain, 'edit' );
				$this->assert_same(
					array( true, null ),
					array( array_key_exists( 'knabbel_sync_error', $data ), $data['knabbel_sync_error'] ?? null ),
					'A post without a story must get null.'
				);
			} finally {
				as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $plain ), self::ACTION_GROUP );
			}

			// An error stored before 2.1.0 has no flag; saving again can fix most of those.
			$state                    = KnabbelWP\get_story_state( $post_id );
			$state['last_sync_error'] = array_diff_key( KnabbelWP\build_story_sync_error( 'E2E old failure', 'update' ), array( 'retry' => true ) );
			KnabbelWP\save_story_state( $post_id, $state );
			$this->assert_same(
				true,
				$get( 'edit' )['knabbel_sync_error']['retry'] ?? null,
				'An error stored without a flag must count as fixable by saving again.'
			);
		} finally {
			wp_set_current_user( $previous_user );
		}

		// 2023-11-14 22:13:20 UTC in Europe/Amsterdam, with the default date and time formats.
		foreach ( array( 1_700_000_000, '1700000000' ) as $timestamp ) {
			$this->assert_same( 'November 14, 2023 11:13 pm', KnabbelWP\format_stored_datetime( $timestamp ), 'Timestamp must use the site time zone.' );
		}
	}

	/**
	 * Renders the debug metabox status of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string The HTML.
	 */
	private function render_metabox( int $post_id ): string {
		require_once KNABBEL_PLUGIN_DIR . 'includes/admin/metabox.php';
		ob_start();
		KnabbelWP\metabox_render_status( get_post( $post_id ) );
		return (string) ob_get_clean();
	}

	/**
	 * Verifies the migration of story states from before reconciling, and runs queued by an older version.
	 */
	private function test_legacy_migration(): void {
		list( $plain_id, $plain_story )     = $this->create_sent_story( 'E2E oude state', 'Een verhaal uit een oudere versie zonder wachtende wijziging.' );
		list( $pending_id, $pending_story ) = $this->create_sent_story( 'E2E oude state met wijziging', 'Een oud verhaal met een mislukte wijziging.' );
		$scheduled_id                       = $this->create_enabled_draft( 'E2E oude state gepland', 'Een run uit een oudere versie die nog moest beginnen.' );
		$this->update_post( $scheduled_id, array( 'post_status' => 'publish' ) );
		as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $scheduled_id ), self::ACTION_GROUP );

		// The legacy shapes: no synced values, and a failed update that left a pending update.
		$legacy   = static fn( int $id, array $state ) => update_post_meta( $id, self::STATE_META_KEY, $state );
		$legacy(
			$plain_id,
			array(
				'status'   => StoryStatus::Sent->value,
				'story_id' => $plain_story,
				'post_id'  => $plain_id,
			)
		);
		$new_date = $this->future_post_date( 7 );
		// The title and date the failed update could not send; written without hooks, as that save was long ago.
		$GLOBALS['wpdb']->update(
			$GLOBALS['wpdb']->posts,
			array(
				'post_title'    => 'E2E oude state met nieuwe titel',
				'post_status'   => 'future',
				'post_date'     => $new_date,
				'post_date_gmt' => get_gmt_from_date( $new_date ),
			),
			array( 'ID' => $pending_id )
		);
		clean_post_cache( $pending_id );
		$window = KnabbelWP\calculate_story_dates( $new_date );
		$legacy(
			$pending_id,
			array(
				'status'         => StoryStatus::Sent->value,
				'story_id'       => $pending_story,
				'post_id'        => $pending_id,
				'pending_update' => array( 'title' => 'E2E oude state met nieuwe titel' ) + $window,
			)
		);
		$legacy( $scheduled_id, array( 'status' => StoryStatus::Scheduled->value ) );
		// Queued by the older version before the update.
		as_schedule_single_action( time(), self::LEGACY_STORY_HOOK, array( 'post_id' => $pending_id ), self::ACTION_GROUP );

		// A state write that a filter blocks counts as failed, so the pass stays unfinished.
		$block = fn( $check, int $id, string $key ) => $plain_id === $id && self::STATE_META_KEY === $key ? false : $check;
		add_filter( 'update_post_metadata', $block, 10, 3 );
		$this->assert_same( false, KnabbelWP\migrate_story_states(), 'A blocked state write must leave the migration unfinished.' );
		remove_filter( 'update_post_metadata', $block );

		delete_option( 'knabbel_reconcile_states' );
		$calls = $this->babbel_calls( fn() => KnabbelWP\init() );
		$this->assert_same( array(), $calls, 'The migration must not call Babbel.' );
		$this->assert_same( true, (bool) get_option( 'knabbel_reconcile_states' ), 'The migration must run once.' );
		$plain   = KnabbelWP\get_story_state( $plain_id );
		$pending = KnabbelWP\get_story_state( $pending_id );
		$this->assert_same(
			array(
				array(
					'title' => 'E2E oude state',
					'day'   => substr( (string) get_post_field( 'post_date', $plain_id ), 0, 10 ),
				),
				array(
					'title' => null,
					'day'   => null,
				),
				false,
			),
			array( $plain['synced'] ?? null, $pending['synced'] ?? null, array_key_exists( 'pending_update', $pending ) ),
			'The migration must record the sent values, and leave the values of a pending update unsent.'
		);
		$this->assert_same(
			array( 0, 1, 1 ),
			array( $this->story_action_count( $plain_id ), $this->story_action_count( $pending_id ), $this->story_action_count( $scheduled_id ) ),
			'The migration must keep the queued legacy run and queue a run only for a state whose run had not finished.'
		);
		$this->run_story( $scheduled_id );
		$this->assert_story_status( $scheduled_id, StoryStatus::Sent, 'The queued run must create the story of a scheduled legacy state.' );

		$writes = $this->babbel_writes(
			function () use ( $pending_id ): void {
				$this->assert_same(
					1,
					knabbel_e2e_run_due_actions( self::LEGACY_STORY_HOOK, self::ACTION_GROUP, array( 'post_id' => $pending_id ) ),
					'The legacy action must run.'
				);
			}
		);
		$this->assert_same(
			array( array( 'PUT /stories/' . $pending_story, $this->sorted( array( 'title' => 'E2E oude state met nieuwe titel' ) + $window ) ) ),
			$writes,
			'A run queued by an older version must send the pending title and window.'
		);
		$this->assert_same(
			array(),
			$this->babbel_writes( fn() => KnabbelWP\reconcile_story( $plain_id ) ),
			'A migrated state without a pending update must send nothing.'
		);

		// A story from before stories had an external ID: Babbel cannot find it by the post.
		$response = $this->babbel_request(
			'POST',
			'/stories',
			array(
				'title'      => 'E2E verhaal zonder extern ID',
				'text'       => 'Een verhaal uit de tijd voor externe ID’s.',
				'start_date' => wp_date( 'Y-m-d' ),
				'end_date'   => wp_date( 'Y-m-d', strtotime( '+1 day' ) ),
			)
		);
		$this->assert_same( 201, wp_remote_retrieve_response_code( $response ), 'Precondition: Babbel must create the old story.' );
		$old_story = (string) ( json_decode( wp_remote_retrieve_body( $response ), true )['id'] ?? '' );
		$old_id    = $this->create_enabled_draft( 'E2E verhaal zonder extern ID', 'Een verhaal uit de tijd voor externe ID’s.' );
		$this->update_post( $old_id, array( 'post_status' => 'publish' ) );
		KnabbelWP\save_story_state(
			$old_id,
			array(
				'status'   => StoryStatus::Sent->value,
				'story_id' => $old_story,
				'synced'   => array(
					'title' => 'E2E verhaal zonder extern ID',
					'day'   => null,
				),
			)
		);
		$this->run_story( $old_id );
		$error = KnabbelWP\get_story_state( $old_id )['last_sync_error'] ?? array();
		$this->assert_same(
			array( 'Babbel has no story linked to this post, so its old story cannot be updated.', false ),
			array( $error['message'] ?? null, $error['retry'] ?? null ),
			'An old story that the post still wants must get an error without a retry.'
		);
		$this->assert_babbel_response_code( 200, 'GET', '/stories/' . $old_story );
		update_post_meta( $old_id, self::SEND_TO_BABBEL_META_KEY, 0 );
		$this->assert_same(
			array( array( 'DELETE /stories/' . $old_story, null ) ),
			$this->babbel_writes( fn() => $this->run_story( $old_id ) ),
			'An old story that the post no longer wants must be deleted by its stored ID.'
		);
		$this->assert_story_status( $old_id, StoryStatus::Deleted, 'The old story must be marked deleted.' );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $old_story );
	}

	/**
	 * Verifies the settings that let Babbel keep its own title and dates after a story is created.
	 */
	private function test_update_settings(): void {
		$settings = get_option( 'knabbel_settings' );
		try {
			$this->set_update_settings( false, false );
			$post_id = $this->create_enabled_draft( 'E2E eigen velden', 'Babbel houdt de titel en de datums die de redactie daar zet.' );
			$writes  = $this->babbel_writes( fn() => $this->publish_and_process( $post_id ) );
			$this->assert_same(
				array( 1, 'POST /stories', 'E2E eigen velden', true ),
				array(
					count( $writes ),
					$writes[0][0] ?? null,
					$writes[0][1]['title'] ?? null,
					isset( $writes[0][1]['start_date'], $writes[0][1]['end_date'], $writes[0][1]['weekdays'] ),
				),
				'Creating a story must send the title and the window, whatever the settings.'
			);
			$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );

			$babbel_dates = wp_array_slice_assoc( KnabbelWP\calculate_story_dates( $this->future_post_date( 20 ) ), array( 'start_date', 'end_date' ) );
			$this->update_in_babbel( $story_id, array( 'title' => 'E2E eigen velden uit Babbel' ) + $babbel_dates );
			$this->update_post( $post_id, array( 'post_title' => 'E2E eigen velden nieuw' ) );
			$this->schedule_post( $post_id, $this->future_post_date( 5 ) );
			$this->assert_same(
				array(),
				$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
				'With both settings off, a new title and day must not be sent.'
			);
			$story = $this->get_babbel_story( $story_id );
			$this->assert_same(
				array( 'E2E eigen velden uit Babbel', $babbel_dates['start_date'], $babbel_dates['end_date'] ),
				array( $story['title'] ?? null, $this->date_only( $story['start_date'] ?? '' ), $this->date_only( $story['end_date'] ?? '' ) ),
				'The title and dates set in Babbel must stay.'
			);

			$this->set_update_settings( true, false );
			$this->update_post( $post_id, array() );
			$this->assert_same(
				array(),
				$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
				'Switching the title setting on must not send a title changed while it was off.'
			);
			$this->update_post( $post_id, array( 'post_title' => 'E2E eigen velden titel aan' ) );
			$this->schedule_post( $post_id, $this->future_post_date( 6 ) );
			$this->assert_same(
				array( array( 'PUT /stories/' . $story_id, array( 'title' => 'E2E eigen velden titel aan' ) ) ),
				$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
				'With only the title setting on, a new title and day must send only the title.'
			);

			$this->set_update_settings( false, true );
			$this->update_post( $post_id, array( 'post_title' => 'E2E eigen velden datums aan' ) );
			$date = $this->future_post_date( 7 );
			$this->schedule_post( $post_id, $date );
			$window = KnabbelWP\calculate_story_dates( $date );
			$this->assert_same(
				array( array( 'PUT /stories/' . $story_id, $this->sorted( $window ) ) ),
				$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
				'With only the dates setting on, a new title and day must send only the window.'
			);

			$this->set_update_settings( false, false );
			delete_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY );
			$this->run_story( $post_id );
			$event = $this->latest_delete_event( $story_id );
			$this->update_post( $post_id, array( 'post_title' => 'E2E eigen velden hersteld' ) );
			$restore_date = $this->future_post_date( 8 );
			$this->schedule_post( $post_id, $restore_date );
			add_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1, true );
			$this->assert_same(
				array(
					array(
						'PATCH /stories/' . $story_id,
						$this->sorted(
							array(
								'deleted_at'      => '',
								'delete_event_id' => $event['id'] ?? null,
							) + KnabbelWP\calculate_story_dates( $restore_date )
						),
					),
				),
				$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
				'With both settings off, a restore must send the window of the current post date but not the new title.'
			);
			$this->assert_story_status( $post_id, StoryStatus::Sent, 'The restored story must be sent.' );
		} finally {
			update_option( 'knabbel_settings', $settings );
		}
	}

	/**
	 * Turns the title and dates update settings on or off.
	 *
	 * @param bool $title Whether WordPress keeps updating the title.
	 * @param bool $dates Whether WordPress keeps updating the dates.
	 */
	private function set_update_settings( bool $title, bool $dates ): void {
		$settings = get_option( 'knabbel_settings' );
		update_option(
			'knabbel_settings',
			array(
				'update_title' => $title,
				'update_dates' => $dates,
			) + $settings
		);
	}

	/**
	 * Verifies that a backslash in a title reaches Babbel and the stored state.
	 */
	private function test_backslash_title(): void {
		$title   = 'E2E pad C:\knabbel\babbel';
		$post_id = $this->create_enabled_draft( wp_slash( $title ), 'Een titel met een backslash blijft heel.' );
		$this->publish_and_process( $post_id );
		$state = KnabbelWP\get_story_state( $post_id );
		$this->assert_same( $title, $this->get_babbel_story( (string) ( $state['story_id'] ?? '' ) )['title'] ?? null, 'Babbel must get the backslash.' );
		$this->assert_same( $title, $state['synced']['title'] ?? null, 'The stored state must keep the backslash.' );
		$this->assert_same(
			array(),
			$this->babbel_writes( fn() => KnabbelWP\reconcile_story( $post_id ) ),
			'An unchanged title with a backslash must not be sent again.'
		);
	}

	/**
	 * Verifies learning from an editor change.
	 */
	private function test_few_shot_sync(): void {
		$edited_text = 'Dit is een aantoonbaar door de redactie aangepaste radiospreektekst voor het nieuws. '
			. 'De tweede zin maakt de tekst geschikt als recent voorbeeld.';
		$this->update_in_babbel(
			$this->published_story_id,
			array(
				'text'   => $edited_text,
				'status' => 'active',
			)
		);

		as_enqueue_async_action( self::FEW_SHOT_HOOK, array(), self::ACTION_GROUP );
		$this->run_action_scheduler( self::FEW_SHOT_HOOK );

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
	 * Verifies the speech prompt REST route.
	 */
	private function test_speech_prompt_rest(): void {
		$original = get_option( 'knabbel_settings' );
		$this->assert_same(
			array(
				'read'                         => true,
				'knabbel_manage_speech_prompt' => true,
			),
			get_role( 'knabbel_prompt_bot' )?->capabilities,
			'The plugin must add the prompt bot role with only its two capabilities.'
		);

		$bot        = wp_create_user( 'e2e-prompt-bot', wp_generate_password() );
		$subscriber = wp_create_user( 'e2e-subscriber', wp_generate_password() );
		get_userdata( $bot )->set_role( 'knabbel_prompt_bot' );
		$request = static function ( int $user_id, string $method, array $body = array() ): array {
			wp_set_current_user( $user_id );
			try {
				$rest = new WP_REST_Request( $method, '/knabbel/v1/speech-prompt' );
				$rest->set_body_params( $body );
				$response = rest_do_request( $rest );
				return array( $response->get_status(), rest_get_server()->response_to_data( $response, false ) );
			} finally {
				wp_set_current_user( 0 );
			}
		};
		$hand    = 'Handmatige prompt, het is {year}.';
		update_option( 'knabbel_settings', array_merge( $original, array( 'speech_prompt' => $hand ) ) );
		$put = array(
			'prompt'          => "  Nieuwe prompt.\n\n<b>Vet</b> 100%20 & \"meer\"\t\n",
			'expected_sha256' => hash( 'sha256', $hand ),
		);

		$this->assert_same(
			array( 403, 403 ),
			array( $request( $subscriber, 'GET' )[0], $request( $subscriber, 'PUT', $put )[0] ),
			'A subscriber must not read or replace the prompt.'
		);
		$this->assert_same(
			array(
				200,
				array(
					'prompt' => $hand,
					'sha256' => hash( 'sha256', $hand ),
				),
			),
			$request( $bot, 'GET' ),
			'The prompt bot must read the prompt and its hash.'
		);

		$expected                  = KnabbelWP\get_plugin_settings();
		$expected['speech_prompt'] = $put['prompt'];
		$stored_sha                = hash( 'sha256', $put['prompt'] );
		set_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT, 'e2e-session' );
		$replaced = $request( $bot, 'PUT', $put );
		$this->assert_same(
			array( array( 200, array( 'sha256' => $stored_sha ) ), $expected, 'e2e-session' ),
			array( $replaced, get_option( 'knabbel_settings' ), get_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT ) ),
			'The prompt bot must replace an unchanged prompt, stored as given, and keep the other settings and the Babbel session.'
		);

		list( $code, $data ) = $request( (int) get_user_by( 'login', 'admin' )->ID, 'PUT', array( 'prompt' => 'Verouderd.' ) + $put );
		$this->assert_same(
			array( 409, $stored_sha, $put['prompt'] ),
			array( $code, $data['data']['sha256'] ?? null, KnabbelWP\get_plugin_settings()['speech_prompt'] ),
			'A stale hash must be refused with the current hash and change nothing, also for a user who manages options.'
		);

		$valid    = array(
			'prompt'          => 'Geldig.',
			'expected_sha256' => $stored_sha,
		);
		$keep_old = static fn( mixed $value, mixed $old ): mixed => $old;
		add_filter( 'pre_update_option_knabbel_settings', $keep_old, 10, 2 );
		$codes    = array( $request( $bot, 'PUT', $valid )[0], $request( $bot, 'PUT', array( 'prompt' => $put['prompt'] ) + $valid )[0] );
		remove_filter( 'pre_update_option_knabbel_settings', $keep_old );
		$this->assert_same( array( 500, 200 ), $codes, 'Only a changed prompt that was not saved must give an error.' );

		foreach ( array( " \n\t\0 ", str_repeat( 'é', 20001 ) ) as $invalid ) {
			$this->assert_same( 400, $request( $bot, 'PUT', array( 'prompt' => $invalid ) + $valid )[0], 'A blank or too long prompt must be refused.' );
		}

		update_option( 'knabbel_settings', $original );
		KnabbelWP\babbel_clear_session_cache();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $bot );
		wp_delete_user( $subscriber );
	}

	/**
	 * Verifies that the radio text panel's choices go out with the next run.
	 */
	private function test_radio_text_edits(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E radiotekst', 'Een artikel waarvan de redactie de radiotekst in WordPress schrijft.' );
		$admin                      = (int) get_user_by( 'login', 'admin' )->ID;
		$subscriber                 = wp_create_user( 'e2e-radio-subscriber', wp_generate_password() );
		$author                     = wp_create_user( 'e2e-radio-author', wp_generate_password() );
		get_userdata( $author )->set_role( 'author' );

		$this->assert_same(
			array( 403, 403, 403, 403 ),
			array(
				$this->radio_text_request( $subscriber, 'GET', $post_id )[0],
				$this->radio_text_request( $subscriber, 'PUT', $post_id, array( 'text' => 'Niet toegestaan.' ) )[0],
				$this->radio_text_request( $author, 'PUT', $post_id, array( 'text' => 'Niet van mij.' ) )[0],
				$this->radio_text_request( $author, 'POST', $post_id, array(), '/generate' )[0],
			),
			'A subscriber, and an author on someone else\'s post, must not read or change its radio text.'
		);

		list( $code, $data ) = $this->radio_text_request( $admin, 'GET', $post_id );
		$this->assert_same(
			array( 200, self::GENERATED_TEXT, self::GENERATED_TEXT, true, false ),
			array(
				$code,
				$data['story']['text'] ?? null,
				$data['story']['original_speech_text'] ?? null,
				$data['wants_story'] ?? null,
				array_key_exists( 'voice_id', $data['story'] ?? array() ) || array_key_exists( 'voices', $data ),
			),
			'The panel must show the story as Babbel has it, and nothing about voices, which Knabbel owns.'
		);

		$edited              = 'De redactie heeft deze radiotekst in WordPress herschreven.';
		list( $code, $data ) = $this->radio_text_request(
			$admin,
			'PUT',
			$post_id,
			array(
				'text'      => $edited,
				'base_text' => self::GENERATED_TEXT,
			)
		);
		$this->assert_same(
			array( 200, $edited, self::GENERATED_TEXT ),
			array( $code, $data['pending']['text'] ?? null, $this->get_babbel_story( $story_id )['text'] ?? null ),
			'Saving the text must only store it; the request itself must not write to Babbel.'
		);
		$this->assert_same(
			array( array( 'PUT /stories/' . $story_id, array( 'text' => $edited ) ) ),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'The run must send only the edited text.'
		);
		$story = $this->get_babbel_story( $story_id );
		$this->assert_same(
			array( $edited, self::GENERATED_TEXT, array() ),
			array( $story['text'] ?? null, $story['metadata']['original_speech_text'] ?? null, KnabbelWP\get_radio_pending( $post_id ) ),
			'Babbel must get the edited text and keep the AI text for the edits analysis; nothing must stay pending.'
		);

		// A voice in the request is no field of this route; Knabbel sets the newsreader.
		$knabbel_voice = $this->create_babbel_voice( 'E2E Nieuwslezer' );
		$this->update_in_babbel( $story_id, array( 'voice_id' => $knabbel_voice ) );
		$this->radio_text_request(
			$admin,
			'PUT',
			$post_id,
			array(
				'is_breaking' => true,
				'voice_id'    => 999,
			)
		);
		$this->assert_same(
			array( array( 'PUT /stories/' . $story_id, array( 'is_breaking' => true ) ) ),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'The run must send only the breaking flag, never a voice.'
		);
		$story = $this->get_babbel_story( $story_id );
		$this->assert_same(
			array( $knabbel_voice, true, $edited ),
			array( $story['voice_id'] ?? null, $story['is_breaking'] ?? null, $story['text'] ?? null ),
			'Babbel must get the breaking flag and keep the voice Knabbel set and the text.'
		);

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $subscriber );
		wp_delete_user( $author );
	}

	/**
	 * Verifies that a text changed in Babbel is not overwritten without asking.
	 */
	private function test_radio_text_conflict(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E radiotekst conflict', 'Een artikel waarvan de tekst ook in Knabbel wordt aangepast.' );
		$admin                      = (int) get_user_by( 'login', 'admin' )->ID;
		$knabbel                    = 'In Knabbel aangepast door de nieuwslezer.';
		$this->update_in_babbel( $story_id, array( 'text' => $knabbel ) );

		$mine                = array(
			'text'      => 'Mijn versie uit WordPress.',
			'base_text' => self::GENERATED_TEXT,
		);
		list( $code, $data ) = $this->radio_text_request( $admin, 'PUT', $post_id, $mine );
		$this->assert_same(
			array( 409, $knabbel, array() ),
			array( $code, $data['data']['text'] ?? null, KnabbelWP\get_radio_pending( $post_id ) ),
			'A save from an older Babbel text must be refused with the current text, and store nothing.'
		);

		list( $code ) = $this->radio_text_request( $admin, 'PUT', $post_id, $mine + array( 'force' => true ) );
		$this->run_story( $post_id );
		$this->assert_same(
			array( 200, 'Mijn versie uit WordPress.' ),
			array( $code, $this->get_babbel_story( $story_id )['text'] ?? null ),
			'Overwriting must store the text, and the run must send it.'
		);

		// A panel still on the AI text is behind, even though WordPress sent the current text itself.
		$stale = array(
			'text'      => 'Nog een versie uit WordPress.',
			'base_text' => self::GENERATED_TEXT,
		);
		$this->assert_same( 409, $this->radio_text_request( $admin, 'PUT', $post_id, $stale )[0], 'Only the text the editor saw may count as the base.' );
		// The panel that saved takes its text as the new base.
		list( $code ) = $this->radio_text_request( $admin, 'PUT', $post_id, array( 'base_text' => 'Mijn versie uit WordPress.' ) + $stale );
		$this->run_story( $post_id );
		$this->assert_same(
			array( 200, 'Nog een versie uit WordPress.' ),
			array( $code, $this->get_babbel_story( $story_id )['text'] ?? null ),
			'A save from the text the editor last saved must go through.'
		);
	}

	/**
	 * Verifies generating in the panel, before and after the story exists.
	 */
	private function test_radio_text_generate(): void {
		$post_id = $this->create_enabled_draft( 'E2E radiotekst vooraf', 'Een concept waarvan de redactie vooraf de radiotekst laat maken.' );
		$admin   = (int) get_user_by( 'login', 'admin' )->ID;
		$calls   = static fn(): int => (int) get_option( 'knabbel_e2e_ai_call_count', 0 );
		$before  = $calls();

		list( $code, $data ) = $this->radio_text_request( $admin, 'POST', $post_id, array( 'base_text' => null ), '/generate' );
		$this->assert_same(
			array( 200, self::GENERATED_TEXT, self::GENERATED_TEXT, null, false, $before + 1, 0 ),
			array(
				$code,
				$data['pending']['text'] ?? null,
				$data['pending']['ai_text'] ?? null,
				array_key_exists( 'story', $data ) ? $data['story'] : 'missing',
				$data['wants_story'] ?? null,
				$calls(),
				$this->story_action_count( $post_id ),
			),
			'Generating a draft must store the text and queue no run, since the draft cannot have a story yet.'
		);

		$rewritten = 'Vooraf door de redactie herschreven.';
		$this->radio_text_request(
			$admin,
			'PUT',
			$post_id,
			array(
				'text'      => $rewritten,
				'base_text' => self::GENERATED_TEXT,
			)
		);
		$this->publish_and_process( $post_id );
		$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );
		$story    = $this->get_babbel_story( $story_id );
		$this->assert_same(
			array( $rewritten, self::GENERATED_TEXT, $before + 1, array() ),
			array( $story['text'] ?? null, $story['metadata']['original_speech_text'] ?? null, $calls(), KnabbelWP\get_radio_pending( $post_id ) ),
			'The story must get the rewritten text and the AI text it came from, without generating again.'
		);

		list( $code ) = $this->radio_text_request( $admin, 'POST', $post_id, array( 'base_text' => $rewritten ), '/generate' );
		$writes       = $this->babbel_writes( fn() => $this->run_story( $post_id ) );
		$story        = $this->get_babbel_story( $story_id );
		$this->assert_same(
			array( 200, 1, self::GENERATED_TEXT, self::GENERATED_TEXT, $post_id ),
			array(
				$code,
				count( $writes ),
				$story['text'] ?? null,
				$story['metadata']['original_speech_text'] ?? null,
				$story['metadata']['wordpress_id'] ?? null,
			),
			'Generating again must replace the text and the AI text in one write, and keep the other metadata.'
		);

		// The panel gets only what it shows: the generation record holds the whole article and the prompt.
		$draft = $this->create_enabled_draft( 'E2E radiotekst velden', 'Een concept waarvan het paneel alleen de keuzes krijgt.' );
		$this->radio_text_request( $admin, 'POST', $draft, array( 'base_text' => null ), '/generate' );
		$this->radio_text_request( $admin, 'PUT', $draft, array( 'is_breaking' => true ) );
		list( , $data ) = $this->radio_text_request( $admin, 'GET', $draft );
		$keys           = array_keys( $data['pending'] ?? array() );
		sort( $keys );
		$this->assert_same(
			array( array( 'ai_text', 'is_breaking', 'text' ), true ),
			array( $keys, isset( KnabbelWP\get_radio_pending( $draft )['generation'] ) ),
			'The panel must get the text, AI text and breaking flag, while the generation record stays in WordPress.'
		);
		wp_delete_post( $draft, true );

		// Another editor saves while the AI writes: the generated text must not overwrite theirs.
		list( $busy_id ) = $this->create_sent_story( 'E2E radiotekst genereren tijdens opslag', 'Een artikel waar twee redacteuren tegelijk aan werken.' );
		$editor_b        = wp_create_user( 'e2e-radio-generator', wp_generate_password() );
		get_userdata( $editor_b )->set_role( 'editor' );
		$colleague = 'Opgeslagen door een collega tijdens het genereren.';
		$filter    = function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$filter, $editor_b, $busy_id, $colleague ): false|array|WP_Error {
			if ( 'https://api.openai.com/v1/responses' === $url ) {
				remove_filter( 'pre_http_request', $filter, 5 );
				$generating_as = get_current_user_id();
				$this->radio_text_request(
					$editor_b,
					'PUT',
					$busy_id,
					array(
						'text'      => $colleague,
						'base_text' => self::GENERATED_TEXT,
					)
				);
				wp_set_current_user( $generating_as );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $filter, 5, 3 );
		try {
			list( $code, $data ) = $this->radio_text_request( $admin, 'POST', $busy_id, array( 'base_text' => self::GENERATED_TEXT ), '/generate' );
		} finally {
			remove_filter( 'pre_http_request', $filter, 5 );
		}
		$this->assert_same(
			array( 409, $colleague, $colleague ),
			array( $code, $data['data']['text'] ?? null, KnabbelWP\get_radio_pending( $busy_id )['text'] ?? null ),
			'A text saved during generation must win, and generating must answer with it as a conflict.'
		);
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $editor_b );

		// A very long article is left out of the generation record, so the hash must tell it was generated from this one.
		$long   = str_repeat( 'Een zin uit een heel lang artikel over de gemeenteraad van Breda. ', 3200 );
		$big_id = $this->create_enabled_draft( 'E2E radiotekst lang artikel', $long );
		$this->radio_text_request( $admin, 'POST', $big_id, array( 'base_text' => null ), '/generate' );
		$generated = $calls();
		$this->publish_and_process( $big_id );
		$this->assert_same(
			array( true, $generated, StoryStatus::Sent->value ),
			array( strlen( $long ) > 200000, $calls(), KnabbelWP\get_story_state( $big_id )['status'] ?? null ),
			'Publishing an article over 200 KB must use the text generated beforehand instead of generating again.'
		);
	}

	/**
	 * Verifies the conflict checks between two editors and between a save and its run.
	 */
	private function test_radio_text_run_conflict(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E radiotekst run-conflict', 'Een artikel dat twee redacteuren tegelijk open hebben.' );
		$editor_a                   = (int) get_user_by( 'login', 'admin' )->ID;
		$editor_b                   = wp_create_user( 'e2e-radio-editor', wp_generate_password() );
		get_userdata( $editor_b )->set_role( 'editor' );

		// Both opened the panel on the AI text. A saves first; the run has not happened yet.
		$this->radio_text_request(
			$editor_a,
			'PUT',
			$post_id,
			array(
				'text'      => 'Versie van redacteur A.',
				'base_text' => self::GENERATED_TEXT,
			)
		);
		list( $code, $data ) = $this->radio_text_request(
			$editor_b,
			'PUT',
			$post_id,
			array(
				'text'      => 'Versie van redacteur B.',
				'base_text' => self::GENERATED_TEXT,
			)
		);
		$this->assert_same(
			array( 409, 'Versie van redacteur A.', 'Versie van redacteur A.' ),
			array( $code, $data['data']['text'] ?? null, KnabbelWP\get_radio_pending( $post_id )['text'] ?? null ),
			'The second editor must see the first one\'s unsent text instead of overwriting it.'
		);

		// Before the run, a newsreader changes the text in Knabbel.
		$knabbel = 'In Knabbel aangepast voordat de run kwam.';
		$this->update_in_babbel( $story_id, array( 'text' => $knabbel ) );
		$this->assert_same(
			array(),
			$this->babbel_writes( fn() => $this->run_story( $post_id ) ),
			'The run must not overwrite a text that changed in Babbel after the save.'
		);
		list( , $data ) = $this->radio_text_request( $editor_a, 'GET', $post_id );
		$this->assert_same(
			array( $knabbel, 'Versie van redacteur A.', $knabbel, 0 ),
			array(
				$this->get_babbel_story( $story_id )['text'] ?? null,
				$data['pending']['text'] ?? null,
				$data['pending']['conflict_text'] ?? null,
				$this->story_action_count( $post_id ),
			),
			'The held-back text and Babbel\'s text must both show in the panel, waiting for the editor, not for a run.'
		);

		// The editor sends their text anyway, from the text they now see.
		list( $code ) = $this->radio_text_request(
			$editor_a,
			'PUT',
			$post_id,
			array(
				'text'      => 'Versie van redacteur A.',
				'base_text' => 'Versie van redacteur A.',
			)
		);
		$this->run_story( $post_id );
		$this->assert_same(
			array( 200, 'Versie van redacteur A.', array() ),
			array( $code, $this->get_babbel_story( $story_id )['text'] ?? null, KnabbelWP\get_radio_pending( $post_id ) ),
			'Sending anyway must make the run send the text.'
		);

		// The other way out: keep Babbel's text.
		$this->radio_text_request(
			$editor_a,
			'PUT',
			$post_id,
			array(
				'text'      => 'Nog een versie.',
				'base_text' => 'Versie van redacteur A.',
			)
		);
		$this->update_in_babbel( $story_id, array( 'text' => $knabbel ) );
		$this->run_story( $post_id );
		list( $code ) = $this->radio_text_request( $editor_a, 'PUT', $post_id, array( 'discard_text' => true ) );
		$this->assert_same(
			array( 200, array(), $knabbel ),
			array( $code, $this->pending_without_time( $post_id ), $this->get_babbel_story( $story_id )['text'] ?? null ),
			'Using the Babbel text must drop the held-back text and leave Babbel as it is.'
		);

		// Saving again before the run keeps the base of the first save, so a change in Babbel between the two still shows.
		$this->radio_text_request(
			$editor_a,
			'PUT',
			$post_id,
			array(
				'text'      => 'Eerste opslag.',
				'base_text' => $knabbel,
			)
		);
		$between = 'Tussen de twee opslagen aangepast in Knabbel.';
		$this->update_in_babbel( $story_id, array( 'text' => $between ) );
		list( $code )   = $this->radio_text_request(
			$editor_a,
			'PUT',
			$post_id,
			array(
				'text'      => 'Tweede opslag.',
				'base_text' => 'Eerste opslag.',
			)
		);
		$writes         = $this->babbel_writes( fn() => $this->run_story( $post_id ) );
		list( , $data ) = $this->radio_text_request( $editor_a, 'GET', $post_id );
		$this->assert_same(
			array( 200, array(), $between, 'Tweede opslag.', $between ),
			array(
				$code,
				$writes,
				$this->get_babbel_story( $story_id )['text'] ?? null,
				$data['pending']['text'] ?? null,
				$data['pending']['conflict_text'] ?? null,
			),
			'A second save over the editor\'s own unsent text must still let the run hold it back for the change in Babbel.'
		);
		$this->radio_text_request( $editor_a, 'PUT', $post_id, array( 'discard_text' => true ) );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $editor_b );
	}

	/**
	 * Verifies a restore that sends a text generated and edited while the story was deleted.
	 */
	private function test_radio_text_restore(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E radiotekst herstellen', 'Een artikel dat even uit het radionieuws gaat.' );
		$admin                      = (int) get_user_by( 'login', 'admin' )->ID;
		$before                     = $this->get_babbel_story( $story_id )['metadata']['generation']['generated_at'] ?? null;

		delete_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY );
		$this->run_story( $post_id );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $story_id );
		list( , $data ) = $this->radio_text_request( $admin, 'GET', $post_id );
		$this->assert_same(
			array( true, self::GENERATED_TEXT ),
			array( $data['story']['deleted'] ?? null, $data['story']['text'] ?? null ),
			'The panel must show the deleted story, with the text it would come back with.'
		);

		// Generated and edited while the story is deleted.
		sleep( 1 );
		list( $code ) = $this->radio_text_request( $admin, 'POST', $post_id, array( 'base_text' => self::GENERATED_TEXT ), '/generate' );
		$this->assert_same( 200, $code, 'Generating for a deleted story must work.' );
		$this->radio_text_request(
			$admin,
			'PUT',
			$post_id,
			array(
				'text'      => 'Hersteld met een nieuwe tekst.',
				'base_text' => self::GENERATED_TEXT,
			)
		);

		add_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1, true );
		$this->run_story( $post_id );
		$story = $this->get_babbel_story( $story_id );
		$this->assert_same(
			array( StoryStatus::Sent->value, 'Hersteld met een nieuwe tekst.', self::GENERATED_TEXT, $post_id, true, array() ),
			array(
				KnabbelWP\get_story_state( $post_id )['status'] ?? null,
				$story['text'] ?? null,
				$story['metadata']['original_speech_text'] ?? null,
				$story['metadata']['wordpress_id'] ?? null,
				( $story['metadata']['generation']['generated_at'] ?? null ) !== $before,
				KnabbelWP\get_radio_pending( $post_id ),
			),
			'The restore must bring the story back with the edited text, the new generation and the other metadata, and leave nothing pending.'
		);
	}

	/**
	 * Verifies a recorded story, the generate limit, pages and the sweep.
	 */
	private function test_radio_text_edge_cases(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E radiotekst randgevallen', 'Een artikel voor de randgevallen van het paneel.' );
		$admin                      = (int) get_user_by( 'login', 'admin' )->ID;

		// A recorded story; Knabbel sets a voice before a newsreader records.
		$this->update_in_babbel( $story_id, array( 'voice_id' => $this->create_babbel_voice( 'E2E Inspreker' ) ) );
		$this->upload_audio_in_babbel( $story_id );
		list( , $data ) = $this->radio_text_request( $admin, 'GET', $post_id );
		$this->assert_same( true, $data['story']['has_audio'] ?? null, 'The panel must know the story was recorded.' );

		// Generating is limited per editor and post.
		$draft = $this->create_enabled_draft( 'E2E radiotekst limiet', 'Een concept waarvan de tekst vaak opnieuw wordt gemaakt.' );
		$codes = array();
		$base  = null;
		for ( $i = 0; $i < 6; ++$i ) {
			list( $code ) = $this->radio_text_request( $admin, 'POST', $draft, array( 'base_text' => $base ), '/generate' );
			$codes[]      = $code;
			$base         = self::GENERATED_TEXT;
		}
		$this->assert_same( array( 200, 200, 200, 200, 200, 429 ), $codes, 'The sixth generation within a minute must be refused.' );

		// Only posts have a radio text.
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'E2E pagina',
				'post_content' => 'Een pagina is geen radionieuws.',
			)
		);
		$this->assert_same(
			array( 404, 404, 404 ),
			array(
				$this->radio_text_request( $admin, 'GET', $page )[0],
				$this->radio_text_request( $admin, 'PUT', $page, array( 'is_breaking' => true ) )[0],
				$this->radio_text_request( $admin, 'POST', $page, array(), '/generate' )[0],
			),
			'A page must have no radio text to read, save or generate.'
		);
		$this->assert_same( array(), KnabbelWP\get_radio_pending( $page ), 'Nothing must be stored for a page.' );

		// A choice whose run was missed is found by the sweep, although the post did not change.
		$this->radio_text_request( $admin, 'PUT', $post_id, array( 'is_breaking' => false ) );
		as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $post_id ), self::ACTION_GROUP );
		update_option( 'knabbel_last_sweep', time(), false );
		KnabbelWP\sweep_missed_runs();
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'The sweep must queue a run for a pending choice.' );
		$this->run_story( $post_id );
		$this->assert_same( false, $this->get_babbel_story( $story_id )['is_breaking'] ?? null, 'The missed choice must reach Babbel.' );
	}

	/**
	 * Verifies the radio news capabilities: the grants, the one-time migration and each check.
	 */
	private function test_capabilities(): void {
		$caps  = array( KnabbelWP\CAP_MANAGE, KnabbelWP\CAP_EDIT, KnabbelWP\CAP_READ );
		$holds = static function ( string $role ) use ( $caps ): array {
			return array_values( array_filter( $caps, static fn( string $cap ): bool => (bool) get_role( $role )?->has_cap( $cap ) ) );
		};
		$roles = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );
		$grant = static fn(): array => array_combine( $roles, array_map( $holds, $roles ) );
		$this->assert_same(
			array(
				'administrator' => $caps,
				'editor'        => array( KnabbelWP\CAP_EDIT, KnabbelWP\CAP_READ ),
				'author'        => array(),
				'contributor'   => array(),
				'subscriber'    => array(),
			),
			$grant(),
			'Activation must give administrators all three capabilities and editors the meta box and the comparison.'
		);

		// A site that updates has not run the activation.
		KnabbelWP\remove_radio_capabilities();
		delete_option( 'knabbel_capabilities' );
		KnabbelWP\migrate_radio_capabilities();
		$this->assert_same( array( KnabbelWP\CAP_EDIT, KnabbelWP\CAP_READ ), $holds( 'editor' ), 'The first request after an update must grant them.' );
		get_role( 'editor' )->remove_cap( KnabbelWP\CAP_EDIT );
		KnabbelWP\migrate_radio_capabilities();
		$this->assert_same( array( KnabbelWP\CAP_READ ), $holds( 'editor' ), 'A capability a site took away must not come back on the next request.' );
		KnabbelWP\activate();
		$this->assert_same( array( KnabbelWP\CAP_READ ), $holds( 'editor' ), 'Activating the plugin again must not bring a removed capability back either.' );
		get_role( 'editor' )->add_cap( KnabbelWP\CAP_EDIT );

		$admin = (int) get_user_by( 'login', 'admin' )->ID;
		$users = array( 'admin' => $admin );
		foreach ( array( 'editor', 'author', 'subscriber' ) as $role ) {
			$users[ $role ] = wp_create_user( "e2e-cap-{$role}", wp_generate_password() );
			get_userdata( $users[ $role ] )->set_role( $role );
		}
		// Someone who only manages the radio news, not the site.
		add_role(
			'e2e_radio_manager',
			'E2E radio manager',
			array(
				'read'               => true,
				KnabbelWP\CAP_MANAGE => true,
			)
		);
		$users['manager'] = wp_create_user( 'e2e-cap-manager', wp_generate_password() );
		get_userdata( $users['manager'] )->set_role( 'e2e_radio_manager' );

		// The author's own post: editing it is not enough for its radio text.
		$post_id = $this->create_enabled_draft( 'E2E rechten', 'Een artikel van de auteur zelf.' );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_author' => $users['author'],
			)
		);
		$matrix = array();
		foreach ( $users as $name => $user_id ) {
			$matrix[ $name ] = array(
				'get'  => $this->radio_text_request( $user_id, 'GET', $post_id )[0],
				'put'  => $this->radio_text_request( $user_id, 'PUT', $post_id, array( 'is_breaking' => false ) )[0],
				'meta' => user_can( $user_id, 'edit_post_meta', $post_id, '_zw_knabbel_send_to_babbel' ),
				'box'  => $this->meta_box_shown( $user_id, $post_id ),
				'read' => user_can( $user_id, KnabbelWP\CAP_READ ),
			);
		}
		$this->assert_same(
			array(
				'admin'      => array(
					'get'  => 200,
					'put'  => 200,
					'meta' => true,
					'box'  => true,
					'read' => true,
				),
				'editor'     => array(
					'get'  => 200,
					'put'  => 200,
					'meta' => true,
					'box'  => true,
					'read' => true,
				),
				'author'     => array(
					'get'  => 403,
					'put'  => 403,
					'meta' => false,
					'box'  => false,
					'read' => false,
				),
				'subscriber' => array(
					'get'  => 403,
					'put'  => 403,
					'meta' => false,
					'box'  => false,
					'read' => false,
				),
				'manager'    => array(
					'get'  => 403,
					'put'  => 403,
					'meta' => false,
					'box'  => false,
					'read' => false,
				),
			),
			$matrix,
			'Only who may write the radio news, and edit the post, may use its radio text, switch and meta box; only editors and up may read the comparison.'
		);

		// The block editor sends the switch with every save; without the right to change it, an unchanged one must not block the save.
		$users['contributor'] = wp_create_user( 'e2e-cap-contributor', wp_generate_password() );
		get_userdata( $users['contributor'] )->set_role( 'contributor' );
		$contributor_post = $this->create_draft( 'E2E rechten bijdrager', 'Een concept van een bijdrager, zonder radionieuws.' );
		wp_update_post(
			array(
				'ID'          => $contributor_post,
				'post_author' => $users['contributor'],
			)
		);
		$saves = array(
			'author keeps it on'             => $this->rest_save_post( $users['author'], $post_id, true, 'E2E rechten auteur bewerkt' ),
			'author turns it off'            => $this->rest_save_post( $users['author'], $post_id, false, 'E2E rechten auteur uit' ),
			// Core stores the post before the meta, so a refused switch may still change the title; the allowed save comes last.
			'contributor turns it on'        => $this->rest_save_post( $users['contributor'], $contributor_post, true, 'E2E rechten bijdrager aan' ),
			'contributor keeps it off'       => $this->rest_save_post( $users['contributor'], $contributor_post, false, 'E2E rechten bijdrager bewerkt' ),
			'editor turns the author\'s off' => $this->rest_save_post( $users['editor'], $post_id, false, 'E2E rechten redacteur uit' ),
		);
		$this->assert_same(
			array(
				'author keeps it on'             => 200,
				'author turns it off'            => 403,
				'contributor turns it on'        => 403,
				'contributor keeps it off'       => 200,
				'editor turns the author\'s off' => 200,
			),
			$saves,
			'A save with the switch as it is must go through for an author or a contributor; changing it must ask for the right.'
		);
		$this->assert_same(
			array( 'E2E rechten redacteur uit', false, 'E2E rechten bijdrager bewerkt', false ),
			array(
				get_post( $post_id )->post_title,
				(bool) get_post_meta( $post_id, '_zw_knabbel_send_to_babbel', true ),
				get_post( $contributor_post )->post_title,
				(bool) get_post_meta( $contributor_post, '_zw_knabbel_send_to_babbel', true ),
			),
			'The saves that went through must store the title, and only the editor may have changed the switch.'
		);
		wp_delete_post( $contributor_post, true );

		$prompt = static function ( int $user_id ): int {
			wp_set_current_user( $user_id );
			try {
				return rest_do_request( new WP_REST_Request( 'GET', '/knabbel/v1/speech-prompt' ) )->get_status();
			} finally {
				wp_set_current_user( 0 );
			}
		};
		$this->assert_same(
			array( 200, 200, 403 ),
			array( $prompt( $users['manager'] ), $prompt( $admin ), $prompt( $users['editor'] ) ),
			'Who manages the radio news, and nobody else besides the prompt bot, must reach the speech prompt.'
		);

		require_once KNABBEL_PLUGIN_DIR . 'includes/admin/settings.php';
		KnabbelWP\settings_init();
		$this->assert_same(
			KnabbelWP\CAP_MANAGE,
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
			apply_filters( 'option_page_capability_knabbel_settings_group', 'manage_options' ),
			'Saving the settings must ask for the capability to manage the radio news.'
		);

		wp_delete_post( $post_id, true );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( array( 'editor', 'author', 'subscriber', 'manager', 'contributor' ) as $name ) {
			wp_delete_user( $users[ $name ] );
		}
		remove_role( 'e2e_radio_manager' );
	}

	/**
	 * Saves a post through the REST API as the block editor does, with the Radio News switch and a new title.
	 *
	 * @param int    $user_id User ID.
	 * @param int    $post_id Post ID.
	 * @param bool   $enabled Value of the Radio News switch in the request.
	 * @param string $title   New title.
	 * @return int HTTP status.
	 */
	private function rest_save_post( int $user_id, int $post_id, bool $enabled, string $title ): int {
		wp_set_current_user( $user_id );
		try {
			$request = new WP_REST_Request( 'POST', "/wp/v2/posts/{$post_id}" );
			$request->set_body_params(
				array(
					'title' => $title,
					'meta'  => array( '_zw_knabbel_send_to_babbel' => $enabled ),
				)
			);
			return rest_do_request( $request )->get_status();
		} finally {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Returns whether the Radionieuws meta box is added for a user.
	 *
	 * @param int $user_id User ID.
	 * @param int $post_id Post ID.
	 * @return bool Whether it is added.
	 */
	private function meta_box_shown( int $user_id, int $post_id ): bool {
		global $wp_meta_boxes;
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/post.php';
		require_once KNABBEL_PLUGIN_DIR . 'includes/admin/block-editor.php';
		$wp_meta_boxes = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only what this call adds.
		wp_set_current_user( $user_id );
		try {
			KnabbelWP\block_editor_add_meta_box( get_post( $post_id ) );
		} finally {
			wp_set_current_user( 0 );
		}
		return isset( $wp_meta_boxes['post']['normal']['high']['knabbel-radionieuws-box'] );
	}

	/**
	 * Verifies the comparison of AI and broadcast texts.
	 */
	private function test_comparison(): void {
		$this->configure_plugin();
		require_once KNABBEL_PLUGIN_DIR . 'includes/admin/comparison.php';
		$admin = (int) get_user_by( 'login', 'admin' )->ID;

		list( $same )                        = $this->create_sent_story( 'E2E vergelijking ongewijzigd', 'Een artikel waarvan de tekst blijft zoals de AI hem schreef.' ); // phpcs:ignore Generic.Files.LineLength.TooLong
		list( $tweaked, $tweaked_story )     = $this->create_sent_story( 'E2E vergelijking aangepast', 'Een artikel waarvan een lezer de tekst iets aanpast.' );
		list( $rewritten, $rewritten_story ) = $this->create_sent_story( 'E2E vergelijking herschreven', 'Een artikel waarvan de redactie de tekst herschrijft.' ); // phpcs:ignore Generic.Files.LineLength.TooLong
		// A newsreader in Knabbel and the newsroom in WordPress both change the text in Babbel.
		$this->update_in_babbel( $tweaked_story, array( 'text' => self::GENERATED_TEXT . ' Erbij.' ) );
		$this->update_in_babbel( $rewritten_story, array( 'text' => 'Een geheel nieuwe tekst van de redactie.' ) );
		// Written without generating, so there is no AI text.
		$own = $this->create_enabled_draft( 'E2E vergelijking zelf geschreven', 'Een artikel waarvan de redactie zelf de tekst schrijft.' );
		$this->radio_text_request( $admin, 'PUT', $own, array( 'text' => 'Zelf geschreven radiotekst.' ) );
		$this->publish_and_process( $own );

		// Another site's story for a post ID this site also has; Babbel cannot filter it out by its link.
		$foreign = $same;
		$other   = static function ( array $response, array $args, string $url ) use ( $foreign ): array {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! str_contains( $url, 'filter%5Bexternal_id%5D%5Bnull%5D' ) || ! is_array( $body['data'] ?? null ) ) {
				return $response;
			}
			array_unshift(
				$body['data'],
				array(
					'id'           => 999999,
					'title'        => 'E2E vergelijking andere site',
					'text'         => 'Een tekst van een andere site.',
					'external_id'  => (string) $foreign,
					'external_url' => 'https://other.example/wp-admin/post.php?post=' . $foreign . '&action=edit',
					'metadata'     => array( 'original_speech_text' => 'Iets anders.' ),
				)
			);
			$response['body'] = (string) wp_json_encode( $body );
			return $response;
		};
		delete_transient( 'knabbel_comparison' );
		$stories = null;
		add_filter( 'http_response', $other, 10, 3 );
		try {
			$calls = $this->babbel_calls(
				function () use ( &$stories ): void {
					$stories = KnabbelWP\comparison_stories();
				}
			);
		} finally {
			remove_filter( 'http_response', $other );
		}
		$this->assert_same( array( 'GET /stories' ), array_unique( array_column( $calls, 0 ) ), 'The comparison must read the stories with list calls only.' );
		$this->assert_same(
			array( true, false ),
			array( is_array( $stories['stories'] ?? null ), $stories['truncated'] ?? null ),
			'The comparison must read the stories, and not report a cut-off list for a handful of stories.'
		);
		$rated = array();
		foreach ( $stories['stories'] as $story ) {
			$rated[ $story['post_id'] ][] = KnabbelWP\comparison_compare( $story['ai_text'], $story['text'] )['status'];
		}
		$this->assert_same(
			array( array( 'unchanged' ), array( 'edited' ), array( 'rewritten' ), array( 'no_ai' ) ),
			array( $rated[ $same ] ?? null, $rated[ $tweaked ] ?? null, $rated[ $rewritten ] ?? null, $rated[ $own ] ?? null ),
			'Each story of this site must be rated by its share of changed words, and the story of another site left out.'
		);
		$this->assert_same( array(), $this->babbel_calls( KnabbelWP\comparison_stories( ... ) ), 'A second read within minutes must come from the cache.' );

		wp_set_current_user( $admin );
		$_GET['status'] = 'edited';
		ob_start();
		KnabbelWP\comparison_page();
		$list = (string) ob_get_clean();
		unset( $_GET['status'] );
		$_GET['post_id'] = (string) $rewritten;
		ob_start();
		KnabbelWP\comparison_page();
		$detail = (string) ob_get_clean();
		unset( $_GET['post_id'] );
		$this->assert_same(
			array( true, false, true, true ),
			array(
				str_contains( $list, 'E2E vergelijking aangepast' ),
				str_contains( $list, 'E2E vergelijking herschreven' ),
				str_contains( $detail, 'Een geheel nieuwe tekst van de redactie.' ) && str_contains( $detail, self::GENERATED_TEXT ),
				1 === preg_match( '/<table class=[\'"]diff/', $detail ),
			),
			'The filter must show only the stories with its status, and a story must show the AI text next to the Babbel text as a diff.'
		);

		// Babbel down: a message, and nothing cached that hides the next try.
		delete_transient( 'knabbel_comparison' );
		$down = static function ( false|array|WP_Error $pre, array $args, string $url ): false|array|WP_Error {
			return str_contains( $url, '/stories' ) ? new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) : $pre;
		};
		add_filter( 'pre_http_request', $down, 10, 3 );
		try {
			ob_start();
			KnabbelWP\comparison_page();
			$failed = (string) ob_get_clean();
		} finally {
			remove_filter( 'pre_http_request', $down );
			wp_set_current_user( 0 );
		}
		$this->assert_same(
			array( true, false ),
			array( str_contains( $failed, 'Babbel could not be reached' ), get_transient( 'knabbel_comparison' ) ),
			'An unreachable Babbel must give a message and cache nothing.'
		);
	}

	/**
	 * Returns the pending choices of a post without the time they were saved.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed> The choices.
	 */
	private function pending_without_time( int $post_id ): array {
		$pending = KnabbelWP\get_radio_pending( $post_id );
		unset( $pending['saved_at'] );
		return $pending;
	}

	/**
	 * Uploads a second of tone as the story's audio, as a newsreader recording in Knabbel would.
	 *
	 * @param string $story_id Story ID.
	 */
	private function upload_audio_in_babbel( string $story_id ): void {
		$rate    = 48000;
		$samples = '';
		for ( $i = 0; $i < $rate; ++$i ) {
			$samples .= pack( 'v', (int) round( 0.4 * 32767 * sin( 2 * M_PI * 440 * $i / $rate ) ) & 0xFFFF );
		}
		$format = pack( 'VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16 );
		$wav    = 'RIFF' . pack( 'V', 36 + strlen( $samples ) ) . 'WAVEfmt ' . $format . 'data' . pack( 'V', strlen( $samples ) ) . $samples;

		$this->babbel_request( 'GET', '/sessions/current' );
		$boundary = 'knabbel' . wp_generate_password( 12, false );
		$part     = "Content-Disposition: form-data; name=\"audio\"; filename=\"opname.wav\"\r\nContent-Type: audio/wav\r\n\r\n";
		$body     = "--{$boundary}\r\n{$part}{$wav}\r\n--{$boundary}--\r\n";
		$response = wp_remote_request(
			self::BABBEL_BASE_URL . '/stories/' . $story_id . '/audio',
			array(
				'method'  => 'POST',
				'timeout' => 60,
				'cookies' => $this->babbel_cookies['admin'],
				'headers' => array(
					self::CLIENT_HEADER => 'admin',
					'Content-Type'      => 'multipart/form-data; boundary=' . $boundary,
				),
				'body'    => $body,
			)
		);
		$this->assert_same( 201, wp_remote_retrieve_response_code( $response ), 'Babbel must take the recording: ' . wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Calls a radio text route as a user.
	 *
	 * @param int                  $user_id User ID.
	 * @param string               $method  HTTP method.
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $body    Body parameters.
	 * @param string               $suffix  Route after /radio-text, such as /generate.
	 * @return array{0: int, 1: array<string, mixed>} The status and the response data as JSON would give it.
	 */
	private function radio_text_request( int $user_id, string $method, int $post_id, array $body = array(), string $suffix = '' ): array {
		wp_set_current_user( $user_id );
		try {
			$rest = new WP_REST_Request( $method, "/knabbel/v1/posts/{$post_id}/radio-text{$suffix}" );
			if ( array() !== $body ) {
				$rest->set_body_params( $body );
			}
			$response = rest_do_request( $rest );
			$data     = json_decode( (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) ), true );
			return array( $response->get_status(), is_array( $data ) ? $data : array() );
		} finally {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Creates a voice in Babbel, as Knabbel would.
	 *
	 * @param string $name Voice name.
	 * @return int The voice ID.
	 */
	private function create_babbel_voice( string $name ): int {
		$response = $this->babbel_request( 'POST', '/voices', array( 'name' => $name ) );
		$this->assert_same( 201, wp_remote_retrieve_response_code( $response ), 'Babbel must create the voice: ' . wp_remote_retrieve_body( $response ) );
		return (int) ( json_decode( wp_remote_retrieve_body( $response ), true )['id'] ?? 0 );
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

		$pending_id = $this->create_enabled_draft( 'E2E deactivatie wachtrij', 'Een wachtende run moet bij deactivatie worden opgeruimd.' );
		$this->update_post( $pending_id, array( 'post_status' => 'publish' ) );
		as_schedule_single_action( time(), self::LEGACY_STORY_HOOK, array( 'post_id' => $pending_id ), self::ACTION_GROUP );
		$this->assert_same( 2, $this->story_action_count( $pending_id ), 'Precondition: a run and a legacy run must be pending.' );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( 'zw-knabbel-wp/zw-knabbel-wp.php' );

		$this->assert_same(
			array( 0, 0, 0, 0 ),
			array(
				$this->action_count( self::STORY_HOOK, ActionScheduler_Store::STATUS_PENDING ),
				$this->action_count( self::LEGACY_STORY_HOOK, ActionScheduler_Store::STATUS_PENDING ),
				$this->action_count( self::FEW_SHOT_HOOK, ActionScheduler_Store::STATUS_PENDING ),
				$this->action_count( self::SWEEP_HOOK, ActionScheduler_Store::STATUS_PENDING ),
			),
			'Deactivation must clear story runs, legacy runs, the recurring few-shot action and the sweep.'
		);
		$this->assert_same( false, get_transient( KnabbelWP\KNABBEL_SESSION_TRANSIENT ), 'Deactivation must clear Babbel sessions.' );
		$this->assert_same( false, get_option( 'knabbel_few_shot_examples', false ), 'Deactivation must clear few-shot data.' );
	}

	/**
	 * Verifies that the sweep queues the runs that deactivation dropped, and only those.
	 */
	private function test_reconcile_sweep(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		activate_plugin( 'zw-knabbel-wp/zw-knabbel-wp.php' );
		$this->configure_plugin();

		list( $unpublished_id, $unpublished_story ) = $this->create_sent_story( 'E2E sweep gedepubliceerd', 'Gaat offline terwijl de plugin uit staat.' );
		list( $deleted_id, $deleted_story )         = $this->create_sent_story( 'E2E sweep verwijderd', 'Verdwijnt voorgoed terwijl de plugin uit staat.' );
		list( $synced_id )                          = $this->create_sent_story( 'E2E sweep in orde', 'Een bericht waarvan het verhaal klopt.' );
		list( $waiting_id )                         = $this->create_sent_story( 'E2E sweep wacht', 'Een bericht waarvan de run nog wacht.' );
		$new_id                                     = $this->create_enabled_draft( 'E2E sweep nieuw', 'Een bericht gaat live terwijl de plugin uit staat.' );
		$given_up_id                                = $this->create_enabled_draft( 'E2E sweep opgegeven', 'Een bericht waarvan de run het opgaf.' );
		$ended_id                                   = $this->create_enabled_draft( 'E2E sweep afgelopen', 'Oud nieuws waarvan het venster voorbij is.' );

		$this->update_post( $unpublished_id, array( 'post_status' => 'draft' ) );
		wp_delete_post( $deleted_id, true );
		$this->update_post( $new_id, array( 'post_status' => 'publish' ) );
		$this->update_post( $given_up_id, array( 'post_status' => 'publish' ) );
		$this->schedule_post( $ended_id, wp_date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) );
		update_option( 'knabbel_last_sweep', time(), false );
		deactivate_plugins( 'zw-knabbel-wp/zw-knabbel-wp.php' );
		activate_plugin( 'zw-knabbel-wp/zw-knabbel-wp.php' );
		$this->assert_same( 1, $this->action_count( self::SWEEP_HOOK, ActionScheduler_Store::STATUS_PENDING ), 'Activation must schedule the sweep once.' );
		$this->assert_same( false, get_option( 'knabbel_last_sweep' ), 'Deactivation must make the next sweep read every post.' );
		$this->assert_same(
			array( 0, 0, 0, 0, 0 ),
			array_map( $this->story_action_count( ... ), array( $unpublished_id, $deleted_id, $new_id, $given_up_id, $ended_id ) ),
			'Precondition: deactivation must drop the queued runs.'
		);

		// A run that gave up after the last save waits for the next save.
		KnabbelWP\save_story_state(
			$given_up_id,
			array(
				'status'          => StoryStatus::Error->value,
				'last_sync_error' => KnabbelWP\build_story_sync_error( 'Niet op te lossen', 'create', false ),
			)
		);
		// An error from before 2.2.0 on old news: a run would make a story that airs from today.
		KnabbelWP\save_story_state(
			$ended_id,
			array(
				'status'  => StoryStatus::Error->value,
				'message' => 'Kon spreektekst niet genereren',
				'synced'  => KnabbelWP\synced_values( get_post( $ended_id ) ),
			)
		);
		// A run that waits, here for a retry, is not missed.
		$this->update_post( $waiting_id, array( 'post_title' => 'E2E sweep wacht nieuw' ) );
		$args = array( 'post_id' => $waiting_id );
		as_unschedule_all_actions( self::STORY_HOOK, $args, self::ACTION_GROUP );
		as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS, self::STORY_HOOK, $args, self::ACTION_GROUP );
		// A run made the story but could not store its state, and the switch went off: only Babbel shows the story.
		list( $stateless_id ) = $this->create_sent_story( 'E2E sweep zonder state', 'Het verhaal staat live, maar de state ging verloren.' );
		delete_post_meta( $stateless_id, self::STATE_META_KEY );
		update_post_meta( $stateless_id, self::SEND_TO_BABBEL_META_KEY, 0 );

		// Only posts changed since the last sweep are read; the post deleted for good is found through its live story.
		update_option( 'knabbel_last_sweep', time(), false );
		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_action_scheduler( self::SWEEP_HOOK ) ), 'The sweep must not write to Babbel.' );
		$this->assert_same(
			array( 1, 1, 1, 1, 0, 1, 0, 0 ),
			array_map(
				$this->story_action_count( ... ),
				array( $unpublished_id, $deleted_id, $new_id, $stateless_id, $synced_id, $waiting_id, $given_up_id, $ended_id )
			),
			'The sweep must queue one run for each missed post, and none for a post in sync, with a waiting run, whose run gave up, or whose window ended.'
		);

		$this->run_story( $unpublished_id );
		$this->run_story( $deleted_id );
		$this->run_story( $new_id );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $unpublished_story );
		$this->assert_babbel_response_code( 404, 'GET', '/stories/' . $deleted_story );
		$this->assert_story_status( $new_id, StoryStatus::Sent, 'The run the sweep queued must create the story.' );

		// A post whose run was lost three hours ago, and that goes live with or without a save.
		$old_id = $this->create_enabled_draft( 'E2E sweep oud', 'Ging lang geleden live, maar de run ging verloren.' );
		$this->update_post( $old_id, array( 'post_status' => 'publish' ) );
		$old     = gmdate( 'Y-m-d H:i:s', time() - 3 * HOUR_IN_SECONDS );
		$went_up = static function ( string $date_gmt ) use ( $wpdb, $old_id, $old ): void {
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_date_gmt'     => $date_gmt,
					'post_modified_gmt' => $old,
				),
				array( 'ID' => $old_id )
			);
			clean_post_cache( $old_id );
			as_unschedule_all_actions( self::STORY_HOOK, array( 'post_id' => $old_id ), self::ACTION_GROUP );
		};
		$went_up( $old );
		KnabbelWP\sweep_missed_runs();
		$this->assert_same( 0, $this->story_action_count( $old_id ), 'A post changed before the last sweep must not be read again.' );
		$went_up( gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) );
		KnabbelWP\sweep_missed_runs();
		$this->assert_same( 1, $this->story_action_count( $old_id ), 'A scheduled post that went live since the last sweep must be read.' );
		$went_up( $old );
		delete_option( 'knabbel_last_sweep' );
		KnabbelWP\sweep_missed_runs();
		$this->assert_same( 1, $this->story_action_count( $old_id ), 'The first sweep must read every post.' );

		// Radio text choices: only those a run could send are read, every sweep.
		list( $pending_id )       = $this->create_sent_story( 'E2E sweep radiotekst', 'Een tekst wacht op een run.' );
		list( $conflict_id )      = $this->create_sent_story( 'E2E sweep conflict', 'Een geparkeerd conflict wacht op de redacteur.' );
		list( $conflict_flag_id ) = $this->create_sent_story( 'E2E sweep conflict met breaking', 'Een geparkeerd conflict met een breaking-keuze.' );
		$draft_id                 = $this->create_enabled_draft( 'E2E sweep concept', 'Een concept met een tekst die op publicatie wacht.' );
		update_post_meta( $pending_id, KnabbelWP\RADIO_PENDING_META, array( 'text' => 'Wacht op de run.' ) );
		update_post_meta(
			$conflict_id,
			KnabbelWP\RADIO_PENDING_META,
			array(
				'text'          => 'Tegengehouden.',
				'conflict_text' => 'In Knabbel.',
			)
		);
		update_post_meta(
			$conflict_flag_id,
			KnabbelWP\RADIO_PENDING_META,
			array(
				'text'          => 'Tegengehouden.',
				'conflict_text' => 'In Knabbel.',
				'is_breaking'   => true,
			)
		);
		update_post_meta( $draft_id, KnabbelWP\RADIO_PENDING_META, array( 'text' => 'Wacht op publicatie.' ) );
		$found = array_values( array_intersect( array( $pending_id, $conflict_id, $conflict_flag_id, $draft_id ), KnabbelWP\radio_pending_post_ids() ) );
		$this->assert_same(
			array( $pending_id, $conflict_flag_id ),
			$found,
			'The sweep must read published choices and a parked conflict with a breaking flag, and leave drafts and a bare parked conflict to the editor.'
		);
	}

	/**
	 * Creates an enabled draft or fails on WordPress errors.
	 *
	 * @param string $title   Post title, slashed.
	 * @param string $content Post content.
	 * @return int Post ID.
	 */
	private function create_enabled_draft( string $title, string $content ): int {
		$post_id = $this->create_draft( $title, $content );
		update_post_meta( $post_id, self::SEND_TO_BABBEL_META_KEY, 1 );

		return $post_id;
	}

	/**
	 * Creates a plain draft or fails on WordPress errors.
	 *
	 * @param string $title   Post title, slashed.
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
		$data = $this->rest_post_data( $post_id, 'edit' );
		$this->assert_same( true, array_key_exists( 'knabbel_sync_error', $data ), 'The edit context must have the sync warning field.' );
		return $data['knabbel_sync_error']['message'] ?? null;
	}

	/**
	 * Returns a post as the admin gets it from the REST API.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $context REST context.
	 * @param string $fields  Value for _fields, or '' for all fields.
	 * @return array<string, mixed> The response data.
	 */
	private function rest_post_data( int $post_id, string $context, string $fields = '' ): array {
		$previous_user = get_current_user_id();
		wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
		try {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
			$request->set_param( 'context', $context );
			if ( '' !== $fields ) {
				$request->set_param( '_fields', $fields );
			}
			$response = rest_do_request( $request );
			$this->assert_same( 200, $response->get_status(), 'The editor must be able to read the post.' );
			return rest_get_server()->response_to_data( $response, false );
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Publishes a post and runs its queued run.
	 *
	 * @param int $post_id Post ID.
	 */
	private function publish_and_process( int $post_id ): void {
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		$this->run_story( $post_id );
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
		$this->assert_story_status( $post_id, StoryStatus::Sent, 'Precondition: the story must be sent.' );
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
	 * Runs the due runs of a post.
	 *
	 * @param int $post_id        Post ID.
	 * @param int $expected_count Expected number of runs.
	 */
	private function run_story( int $post_id, int $expected_count = 1 ): void {
		$this->run_action_scheduler( self::STORY_HOOK, $expected_count, array( 'post_id' => $post_id ) );
	}

	/**
	 * Checks that one retry of a post waits about the given delay, then runs it now.
	 *
	 * @param int $post_id Post ID.
	 * @param int $delay   Expected seconds from now.
	 */
	private function run_retry( int $post_id, int $delay ): void {
		$this->assert_retry_delay( $post_id, $delay );
		$args = array( 'post_id' => $post_id );
		as_unschedule_all_actions( self::STORY_HOOK, $args, self::ACTION_GROUP );
		as_schedule_single_action( time(), self::STORY_HOOK, $args, self::ACTION_GROUP );
		$this->run_story( $post_id );
	}

	/**
	 * Asserts that one retry is queued for a post, after the given delay.
	 *
	 * @param int $post_id Post ID.
	 * @param int $delay   Expected delay in seconds.
	 */
	private function assert_retry_delay( int $post_id, int $delay ): void {
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::STORY_HOOK,
				'args'     => array( 'post_id' => $post_id ),
				'group'    => self::ACTION_GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
		$this->assert_same( 1, count( $pending ), 'One retry must be queued.' );
		$wait = reset( $pending )->get_schedule()->get_date()->getTimestamp() - time();
		$this->assert_same( true, abs( $wait - $delay ) <= 10, sprintf( 'The retry must wait %d seconds, not %d.', $delay, $wait ) );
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
	 * Counts pending runs for a post, also those queued by an older version.
	 *
	 * @param int $post_id Post ID.
	 * @return int Action count.
	 */
	private function story_action_count( int $post_id ): int {
		$args = array( 'post_id' => $post_id );
		return $this->action_count( self::STORY_HOOK, ActionScheduler_Store::STATUS_PENDING, $args )
			+ $this->action_count( self::LEGACY_STORY_HOOK, ActionScheduler_Store::STATUS_PENDING, $args );
	}

	/**
	 * Records the plugin's Babbel requests while a callback runs.
	 *
	 * @param callable $callback Code to run.
	 * @return array<int, array{0: string, 1: mixed}> Each request as "METHOD /path" and its decoded body, keys sorted.
	 */
	private function babbel_calls( callable $callback ): array {
		$calls    = array();
		$recorder = function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$calls ): false|array|WP_Error {
			if ( str_starts_with( $url, self::BABBEL_BASE_URL ) && empty( $args['headers'][ self::CLIENT_HEADER ] ) ) {
				$path    = (string) wp_parse_url( substr( $url, strlen( self::BABBEL_BASE_URL ) ), PHP_URL_PATH );
				$body    = json_decode( (string) ( $args['body'] ?? '' ), true );
				$calls[] = array( ( $args['method'] ?? 'GET' ) . ' ' . $path, is_array( $body ) ? $this->sorted( $body ) : null );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $recorder, 1, 3 );
		try {
			$callback();
		} finally {
			remove_filter( 'pre_http_request', $recorder, 1 );
		}

		return $calls;
	}

	/**
	 * Records the plugin's Babbel requests that change data, leaving out logins.
	 *
	 * @param callable $callback Code to run.
	 * @return array<int, array{0: string, 1: mixed}> Each write as "METHOD /path" and its decoded body, keys sorted.
	 */
	private function babbel_writes( callable $callback ): array {
		return array_values(
			array_filter(
				$this->babbel_calls( $callback ),
				static fn( array $call ): bool => ! str_starts_with( $call[0], 'GET ' ) && 'POST /sessions' !== $call[0]
			)
		);
	}

	/**
	 * Returns fields of the stored sync error of a state.
	 *
	 * @param array<string, mixed> $state  Story state.
	 * @param string               ...$keys Error fields.
	 * @return array<int, mixed> The values, null when missing.
	 */
	private function error_fields( array $state, string ...$keys ): array {
		return array_map( static fn( string $key ): mixed => $state['last_sync_error'][ $key ] ?? null, $keys );
	}

	/**
	 * Returns an array with its keys sorted, for comparing request bodies.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return array<string, mixed> The values.
	 */
	private function sorted( array $values ): array {
		ksort( $values );
		return $values;
	}

	/**
	 * Builds an HTTP API response.
	 *
	 * @param int                   $code    Status code.
	 * @param string                $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @return array<string, mixed> Response.
	 */
	private function http_response( int $code, string $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Sends a request through an independent test client.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   API path below /api/v1.
	 * @param array<string, mixed>|null $body   Optional JSON body.
	 * @param string                    $user   'admin', the account the plugin uses too, or 'other', another Babbel user.
	 * @return array<string, mixed> WordPress HTTP response.
	 * @throws RuntimeException When the HTTP request fails.
	 */
	private function babbel_request( string $method, string $path, ?array $body = null, string $user = 'admin' ): array {
		if ( ! isset( $this->babbel_cookies[ $user ] ) ) {
			$this->babbel_login( $user );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'cookies' => $this->babbel_cookies[ $user ],
			'headers' => array( self::CLIENT_HEADER => $user ),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::BABBEL_BASE_URL . $path, $args );
		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Independent Babbel request failed: ' . $response->get_error_message() );
		}

		return $response;
	}

	/**
	 * Authenticates an independent test client, and first creates the other Babbel user.
	 *
	 * @param string $user 'admin' or 'other'.
	 * @throws RuntimeException When the HTTP request fails.
	 */
	private function babbel_login( string $user ): void {
		if ( 'other' === $user ) {
			$created = $this->babbel_request(
				'POST',
				'/users',
				array(
					'username'  => self::OTHER_USER['username'],
					'full_name' => 'E2E andere redacteur',
					'password'  => self::OTHER_USER['password'],
					'role'      => 'editor',
				)
			);
			$this->assert_same(
				201,
				wp_remote_retrieve_response_code( $created ),
				'Babbel must create the other user: ' . wp_remote_retrieve_body( $created )
			);
		}

		// Keep the Babbel fixture credentials in sync with tests/playwright/utils.ts.
		$credentials = 'other' === $user ? self::OTHER_USER : array(
			'username' => 'admin',
			'password' => 'admin',
		);
		$response    = wp_remote_post(
			self::BABBEL_BASE_URL . '/sessions',
			array(
				'headers' => array(
					'Content-Type'      => 'application/json',
					self::CLIENT_HEADER => $user,
				),
				'body'    => wp_json_encode( $credentials ),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Independent Babbel login failed: ' . $response->get_error_message() );
		}

		$this->assert_same( 201, wp_remote_retrieve_response_code( $response ), 'Independent Babbel client must authenticate as ' . $user . '.' );
		$this->babbel_cookies[ $user ] = wp_remote_retrieve_cookies( $response );
		$this->assert_same( true, ! empty( $this->babbel_cookies[ $user ] ), 'Independent Babbel login must return a cookie.' );
	}

	/**
	 * Returns the Babbel user ID of a test client.
	 *
	 * @param string $user 'admin' or 'other'.
	 * @return mixed The ID.
	 */
	private function babbel_user_id( string $user ): mixed {
		return $this->babbel_get_json( '/sessions/current', 'The Babbel session must be readable.', $user )['id'] ?? null;
	}

	/**
	 * Returns the latest delete audit event of a story.
	 *
	 * @param string $story_id Story ID.
	 * @return array<string, mixed> The event.
	 */
	private function latest_delete_event( string $story_id ): array {
		$path = '/audit-events?' . http_build_query(
			array(
				'filter' => array(
					'entity_type' => 'story',
					'entity_id'   => $story_id,
					'action'      => 'delete',
				),
				'sort'   => '-id',
				'limit'  => 1,
			)
		);
		return (array) ( $this->babbel_get_json( $path, 'Babbel audit events must be readable.' )['data'][0] ?? array() );
	}

	/**
	 * Sends a GET request and decodes its JSON body.
	 *
	 * @param string $path    API path.
	 * @param string $message Failure message for a non-200 response.
	 * @param string $user    'admin' or 'other'.
	 * @return array<string, mixed> Decoded response.
	 */
	private function babbel_get_json( string $path, string $message, string $user = 'admin' ): array {
		$response = $this->babbel_request( 'GET', $path, null, $user );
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
	 * Returns the IDs of the Babbel stories of a post, also deleted ones.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, string> Story IDs.
	 */
	private function story_ids_by_external_id( int $post_id ): array {
		$path    = '/stories?' . http_build_query(
			array(
				'filter'  => array( 'external_id' => (string) $post_id ),
				'trashed' => 'with',
			)
		);
		$stories = $this->babbel_get_json( $path, 'Babbel stories must be searchable.' )['data'] ?? array();
		return array_map( static fn( array $story ): string => (string) $story['id'], $stories );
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
	 * Changes a story in Babbel as an editor, outside the plugin.
	 *
	 * @param string               $story_id Story ID.
	 * @param array<string, mixed> $fields   Story fields.
	 */
	private function update_in_babbel( string $story_id, array $fields ): void {
		$response = $this->babbel_request( 'PUT', '/stories/' . $story_id, $fields );
		$this->assert_same( 200, wp_remote_retrieve_response_code( $response ), 'Babbel must update the story: ' . wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Deletes a story in Babbel, outside the plugin.
	 *
	 * @param string $story_id Story ID.
	 * @param string $user     'admin' or 'other'.
	 */
	private function delete_in_babbel( string $story_id, string $user ): void {
		$response = $this->babbel_request( 'DELETE', '/stories/' . $story_id, null, $user );
		$this->assert_same( 204, wp_remote_retrieve_response_code( $response ), 'Babbel must delete the story.' );
	}

	/**
	 * Restores a deleted story in Babbel, outside the plugin.
	 *
	 * @param string $story_id Story ID.
	 * @param string $user     'admin' or 'other'.
	 */
	private function restore_in_babbel( string $story_id, string $user ): void {
		$response = $this->babbel_request( 'PATCH', '/stories/' . $story_id, array( 'deleted_at' => '' ), $user );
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
		$actual = array( $this->date_only( $story['start_date'] ?? '' ), $this->date_only( $story['end_date'] ?? '' ) );
		$this->assert_same(
			true,
			in_array( $actual, array( array( $before['start_date'], $before['end_date'] ), array( $after['start_date'], $after['end_date'] ) ), true ),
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
