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

	$candidates = array();
	for ( $index = 1; $index <= 14; ++$index ) {
		$accepted     = $index <= 6;
		$candidates[] = array(
			'post_id'             => $index,
			'input'               => "Bronartikel {$index}",
			'output'              => "Radiotekst {$index}. Tweede zin voor voorbeeld {$index}.",
			'edit_score'          => $accepted ? 0.0 : (float) ( $index * 3 ),
			'original_word_count' => 25 + ( $index * 5 ),
			'output_word_count'   => 20 + ( $index * 3 ),
			'sentence_count'      => 2 + ( $index % 5 ),
			'provenance'          => $accepted ? 'accepted' : 'edited',
		);
	}

	$selected = KnabbelWP\select_example_mix( $candidates, 8 );

	// Accepted 1-6 and edited 7-14 grow in output length; ties in edit score fall back to the pool order.
	// The first examples of each group would give 1, 2, 3, 7, 8, 9, 10 and 11.
	$selected_ids = array_column( $selected, 'post_id' );
	$ensure( array( 1, 2, 6, 7, 8, 9, 13, 14 ) === $selected_ids, 'Selection must be diverse and sorted by output length.' );
	$ensure(
		array( 'accepted', 'accepted', 'accepted', 'edited', 'edited', 'edited', 'edited', 'edited' ) === array_column( $selected, 'provenance' ),
		'Selection must keep the provenance.'
	);
	$ensure( KnabbelWP\select_example_mix( $candidates, 8 ) === $selected, 'Selection must be deterministic.' );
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
