<?php
/**
 * Fast regression tests for the comparison of AI and broadcast texts.
 *
 * @package KnabbelWP
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/includes/admin/comparison.php';

( static function (): void {
	$ensure = static function ( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	};
	// Ten distinct words, so a changed word never matches elsewhere.
	$ten     = 'een twee drie vier vijf zes zeven acht negen tien';
	$replace = static function ( string $text, int $count ): string {
		$words = explode( ' ', $text );
		for ( $i = 0; $i < $count; $i++ ) {
			$words[ $i ] = 'nieuw' . $i;
		}
		return implode( ' ', $words );
	};

	$ensure( 0.0 === KnabbelWP\comparison_edit_fraction( $ten, $ten ), 'The same text has no words changed.' );
	$spaced = "  een twee\ndrie vier\u{00A0}vijf zes zeven acht negen tien ";
	$ensure( 0.0 === KnabbelWP\comparison_edit_fraction( $ten, $spaced ), 'Whitespace, a non-breaking space too, is not a change.' );
	$ensure( 0.0 === KnabbelWP\comparison_edit_fraction( '', '' ), 'Two empty texts have no words changed.' );
	$ensure( 0.2 === KnabbelWP\comparison_edit_fraction( 'een twee drie vier vijf', 'een zes drie vier vijf' ), 'Words before the longest block count too.' );
	$ensure( 1.0 === KnabbelWP\comparison_edit_fraction( $ten, 'iets heel anders' ), 'No word in common is everything changed.' );
	$ensure( 0.2 === KnabbelWP\comparison_edit_fraction( 'een twee drie vier', 'een twee extra drie vier' ), 'Added words count over the longer text.' );
	$ensure( 0.5 === KnabbelWP\comparison_edit_fraction( 'een twee drie vier', 'een twee' ), 'Removed words count over the longer text.' );
	$ensure( 0.4 === KnabbelWP\comparison_edit_fraction( 'een twee drie vier vijf', 'vijf een twee drie' ), 'A moved word counts as changed.' );
	$ensure( 0.1 === KnabbelWP\comparison_edit_fraction( $ten, str_replace( 'tien', 'tien.', $ten ) ), 'Punctuation makes a word differ.' );
	// SequenceMatcher takes the longest block first and does not look back; the longest common subsequence would find 3.
	$ensure( 0.5 === KnabbelWP\comparison_edit_fraction( 'de de de', 'de en de de' ), 'Words must match as babbel-analyse matches them.' );

	// The thresholds of the babbel-analyse report, both inclusive.
	$twenty = $ten . ' ' . str_replace( ' ', 'x ', $ten ) . 'x';
	$ensure( 'unchanged' === KnabbelWP\comparison_compare( $twenty, $replace( $twenty, 1 ) )['status'], 'One word in twenty (5%) is still unchanged.' );
	$ensure( 'edited' === KnabbelWP\comparison_compare( $ten, $replace( $ten, 1 ) )['status'], 'One word in ten (10%) is edited.' );
	$ensure( 'edited' === KnabbelWP\comparison_compare( $ten, $replace( $ten, 4 ) )['status'], 'Four words in ten (40%) is still edited.' );
	$ensure( 'rewritten' === KnabbelWP\comparison_compare( $ten, $replace( $ten, 5 ) )['status'], 'Half the words changed is rewritten.' );
	$ensure(
		array(
			'status'   => 'no_ai',
			'fraction' => 0.0,
		) === KnabbelWP\comparison_compare( null, $ten ),
		'A story without an AI text has nothing to compare.'
	);
	$ensure( 'no_ai' === KnabbelWP\comparison_compare( ' ', $ten )['status'], 'A blank AI text is no AI text.' );

	echo "Comparison tests passed.\n";
} )();
