<?php
/**
 * Few-shot example caching for AI prompt improvement.
 *
 * Syncs a pool of the newest usable texts from Babbel every night.
 *
 * @package KnabbelWP
 * @since   0.3.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const KNABBEL_FEW_SHOT_COUNT          = 8;
const KNABBEL_FEW_SHOT_MAX_AGE_MONTHS = 3;
// Quality gates for candidate speech texts.
const KNABBEL_FEW_SHOT_MIN_WORDS     = 20;
const KNABBEL_FEW_SHOT_MIN_SENTENCES = 2;

/**
 * Registers the nightly synchronization hook.
 *
 * @since 0.3.0
 */
function few_shot_register_hook(): void {
	add_action( 'knabbel_sync_few_shot_examples', __NAMESPACE__ . '\\sync_few_shot_examples' );
}

/**
 * Schedules the nightly example synchronization.
 *
 * @since 0.3.0
 */
function few_shot_schedule_sync(): void {
	if ( false === \as_has_scheduled_action( 'knabbel_sync_few_shot_examples', array(), 'zw-knabbel-wp' ) ) {
		\as_schedule_recurring_action(
			strtotime( 'tomorrow 03:00' ),
			DAY_IN_SECONDS,
			'knabbel_sync_few_shot_examples',
			array(),
			'zw-knabbel-wp'
		);
	}
}

/**
 * Cancels synchronization and clears cached examples.
 *
 * @since 0.3.0
 */
function few_shot_unschedule_sync(): void {
	// Hook-only takes the bulk-cancel path; passing args or a group forces an exact args match.
	\as_unschedule_all_actions( 'knabbel_sync_few_shot_examples' );
	delete_option( 'knabbel_few_shot_examples' );
}

/**
 * Returns the oldest allowed candidate creation timestamp.
 *
 * @since 0.7.0
 * @return int Unix timestamp.
 */
function few_shot_cutoff_timestamp(): int {
	return (int) strtotime( sprintf( '-%d months', KNABBEL_FEW_SHOT_MAX_AGE_MONTHS ) );
}

/**
 * Refreshes the recent few-shot candidate pool from Babbel.
 *
 * @since 0.3.0
 * @since 0.7.0 Stores a recent candidate pool for per-request selection.
 */
function sync_few_shot_examples(): void {
	$stories = babbel_fetch_recent_stories( gmdate( DATE_ATOM, few_shot_cutoff_timestamp() ) );

	if ( is_wp_error( $stories ) ) {
		log(
			'error',
			'FewShotCache',
			'Failed to fetch stories for few-shot cache',
			array( 'error' => $stories->get_error_message() )
		);
		return;
	}

	$pool = build_few_shot_candidates( $stories );

	if ( empty( $pool ) ) {
		log( 'info', 'FewShotCache', 'No valid recent few-shot candidates found' );
		delete_option( 'knabbel_few_shot_examples' );
		return;
	}

	// Store the candidate pool without autoloading it. Selection is post-specific.
	update_option( 'knabbel_few_shot_examples', $pool, false );

	log(
		'info',
		'FewShotCache',
		'Few-shot candidate cache updated',
		array( 'candidates_cached' => count( $pool ) )
	);
}

/**
 * Normalizes whitespace in the example input and output.
 *
 * @since 0.7.0
 * @param string $text Text to normalize.
 * @return string Normalized text.
 */
function normalize_few_shot_text( string $text ): string {
	$normalized = preg_replace( '/\s+/u', ' ', trim( $text ) );
	return is_string( $normalized ) ? $normalized : trim( $text );
}

/**
 * Counts whitespace-separated words containing a letter or number.
 *
 * @since 0.7.0
 * @param string $text Text to count.
 * @return int Word count.
 */
function few_shot_count_words( string $text ): int {
	// Match the first letter or number and consume the rest of that word.
	return (int) preg_match_all( '/[\p{L}\p{N}]\S*/u', $text );
}

/**
 * Counts sentence-like units using the same boundary as the reference script.
 *
 * @since 0.7.0
 * @param string $text Text to inspect.
 * @return int Sentence count.
 */
function few_shot_count_sentences( string $text ): int {
	$text      = trim( $text );
	$sentences = '' === $text ? array() : preg_split( '/(?<=[.!?])\s+(?=(?:["\'“‘]?\p{Lu}|\d))/u', $text, -1, PREG_SPLIT_NO_EMPTY );
	return is_array( $sentences ) ? count( $sentences ) : 1;
}

/**
 * Builds the pool in Babbel's order, most recently updated first.
 *
 * @since 0.3.0
 * @since 0.7.0 Added age, quality, duplicate, and provenance handling.
 * @since 2.4.0 Leaves out rewritten texts, rated as on the comparison page.
 * @param array<int, array<string, mixed>> $stories Stories from the Babbel API.
 * @return array<int, array<string, mixed>> Candidate examples.
 *
 * @phpstan-return list<FewShotCandidate>
 */
function build_few_shot_candidates( array $stories ): array {
	$candidates = array();
	$cutoff     = few_shot_cutoff_timestamp();

	// Warm the post cache in one query instead of one query per get_post() call below.
	$post_ids = array_filter( array_map( static fn ( array $story ): int => (int) ( $story['metadata']['wordpress_id'] ?? 0 ), $stories ) );
	if ( array() !== $post_ids ) {
		_prime_post_caches( array_values( $post_ids ), false, false );
	}

	foreach ( $stories as $story ) {
		// Re-check the cutoff; Babbel's filter drifts if its MySQL and server timezones differ.
		$created_at = $story['created_at'] ?? null;
		$created    = is_string( $created_at ) ? strtotime( $created_at ) : false;
		if ( false === $created || $created < $cutoff ) {
			continue;
		}

		$wp_post_id = (int) ( $story['metadata']['wordpress_id'] ?? 0 );
		if ( $wp_post_id <= 0 || isset( $candidates[ $wp_post_id ] ) ) {
			continue;
		}

		$output = normalize_few_shot_text( (string) ( $story['text'] ?? '' ) );
		if ( few_shot_count_words( $output ) < KNABBEL_FEW_SHOT_MIN_WORDS || few_shot_count_sentences( $output ) < KNABBEL_FEW_SHOT_MIN_SENTENCES ) {
			continue;
		}

		// A rewritten text often holds news the AI did not have.
		$original_speech = (string) ( $story['metadata']['original_speech_text'] ?? '' );
		$status          = comparison_compare( $original_speech, $output )['status'];
		if ( 'no_ai' === $status || 'rewritten' === $status ) {
			continue;
		}

		$post = get_post( $wp_post_id );
		if ( ! $post ) {
			continue;
		}

		$input = normalize_few_shot_text( wp_strip_all_tags( $post->post_content ) );
		if ( '' === $input ) {
			continue;
		}

		$candidates[ $wp_post_id ] = array(
			'post_id'    => $wp_post_id,
			'input'      => $input,
			'output'     => $output,
			'provenance' => 'unchanged' === $status ? 'accepted' : 'edited',
		);

		// Keep one spare because a request leaves out its own post.
		if ( count( $candidates ) === KNABBEL_FEW_SHOT_COUNT + 1 ) {
			break;
		}
	}

	return array_values( $candidates );
}

/**
 * Returns the newest cached examples, without the current post.
 *
 * @since 0.7.0
 * @since 2.4.0 Takes the newest instead of a mix of the most extreme examples.
 * @param int $excluded_post_id Current WordPress post ID, if any.
 * @return array<int, array<string, mixed>> Selected examples.
 *
 * @phpstan-return list<FewShotCandidate>
 */
function get_few_shot_examples( int $excluded_post_id = 0 ): array {
	/**
	 * The pool as the nightly sync wrote it.
	 *
	 * @var list<FewShotCandidate> $pool
	 */
	$pool = get_option( 'knabbel_few_shot_examples', array() );
	$pool = array_filter( $pool, static fn ( array $example ): bool => $example['post_id'] !== $excluded_post_id );
	return array_slice( $pool, 0, KNABBEL_FEW_SHOT_COUNT );
}
