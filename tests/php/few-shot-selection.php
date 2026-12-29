<?php
/**
 * Fast regression tests for few-shot selection.
 *
 * @package KnabbelWP
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/includes/few-shot-selection.php';

( static function (): void {
	$ensure = static function ( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	};

	$candidates  = array();
	$edit_scores = array( 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 39.9, 40.0, 5.0, 5.0, 5.0, 5.0, 5.0, 5.0 );
	foreach ( $edit_scores as $index => $edit_score ) {
		$candidates[] = array(
			'post_id'    => $index + 1,
			'input'      => "Bronartikel {$index}",
			'output'     => "Radiotekst {$index}. Tweede zin voor voorbeeld {$index}.",
			'edit_score' => $edit_score,
			'provenance' => 0.0 === $edit_score ? 'accepted' : 'edited',
		);
	}

	$selected = KnabbelWP\select_example_mix( $candidates, 8 );

	$ensure(
		array( 1, 2, 3, 7, 9, 10, 11, 12 ) === array_column( $selected, 'post_id' ),
		'Selection must take the three newest accepted and the five newest edited examples without rewritten ones.'
	);
	$ensure(
		KnabbelWP\select_example_mix( KnabbelWP\select_example_mix( $candidates, 10 ), 8 ) === $selected,
		'Selecting from the cached pool must give the newest examples too.'
	);
	$ensure( 0.0 === KnabbelWP\calculate_edit_score( " Zelfde\ntekst ", 'zelfde tekst' ), 'Whitespace and case must normalize.' );
	$ensure( 0.0 === KnabbelWP\calculate_edit_score( 'zelfde tekst', " ZELFDE\ttekst " ), 'Whitespace and case must normalize in the editor text too.' );
	$ensure( 0.0 < KnabbelWP\calculate_edit_score( 'Eerste tekst.', 'Volledig andere tekst.' ), 'Changed text must score positively.' );
	$ensure( 100.0 === KnabbelWP\calculate_edit_score( 'e', 'é' ), 'A fully replaced character must score 100.' );
	$small_selection = KnabbelWP\select_example_mix( array_slice( $candidates, 0, 5 ), 8 );
	$ensure( array( 1, 2, 3, 4, 5 ) === array_column( $small_selection, 'post_id' ), 'Selection must return all five examples.' );
	$weak_edited               = $candidates[6];
	$weak_edited['post_id']    = 99;
	$weak_edited['edit_score'] = 0.5;
	$ensure(
		2 === count( KnabbelWP\select_example_mix( array( $candidates[0], $candidates[6], $weak_edited ), 8 ) ),
		'Fallback selection must not reintroduce edited examples below the minimum edit score.'
	);
	$ensure( array() === KnabbelWP\select_example_mix( $candidates, 0 ), 'A zero example count must select nothing.' );
	$valid_candidate = $candidates[6];
	foreach (
		array(
			'post_id'    => 'A cached candidate without a WordPress post ID must be rejected.',
			'edit_score' => 'A cached candidate without an edit score must be rejected.',
		) as $missing_key => $message
	) {
		$invalid_candidate = $valid_candidate;
		unset( $invalid_candidate[ $missing_key ] );
		$ensure( null === KnabbelWP\normalize_few_shot_candidate( $invalid_candidate ), $message );
	}
	$ensure( 6 === KnabbelWP\few_shot_count_words( 'Er is 3,8 miljoen euro beschikbaar.' ), 'Decimal numbers must count as one word.' );
	$ensure( 2 === KnabbelWP\few_shot_count_sentences( 'Het evenement begint vandaag. 365 kinderen doen mee.' ), 'Numeric sentences must count.' );

	echo "Few-shot selection tests passed.\n";
} )();
