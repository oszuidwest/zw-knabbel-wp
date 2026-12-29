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
			'switching off deletes the story and the meta box refuses text for it; switching on restores it with a recomputed window and its own text',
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
		$this->run_case( 'E2E-014', 'a run honours an edit or a switch-off made during the AI call or the lookup', $this->test_edit_during_ai_call( ... ) );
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
			'only editors who may edit a post change its radio text, never on a page, and a save reaches Babbel at once without a run',
			$this->test_radio_text_edits( ... )
		);
		$this->run_case(
			'E2E-024',
			'a save over a newer Babbel text, also one written while it saves, or a new text for a recording is refused; an outage refuses all reads and saves',
			$this->test_radio_text_conflict( ... )
		);
		$this->run_case(
			'E2E-025',
			'a text and breaking flag written on a draft create the story without an AI call',
			$this->test_radio_text_create( ... )
		);
		$this->run_case(
			'E2E-026',
			'the comparison page is there for editors once switched on, rates this site\'s stories in one cached read, and counts only aired ones',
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
				'word_limit'        => 40,
				'speech_text_box'   => true,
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
		// A blank written text still gets the AI text.
		update_post_meta( $post_id, KnabbelWP\SPEECH_TEXT_META, " \n " );

		update_option(
			'knabbel_few_shot_examples',
			array(
				array(
					'post_id'    => $post_id,
					'input'      => 'Dit huidige artikel mag nooit zijn eigen voorbeeld worden.',
					'output'     => 'Deze uitvoer moet buiten de AI-aanvraag blijven.',
					'provenance' => 'accepted',
				),
				array(
					'post_id'    => $post_id + 1001,
					'input'      => $accepted_example_input,
					'output'     => $accepted_example_output,
					'provenance' => 'accepted',
				),
				array(
					'post_id'    => $post_id + 1000,
					'input'      => $example_input,
					'output'     => $example_output,
					'provenance' => 'edited',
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
		$instructions = (string) ( $ai_request['instructions'] ?? '' );
		$this->assert_same(
			true,
			str_contains( $instructions, 'Het is ' . wp_date( 'Y' ) . '.' ),
			'The default prompt must state the current year.'
		);
		$this->assert_same(
			true,
			str_contains( $instructions, 'maximaal 40 woorden' ),
			'The default prompt must use the configured word limit.'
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
					'speech_prompt' => 'Eigen prompt, het is {year}, maximaal {words} woorden.',
					'ai_model'      => '',
				)
			)
		);
		$custom_generation = KnabbelWP\ai_generate_content( str_repeat( 'a', KnabbelWP\AI_GENERATION_ARTICLE_MAX_BYTES ), 0 );
		update_option( 'knabbel_settings', $settings );
		$custom_request = get_option( 'knabbel_e2e_ai_last_request', array() );
		$this->assert_same(
			'Eigen prompt, het is ' . wp_date( 'Y' ) . ', maximaal 40 woorden.',
			$custom_request['instructions'] ?? null,
			'A custom prompt must get the current year for {year} and the word setting for {words}.'
		);
		$this->assert_same(
			array( 'custom', $custom_request['instructions'] ?? null, 'openai/' . ( $custom_request['model'] ?? '' ) ),
			array(
				$custom_generation['generation']['prompt_source'] ?? null,
				$custom_generation['generation']['prompt'] ?? null,
				$custom_generation['generation']['model'] ?? null,
			),
			'The generation record must name a custom prompt as sent, after the replacements, and the model that answered.'
		);
		$this->assert_same(
			KnabbelWP\AI_GENERATION_ARTICLE_MAX_BYTES,
			strlen( $custom_generation['generation']['article'] ?? '' ),
			'An article at the size limit must stay in the generation record.'
		);
		$above_limit = KnabbelWP\ai_generate_content( str_repeat( 'a', KnabbelWP\AI_GENERATION_ARTICLE_MAX_BYTES + 1 ), 0 );
		$this->assert_same(
			array( self::GENERATED_TEXT, false ),
			array( $above_limit['text'] ?? null, isset( $above_limit['generation']['article'] ) ),
			'An article above the size limit must be left out of the record without failing the generation.'
		);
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
		$this->assert_story_window( $this->get_babbel_story( $story_id ), $date, 'Babbel must get the window of the new day.' );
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
		$this->assert_story_window( $this->get_babbel_story( $story_id ), $date, 'A scheduled story must get the window of its publish day.' );

		$editor_window = KnabbelWP\calculate_story_dates( $this->future_post_date( 20 ) );
		$this->update_in_babbel( $story_id, array_intersect_key( $editor_window, array_flip( array( 'start_date', 'end_date' ) ) ) );

		wp_publish_post( $post_id );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'Publishing by cron must queue a run.' );
		$this->assert_same( array(), $this->babbel_writes( fn() => $this->run_story( $post_id ) ), 'Publishing a scheduled post must not write to Babbel.' );
		$this->assert_story_window( $this->get_babbel_story( $story_id ), $this->future_post_date( 20 ), 'The date an editor set in Babbel must stay.' );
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
		$admin                  = (int) get_user_by( 'login', 'admin' )->ID;
		list( , $data )         = $this->radio_text_request( $admin, 'GET', $post_id );
		list( $code, $refusal ) = $this->save_radio_text( $admin, $post_id, 'Een tekst voor het verwijderde verhaal.', self::GENERATED_TEXT );
		$this->assert_same(
			array( true, 409, 'knabbel_radio_text_no_story' ),
			array( $data['story']['deleted'] ?? null, $code, $refusal['code'] ?? null ),
			'The meta box must show the deleted story and refuse a new text for it.'
		);

		// A text written for a first creation is never sent with a restore; the payload below has no text.
		update_post_meta( $post_id, KnabbelWP\SPEECH_TEXT_META, 'Een eerder geschreven tekst.' );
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
		$this->assert_story_window( $this->get_babbel_story( $story_id ), $date, 'A restored story must get the window of the new date.' );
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
								'text'         => 'Van een andere site.',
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
			$admin                = (int) get_user_by( 'login', 'admin' )->ID;
			list( $code, $error ) = $this->save_radio_text( $admin, $post_id, 'Nieuwe tekst.', '' );
			$this->assert_same( array( 409, 'other_link' ), array( $code, $error['code'] ?? null ), 'Identify a story belonging to another site.' );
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

		// A written text needs no AI call, and a post without state queues no run when it goes back to draft.
		$title   = 'E2E teruggezet tijdens het opzoeken';
		$post_id = $this->create_enabled_draft( $title, 'Een redacteur zet het bericht terug naar concept terwijl de run het verhaal zoekt.' );
		update_post_meta( $post_id, KnabbelWP\SPEECH_TEXT_META, 'Een tekst die nooit uitgaat.' );
		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );
		$to_draft = fn() => $this->update_post( $post_id, array( 'post_status' => 'draft' ) );
		$this->during_request( fn() => $this->run_story( $post_id ), $to_draft, 'filter[external_id]' );
		$this->assert_same(
			array( array(), 0, 0 ),
			array( KnabbelWP\get_story_state( $post_id ), $this->count_babbel_stories_by_title( $title ), $this->story_action_count( $post_id ) ),
			'A post back in draft after the lookup must not get a story.'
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

		$title   = 'E2E tekst geschreven tijdens generatie';
		$written = 'Tijdens het genereren zelf geschreven.';
		$post_id = $this->process_with_edit_during_ai_call( $title, fn( int $id ) => update_post_meta( $id, KnabbelWP\SPEECH_TEXT_META, $written ) );
		$before  = $this->count_babbel_stories_by_title( $title );
		$this->run_story( $post_id );
		$this->assert_same(
			array( 0, $written ),
			array( $before, $this->get_babbel_story( (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' ) )['text'] ?? null ),
			'A text written during generation must make the story in the next run instead of the generated one.'
		);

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
		$story    = $this->get_babbel_story( $story_id );
		$this->assert_same( 'E2E herpland met nieuwe titel', $story['title'] ?? null, 'The story must get the title the post has after generation.' );
		$this->assert_story_window( $story, $date, 'A post rescheduled during generation must get the window of its new date.' );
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

		$this->during_request( fn() => $this->run_story( $post_id ), fn() => $edit( $post_id ) );
		$this->assert_same( 1, $this->story_action_count( $post_id ), 'The edit during the run must queue another run.' );

		return $post_id;
	}

	/**
	 * Runs a callback and an action during its first request to a URL, by default the AI provider's.
	 *
	 * @param callable $callback What makes the request, such as a story run.
	 * @param callable $during   The action to take while the request runs.
	 * @param string   $url_part A part of the URL to wait for.
	 * @return mixed What the callback returns.
	 */
	private function during_request( callable $callback, callable $during, string $url_part = 'https://api.openai.com/v1/responses' ): mixed {
		$filter = static function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$filter, $during, $url_part ): false|array|WP_Error {
			if ( str_contains( $url, $url_part ) ) {
				remove_filter( 'pre_http_request', $filter, 5 );
				$during();
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $filter, 5, 3 );
		try {
			return $callback();
		} finally {
			remove_filter( 'pre_http_request', $filter, 5 );
		}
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
		$admin                  = (int) get_user_by( 'login', 'admin' )->ID;
		list( , $data )         = $this->radio_text_request( $admin, 'GET', $old_id );
		list( $code, $refusal ) = $this->radio_text_request( $admin, 'PUT', $old_id, array( 'is_breaking' => true ) );
		$this->assert_same(
			array( array( 'story' => null ), 409, 'knabbel_radio_text_no_story' ),
			array( $data, $code, $refusal['code'] ?? null ),
			'An old story Babbel cannot find by the post must read as none and take no change.'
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

		$pool = array_map( static fn ( int $id ): array => array( 'post_id' => $id ), range( 1, 9 ) );
		update_option( 'knabbel_few_shot_examples', $pool, false );
		$this->assert_same( range( 1, 8 ), array_column( KnabbelWP\get_few_shot_examples(), 'post_id' ), 'A request must get the newest eight examples.' );
		$this->assert_same( range( 2, 9 ), array_column( KnabbelWP\get_few_shot_examples( 1 ), 'post_id' ), 'The ninth must replace the current post.' );

		// The stub's text is so short that every example would count as rewritten.
		$story = array(
			'text'     => $edited_text,
			'status'   => 'active',
			'metadata' => array(
				'wordpress_id'         => $this->published_post_id,
				'original_speech_text' => str_replace( 'aantoonbaar door de redactie aangepaste ', '', $edited_text ),
			),
		);
		$this->update_in_babbel( $this->published_story_id, $story );

		as_enqueue_async_action( self::FEW_SHOT_HOOK, array(), self::ACTION_GROUP );
		$calls  = $this->babbel_calls( fn() => $this->run_action_scheduler( self::FEW_SHOT_HOOK ) );
		$cutoff = array_column( $calls, 1, 0 )['GET /stories']['filter']['created_at']['gte'] ?? '';
		$this->assert_same( 0, date_parse( $cutoff )['zone'] ?? null, 'The few-shot sync must send a created_at cutoff in UTC, got "' . $cutoff . '".' );

		$examples = get_option( 'knabbel_few_shot_examples', array() );
		$this->assert_same( 1, count( $examples ), 'Few-shot sync must cache the available candidate.' );
		$this->assert_same( $edited_text, $examples[0]['output'] ?? null, 'Few-shot output must use editor-corrected Babbel text.' );
		$this->assert_same( 'edited', $examples[0]['provenance'] ?? null, 'Few-shot sync must mark editor-corrected stories as edited.' );
		$this->assert_same(
			wp_strip_all_tags( get_post_field( 'post_content', $this->published_post_id ) ),
			$examples[0]['input'] ?? null,
			'Few-shot input must use current WordPress content.'
		);

		$story['created_at']                       = gmdate( DATE_ATOM );
		$story['metadata']['original_speech_text'] = $edited_text;
		$accepted                                  = KnabbelWP\build_few_shot_candidates( array( $story ) );
		$this->assert_same( 'accepted', $accepted[0]['provenance'] ?? null, 'An unchanged text must count as accepted.' );

		$story['metadata']['original_speech_text'] = self::GENERATED_TEXT;
		$this->assert_same( array(), KnabbelWP\build_few_shot_candidates( array( $story ) ), 'A rewritten text must not become an example.' );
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
		$request = fn( int $user_id, string $method, array $body = array() ): array =>
			$this->rest_request_as( $user_id, $method, '/knabbel/v1/speech-prompt', $body );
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
	 * Verifies who may change the radio text, and that a save reaches Babbel at once.
	 */
	private function test_radio_text_edits(): void {
		$post_id = $this->create_enabled_draft( 'E2E radiotekst', 'Een artikel waarvan de redactie de radiotekst in WordPress schrijft.' );
		$admin   = (int) get_user_by( 'login', 'admin' )->ID;
		$author  = wp_create_user( 'e2e-radio-author', wp_generate_password() );
		get_userdata( $author )->set_role( 'author' );
		$editor = wp_create_user( 'e2e-radio-editor', wp_generate_password() );
		get_userdata( $editor )->set_role( 'editor' );
		$this->update_post( $post_id, array( 'post_author' => $author ) );
		$this->publish_and_process( $post_id );
		$story_id = (string) ( KnabbelWP\get_story_state( $post_id )['story_id'] ?? '' );
		$page     = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'E2E pagina',
				'post_content' => 'Een pagina is geen radionieuws.',
			)
		);

		list( $code, $data ) = $this->radio_text_request( $editor, 'GET', $post_id );
		$this->assert_same(
			array(
				200,
				array(
					'story_id'    => $story_id,
					'deleted'     => false,
					'text'        => self::GENERATED_TEXT,
					'is_breaking' => false,
					'status'      => 'draft',
					'has_audio'   => false,
				),
			),
			array( $code, $data['story'] ?? null ),
			'The box must show the story as Babbel has it.'
		);

		foreach ( array( " \n\t ", str_repeat( 'é', KnabbelWP\RADIO_TEXT_MAX_LENGTH + 1 ) ) as $invalid ) {
			$this->assert_same( 400, $this->save_radio_text( $editor, $post_id, $invalid, self::GENERATED_TEXT )[0], 'Reject blank or oversized radio text.' );
		}

		$edited                = 'De redactie leest het pad C:\\radio voor.';
		$data['story']['text'] = $edited;
		$writes                = $this->babbel_writes(
			function () use ( $editor, $post_id, $edited, $data ): void {
				$saved = $this->save_radio_text( $editor, $post_id, $edited, self::GENERATED_TEXT );
				$this->assert_same( array( 200, $data ), $saved, 'A save must answer with the story as it is now.' );
			}
		);
		$this->assert_same(
			array( array( array( 'PUT /stories/' . $story_id, array( 'text' => $edited ) ) ), 0 ),
			array( $writes, $this->story_action_count( $post_id ) ),
			'A save must send only the edited text to Babbel at once, without a run.'
		);

		$breaking = array(
			'text'        => $edited,
			'base_text'   => $edited,
			'is_breaking' => true,
		);
		$this->assert_same(
			array( array( 'PUT /stories/' . $story_id, array( 'is_breaking' => true ) ) ),
			$this->babbel_writes( fn() => $this->radio_text_request( $editor, 'PUT', $post_id, $breaking ) ),
			'Only the changed breaking flag must go to Babbel.'
		);

		get_userdata( $editor )->add_cap( 'edit_published_posts', false );
		$codes = fn( int $user, int $id ): array => array(
			$this->radio_text_request( $user, 'GET', $id )[0],
			$this->radio_text_request( $user, 'PUT', $id, array( 'is_breaking' => true ) )[0],
		);
		$this->assert_same(
			array_fill( 0, 3, array( 403, 403 ) ),
			array( $codes( $author, $post_id ), $codes( $editor, $post_id ), $codes( $admin, $page ) ),
			'An author, an editor who may not edit the post, and a page all get no radio text.'
		);

		// The block editor sends every meta value it got, from a read or an autosave, with any meta change.
		$draft      = $this->create_enabled_draft( 'E2E concept van een auteur', 'Een auteur bewaart zijn eigen concept.' );
		$route      = '/wp/v2/posts/' . $draft;
		$radio_meta = array_flip( array( KnabbelWP\SPEECH_TEXT_META, KnabbelWP\BREAKING_META ) );
		$this->update_post( $draft, array( 'post_author' => $author ) );
		list( $read, $post )                   = $this->rest_request_as( $author, 'GET', $route, array( 'context' => 'edit' ) );
		$autosave                              = $this->own_draft_autosave_as( $author, $draft );
		$meta                                  = (array) ( $autosave['meta'] ?? array() );
		$switches                              = array_column( array( (array) ( $post['meta'] ?? array() ), $meta ), self::SEND_TO_BABBEL_META_KEY );
		$meta[ self::SEND_TO_BABBEL_META_KEY ] = false;
		list( $code )                          = $this->rest_request_as( $author, 'POST', $route, array( 'meta' => $meta ) );
		$author_text                           = array( 'meta' => array( KnabbelWP\SPEECH_TEXT_META => 'Van de auteur.' ) );
		list( $text_refused )                  = $this->rest_request_as( $author, 'POST', $route, $author_text );
		$breaking_meta                         = array( 'meta' => array( KnabbelWP\BREAKING_META => true ) );
		list( $flag_refused )                  = $this->rest_request_as( $author, 'POST', $route, $breaking_meta );
		$edit                                  = $this->rest_post_data( $draft, 'edit' );
		$settings                              = get_option( 'knabbel_settings' );
		update_option( 'knabbel_settings', array_merge( $settings, array( 'speech_text_box' => false ) ) );
		$off                 = $this->rest_post_data( $draft, 'edit' );
		$off_routes          = $codes( $admin, $post_id );
		list( $off_refused ) = $this->rest_request_as( $admin, 'POST', $route, $breaking_meta );
		update_option( 'knabbel_settings', $settings );
		list( $public, $view ) = $this->rest_request_as( 0, 'GET', '/wp/v2/posts/' . $post_id, array() );
		$this->assert_same(
			array( 200, array( true, true ), array(), array(), 200, '0', 403, 403, 2, array(), array( 403, 403 ), 403, 200, array() ),
			array(
				$read,
				$switches,
				array_intersect_key( (array) ( $post['meta'] ?? array() ), $radio_meta ),
				array_intersect_key( $meta, $radio_meta ),
				$code,
				get_post_meta( $draft, self::SEND_TO_BABBEL_META_KEY, true ),
				$text_refused,
				$flag_refused,
				count( array_intersect_key( (array) ( $edit['meta'] ?? array() ), $radio_meta ) ),
				array_intersect_key( (array) ( $off['meta'] ?? array() ), $radio_meta ),
				$off_routes,
				$off_refused,
				$public,
				array_intersect_key( (array) ( $view['meta'] ?? array() ), $radio_meta ),
			),
			'The setting gates the radio routes and meta. Authors can still save the post, and readers see no radio meta.'
		);
		wp_delete_post( $draft, true );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		// Handed back, as deleting the author would delete the post too.
		wp_delete_user( $author, $admin );
		wp_delete_user( $editor );
	}

	/**
	 * Verifies that a newer Babbel text or a recording is not overwritten, and that an outage refuses saves.
	 */
	private function test_radio_text_conflict(): void {
		list( $post_id, $story_id ) = $this->create_sent_story( 'E2E radiotekst conflict', 'Een artikel waarvan de tekst ook in Knabbel wordt aangepast.' );
		$admin                      = (int) get_user_by( 'login', 'admin' )->ID;
		$knabbel                    = 'In Knabbel aangepast door de nieuwslezer.';
		$this->update_in_babbel( $story_id, array( 'text' => $knabbel ) );

		list( $code, $data ) = $this->save_radio_text( $admin, $post_id, 'Mijn versie uit WordPress.', self::GENERATED_TEXT );
		$this->assert_same(
			array( 409, 'knabbel_radio_text_conflict', $knabbel ),
			array( $code, $data['code'] ?? null, $this->get_babbel_story( $story_id )['text'] ?? null ),
			'A save from an older text must be refused and leave Babbel alone.'
		);

		// Knabbel changes the text between the save's read and its write, the save's only request to this URL.
		$later               = 'Tijdens het opslaan in Knabbel aangepast.';
		list( $code, $data ) = $this->during_request(
			fn() => $this->save_radio_text( $admin, $post_id, 'Mijn versie over de Knabbel-tekst.', $knabbel ),
			fn() => $this->update_in_babbel( $story_id, array( 'text' => $later ) ),
			'/stories/' . $story_id
		);

		$story = $this->get_babbel_story( $story_id );
		// A Babbel before story revisions takes the write regardless.
		$this->assert_same(
			isset( $story['revision'] ) ? array( 409, 'knabbel_radio_text_conflict', $later ) : array( 200, null, 'Mijn versie over de Knabbel-tekst.' ),
			array( $code, $data['code'] ?? null, $story['text'] ?? null ),
			'With story revisions, a save must be refused when Knabbel changed the story between its read and its write.'
		);
		$knabbel = $story['text'];

		$this->record_in_babbel( $story_id );
		list( $code, $data ) = $this->save_radio_text( $admin, $post_id, 'Een nieuwe tekst na de opname.', $knabbel );
		// Knabbel renames the story while the flag saves; a flag needs no unchanged story.
		$renamed          = 'In Knabbel hernoemd.';
		list( $breaking ) = $this->during_request(
			fn() => $this->radio_text_request( $admin, 'PUT', $post_id, array( 'is_breaking' => true ) ),
			fn() => $this->update_in_babbel( $story_id, array( 'title' => $renamed ) ),
			'/stories/' . $story_id
		);
		$story            = $this->get_babbel_story( $story_id );
		$this->assert_same(
			array( 409, 'knabbel_radio_text_recorded', $knabbel, 200, true, $renamed ),
			array( $code, $data['code'] ?? null, $story['text'] ?? null, $breaking, $story['is_breaking'] ?? null, $story['title'] ?? null ),
			'A recorded story must refuse a new text and take the breaking flag during a rename.'
		);

		$down = fn() => $this->http_response( 503, 'Unavailable' );
		add_filter( 'pre_http_request', $down );
		try {
			$codes = array(
				$this->radio_text_request( $admin, 'GET', $post_id )[0],
				$this->radio_text_request( $admin, 'PUT', $post_id, array( 'is_breaking' => false ) )[0],
			);
		} finally {
			remove_filter( 'pre_http_request', $down );
		}
		$this->assert_same( array( 503, 503 ), $codes, 'With Babbel down, the box must neither read nor save.' );
	}

	/**
	 * Verifies that the text and breaking flag written on a draft create the story without an AI call.
	 */
	private function test_radio_text_create(): void {
		$post_id = $this->create_enabled_draft( 'E2E radiotekst vooraf', 'Een concept waarvan de redactie vooraf de radiotekst schrijft.' );
		$manual  = 'Zelf geschreven voor publicatie.';
		update_post_meta( $post_id, KnabbelWP\SPEECH_TEXT_META, $manual );
		update_post_meta( $post_id, KnabbelWP\BREAKING_META, true );

		$calls  = (int) get_option( 'knabbel_e2e_ai_call_count', 0 );
		$writes = $this->babbel_writes( fn() => $this->publish_and_process( $post_id ) );
		$this->assert_same(
			array( 'POST /stories', $manual, true, array( 'wordpress_id' => $post_id ), $calls, '' ),
			array(
				$writes[0][0] ?? null,
				$writes[0][1]['text'] ?? null,
				$writes[0][1]['is_breaking'] ?? null,
				$writes[0][1]['metadata'] ?? null,
				(int) get_option( 'knabbel_e2e_ai_call_count', 0 ),
				KnabbelWP\get_story_state( $post_id )['generated_speech_text'] ?? null,
			),
			'The story must be created from the draft text and flag, without an AI call or AI metadata.'
		);
	}

	/**
	 * Verifies the page that compares the AI text of each story with the text in Babbel.
	 */
	private function test_comparison(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/user.php';
		KnabbelWP\admin_init();
		$settings = get_option( 'knabbel_settings' );
		$author   = wp_create_user( 'e2e-comparison-author', wp_generate_password() );
		get_userdata( $author )->set_role( 'author' );
		$editor = wp_create_user( 'e2e-comparison-editor', wp_generate_password() );
		get_userdata( $editor )->set_role( 'editor' );

		$listed = static function ( int $user_id, bool $enabled ) use ( $settings ): bool {
			global $submenu;
			update_option( 'knabbel_settings', array( 'comparison_page' => $enabled ) + $settings );
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh menu per check.
			wp_set_current_user( $user_id );
			try {
				do_action( 'admin_menu', '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			} finally {
				wp_set_current_user( 0 );
			}
			return in_array( KnabbelWP\COMPARISON_PAGE, array_column( $submenu['edit.php'] ?? array(), 2 ), true );
		};
		$this->assert_same(
			array( true, false, false ),
			array( $listed( $editor, true ), $listed( $author, true ), $listed( $editor, false ) ),
			'Only editors and up must get the page under Posts, and only with the setting on.'
		);
		update_option( 'knabbel_settings', $settings );

		list( $same, $same_story )           = $this->create_sent_story( 'E2E vergelijking ongewijzigd', 'Een artikel met de tekst van de AI.' );
		list( $tweaked, $tweaked_story )     = $this->create_sent_story( 'E2E vergelijking aangepast', 'Een artikel waarvan een lezer de tekst iets aanpast.' );
		list( $rewritten, $rewritten_story ) = $this->create_sent_story( 'E2E vergelijking herschreven', 'Een artikel met een nieuwe tekst.' );
		// A newsreader in Knabbel and the newsroom in WordPress both change the text in Babbel. Three of them aired.
		$this->update_in_babbel( $tweaked_story, array( 'text' => self::GENERATED_TEXT . ' Erbij.' ) );
		$this->update_in_babbel( $rewritten_story, array( 'text' => 'Een geheel nieuwe tekst van de redactie.' ) );
		$this->update_in_babbel( $same_story, array( 'status' => 'expired' ) );
		$this->update_in_babbel( $tweaked_story, array( 'status' => 'expired' ) );
		// Written before the story existed, so there is no AI text.
		$own = $this->create_enabled_draft( 'E2E vergelijking zelf geschreven', 'Een artikel waarvan de redactie zelf de tekst schrijft.' );
		update_post_meta( $own, KnabbelWP\SPEECH_TEXT_META, 'Zelf geschreven radiotekst.' );
		$this->publish_and_process( $own );
		$this->update_in_babbel( (string) KnabbelWP\get_story_state( $own )['story_id'], array( 'status' => 'expired' ) );

		// Babbel cannot filter out a story from another site by its link.
		$other_id = 100000;
		$other    = static function ( array $response, array $args, string $url ) use ( $other_id ): array {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! str_starts_with( $url, self::BABBEL_BASE_URL . '/stories?' ) || ! is_array( $body['data'] ?? null ) ) {
				return $response;
			}
			array_unshift(
				$body['data'],
				array(
					'title'        => 'E2E vergelijking andere site',
					'text'         => 'Een tekst van een andere site.',
					'status'       => 'expired',
					'external_id'  => (string) $other_id,
					'external_url' => 'https://other.example/wp-admin/post.php?post=' . $other_id . '&action=edit',
					'metadata'     => array( 'original_speech_text' => 'Iets anders.' ),
				)
			);
			$response['body'] = (string) wp_json_encode( $body );
			return $response;
		};
		delete_transient( 'knabbel_comparison' );
		add_filter( 'http_response', $other, 10, 3 );
		try {
			$calls = $this->babbel_calls( KnabbelWP\comparison_stories( ... ) );
		} finally {
			remove_filter( 'http_response', $other );
		}
		$this->assert_same( array( 'GET /stories' ), array_column( $calls, 0 ), 'The comparison must read this short list with one request.' );
		$read = get_transient( 'knabbel_comparison' );
		$this->assert_same( false, $read['truncated'] ?? null, 'A handful of stories must not be reported as a cut-off list.' );
		$rated = array_column( $read['stories'], 'status', 'post_id' );
		$this->assert_same(
			array( 'unchanged', 'edited', 'rewritten', 'no_ai', null ),
			array( $rated[ $same ] ?? null, $rated[ $tweaked ] ?? null, $rated[ $rewritten ] ?? null, $rated[ $own ] ?? null, $rated[ $other_id ] ?? null ),
			'Each story of this site must be rated by its share of changed words, and the story of another site left out.'
		);
		$this->assert_same( array(), $this->babbel_calls( KnabbelWP\comparison_stories( ... ) ), 'A second read within minutes must come from the cache.' );

		$render = static function ( array $query ): string {
			$request_uri            = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored below.
			$_GET                   = $query;
			$_SERVER['REQUEST_URI'] = add_query_arg( array( 'page' => KnabbelWP\COMPARISON_PAGE ) + $query, '/wp-admin/edit.php' );
			ob_start();
			try {
				KnabbelWP\comparison_page();
			} finally {
				$_GET                   = array();
				$_SERVER['REQUEST_URI'] = $request_uri;
			}
			return (string) ob_get_clean();
		};
		$list   = $render( array( 'status' => 'edited' ) );
		$detail = $render( array( 'post_id' => (string) $rewritten ) );
		$this->assert_same(
			array( true, true, true, false, true, true ),
			array(
				str_contains( $list, 'Aired with an AI text: 2. Unchanged: 50%, edited: 50%, rewritten: 0%.' ),
				str_contains( $list, 'E2E vergelijking aangepast' ),
				str_contains( $list, '33.3%' ),
				str_contains( $list, 'E2E vergelijking herschreven' ),
				str_contains( $detail, 'Een geheel nieuwe tekst van de redactie.' ) && str_contains( $detail, self::GENERATED_TEXT ),
				str_contains( $detail, 'diff is-split-view' ),
			),
			'The shares must count only the aired stories with an AI text, the filter only its status, and a story must show both texts as a diff.'
		);

		// The first Babbel page fills two table pages. The next repeats its last story, as after a new story, and has the story on the third table page.
		$rows = array();
		foreach ( range( 1, 101 ) as $number ) {
			$rows[] = array(
				'external_id'  => (string) $number,
				'external_url' => KnabbelWP\story_external_url( $number ),
				'title'        => sprintf( 'E2E pagina %03d', $number ),
				'text'         => 'Tekst.',
				'status'       => 'expired',
				'metadata'     => array( 'original_speech_text' => 'Tekst.' ),
			);
		}
		$fail_second_page = false;
		$list_page        = function ( false|array|WP_Error $pre, array $args, string $url ) use ( $rows, &$fail_second_page ): false|array|WP_Error {
			if ( ! str_starts_with( $url, self::BABBEL_BASE_URL . '/stories?' ) ) {
				return $pre;
			}
			wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			if ( $fail_second_page && (int) $query['offset'] > 0 ) {
				return $this->http_response( 503, 'Unavailable' );
			}
			$data = array_slice( $rows, max( 0, (int) $query['offset'] - 1 ), (int) $query['limit'] );
			return $this->http_response( 200, (string) wp_json_encode( array( 'data' => $data ) ) );
		};
		delete_transient( 'knabbel_comparison' );
		add_filter( 'pre_http_request', $list_page, 10, 3 );
		try {
			$third = $render(
				array(
					'status' => 'unchanged',
					'paged'  => '3',
				)
			);

			// A failure after a successful Babbel page must discard the partial read.
			delete_transient( 'knabbel_comparison' );
			$fail_second_page = true;
			$failed           = $render( array() );
		} finally {
			remove_filter( 'pre_http_request', $list_page );
		}
		$this->assert_same(
			array( false, true, true ),
			array(
				str_contains( $third, 'E2E pagina 100' ),
				str_contains( $third, 'E2E pagina 101' ),
				str_contains( html_entity_decode( $third ), 'status=unchanged&paged=2"' ),
			),
			'The third page must show the story from the second Babbel response once, with links that keep the status filter.'
		);

		$this->assert_same(
			array( true, false ),
			array( str_contains( $failed, 'Babbel could not be reached' ), get_transient( 'knabbel_comparison' ) ),
			'A failed second Babbel page must give a message and cache nothing.'
		);

		wp_delete_user( $author );
		wp_delete_user( $editor );
	}

	/**
	 * Assigns a newsreader and uploads a second of tone as their recording in Knabbel.
	 *
	 * @param string $story_id Story ID.
	 */
	private function record_in_babbel( string $story_id ): void {
		$response = $this->babbel_request( 'POST', '/voices', array( 'name' => 'E2E Inspreker' ) );
		$this->assert_same( 201, wp_remote_retrieve_response_code( $response ), 'Babbel must create the voice: ' . wp_remote_retrieve_body( $response ) );
		$voice_id = (int) ( json_decode( wp_remote_retrieve_body( $response ), true )['id'] ?? 0 );
		$this->update_in_babbel( $story_id, array( 'voice_id' => $voice_id ) );

		// One second of tone, repeating a four-sample cycle.
		$rate    = 8000;
		$samples = str_repeat( pack( 'v4', 0, 12000, 0, -12000 ), intdiv( $rate, 4 ) );
		$format  = pack( 'VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16 );
		$wav     = 'RIFF' . pack( 'V', 36 + strlen( $samples ) ) . 'WAVEfmt ' . $format . 'data' . pack( 'V', strlen( $samples ) ) . $samples;

		$boundary = 'knabbel' . wp_generate_password( 12, false );
		$part     = "Content-Disposition: form-data; name=\"audio\"; filename=\"opname.wav\"\r\nContent-Type: audio/wav\r\n\r\n";
		$body     = "--{$boundary}\r\n{$part}{$wav}\r\n--{$boundary}--\r\n";
		$response = $this->babbel_request( 'POST', '/stories/' . $story_id . '/audio', $body, 'admin', 'multipart/form-data; boundary=' . $boundary );
		$this->assert_same( 201, wp_remote_retrieve_response_code( $response ), 'Babbel must take the recording: ' . wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Saves a text from the version the editor saw.
	 *
	 * @param int    $user_id   Editor ID.
	 * @param int    $post_id   Post ID.
	 * @param string $text      New text.
	 * @param string $base_text Text the editor started from.
	 * @return array{0: int, 1: array<string, mixed>} REST status and response data.
	 */
	private function save_radio_text( int $user_id, int $post_id, string $text, string $base_text ): array {
		return $this->radio_text_request(
			$user_id,
			'PUT',
			$post_id,
			array(
				'text'      => $text,
				'base_text' => $base_text,
			)
		);
	}

	/**
	 * Calls a radio text route as a user.
	 *
	 * @param int                  $user_id User ID.
	 * @param string               $method  HTTP method.
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $body    Body parameters.
	 * @return array{0: int, 1: array<string, mixed>} The status and the response data as JSON would give it.
	 */
	private function radio_text_request( int $user_id, string $method, int $post_id, array $body = array() ): array {
		return $this->rest_request_as( $user_id, $method, "/knabbel/v1/posts/{$post_id}/radio-text", $body );
	}

	/**
	 * Returns what an autosave of a user's own draft answers: the post itself.
	 *
	 * The autosave request is not dispatched, as it marks the rest of the suite as an autosave.
	 *
	 * @param int $user_id User ID.
	 * @param int $post_id Post ID.
	 * @return array<string, mixed> Response data.
	 */
	private function own_draft_autosave_as( int $user_id, int $post_id ): array {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id . '/autosaves' );
		$request->set_param( 'context', 'edit' );
		$previous_user = get_current_user_id();
		wp_set_current_user( $user_id );
		try {
			$response = ( new WP_REST_Autosaves_Controller( 'post' ) )->prepare_item_for_response( get_post( $post_id ), $request );
		} finally {
			wp_set_current_user( $previous_user );
		}
		return (array) $response->get_data();
	}

	/**
	 * Dispatches a REST request as a user and restores the caller's user afterwards.
	 *
	 * @param int                  $user_id User ID.
	 * @param string               $method  HTTP method.
	 * @param string               $route   REST route.
	 * @param array<string, mixed> $params  Request parameters.
	 * @return array{0: int, 1: array<string, mixed>} Status and response data.
	 */
	private function rest_request_as( int $user_id, string $method, string $route, array $params ): array {
		$rest = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$rest->set_param( $key, $value );
		}
		$previous_user = get_current_user_id();
		wp_set_current_user( $user_id );
		try {
			$response = rest_do_request( $rest );
			return array( $response->get_status(), rest_get_server()->response_to_data( $response, false ) );
		} finally {
			wp_set_current_user( $previous_user );
		}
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
		$params = array( 'context' => $context );
		if ( '' !== $fields ) {
			$params['_fields'] = $fields;
		}
		list( $status, $data ) = $this->rest_request_as( (int) get_user_by( 'login', 'admin' )->ID, 'GET', '/wp/v2/posts/' . $post_id, $params );
		$this->assert_same( 200, $status, 'The editor must be able to read the post.' );
		return $data;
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
	 * @return array<int, array{0: string, 1: mixed}> Each request as "METHOD /path" and its decoded body, or its query without one, keys sorted.
	 */
	private function babbel_calls( callable $callback ): array {
		$calls    = array();
		$recorder = function ( false|array|WP_Error $pre, array $args, string $url ) use ( &$calls ): false|array|WP_Error {
			if ( str_starts_with( $url, self::BABBEL_BASE_URL ) && empty( $args['headers'][ self::CLIENT_HEADER ] ) ) {
				wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$path    = (string) wp_parse_url( substr( $url, strlen( self::BABBEL_BASE_URL ) ), PHP_URL_PATH );
				$body    = json_decode( (string) ( $args['body'] ?? '' ), true ) ?? ( array() === $query ? null : $query );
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
	 * @param string                           $method       HTTP method.
	 * @param string                           $path         API path below /api/v1.
	 * @param array<string, mixed>|string|null $body         Optional body, sent as JSON unless it is a string.
	 * @param string                           $user         'admin', the account the plugin uses too, or 'other', another Babbel user.
	 * @param string                           $content_type Content type of the body.
	 * @return array<string, mixed> WordPress HTTP response.
	 * @throws RuntimeException When the HTTP request fails.
	 */
	private function babbel_request(
		string $method,
		string $path,
		array|string|null $body = null,
		string $user = 'admin',
		string $content_type = 'application/json'
	): array {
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
			$args['headers']['Content-Type'] = $content_type;
			$args['body']                    = is_string( $body ) ? $body : wp_json_encode( $body );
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
	 * @param array<string, mixed> $story     Babbel story.
	 * @param string               $base_date Base date for calculate_story_dates().
	 * @param string               $message   Failure message.
	 */
	private function assert_story_window( array $story, string $base_date, string $message ): void {
		$dates = KnabbelWP\calculate_story_dates( $base_date );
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
