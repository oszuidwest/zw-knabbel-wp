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
	$ensure(
		array( 'text' => 'Aangepast.' ) === KnabbelWP\radio_pending_fields( array( 'text' => 'Aangepast.' ), null ),
		'An edited text must send only the text.'
	);
	$ensure(
		array(
			'voice_id'    => 3,
			'is_breaking' => false,
		) === KnabbelWP\radio_pending_fields(
			array(
				'voice_id'    => 3,
				'is_breaking' => false,
			),
			null
		),
		'A voice and an unset breaking flag must both be sent.'
	);

	$regenerated = KnabbelWP\radio_pending_fields(
		array(
			'text'       => 'Nieuwe AI-tekst.',
			'ai_text'    => 'Nieuwe AI-tekst.',
			'generation' => $generation,
		),
		$metadata
	);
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
	$without_metadata = KnabbelWP\radio_pending_fields(
		array(
			'ai_text'    => 'x',
			'generation' => $generation,
		),
		null
	);
	$ensure( ! isset( $without_metadata['metadata'] ), 'Without the current metadata no metadata may be sent, as Babbel replaces it as a whole.' );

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
		null === KnabbelWP\radio_text_for_create( array( 'voice_id' => 3 ), 'Het artikel.' ),
		'Only a voice must still generate the text.'
	);

	$ensure( 0 === KnabbelWP\radio_word_count( "  \n " ), 'An empty text has no words.' );
	$ensure( 6 === KnabbelWP\radio_word_count( "Er is 3,8 miljoen\neuro beschikbaar. " ), 'Words split on any whitespace.' );

	echo "Radio text tests passed.\n";
} )();
