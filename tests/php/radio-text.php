<?php
/**
 * Fast regression tests for the radio text choices.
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

	$generation = array(
		'version' => 1,
		'model'   => 'openai/gpt-4.1-mini',
		'article' => 'Het artikel.',
	);
	$metadata   = array(
		'wordpress_id'         => 12,
		'original_speech_text' => 'Oude AI-tekst.',
		'generation'           => array( 'version' => 1 ),
		'priority'             => 'high',
	);

	// An edit only changes the text, so the analysis keeps comparing the AI text with what aired.
	$edit = array(
		'text'      => 'Aangepast.',
		'base_text' => 'Oud.',
	);
	$ensure(
		array(
			'fields'   => array( 'text' => 'Aangepast.' ),
			'conflict' => null,
		) === KnabbelWP\radio_send_plan( $edit, 'Oud.', $metadata ),
		'An edit of the text Babbel still has must send only the text.'
	);
	$ensure(
		array( 'text' => 'Aangepast.' ) === KnabbelWP\radio_send_plan( $edit, 'Aangepast.', $metadata )['fields'],
		'An edit Babbel already has must be sent again without counting as a conflict.'
	);
	$ensure(
		array(
			'fields'   => array( 'is_breaking' => true ),
			'conflict' => 'In Knabbel aangepast.',
		) === KnabbelWP\radio_send_plan( $edit + array( 'is_breaking' => true ), 'In Knabbel aangepast.', $metadata ),
		'A text changed in Babbel after the save must be held back as a conflict, while the breaking flag still goes.'
	);
	$ensure(
		array(
			'fields'   => array(),
			'conflict' => 'Oud.',
		) === KnabbelWP\radio_send_plan( $edit + array( 'conflict_text' => 'Oud.' ), 'Oud.', $metadata ),
		'A parked conflict must wait for the editor.'
	);
	$ensure(
		array( 'text' => 'Nieuw.' ) === KnabbelWP\radio_send_plan(
			array(
				'text'      => 'Nieuw.',
				'base_text' => 'Tom &amp; Jerry',
			),
			'Tom & Jerry',
			$metadata
		)['fields'],
		'Entities must not make the same text look changed.'
	);
	$ensure(
		array( 'is_breaking' => false ) === KnabbelWP\radio_send_plan( array( 'is_breaking' => false ), null, null )['fields'],
		'An unset breaking flag must be sent.'
	);

	$regenerated = KnabbelWP\radio_send_plan(
		array(
			'text'       => 'Nieuwe AI-tekst.',
			'ai_text'    => 'Nieuwe AI-tekst.',
			'generation' => $generation,
			'base_text'  => 'Oud.',
		),
		'Oud.',
		$metadata
	)['fields'];
	$ensure( 'Nieuwe AI-tekst.' === $regenerated['text'], 'A new generation must send its text.' );
	$ensure(
		array(
			'wordpress_id'         => 12,
			'original_speech_text' => 'Nieuwe AI-tekst.',
			'generation'           => $generation,
			'priority'             => 'high',
		) === $regenerated['metadata'],
		'A new generation must replace the AI text and its record, and keep the other metadata keys.'
	);

	// What stays after a run.
	$ensure( array() === KnabbelWP\radio_pending_after_send( $edit + array( 'is_breaking' => true ), null ), 'A sent set must leave nothing.' );
	$ensure(
		array(
			'text'          => 'Aangepast.',
			'base_text'     => 'Oud.',
			'conflict_text' => 'Nieuw in Babbel.',
		) === KnabbelWP\radio_pending_after_send( $edit + array( 'is_breaking' => true ), 'Nieuw in Babbel.' ),
		'A conflict must keep the text and its base, and drop what was sent.'
	);
	$ensure( ! KnabbelWP\radio_pending_waits( $edit + array( 'conflict_text' => 'x' ) ), 'A parked conflict must not wait for a run.' );
	$ensure( KnabbelWP\radio_pending_waits( $edit ), 'An edited text must wait for a run.' );

	// The text an editor sees as current, and how texts compare.
	$ensure( 'Aangepast.' === KnabbelWP\radio_current_text( $edit, 'Oud.' ), 'A text waiting to be sent is the current one.' );
	$ensure( 'Oud.' === KnabbelWP\radio_current_text( array(), 'Oud.' ), 'Without one, Babbel\'s text is current.' );
	$ensure( KnabbelWP\radio_same_text( "Een\r\nzin. ", 'Een' . "\n" . 'zin.' ), 'Line endings and outer spaces must not count.' );
	$ensure( ! KnabbelWP\radio_same_text( null, '' ), 'No text is not an empty text.' );

	// Creating a story: when the pending text is used and when the run generates.
	$generated = array(
		'text'       => 'Gegenereerd.',
		'ai_text'    => 'Gegenereerd.',
		'generation' => $generation,
	);
	$ensure( null === KnabbelWP\radio_text_for_create( array(), 'Het artikel.' ), 'Without choices the run must generate.' );
	$ensure(
		KnabbelWP\radio_text_for_create( $generated, 'Het artikel.' ) === $generated,
		'A generated text of the current article must be used.'
	);
	$ensure(
		null === KnabbelWP\radio_text_for_create( $generated, 'Het artikel is aangepast.' ),
		'An unedited text of an older article must be generated again.'
	);
	$ensure(
		array(
			'text'       => 'Door de redactie herschreven.',
			'ai_text'    => 'Gegenereerd.',
			'generation' => $generation,
		) === KnabbelWP\radio_text_for_create( array( 'text' => 'Door de redactie herschreven.' ) + $generated, 'Het artikel is aangepast.' ),
		'An edited text must be used even after the article changed, and keep the AI text it came from.'
	);
	$ensure(
		array(
			'text'       => 'Zelf geschreven.',
			'ai_text'    => '',
			'generation' => array(),
		) === KnabbelWP\radio_text_for_create( array( 'text' => 'Zelf geschreven.' ), 'Het artikel.' ),
		'A text written without generating must be used, without an AI text.'
	);
	$ensure(
		null === KnabbelWP\radio_text_for_create( array( 'is_breaking' => true ), 'Het artikel.' ),
		'Only a breaking flag must still generate the text.'
	);

	// A long article is left out of the generation record, so the hash tells it is the same one.
	$long = array(
		'text'         => 'Gegenereerd.',
		'ai_text'      => 'Gegenereerd.',
		'generation'   => array( 'version' => 1 ),
		'article_hash' => KnabbelWP\radio_article_hash( 'Een heel lang artikel.' ),
	);
	$same = KnabbelWP\radio_text_for_create( $long, 'Een heel lang artikel.' );
	$ensure( 'Gegenereerd.' === ( $same['text'] ?? null ), 'A text generated from the same long article must be used.' );
	$ensure( null === KnabbelWP\radio_text_for_create( $long, 'Een ander artikel.' ), 'A text generated from another article must be made again.' );

	// A text that waits keeps the Babbel text it was first saved against.
	$ensure(
		'B0' === KnabbelWP\radio_base_for_save(
			array(
				'text'      => 'T1',
				'base_text' => 'B0',
			),
			'B1'
		),
		'A second save must keep the first base, so a change in Babbel still shows.'
	);
	$ensure(
		null === KnabbelWP\radio_base_for_save(
			array(
				'text'      => 'T1',
				'base_text' => null,
			),
			'B1'
		),
		'A text saved before the story existed keeps having no base.'
	);
	$ensure( 'B1' === KnabbelWP\radio_base_for_save( array( 'is_breaking' => true ), 'B1' ), 'Without a waiting text the base is Babbel\'s text now.' );
	$ensure(
		'K' === KnabbelWP\radio_base_for_save(
			array(
				'text'          => 'T1',
				'base_text'     => 'B0',
				'conflict_text' => 'K',
			),
			'B2'
		),
		'Settling a parked conflict counts from the Babbel text the editor was shown.'
	);

	$ensure( 0 === KnabbelWP\radio_word_count( "  \n " ), 'An empty text has no words.' );
	$ensure( 6 === KnabbelWP\radio_word_count( "Er is 3,8 miljoen\neuro beschikbaar. " ), 'Words split on any whitespace.' );

	echo "Radio text tests passed.\n";
} )();
