<?php
/**
 * Fast regression tests for the radio text comparison.
 *
 * @package KnabbelWP
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/includes/radio-text.php';

( static function (): void {
	$ensure = static function ( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	};

	// How texts compare: what the editor saw against what Babbel stores.
	$ensure( KnabbelWP\radio_same_text( 'Tom &amp; Jerry', 'Tom & Jerry' ), 'Entities must not count.' );
	$ensure( KnabbelWP\radio_same_text( "Een\r\nzin. ", 'Een' . "\n" . 'zin.' ), 'Line endings and outer spaces must not count.' );
	$ensure( ! KnabbelWP\radio_same_text( null, '' ), 'No text is not an empty text.' );
	$ensure( ! KnabbelWP\radio_same_text( 'Oud.', 'Nieuw.' ), 'Different texts must differ.' );

	echo "Radio text tests passed.\n";
} )();
