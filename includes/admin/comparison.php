<?php
/**
 * Comparison of AI and broadcast texts.
 *
 * Lists the recent radio stories of this site with the AI text
 * (metadata.original_speech_text) next to the text as it is in Babbel now,
 * where the newsroom or a newsreader in Knabbel may have changed it. Each
 * story gets a status by the share of words that changed, with the thresholds
 * of the weekly babbel-analyse report, so both tell the same story.
 *
 * @package KnabbelWP
 * @since   2.4.0
 */

declare(strict_types=1);

namespace KnabbelWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const COMPARISON_PAGE = 'knabbel-radionieuws';
// Share of words changed, as babbel-analyse measures it: up to 5% counts as unchanged, up to 40% as edited.
const COMPARISON_UNCHANGED_MAX = 0.05;
const COMPARISON_EDITED_MAX    = 0.40;
// How far back the page looks, how many of this site's stories it shows at most, and how many list calls of a hundred it
// makes for them, as Babbel also holds the stories of other sites.
const COMPARISON_DAYS        = 90;
const COMPARISON_MAX_STORIES = 300;
const COMPARISON_MAX_PAGES   = 10;
const COMPARISON_PER_PAGE    = 20;

/**
 * Returns the share of words changed from one text to another.
 *
 * The words that are not part of the longest common sequence, over the length
 * of the longer text. babbel-analyse counts the same way with Python's
 * SequenceMatcher, whose greedy matching can find a few matches less, so its
 * share is at most slightly higher.
 *
 * @since 2.4.0
 * @param string $from The AI text.
 * @param string $to   The text as it is now.
 * @return float From 0 (the same words) to 1 (no word in common).
 */
function comparison_edit_fraction( string $from, string $to ): float {
	$a = comparison_words( $from );
	$b = comparison_words( $to );
	$n = max( count( $a ), count( $b ) );
	if ( 0 === $n ) {
		return 0.0;
	}

	// Longest common subsequence of words, one row at a time.
	$previous = array_fill( 0, count( $b ) + 1, 0 );
	foreach ( $a as $word ) {
		$current = array( 0 );
		foreach ( $b as $j => $other ) {
			$current[] = $word === $other ? $previous[ $j ] + 1 : max( $previous[ $j + 1 ], $current[ $j ] );
		}
		$previous = $current;
	}
	return ( $n - $previous[ count( $b ) ] ) / $n;
}

/**
 * Splits a text into words on whitespace, punctuation included.
 *
 * @since 2.4.0
 * @param string $text The text.
 * @return list<string> The words.
 */
function comparison_words( string $text ): array {
	$words = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
	return is_array( $words ) ? $words : array();
}

/**
 * Compares the AI text of a story with its text now.
 *
 * @since 2.4.0
 * @param string|null $ai_text The AI text, or null when the story has none.
 * @param string      $text    The text as it is now.
 * @return array{status: string, fraction: float} The status (unchanged, edited, rewritten or no_ai) and the share of words changed.
 */
function comparison_compare( ?string $ai_text, string $text ): array {
	if ( null === $ai_text || '' === trim( $ai_text ) ) {
		return array(
			'status'   => 'no_ai',
			'fraction' => 0.0,
		);
	}
	$fraction = comparison_edit_fraction( $ai_text, $text );
	$status   = match ( true ) {
		$fraction <= COMPARISON_UNCHANGED_MAX => 'unchanged',
		$fraction <= COMPARISON_EDITED_MAX    => 'edited',
		default                               => 'rewritten',
	};
	return array(
		'status'   => $status,
		'fraction' => $fraction,
	);
}

/**
 * Counts the stories per status.
 *
 * @since 2.4.0
 * @param list<array{status: string}> $rows Compared stories.
 * @return array<string, int> Count per status, plus all.
 */
function comparison_counts( array $rows ): array {
	$counts = array(
		'all'       => count( $rows ),
		'unchanged' => 0,
		'edited'    => 0,
		'rewritten' => 0,
		'no_ai'     => 0,
	);
	foreach ( $rows as $row ) {
		++$counts[ $row['status'] ];
	}
	return $counts;
}

/**
 * Counts the stories the percentages are about, per status.
 *
 * Like the weekly edits analysis, only stories that aired, expired in Babbel,
 * with an AI text: a story still in the works can change, and one without an
 * AI text has nothing to compare.
 *
 * @since 2.4.0
 * @param list<array{status: string, babbel_status: string}> $rows Compared stories.
 * @return array<string, int> Count per status, plus all.
 */
function comparison_aired_counts( array $rows ): array {
	$aired = array_values( array_filter( $rows, static fn( array $row ): bool => 'expired' === $row['babbel_status'] && 'no_ai' !== $row['status'] ) );
	return comparison_counts( $aired );
}

/**
 * Reads the recent radio stories of this site from Babbel, a few minutes cached.
 *
 * One list call per hundred stories rather than a call per post, with only
 * the fields the page needs. Babbel cannot leave out the article inside each
 * story's metadata, so only what the page shows is cached.
 *
 * @since 2.4.0
 * @return array<string, mixed>|\WP_Error The stories, newest first, and whether the list was cut off; or WP_Error when
 *                                         Babbel cannot be read.
 *
 * @phpstan-return array{stories: list<ComparisonStory>, truncated: bool}|\WP_Error
 */
function comparison_stories(): array|\WP_Error {
	$cached = get_transient( 'knabbel_comparison' );
	if ( is_array( $cached ) && isset( $cached['stories'], $cached['truncated'] ) ) {
		return $cached;
	}

	$since     = gmdate( 'Y-m-d\TH:i:s\Z', time() - COMPARISON_DAYS * DAY_IN_SECONDS );
	$stories   = array();
	$truncated = false;
	for ( $page_number = 0; ; ++$page_number ) {
		if ( COMPARISON_MAX_PAGES === $page_number ) {
			$truncated = true;
			break;
		}
		$page = babbel_list(
			'/stories',
			array(
				'filter[external_id][null]' => 'false',
				'filter[created_at][gte]'   => $since,
				'sort'                      => '-created_at',
				'fields'                    => 'id,title,text,status,external_id,external_url,audio_file,created_at,metadata',
				'limit'                     => 100,
				'offset'                    => $page_number * 100,
			)
		);
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		foreach ( $page as $story ) {
			$post_id = (int) ( $story['external_id'] ?? 0 );
			// Babbel cannot filter on the link, which tells this site's stories from those of other sites.
			$ours = ( $story['external_url'] ?? null ) === story_external_url( $post_id );
			if ( ! $ours || ! is_int( $story['id'] ?? null ) || ! is_string( $story['text'] ?? null ) ) {
				continue;
			}
			if ( COMPARISON_MAX_STORIES === count( $stories ) ) {
				$truncated = true;
				break 2;
			}
			$ai        = $story['metadata']['original_speech_text'] ?? null;
			$stories[] = array(
				'story_id'      => $story['id'],
				'post_id'       => $post_id,
				'title'         => is_string( $story['title'] ?? null ) ? $story['title'] : '',
				'ai_text'       => is_string( $ai ) ? $ai : null,
				'text'          => $story['text'],
				'babbel_status' => is_string( $story['status'] ?? null ) ? $story['status'] : '',
				'has_audio'     => is_string( $story['audio_file'] ?? null ) && '' !== $story['audio_file'],
				'created_at'    => is_string( $story['created_at'] ?? null ) ? $story['created_at'] : '',
			);
		}
		if ( count( $page ) < 100 ) {
			break;
		}
	}

	$result = array(
		'stories'   => $stories,
		'truncated' => $truncated,
	);
	set_transient( 'knabbel_comparison', $result, 5 * MINUTE_IN_SECONDS );
	return $result;
}

/**
 * Returns the label of a story's state in Babbel.
 *
 * A draft with audio is recorded and waits to be made active.
 *
 * @since 2.4.0
 * @param string $status    Babbel's status.
 * @param bool   $has_audio Whether the story has audio.
 * @return string The label.
 */
function comparison_babbel_status_label( string $status, bool $has_audio ): string {
	return match ( $status ) {
		'draft'   => $has_audio ? __( 'Recorded', 'zw-knabbel-wp' ) : __( 'Draft', 'zw-knabbel-wp' ),
		'active'  => __( 'Active', 'zw-knabbel-wp' ),
		'expired' => __( 'Expired', 'zw-knabbel-wp' ),
		default   => $status,
	};
}

/**
 * Returns the badge of a comparison status.
 *
 * @since 2.4.0
 * @param string $status The status.
 * @return string Fixed markup with an escaped label.
 */
function comparison_badge( string $status ): string {
	$labels = comparison_status_labels();
	$class  = array(
		'unchanged' => 'ok',
		'edited'    => 'edited',
		'rewritten' => 'rewritten',
	)[ $status ] ?? 'none';
	$label  = $labels[ $status ] ?? $status;
	return '<span class="knabbel-audit-badge knabbel-audit-badge--' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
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
		'no_ai'     => __( 'No AI', 'zw-knabbel-wp' ),
	);
}

/**
 * Renders the comparison page, or the comparison of one story.
 *
 * @since 2.4.0
 */
function comparison_page(): void {
	if ( ! current_user_can( CAP_READ ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to view this page.', 'zw-knabbel-wp' ) );
	}
	wp_enqueue_style( 'zw-knabbel-wp-admin', KNABBEL_PLUGIN_URL . 'assets/admin.css', array(), KNABBEL_VERSION );

	echo '<div class="wrap knabbel-admin knabbel-comparison">';
	echo '<h1>' . esc_html__( 'AI and broadcast texts', 'zw-knabbel-wp' ) . '</h1>';

	$read = comparison_stories();
	if ( is_wp_error( $read ) ) {
		log( 'error', 'Comparison', 'Could not read the stories for the comparison', array( 'error' => $read->get_error_message() ) );
		$message = __( 'Babbel could not be reached, so the comparison cannot be shown now. Try again in a moment.', 'zw-knabbel-wp' );
		echo '<div class="notice notice-error inline"><p>' . esc_html( $message ) . '</p></div></div>';
		return;
	}

	$rows = array();
	foreach ( $read['stories'] as $story ) {
		$rows[] = $story + comparison_compare( $story['ai_text'], $story['text'] );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, no action taken.
	$detail = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
	if ( $detail > 0 ) {
		comparison_render_detail( $rows, $detail );
	} else {
		comparison_render_list( $rows, $read['truncated'] );
	}
	echo '</div>';
}

/**
 * Renders the list of stories with their status.
 *
 * @since 2.4.0
 * @param list<array<string, mixed>> $rows      Compared stories.
 * @param bool                       $truncated Whether older stories were left out.
 */
function comparison_render_list( array $rows, bool $truncated ): void {
	$labels = comparison_status_labels();
	$counts = comparison_counts( $rows );
	$aired  = comparison_aired_counts( $rows );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
	$filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
	if ( ! isset( $labels[ $filter ] ) ) {
		$filter = '';
	}
	$shown = $rows;
	if ( '' !== $filter ) {
		$shown = array_values( array_filter( $rows, static fn( array $row ): bool => $row['status'] === $filter ) );
	}

	$pages = max( 1, (int) ceil( count( $shown ) / COMPARISON_PER_PAGE ) );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
	$paged = min( $pages, max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ) );
	$shown = array_slice( $shown, ( $paged - 1 ) * COMPARISON_PER_PAGE, COMPARISON_PER_PAGE );

	$share = static fn( int $n ): string => $aired['all'] > 0 ? round( $n / $aired['all'] * 100 ) . '%' : '-';
	?>
	<p class="description">
		<?php
		/* translators: %d: number of days */
		$intro = __( 'Radio stories of the last %d days: the AI text next to the text in Babbel now. The percentages count the stories that aired with an AI text, as the weekly edits analysis does: up to 5%% of the words changed is unchanged, over 40%% rewritten.', 'zw-knabbel-wp' ); // phpcs:ignore Generic.Files.LineLength.TooLong -- One translatable sentence.
		echo esc_html( sprintf( $intro, COMPARISON_DAYS ) );
		?>
	</p>
	<?php if ( $truncated ) : ?>
	<div class="notice notice-info inline"><p>
		<?php
		/* translators: %d: number of stories */
		echo esc_html( sprintf( __( 'Only the %d most recent stories are shown; older ones are left out.', 'zw-knabbel-wp' ), count( $rows ) ) );
		?>
	</p></div>
	<?php endif; ?>
	<dl class="knabbel-audit-stats">
		<?php
		$cards = array( __( 'Aired with an AI text', 'zw-knabbel-wp' ) => (string) $aired['all'] );
		foreach ( array( 'unchanged', 'edited', 'rewritten' ) as $status ) {
			$cards[ $labels[ $status ] ] = $share( $counts[ $status ] );
		}
		?>
		<?php foreach ( $cards as $card_label => $card_value ) : ?>
		<div class="knabbel-audit-stat-card">
			<dt class="knabbel-audit-stat-label"><?php echo esc_html( $card_label ); ?></dt>
			<dd class="knabbel-audit-stat-number"><?php echo esc_html( $card_value ); ?></dd>
		</div>
		<?php endforeach; ?>
	</dl>

	<ul class="subsubsub knabbel-audit-filter">
		<?php
		$links = array( '' => __( 'All', 'zw-knabbel-wp' ) ) + $labels;
		$items = array();
		foreach ( $links as $status => $label ) {
			$url     = comparison_url( '' === $status ? array() : array( 'status' => $status ) );
			$count   = $counts[ '' === $status ? 'all' : $status ];
			$current = $status === $filter ? ' class="current" aria-current="page"' : '';
			$items[] = '<li><a href="' . esc_url( $url ) . '"' . $current . '>' . esc_html( $label )
				. ' <span class="count">(' . esc_html( (string) $count ) . ')</span></a>';
		}
		echo wp_kses_post( implode( ' |</li>', $items ) . '</li>' );
		?>
	</ul>

	<?php if ( array() === $shown ) : ?>
		<p class="knabbel-audit-empty"><?php esc_html_e( 'No radio stories to compare.', 'zw-knabbel-wp' ); ?></p>
	<?php else : ?>
	<table class="widefat striped knabbel-audit-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Story', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'Comparison', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'Words changed', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'In Babbel', 'zw-knabbel-wp' ); ?></th>
				<th><?php esc_html_e( 'Created', 'zw-knabbel-wp' ); ?></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $shown as $row ) : ?>
			<tr>
				<td>
					<strong>
					<?php
					$edit = get_edit_post_link( $row['post_id'] );
					$name = '' !== $row['title'] ? $row['title'] : get_the_title( $row['post_id'] );
					echo $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
					?>
					</strong>
				</td>
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup with an escaped label. ?>
				<td><?php echo comparison_badge( $row['status'] ); ?></td>
				<td><?php echo esc_html( 'no_ai' === $row['status'] ? '-' : round( $row['fraction'] * 100 ) . '%' ); ?></td>
				<td><?php echo esc_html( comparison_babbel_status_label( $row['babbel_status'], $row['has_audio'] ) ); ?></td>
				<td><?php echo esc_html( '' !== $row['created_at'] ? wp_date( 'j M Y H:i', (int) strtotime( $row['created_at'] ) ) : '-' ); ?></td>
				<td>
					<a class="button button-small" href="<?php echo esc_url( comparison_url( array( 'post_id' => (string) $row['post_id'] ) ) ); ?>">
						<?php esc_html_e( 'View', 'zw-knabbel-wp' ); ?>
					</a>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
		<?php if ( $pages > 1 ) : ?>
	<div class="tablenav"><div class="tablenav-pages">
			<?php
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', comparison_url( '' === $filter ? array() : array( 'status' => $filter ) ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			?>
	</div></div>
		<?php endif; ?>
	<?php endif; ?>
	<?php
}

/**
 * Renders the comparison of one story.
 *
 * @since 2.4.0
 * @param list<array<string, mixed>> $rows    Compared stories.
 * @param int                        $post_id Post ID of the story to show.
 */
function comparison_render_detail( array $rows, int $post_id ): void {
	$row = null;
	foreach ( $rows as $candidate ) {
		if ( $candidate['post_id'] === $post_id ) {
			$row = $candidate;
			break;
		}
	}

	echo '<p><a href="' . esc_url( comparison_url() ) . '">&larr; ' . esc_html__( 'Back to the overview', 'zw-knabbel-wp' ) . '</a>';
	$edit = get_edit_post_link( $post_id );
	if ( $edit ) {
		echo ' | <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit post', 'zw-knabbel-wp' ) . '</a>';
	}
	echo '</p>';

	if ( null === $row ) {
		/* translators: %d: number of days */
		echo '<p>' . esc_html( sprintf( __( 'This post has no radio story in Babbel from the last %d days.', 'zw-knabbel-wp' ), COMPARISON_DAYS ) ) . '</p>';
		return;
	}

	$name = '' !== $row['title'] ? $row['title'] : get_the_title( $post_id );
	echo '<div class="knabbel-settings-card"><div class="knabbel-card-title"><h2>' . esc_html( $name ) . '</h2>';
	echo comparison_badge( $row['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup with an escaped label.
	echo '</div><div class="knabbel-card-content">';
	if ( null === $row['ai_text'] ) {
		echo '<p class="description">' . esc_html__( 'This story has no AI text to compare with.', 'zw-knabbel-wp' ) . '</p>';
	} else {
		$diff = wp_text_diff(
			$row['ai_text'],
			$row['text'],
			array(
				'title_left'      => __( 'AI text', 'zw-knabbel-wp' ),
				'title_right'     => __( 'Text in Babbel', 'zw-knabbel-wp' ),
				'show_split_view' => true,
			)
		);
		if ( $diff ) {
			echo $diff; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output of wp_text_diff().
		} else {
			echo '<p class="description">' . esc_html__( 'No changes.', 'zw-knabbel-wp' ) . '</p>';
		}
	}
	echo '</div></div>';
}

/**
 * Returns the URL of the comparison page.
 *
 * @since 2.4.0
 * @param array<string, string> $args Extra query arguments.
 * @return string The URL.
 */
function comparison_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => COMPARISON_PAGE ) + $args, admin_url( 'admin.php' ) );
}
