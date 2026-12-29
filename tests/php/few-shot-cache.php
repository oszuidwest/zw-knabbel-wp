<?php
/**
 * Fast regression tests for the few-shot text measures.
 *
 * @package KnabbelWP
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/includes/few-shot-cache.php';

( static function (): void {
	$ensure = static function ( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	};

	$start = str_repeat( 'woord ', 17 );
	$ensure( KnabbelWP\few_shot_is_long_enough( $start . '3,8 miljoen. 365' ), 'A number can start the second sentence.' );
	$ensure( ! KnabbelWP\few_shot_is_long_enough( $start . '3,8. 365' ), 'A decimal counts as one word, leaving only nineteen.' );
	$ensure( ! KnabbelWP\few_shot_is_long_enough( $start . '3,8 miljoen euro.' ), 'Twenty words in one sentence are not enough.' );

	echo "Few-shot tests passed.\n";
} )();
