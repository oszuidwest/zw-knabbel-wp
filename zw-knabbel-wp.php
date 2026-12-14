<?php
/**
 * Plugin Name: ZuidWest Knabbel
 * Plugin URI: https://github.com/oszuidwest/zw-knabbel-wp
 * Description: WordPress plugin om berichten naar de Babbel API te sturen voor het radionieuws. Gebruikt de WordPress AI Client voor AI-gegenereerde content.
 * Version: 2.3.0
 * Requires at least: 7.0
 * Requires PHP: 8.4
 * Author: Streekomroep ZuidWest
 * Author URI: https://www.zuidwesttv.nl
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: zw-knabbel-wp
 * Domain Path: /languages
 *
 * @package KnabbelWP
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Read version from plugin header (single source of truth).
$knabbel_plugin_data = get_file_data( __FILE__, array( 'Version' => 'Version' ) );
define( 'KNABBEL_VERSION', $knabbel_plugin_data['Version'] );
unset( $knabbel_plugin_data );
define( 'KNABBEL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'KNABBEL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Load composer autoloader.
require_once KNABBEL_PLUGIN_DIR . 'vendor/autoload.php';

// Load Action Scheduler (not PSR-4, needs explicit bootstrap).
require_once KNABBEL_PLUGIN_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

// Direct includes.
require_once KNABBEL_PLUGIN_DIR . 'includes/capabilities.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/story-status.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/weekdays.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/babbel-api.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/ai-handler.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/few-shot-selection.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/few-shot-cache.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/reconcile.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/speech-prompt-rest.php';
require_once KNABBEL_PLUGIN_DIR . 'includes/radio-text.php';

// Register plugin lifecycle hooks.
add_action( 'init', __NAMESPACE__ . '\\init' );
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate' );

/**
 * Reports whether Debug Mode is enabled.
 *
 * @since 0.1.0
 * @return bool True when debug mode is enabled, false otherwise.
 */
function debug_enabled(): bool {
	return ! empty( get_plugin_settings()['debug_mode'] );
}

/**
 * Bounds context for recent-error storage.
 *
 * Debug logs retain the complete context, but persistent production data is
 * limited to known diagnostic fields and excludes response/request bodies.
 *
 * @since 0.5.0
 * @param array<string, mixed> $context Raw log context.
 * @return array<string, mixed> Safe context for persistent storage.
 *
 * @phpstan-param LogContext $context
 */
function prepare_log_context_for_storage( array $context ): array {
	$safe_context = array();

	// Textual diagnostic fields, bounded per field.
	$text_fields = array(
		'endpoint'   => 500,
		'story_id'   => 100,
		'error'      => 500,
		'context'    => 100,
		'api_error'  => 500,
		'json_error' => 500,
		'error_code' => 100,
	);
	foreach ( $text_fields as $key => $max_length ) {
		if ( isset( $context[ $key ] ) && is_scalar( $context[ $key ] ) ) {
			$value                = sanitize_textarea_field( (string) $context[ $key ] );
			$safe_context[ $key ] = wp_html_excerpt( $value, $max_length, '' );
		}
	}

	// Numeric diagnostic fields.
	foreach ( array( 'post_id', 'response_code' ) as $key ) {
		if ( isset( $context[ $key ] ) && is_numeric( $context[ $key ] ) ) {
			$safe_context[ $key ] = (int) $context[ $key ];
		}
	}

	// Bounded list of field names.
	if ( isset( $context['fields'] ) && is_array( $context['fields'] ) ) {
		$fields = array();
		foreach ( array_slice( $context['fields'], 0, 20 ) as $field ) {
			if ( is_scalar( $field ) ) {
				$fields[] = sanitize_key( (string) $field );
			}
		}
		$safe_context['fields'] = $fields;
	}

	return $safe_context;
}

/**
 * Sanitizes an error for bounded storage.
 *
 * This also normalizes legacy entries before they are written back, ensuring
 * previously stored response bodies do not remain in the rolling list.
 *
 * @since 0.5.0
 * @param array<string, mixed> $entry Raw error entry.
 * @return array<string, mixed>|null Sanitized entry, or null when invalid.
 *
 * @phpstan-return RecentError|null
 */
function prepare_recent_error_for_storage( array $entry ): ?array {
	if ( ! isset( $entry['component'], $entry['message'] ) || ! is_scalar( $entry['component'] ) || ! is_scalar( $entry['message'] ) ) {
		return null;
	}

	$timestamp = isset( $entry['timestamp'] ) && is_scalar( $entry['timestamp'] )
		? wp_html_excerpt( sanitize_text_field( (string) $entry['timestamp'] ), 32, '' )
		: current_time( 'mysql' );
	$context   = isset( $entry['context'] ) && is_array( $entry['context'] ) ? $entry['context'] : array();

	return array(
		'timestamp' => $timestamp,
		'component' => wp_html_excerpt( sanitize_text_field( (string) $entry['component'] ), 80, '' ),
		'message'   => wp_html_excerpt( sanitize_textarea_field( (string) $entry['message'] ), 500, '' ),
		'context'   => prepare_log_context_for_storage( $context ),
	);
}

/**
 * Normalizes a stored error history.
 *
 * @since 0.5.0
 * @param mixed $stored_errors Stored option value.
 * @return list<array<string, mixed>>
 *
 * @phpstan-return list<RecentError>
 */
function prepare_error_history( mixed $stored_errors ): array {
	$errors = array();
	if ( ! is_array( $stored_errors ) ) {
		return $errors;
	}

	foreach ( $stored_errors as $stored_error ) {
		if ( ! is_array( $stored_error ) ) {
			continue;
		}

		$prepared_error = prepare_recent_error_for_storage( $stored_error );
		if ( null !== $prepared_error ) {
			$errors[] = $prepared_error;
		}
	}

	return $errors;
}

/**
 * Adds an error using bounded optimistic retries.
 *
 * This is a diagnostic buffer rather than an audit log. A collision never
 * overwrites another request's entry, while the small retry limit keeps error
 * bursts from adding unbounded latency to the request that emitted the log.
 *
 * @since 0.5.0
 * @param array<string, mixed> $new_error Prepared error entry.
 *
 * @phpstan-param RecentError $new_error
 */
function append_recent_error( array $new_error ): void {
	global $wpdb;

	$option_name  = 'knabbel_recent_errors';
	$max_attempts = 3;

	for ( $attempt = 0; $attempt < $max_attempts; ++$attempt ) {
		// A direct read is required so the serialized value can be used as the
		// compare-and-swap token in the conditional update below.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored_value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$option_name
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $stored_value ) {
			if ( add_option( $option_name, array( $new_error ), '', false ) ) {
				return;
			}
		} else {
			$recent_errors   = prepare_error_history( maybe_unserialize( $stored_value ) );
			$recent_errors[] = $new_error;
			$recent_errors   = array_slice( $recent_errors, -10 );
			$new_value       = maybe_serialize( $recent_errors );

			if ( $new_value === $stored_value ) {
				return;
			}

			// Only update the row if no other request changed it after our read.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'off' WHERE option_name = %s AND option_value = %s",
					$new_value,
					$option_name,
					$stored_value
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( 1 === $updated ) {
				wp_cache_delete( $option_name, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				return;
			}
		}
	}
}

/**
 * Writes structured diagnostics to WordPress logging and recent errors.
 *
 * @since 0.1.0
 * @param string               $level     Log level: 'error', 'warning', 'info'.
 * @param string               $component Component name: 'BabbelApi', 'AiHandler', etc.
 * @param string               $message   Log message.
 * @param array<string, mixed> $context   Additional context data.
 *
 * @phpstan-param LogContext $context
 */
function log( string $level, string $component, string $message, array $context = array() ): void {
	// Store critical errors for admin display regardless of debug logging.
	if ( 'error' === $level ) {
		$new_error = prepare_recent_error_for_storage(
			array(
				'timestamp' => current_time( 'mysql' ),
				'component' => $component,
				'message'   => $message,
				'context'   => $context,
			)
		);
		if ( null !== $new_error ) {
			append_recent_error( $new_error );
		}
	}

	// Only write to the PHP error log when WordPress debug logging is enabled.
	if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
		return;
	}

	$log_entry = sprintf(
		'[Knabbel WP] [%s] [%s] %s%s',
		strtoupper( $level ),
		$component,
		$message,
		empty( $context ) ? '' : ' | Context: ' . wp_json_encode( $context, JSON_UNESCAPED_UNICODE )
	);

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging to WP_DEBUG_LOG.
	error_log( $log_entry );
}

/**
 * Stores the story state of a post.
 *
 * Only a reconcile run writes the state, and it holds the lock of the post.
 *
 * @since 2.2.0
 * @param int                  $post_id The post ID.
 * @param array<string, mixed> $state   The full story state.
 * @return bool False when the state could not be written.
 *
 * @phpstan-param StoryState $state
 */
function save_story_state( int $post_id, array $state ): bool {
	$old              = get_story_state( $post_id );
	$state['post_id'] = $post_id;
	if ( ( $old['status'] ?? null ) !== ( $state['status'] ?? null ) ) {
		$state['status_changed_at'] = current_time( 'mysql' );
	}
	if ( $state === $old ) {
		return true;
	}

	// update_post_meta() unslashes the value, which would drop backslashes from a title. It also gives false for an
	// unchanged value, but that returned above, so treat false as a failed write.
	if ( false === update_post_meta( $post_id, '_zw_knabbel_story_state', wp_slash( $state ) ) ) {
		log( 'error', 'Reconcile', 'Could not store a story state', array( 'post_id' => $post_id ) );
		return false;
	}

	/**
	 * Fires when story state is changed.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $post_id   The post ID.
	 * @param array $state     The new story state array.
	 * @param array $old       The previous story state array.
	 */
	do_action( 'knabbel_story_state_changed', $post_id, $state, $old );
	return true;
}

/**
 * Deletes the story state of a post that has no story left in Babbel.
 *
 * @since 2.2.0
 * @param int $post_id The post ID.
 */
function delete_story_state( int $post_id ): void {
	delete_post_meta( $post_id, '_zw_knabbel_story_state' );
}

/**
 * Returns story state data for a post.
 *
 * @since 0.1.0
 * @param int $post_id The post ID.
 * @return array<string, mixed> Story state data, or an empty array.
 *
 * @phpstan-return StoryState
 */
function get_story_state( int $post_id ): array {
	$state = get_post_meta( $post_id, '_zw_knabbel_story_state', true );
	return is_array( $state ) ? $state : array();
}

/**
 * Builds a bounded error for persistent story state.
 *
 * @since 0.5.0
 * @since 2.1.0 Records whether saving the post again can fix the error.
 * @param string $message   Error message to show to operators and editors.
 * @param string $operation Sync operation: create, update, restore, or delete.
 * @param bool   $retry     Whether saving the post again can fix the error; false when it would fail the same way.
 * @return array{message: string, occurred_at: string, operation: string, retry: bool} Sync error data.
 *
 * @phpstan-return array{message: string, occurred_at: string, operation: string, retry: bool}
 */
function build_story_sync_error( string $message, string $operation, bool $retry = true ): array {
	$allowed_operations = array( 'create', 'update', 'restore', 'delete' );
	$operation          = sanitize_key( $operation );

	return array(
		'message'     => wp_html_excerpt( sanitize_textarea_field( $message ), 500, '' ),
		'occurred_at' => current_time( 'mysql' ),
		'operation'   => in_array( $operation, $allowed_operations, true ) ? $operation : 'update',
		'retry'       => $retry,
	);
}

/**
 * Returns a valid sync error from story state.
 *
 * @since 0.5.0
 * @since 0.8.0 Returns null for a blank message.
 * @since 2.1.0 Also returns whether saving the post again can fix the error.
 * @since 2.2.0 Takes the retry flag of an update error as stored.
 * @param array<string, mixed> $state Story state data.
 * @return array{message: string, occurred_at: string, operation: string, retry: bool}|null Sync error, or null when absent, malformed, or blank.
 *
 * @phpstan-return array{message: string, occurred_at: string, operation: string, retry: bool}|null
 */
function get_story_sync_error( array $state ): ?array {
	$error = $state['last_sync_error'] ?? null;
	if ( ! is_array( $error ) || ! isset( $error['message'], $error['occurred_at'], $error['operation'] ) ) {
		return null;
	}
	if ( ! is_string( $error['message'] ) || ! is_string( $error['occurred_at'] ) || ! is_string( $error['operation'] ) ) {
		return null;
	}
	if ( '' === trim( $error['message'] ) ) {
		return null;
	}

	return array(
		'message'     => $error['message'],
		'occurred_at' => $error['occurred_at'],
		'operation'   => $error['operation'],
		// Errors stored before 2.1.0 have no flag. Most of those can be fixed by saving again;
		// an old deleted-story error then shows the button too, until the next run stores the flag.
		'retry'       => false !== ( $error['retry'] ?? true ),
	);
}

/**
 * Formats a stored datetime for admin display.
 *
 * Accepts a local-time MySQL string as written by current_time( 'mysql' ), or a
 * Unix timestamp. Falls back to the raw input when it cannot be parsed.
 *
 * @since 0.8.0
 * @param int|string $datetime Stored local-time string or Unix timestamp.
 * @return string Localized date and time in the site's display format.
 */
function format_stored_datetime( int|string $datetime ): string {
	$timestamp = is_int( $datetime ) || false !== filter_var( $datetime, FILTER_VALIDATE_INT )
		? (int) $datetime
		: strtotime( $datetime . ' ' . wp_timezone_string() );
	if ( false === $timestamp ) {
		return (string) $datetime;
	}

	$formatted = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	return false === $formatted ? (string) $datetime : $formatted;
}

/**
 * Derives story dates from a base date and configured offsets.
 *
 * Callers pass the day story_window() works out.
 *
 * @since 0.2.0
 * @param string $base_date Date string to calculate from (e.g., 'now' or '2025-01-15 10:00:00').
 * @return array{start_date: string, end_date: string, weekdays: int} Story dates and weekdays bitmask.
 */
function calculate_story_dates( string $base_date = 'now' ): array {
	$options      = get_plugin_settings();
	$start_offset = (int) $options['start_days_offset'];
	$end_offset   = (int) $options['end_days_offset'];

	$tz   = wp_timezone();
	$base = new \DateTimeImmutable( $base_date, $tz );

	return array(
		'start_date' => $base->modify( "+{$start_offset} day" )->format( 'Y-m-d' ),
		'end_date'   => $base->modify( "+{$end_offset} day" )->format( 'Y-m-d' ),
		'weekdays'   => settings_to_weekdays_bitmask( $options ),
	);
}

/**
 * Returns the link a story is created with, which a lookup in Babbel compares.
 *
 * @since 2.1.0
 * @param int $post_id Post ID.
 * @return string The edit screen URL of the post.
 */
function story_external_url( int $post_id ): string {
	// The worker runs without a user, and get_edit_post_link() needs one who may edit the post.
	return admin_url( 'post.php?post=' . $post_id . '&action=edit' );
}

/**
 * Reports whether a post should have a story: published or scheduled, with Radio News on.
 *
 * @since 2.1.1
 * @param \WP_Post $post The post.
 * @return bool True when the post should have a story.
 */
function post_wants_story( \WP_Post $post ): bool {
	return in_array( $post->post_status, array( 'publish', 'future' ), true ) && (bool) get_post_meta( $post->ID, '_zw_knabbel_send_to_babbel', true );
}

/**
 * Loads translations and registers plugin hooks.
 *
 * @since 0.1.0
 * @since 0.8.0 Runs legacy cleanup only when the installed version changes.
 * @since 2.2.0 Moves story states to the reconcile format once.
 * @since 2.3.0 Schedules the sweep for missed runs.
 * @since 2.4.0 Adds the prompt bot role and registers the speech prompt REST route.
 * @since 2.4.0 Grants the radio news capabilities once.
 */
function init(): void {
	load_plugin_textdomain( 'zw-knabbel-wp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

	// Its own version, so the grants reach a site whichever release first carries them.
	migrate_radio_capabilities();

	// Run one-time migrations only when the installed version changes.
	if ( KNABBEL_VERSION !== get_option( 'knabbel_version' ) ) {
		cleanup_legacy_data();
		// Activation does not run on an update. A lost sweep comes back with Action Scheduler's daily check below.
		schedule_reconcile_sweep();
		add_role(
			'knabbel_prompt_bot',
			'Knabbel prompt bot',
			array(
				'read'                   => true,
				SPEECH_PROMPT_CAPABILITY => true,
			)
		);
		update_option( 'knabbel_version', KNABBEL_VERSION, false );
	}
	// Its own flag, so it runs once whatever version it ships in; autoloaded, so checking it costs no query. Set after
	// the pass, so a pass that stops halfway goes on in the next request; requests at the same time skip what is done.
	if ( ! get_option( 'knabbel_reconcile_states' ) && migrate_story_states() ) {
		update_option( 'knabbel_reconcile_states', 1, true );
	}

	// Register few-shot example sync hook and ensure it is scheduled.
	// Schedule check runs on every init because activation hooks do not fire on plugin updates.
	few_shot_register_hook();
	few_shot_schedule_sync();
	// Not on every request, which would cost a queue lookup each time.
	add_action( 'action_scheduler_ensure_recurring_actions', __NAMESPACE__ . '\\schedule_reconcile_sweep' );

	add_action( 'rest_api_init', __NAMESPACE__ . '\\speech_prompt_register_routes' );
	add_action( 'rest_api_init', __NAMESPACE__ . '\\radio_text_register_routes' );

	// Register global post hooks for REST API, CLI, and cron support.
	// This file contains only sync logic, no admin UI code.
	require_once KNABBEL_PLUGIN_DIR . 'includes/post-hooks.php';
	register_post_hooks();

	if ( is_admin() ) {
		admin_init();
	}
}

/**
 * Loads admin functions and registers their hooks.
 *
 * @since 0.1.0
 */
function admin_init(): void {
	// Load admin functions directly.
	require_once KNABBEL_PLUGIN_DIR . 'includes/admin/settings.php';
	require_once KNABBEL_PLUGIN_DIR . 'includes/admin/comparison.php';
	require_once KNABBEL_PLUGIN_DIR . 'includes/admin/metabox.php';
	require_once KNABBEL_PLUGIN_DIR . 'includes/admin/block-editor.php';

	// Initialize admin functionality.
	settings_init();
	metabox_init();
	block_editor_init();

	add_action( 'wp_ajax_knabbel_test_api', __NAMESPACE__ . '\\ajax_test_api' );
}

/**
 * Returns defaults for the knabbel_settings option.
 *
 * @since 0.6.0
 * @since 0.7.0 Removed the `few_shot_count` setting.
 * @since 2.3.0 Added the `update_title` and `update_dates` settings.
 * @return array<string, mixed> The default settings.
 */
function default_settings(): array {
	return array(
		'api_base_url'      => '',
		'api_username'      => '',
		'api_password'      => '',
		'ai_model'          => '',
		'speech_prompt'     => '',
		'debug_mode'        => false,
		// Story defaults.
		'start_days_offset' => 1,
		'end_days_offset'   => 2,
		'default_status'    => 'draft',
		'weekday_sunday'    => true,
		'weekday_monday'    => true,
		'weekday_tuesday'   => true,
		'weekday_wednesday' => true,
		'weekday_thursday'  => true,
		'weekday_friday'    => true,
		'weekday_saturday'  => true,
		'update_title'      => true,
		'update_dates'      => true,
	);
}

/**
 * Returns stored settings merged over the defaults.
 *
 * Guarantees every default key exists, so read sites need no per-key fallbacks.
 *
 * @since 0.6.0
 * @return array<string, mixed> The plugin settings.
 */
function get_plugin_settings(): array {
	return wp_parse_args( (array) get_option( 'knabbel_settings', array() ), default_settings() );
}

/**
 * Initializes settings and scheduled work on activation.
 *
 * @since 0.1.0
 * @since 0.8.0 Leaves legacy cleanup to the version gate in init().
 * @since 2.3.0 Schedules the sweep for missed runs.
 * @since 2.4.0 Grants the radio news capabilities.
 */
function activate(): void {
		// Explicitly set autoload to true since these settings are needed on every admin page load.
		// WP 6.6+ changed the default autoload behavior from 'yes' to dynamic heuristics.
		add_option( 'knabbel_settings', default_settings(), '', true );

		// Schedule nightly few-shot example sync. Legacy cleanup runs from init()
		// via the version gate.
		few_shot_schedule_sync();
		schedule_reconcile_sweep();

		// Only once, as on an update: a capability a site took away stays away after deactivating and activating again.
		migrate_radio_capabilities();
}

/**
 * Removes sessions and scheduled work on deactivation.
 *
 * @since 0.1.0
 * @since 2.3.0 Cancels the sweep for missed runs.
 */
function deactivate(): void {
	babbel_clear_session_cache();

	// Clear Action Scheduler jobs. Hook-only takes the bulk-cancel path; passing
	// args or a group forces an exact args match and would skip per-post actions.
	\as_unschedule_all_actions( RECONCILE_HOOK );
	\as_unschedule_all_actions( 'knabbel_process_story' );
	\as_unschedule_all_actions( SWEEP_HOOK );
	// Runs that were queued for longer than the sweep looks back are gone now, so the next sweep reads every post.
	delete_option( 'knabbel_last_sweep' );

	// Clear few-shot sync schedule and cached data.
	few_shot_unschedule_sync();
}

/**
 * Removes deprecated settings when the installed version changes.
 *
 * Safe to run multiple times. Keep through the migration window for settings
 * removed up to and including 0.7.0.
 *
 * @since 0.1.0
 * @since 0.7.0 Removes the obsolete `few_shot_count` setting.
 * @since 0.8.0 Runs when the installed version changes instead of on every request.
 */
function cleanup_legacy_data(): void {
	// Raw read on purpose: this rewrites the stored value, and reading through
	// get_plugin_settings() would bake the merged defaults into the database.
	$settings = get_option( 'knabbel_settings' );
	if ( ! is_array( $settings ) ) {
		return;
	}

	$clean_settings = array_diff_key( $settings, array_flip( array( 'title_prompt', 'openai_api_key', 'openai_model', 'few_shot_count' ) ) );
	if ( $clean_settings !== $settings ) {
		update_option( 'knabbel_settings', $clean_settings );
	}
}

/**
 * Records, for story states from before 2.2.0, the post values their story was sent with.
 *
 * Writes nothing to Babbel: a story keeps its title and window until the post
 * title or the day of the post date changes. A failed update left a pending
 * update, so those values count as not sent and go with the next run. A post
 * whose story was still being made gets a run, as its queued action may be gone.
 *
 * @since 2.2.0
 * @return bool True when every state is migrated; false when the query, a post lock or a write failed, so a later
 *              request runs the pass again.
 */
function migrate_story_states(): bool {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One pass over the states.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_zw_knabbel_story_state' ) );
	if ( '' !== $wpdb->last_error ) {
		return false;
	}
	// Only the states without synced values, so a pass after one that stopped halfway loads only what is left.
	$post_ids = array();
	foreach ( $rows as $row ) {
		$state = maybe_unserialize( $row->meta_value );
		if ( ! is_array( $state ) || ! array_key_exists( 'synced', $state ) ) {
			$post_ids[] = (int) $row->post_id;
		}
	}

	$done = true;
	foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
		// Loads the posts in one query per chunk instead of one per post.
		_prime_post_caches( $chunk, false, false );
		foreach ( $chunk as $post_id ) {
			// Under the lock of a run, so neither overwrites the other. A locked post or a failed write waits for the next pass.
			$migrated = false;
			$locked   = with_post_lock(
				$post_id,
				static function ( int $id ) use ( &$migrated ): void {
					$migrated = migrate_story_state( $id );
				}
			);
			$done     = $locked && $migrated && $done;
		}
	}
	return $done;
}

/**
 * Moves one story state from before 2.2.0 to the reconcile format.
 *
 * @since 2.2.0
 * @param int $post_id The post ID.
 * @return bool False when the run could not be queued or the state not written.
 */
function migrate_story_state( int $post_id ): bool {
	wp_cache_delete( $post_id, 'post_meta' );
	$state = get_story_state( $post_id );
	$post  = get_post( $post_id );
	if ( ! $post || array_key_exists( 'synced', $state ) ) {
		return true;
	}

	$pending         = $state['pending_update'] ?? array();
	$state['synced'] = synced_values( $post );
	if ( isset( $pending['title'] ) ) {
		$state['synced']['title'] = null;
	}
	if ( isset( $pending['start_date'] ) ) {
		$state['synced']['day'] = null;
	}
	unset( $state['pending_update'] );
	// Queued first: a request that stops in between leaves the state unmigrated, so the next pass queues again.
	$unfinished = in_array( $state['status'] ?? '', array( StoryStatus::Scheduled->value, StoryStatus::Processing->value ), true );
	if ( $unfinished && ! queue_reconcile( $post_id ) ) {
		return false;
	}
	return save_story_state( $post_id, $state );
}

/**
 * Handles an authorized Babbel connection test.
 *
 * @since 0.1.0
 */
function ajax_test_api(): void {
	check_ajax_referer( 'knabbel_test_api_nonce' );

	if ( ! current_user_can( CAP_MANAGE ) ) {
		wp_die( esc_html__( 'Insufficient permissions', 'zw-knabbel-wp' ) );
	}

	$result = babbel_test_connection();

	if ( $result['success'] ) {
		wp_send_json_success( $result['message'] );
	} else {
		wp_send_json_error( $result['message'] );
	}
}
