<?php
/**
 * Uninstall script for Knabbel WP plugin.
 *
 * Cleans up temporary data when the plugin is deleted.
 * Settings and story data are preserved for potential reinstallation.
 *
 * @package KnabbelWP
 * @since   0.1.0
 */

// Exit if not called by WordPress uninstaller.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Clean up the session cache.
require_once __DIR__ . '/includes/babbel-api.php';
KnabbelWP\babbel_clear_session_cache();

// Clean up temporary options.
delete_option( 'knabbel_recent_errors' );
delete_option( 'knabbel_migration_status_changed_at' );
delete_option( 'knabbel_few_shot_examples' );
delete_option( 'knabbel_version' );
delete_option( 'knabbel_reconcile_states' );
delete_option( 'knabbel_last_sweep' );

// Remove the prompt bot role. Users who had it are left without a role.
remove_role( 'knabbel_prompt_bot' );

// Remove the radio news capabilities from every role, on every site of a network: roles are stored per site.
require_once __DIR__ . '/includes/capabilities.php';
if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $knabbel_site ) {
		switch_to_blog( (int) $knabbel_site );
		KnabbelWP\remove_radio_capabilities();
		delete_option( 'knabbel_capabilities' );
		restore_current_blog();
	}
} else {
	KnabbelWP\remove_radio_capabilities();
	delete_option( 'knabbel_capabilities' );
}

// Clean up any remaining Action Scheduler jobs.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	// Hook only: with a group, only actions without args match, and story runs have the post ID as args.
	as_unschedule_all_actions( 'knabbel_reconcile_story' );
	as_unschedule_all_actions( 'knabbel_process_story' );
	as_unschedule_all_actions( 'knabbel_reconcile_sweep' );
	as_unschedule_all_actions( 'knabbel_sync_few_shot_examples', array(), 'zw-knabbel-wp' );
}

// Note: The following data is intentionally preserved:
// - Option: knabbel_settings (user configuration)
// - Post meta: _zw_knabbel_story_state (story processing history)
// - Post meta: _zw_knabbel_send_to_babbel (user selections)
// - Post meta: _zw_knabbel_radio_pending (radio text choices not yet in Babbel).
