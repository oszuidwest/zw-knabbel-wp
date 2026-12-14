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
	$close  = static fn( float $a, float $b ): bool => abs( $a - $b ) < 1e-9;
	// Ten distinct words, so a changed word never matches elsewhere.
	$ten     = 'een twee drie vier vijf zes zeven acht negen tien';
	$replace = static function ( string $text, int $count ): string {
		$words = explode( ' ', $text );
		for ( $i = 0; $i < $count; $i++ ) {
			$words[ $i ] = 'nieuw' . $i;
		}
		return implode( ' ', $words );
	};

	$ensure( $close( 0.0, KnabbelWP\comparison_edit_fraction( $ten, $ten ) ), 'The same text has no words changed.' );
	$spaced = "  een twee\ndrie vier vijf zes zeven acht negen tien ";
	$ensure( $close( 0.0, KnabbelWP\comparison_edit_fraction( $ten, $spaced ) ), 'Whitespace is not a change.' );
	$ensure( $close( 0.0, KnabbelWP\comparison_edit_fraction( '', '' ) ), 'Two empty texts have no words changed.' );
	$ensure( $close( 0.2, KnabbelWP\comparison_edit_fraction( $ten, $replace( $ten, 2 ) ) ), 'Two of ten words replaced is a fifth.' );
	$ensure( $close( 1.0, KnabbelWP\comparison_edit_fraction( $ten, 'iets heel anders' ) ), 'No word in common is everything changed.' );
	$ensure( $close( 0.2, KnabbelWP\comparison_edit_fraction( 'een twee drie vier', 'een twee extra drie vier' ) ), 'An added word counts over the longer.' );
	$ensure( $close( 0.5, KnabbelWP\comparison_edit_fraction( 'een twee drie vier', 'een twee' ) ), 'Removed words count over the longer text.' );
	$moved = KnabbelWP\comparison_edit_fraction( 'een twee drie vier vijf', 'vijf een twee drie' );
	$ensure( $close( 0.4, $moved ), 'Moved words count once they leave the common order.' );
	$ensure( $close( 0.1, KnabbelWP\comparison_edit_fraction( $ten, str_replace( 'tien', 'tien.', $ten ) ) ), 'Punctuation makes a word differ.' );

	// The thresholds of the babbel-analyse report, both inclusive.
	$twenty = $ten . ' ' . str_replace( ' ', 'x ', $ten ) . 'x';
	$ensure( 'unchanged' === KnabbelWP\comparison_compare( $ten, $ten )['status'], 'The same text is unchanged.' );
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
	$ensure( 'no_ai' === KnabbelWP\comparison_compare( ' ', $ten )['status'], 'An empty AI text, as a text written without generating has, is no AI text.' );

	$ensure(
		array(
			'all'       => 4,
			'unchanged' => 2,
			'edited'    => 0,
			'rewritten' => 1,
			'no_ai'     => 1,
		) === KnabbelWP\comparison_counts(
			array(
				array( 'status' => 'unchanged' ),
				array( 'status' => 'rewritten' ),
				array( 'status' => 'no_ai' ),
				array( 'status' => 'unchanged' ),
			)
		),
		'Each status must be counted.'
	);

	$ensure(
		array(
			'all'       => 2,
			'unchanged' => 1,
			'edited'    => 0,
			'rewritten' => 1,
			'no_ai'     => 0,
		) === KnabbelWP\comparison_aired_counts(
			array(
				array(
					'status'        => 'unchanged',
					'babbel_status' => 'expired',
				),
				array(
					'status'        => 'rewritten',
					'babbel_status' => 'expired',
				),
				array(
					'status'        => 'edited',
					'babbel_status' => 'active',
				),
				array(
					'status'        => 'unchanged',
					'babbel_status' => 'draft',
				),
				array(
					'status'        => 'no_ai',
					'babbel_status' => 'expired',
				),
			)
		),
		'Only stories that aired with an AI text must count toward the percentages.'
	);

	echo "Comparison tests passed.\n";
} )();
