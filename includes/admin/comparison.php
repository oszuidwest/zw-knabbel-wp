<?php
/**
 * Comparison of AI and broadcast texts.
 *
 * Lists the recent radio stories of this site with the AI text
 * (metadata.original_speech_text) next to the text as it is in Babbel now,
 * where the newsroom or a newsreader in Knabbel may have changed it. Each
 * story is rated by the share of words that changed, measured and bounded as
 * the weekly babbel-analyse report does, so both give the same numbers.
 *
 * @package KnabbelWP
 * @since   2.4.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const COMPARISON_PAGE = 'knabbel-comparison';
// Share of words changed, as babbel-analyse buckets it: up to 5% is unchanged, up to 40% edited, above that rewritten.
const COMPARISON_UNCHANGED_MAX = 0.05;
const COMPARISON_EDITED_MAX    = 0.40;
// How far back the page looks, how many list calls of a hundred it makes at most, as Babbel also holds the stories of
// other sites, and how many stories the table shows per page.
const COMPARISON_DAYS      = 90;
const COMPARISON_MAX_PAGES = 10;
const COMPARISON_PER_PAGE  = 50;

/**
 * Registers the comparison page hooks.
 *
 * @since 2.4.0
 */
function comparison_init(): void {
	add_action( 'admin_menu', __NAMESPACE__ . '\\comparison_add_page' );
}

/**
 * Adds the comparison page under Posts when the setting is on.
 *
 * @since 2.4.0
 */
function comparison_add_page(): void {
	if ( ! get_plugin_settings()['comparison_page'] ) {
		return;
	}
	add_posts_page(
		__( 'AI and broadcast texts', 'zw-knabbel-wp' ),
		__( 'Radio texts', 'zw-knabbel-wp' ),
		// Editors and administrators, as for the speech text box.
		'edit_others_posts',
		COMPARISON_PAGE,
		__NAMESPACE__ . '\\comparison_page'
	);
}

/**
 * Returns the share of words changed from one text to another.
 *
 * The words outside the matching blocks of Python's SequenceMatcher (without
 * junk), over the length of the longer text, as babbel-analyse counts them.
 *
 * @since 2.4.0
 * @param string $from The AI text.
 * @param string $to   The text as it is now.
 * @return float From 0 (the same words) to 1 (no word in common).
 */
function comparison_edit_fraction( string $from, string $to ): float {
	$split = static function ( string $text ): array {
		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $words ) ? $words : array();
	};
	$a     = $split( $from );
	$b     = $split( $to );
	if ( $a === $b ) {
		return 0.0;
	}

	$positions = array();
	foreach ( $b as $j => $word ) {
		$positions[ $word ][] = $j;
	}
	// Take the longest block of words in common, then do the same left and right of it. On a tie the block that comes
	// first in $from wins, as in SequenceMatcher, since that choice decides what is left on either side.
	$matched = 0;
	$ranges  = array( array( 0, count( $a ), 0, count( $b ) ) );
	while ( array() !== $ranges ) {
		list( $a_low, $a_high, $b_low, $b_high ) = array_pop( $ranges );
		list( $best_a, $best_b, $size )          = array( $a_low, $b_low, 0 );
		$lengths                                 = array();
		for ( $i = $a_low; $i < $a_high; ++$i ) {
			$next = array();
			foreach ( $positions[ $a[ $i ] ] ?? array() as $j ) {
				if ( $j < $b_low ) {
					continue;
				}
				if ( $j >= $b_high ) {
					break;
				}
				$next[ $j ] = ( $lengths[ $j - 1 ] ?? 0 ) + 1;
				if ( $next[ $j ] > $size ) {
					list( $best_a, $best_b, $size ) = array( $i - $next[ $j ] + 1, $j - $next[ $j ] + 1, $next[ $j ] );
				}
			}
			$lengths = $next;
		}
		if ( $size > 0 ) {
			$matched += $size;
			$ranges[] = array( $a_low, $best_a, $b_low, $best_b );
			$ranges[] = array( $best_a + $size, $a_high, $best_b + $size, $b_high );
		}
	}
	$n = max( count( $a ), count( $b ) );
	return ( $n - $matched ) / $n;
}

/**
 * Rates the AI text of a story against its text now.
 *
 * @since 2.4.0
 * @param string|null $ai_text The AI text, or null when the story has none.
 * @param string      $text    The text as it is now.
 * @return array{status: string, fraction: float} The status (unchanged, edited, rewritten or no_ai) and the share of words changed.
 */
function comparison_compare( ?string $ai_text, string $text ): array {
	if ( null === $ai_text || 1 !== preg_match( '/\S/u', $ai_text ) ) {
		return array(
			'status'   => 'no_ai',
			'fraction' => 0.0,
		);
	}
	$fraction = comparison_edit_fraction( $ai_text, $text );
	return array(
		'status'   => match ( true ) {
			$fraction <= COMPARISON_UNCHANGED_MAX => 'unchanged',
			$fraction <= COMPARISON_EDITED_MAX    => 'edited',
			default                               => 'rewritten',
		},
		'fraction' => $fraction,
	);
}

/**
 * Counts the stories per status.
 *
 * @since 2.4.0
 * @param array<int, array{status: string}> $rows Rated stories.
 * @return array<string, int> Count per status, plus all.
 */
function comparison_counts( array $rows ): array {
	$counts = array_count_values( array_column( $rows, 'status' ) );
	return array( 'all' => count( $rows ) ) + $counts + array_fill_keys( array_keys( comparison_status_labels() ), 0 );
}

/**
 * Reads and rates the recent radio stories of this site, a few minutes cached.
 *
 * One list call per hundred stories rather than a call per post, with only
 * the fields the page needs. The rating is cached with the stories, so only
 * opening a story compares its texts again, word by word.
 *
 * @since 2.4.0
 * @return array<string, mixed>|\WP_Error The stories, newest first, and whether the read limit was reached; or WP_Error when
 *                                         Babbel cannot be read.
 *
 * @phpstan-return array{stories: list<ComparisonStory>, truncated: bool}|\WP_Error
 */
function comparison_stories(): array|\WP_Error {
	$cached = get_transient( 'knabbel_comparison' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$since   = gmdate( 'Y-m-d\TH:i:s\Z', time() - COMPARISON_DAYS * DAY_IN_SECONDS );
	$stories = array();
	// Only a short page shows that the list reached its end.
	$truncated = true;
	$limit     = 100;
	for ( $page_number = 0; $page_number < COMPARISON_MAX_PAGES; ++$page_number ) {
		$page = babbel_list(
			'/stories',
			array(
				'filter[external_id][null]' => 'false',
				'filter[created_at][gte]'   => $since,
				'sort'                      => '-created_at,-id',
				'fields'                    => 'title,text,status,external_id,external_url,audio_file,created_at,metadata',
				'limit'                     => $limit,
				'offset'                    => $page_number * $limit,
			)
		);
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		foreach ( $page as $story ) {
			$post_id = (int) ( $story['external_id'] ?? 0 );
			// Babbel cannot filter on the link, which tells this site's stories from those of other sites.
			if ( ( $story['external_url'] ?? null ) !== story_external_url( $post_id ) || ! is_string( $story['text'] ?? null ) ) {
				continue;
			}
			$ai     = $story['metadata']['original_speech_text'] ?? null;
			$ai     = is_string( $ai ) ? $ai : null;
			$status = is_string( $story['status'] ?? null ) ? $story['status'] : '';
			// Keyed by post, as a story added during the read pushes the last one of a page onto the next.
			$stories[ $post_id ] = array(
				'post_id'    => $post_id,
				'title'      => is_string( $story['title'] ?? null ) ? $story['title'] : '',
				'ai_text'    => $ai,
				'text'       => $story['text'],
				// A draft with audio is recorded and waits to be made active.
				'state'      => 'draft' === $status && is_string( $story['audio_file'] ?? null ) && '' !== $story['audio_file'] ? 'recorded' : $status,
				'created_at' => is_string( $story['created_at'] ?? null ) ? $story['created_at'] : '',
			) + comparison_compare( $ai, $story['text'] );
		}
		if ( count( $page ) < $limit ) {
			$truncated = false;
			break;
		}
	}

	$result = array(
		'stories'   => array_values( $stories ),
		'truncated' => $truncated,
	);
	set_transient( 'knabbel_comparison', $result, 5 * MINUTE_IN_SECONDS );
	return $result;
}

/**
 * Returns the labels of the comparison statuses.
 *
 * @since 2.4.0
 * @return array<string, string> Label per status.
 */
function comparison_status_labels(): array {
	return array(
		'unchanged' => __( 'Unchanged', 'zw-knabbel-wp' ),
		'edited'    => __( 'Edited', 'zw-knabbel-wp' ),
		'rewritten' => __( 'Rewritten', 'zw-knabbel-wp' ),
		'no_ai'     => __( 'No AI text', 'zw-knabbel-wp' ),
	);
}

/**
 * Renders the comparison page, or the comparison of one story.
 *
 * @since 2.4.0
 */
function comparison_page(): void {
	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'AI and broadcast texts', 'zw-knabbel-wp' ) . '</h1>';

	$read = comparison_stories();
	if ( is_wp_error( $read ) ) {
		$message = __( 'Babbel could not be reached, so the comparison cannot be shown now. Try again in a moment.', 'zw-knabbel-wp' );
		echo '<div class="notice notice-error inline"><p>' . esc_html( $message ) . '</p></div></div>';
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, no action taken.
	$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
	if ( $post_id > 0 ) {
		comparison_render_story( $read['stories'], $post_id );
	} else {
		comparison_render_list( $read['stories'], $read['truncated'] );
	}
	echo '</div>';
}

/**
 * Renders the list of stories with their status.
 *
 * @since 2.4.0
 * @param list<array<string, mixed>> $rows      Rated stories.
 * @param bool                       $truncated Whether the read limit was reached.
 *
 * @phpstan-param list<ComparisonStory> $rows
 */
function comparison_render_list( array $rows, bool $truncated ): void {
	$labels = comparison_status_labels();
	$states = story_state_labels();
	$counts = comparison_counts( $rows );
	// Like the weekly report, the shares count only stories that aired, expired in Babbel, with an AI text: a story
	// still in the works can change, and one without an AI text has nothing to compare.
	$aired = comparison_counts( array_filter( $rows, static fn( array $row ): bool => 'expired' === $row['state'] && 'no_ai' !== $row['status'] ) );
	$share = static fn( string $status ): string => $aired['all'] > 0 ? round( $aired[ $status ] / $aired['all'] * 100 ) . '%' : '-';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
	$filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
	$filter = isset( $labels[ $filter ] ) ? $filter : '';
	$shown  = '' === $filter ? $rows : array_filter( $rows, static fn( array $row ): bool => $row['status'] === $filter );

	/* translators: %d: number of days */
	$intro = __( 'Radio stories of the last %d days, with the AI text next to the text in Babbel now. Up to 5%% of the words changed is unchanged, up to 40%% edited, and above that rewritten.', 'zw-knabbel-wp' ); // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable sentence.
	echo '<p>' . esc_html( sprintf( $intro, COMPARISON_DAYS ) ) . '</p>';
	/* translators: 1: number of stories, 2: share unchanged, 3: share edited, 4: share rewritten */
	$summary = __( 'Aired with an AI text: %1$d. Unchanged: %2$s, edited: %3$s, rewritten: %4$s.', 'zw-knabbel-wp' );
	echo '<p><strong>' . esc_html( sprintf( $summary, $aired['all'], $share( 'unchanged' ), $share( 'edited' ), $share( 'rewritten' ) ) ) . '</strong></p>';
	if ( $truncated ) {
		$message = __( 'This page reached its Babbel read limit. Older stories may be missing.', 'zw-knabbel-wp' );
		echo '<div class="notice notice-info inline"><p>' . esc_html( $message ) . '</p></div>';
	}

	$links = array();
	foreach ( array( '' => __( 'All', 'zw-knabbel-wp' ) ) + $labels as $status => $label ) {
		$current = $status === $filter ? ' class="current" aria-current="page"' : '';
		$url     = comparison_url( '' === $status ? array() : array( 'status' => $status ) );
		$links[] = '<li><a href="' . esc_url( $url ) . '"' . $current . '>' . esc_html( $label )
			. ' <span class="count">(' . esc_html( (string) $counts[ '' === $status ? 'all' : $status ] ) . ')</span></a>';
	}
	echo '<ul class="subsubsub">' . wp_kses_post( implode( ' |</li>', $links ) ) . '</li></ul><br class="clear">';

	if ( array() === $shown ) {
		echo '<p>' . esc_html__( 'No radio stories to compare.', 'zw-knabbel-wp' ) . '</p>';
		return;
	}
	$pages = (int) ceil( count( $shown ) / COMPARISON_PER_PAGE );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page number.
	$paged = min( max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ), $pages );
	$shown = array_slice( $shown, ( $paged - 1 ) * COMPARISON_PER_PAGE, COMPARISON_PER_PAGE );
	?>
	<table class="widefat striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Story', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'Comparison', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'Words changed', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'In Babbel', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'Created', 'zw-knabbel-wp' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $shown as $row ) : ?>
			<tr>
				<td>
					<a href="<?php echo esc_url( comparison_url( array( 'post_id' => (string) $row['post_id'] ) ) ); ?>">
						<?php echo esc_html( $row['title'] ); ?>
					</a>
				</td>
				<td><?php echo esc_html( $labels[ $row['status'] ] ); ?></td>
				<td><?php echo esc_html( 'no_ai' === $row['status'] ? '-' : number_format_i18n( $row['fraction'] * 100, 1 ) . '%' ); ?></td>
				<td><?php echo esc_html( $states[ $row['state'] ] ?? $row['state'] ); ?></td>
				<td><?php echo esc_html( '' !== $row['created_at'] ? wp_date( 'j M Y H:i', (int) strtotime( $row['created_at'] ) ) : '-' ); ?></td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
	$pagination = paginate_links(
		array(
			'base'    => add_query_arg( 'paged', '%#%' ),
			'current' => $paged,
			'total'   => $pages,
		)
	);
	if ( is_string( $pagination ) ) {
		echo '<div class="tablenav bottom"><div class="tablenav-pages">' . wp_kses_post( $pagination ) . '</div></div>';
	}
}

/**
 * Renders the AI text of one story next to its text now.
 *
 * @since 2.4.0
 * @param list<array<string, mixed>> $rows    Rated stories.
 * @param int                        $post_id Post ID of the story to show.
 *
 * @phpstan-param list<ComparisonStory> $rows
 */
function comparison_render_story( array $rows, int $post_id ): void {
	echo '<p><a href="' . esc_url( comparison_url() ) . '">&larr; ' . esc_html__( 'Back to the overview', 'zw-knabbel-wp' ) . '</a>';
	$edit = get_edit_post_link( $post_id );
	if ( $edit ) {
		echo ' | <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit post', 'zw-knabbel-wp' ) . '</a>';
	}
	echo '</p>';

	$row = array_find( $rows, static fn( array $row ): bool => $row['post_id'] === $post_id );
	if ( null === $row ) {
		/* translators: %d: number of days */
		$message = sprintf( __( 'This post has no radio story in Babbel from the last %d days.', 'zw-knabbel-wp' ), COMPARISON_DAYS );
		echo '<p>' . esc_html( $message ) . '</p>';
		return;
	}

	echo '<h2>' . esc_html( $row['title'] . ': ' . comparison_status_labels()[ $row['status'] ] ) . '</h2>';
	if ( 'no_ai' === $row['status'] ) {
		echo '<p>' . esc_html__( 'This story has no AI text to compare with.', 'zw-knabbel-wp' ) . '</p>';
		return;
	}
	$diff = wp_text_diff(
		$row['ai_text'],
		$row['text'],
		array(
			'title_left'  => __( 'AI text', 'zw-knabbel-wp' ),
			'title_right' => __( 'Text in Babbel', 'zw-knabbel-wp' ),
		)
	);
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output of wp_text_diff(), escaped by core.
	echo '' !== $diff ? $diff : '<p>' . esc_html__( 'No changes.', 'zw-knabbel-wp' ) . '</p>';
}

/**
 * Returns the URL of the comparison page.
 *
 * @since 2.4.0
 * @param array<string, string> $args Extra query arguments.
 * @return string The URL.
 */
function comparison_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => COMPARISON_PAGE ) + $args, admin_url( 'edit.php' ) );
}
