<?php
/**
 * Capabilities of the radio news features.
 *
 * Three capabilities, so a site can give the newsroom the meta box without the
 * settings:
 * - manage_radionieuws: settings and the speech prompt (administrators);
 * - edit_radionieuws: the Radionieuws meta box on posts (editors and administrators);
 * - read_radionieuws: the comparison of AI and broadcast texts (editors and administrators).
 *
 * They are granted on activation, and once on the first request after an
 * update, as activation does not run then. The prompt bot role keeps its own
 * knabbel_manage_speech_prompt, which still opens the speech prompt route.
 *
 * @package KnabbelWP
 * @since   2.4.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CAP_MANAGE = 'manage_radionieuws';
const CAP_EDIT   = 'edit_radionieuws';
const CAP_READ   = 'read_radionieuws';

// Raised when the grants below change, so existing sites get them once.
const CAPABILITIES_VERSION = 1;

/**
 * Returns the capabilities each role gets.
 *
 * @since 2.4.0
 * @return array<string, list<string>> Capabilities by role name.
 */
function radio_role_capabilities(): array {
	return array(
		'administrator' => array( CAP_MANAGE, CAP_EDIT, CAP_READ ),
		'editor'        => array( CAP_EDIT, CAP_READ ),
	);
}

/**
 * Grants the radio news capabilities to the roles that get them.
 *
 * A role a site removed is skipped. Capabilities a site took away from a
 * role come back only when the version above is raised.
 *
 * @since 2.4.0
 */
function grant_radio_capabilities(): void {
	foreach ( radio_role_capabilities() as $role_name => $capabilities ) {
		$role = get_role( $role_name );
		if ( ! $role ) {
			continue;
		}
		foreach ( $capabilities as $capability ) {
			$role->add_cap( $capability );
		}
	}
}

/**
 * Grants the capabilities once after an update.
 *
 * @since 2.4.0
 */
function migrate_radio_capabilities(): void {
	// Autoloaded, so checking it costs no query.
	if ( (int) get_option( 'knabbel_capabilities' ) >= CAPABILITIES_VERSION ) {
		return;
	}
	grant_radio_capabilities();
	update_option( 'knabbel_capabilities', CAPABILITIES_VERSION, true );
}

/**
 * Removes the radio news capabilities from every role.
 *
 * @since 2.4.0
 */
function remove_radio_capabilities(): void {
	foreach ( wp_roles()->role_objects as $role ) {
		foreach ( array( CAP_MANAGE, CAP_EDIT, CAP_READ ) as $capability ) {
			$role->remove_cap( $capability );
		}
	}
}
