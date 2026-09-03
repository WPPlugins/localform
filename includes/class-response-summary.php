<?php
namespace LocalForm;

/**
 * Aggregates a form's submissions into per-question summaries for the
 * Responses screen (option counts for choice fields, min/avg/max for
 * numbers, per-day counts for dates, latest answers for free text).
 */
class Response_Summary {

	private const CACHE_PREFIX = 'localform_summary_';

	/**
	 * Upper bound on submissions read per summary.
	 *
	 * Unlike an export, which streams and has no ceiling, a summary holds
	 * every answer in memory to aggregate it. Past this point the newest
	 * responses are summarized and the rest left out - `summarize()` reports
	 * `capped` so a caller can say so rather than quietly showing a partial
	 * picture as the whole.
	 */
	public const MAX_SUBMISSIONS = 10000;

	private const TEXT_SAMPLE_SIZE = 5;

	public static function invalidate( int $form_id ): void {
		delete_transient( self::CACHE_PREFIX . $form_id );
	}

	/**
	 * Builds (or returns the cached) summary for a form.
	 *
	 * @param object $form The form record from Form::get().
	 * @return array{total:int,capped:bool,quiz:array<string,mixed>|null,fields:array<int,array<string,mixed>>}
	 */
	public static function summarize( object $form ): array {
		$form_id = (int) $form->id;
		$cached  = get_transient( self::CACHE_PREFIX . $form_id );
		// The quiz key checks the shape as well as the presence: a summary
		// cached by a version that did not grade would otherwise be served
		// without its quiz block until it expired on its own.
		if ( is_array( $cached ) && isset( $cached['capped'] ) && array_key_exists( 'quiz', $cached ) ) {
			return $cached;
		}

		$summary = self::summarize_submissions( $form, self::read_for_summary( $form_id ) );

		set_transient( self::CACHE_PREFIX . $form_id, $summary, HOUR_IN_SECONDS );

		return $summary;
	}

	/**
	 * Reads the submissions a summary is built from, newest first so the
	 * first free-text answers seen are the latest.
	 *
	 * @param int   $form_id Owning form.
	 * @param array $args    Submission filters, as `Submission::get_by_form()` takes them.
	 */
	public static function read_for_summary( int $form_id, array $args = [] ): array {
		return Submission::get_by_form(
			$form_id,
			$args + [
				'limit'   => self::MAX_SUBMISSIONS,
				'orderby' => 'id',
				'order'   => 'DESC',
			]
		);
	}

	/**
	 * Aggregates a set of submissions that is already in hand.
	 *
	 * Split out from `summarize()` so an export can summarize the responses a
	 * filter left rather than the form's whole history, and without touching
	 * the cached whole-form summary the screen reads.
	 *
	 * @param object $form        The form record.
	 * @param array  $submissions Decoded submission records, newest first.
	 * @return array{total:int,capped:bool,quiz:array<string,mixed>|null,fields:array<int,array<string,mixed>>}
	 */
	public static function summarize_submissions( object $form, array $submissions ): array {
		$data_fields = array_filter(
			(array) $form->fields,
			fn( $field ) => ! in_array( $field['type'], Form::static_field_types(), true )
		);

		$summary = [
			'total'  => count( $submissions ),
			'capped' => count( $submissions ) >= self::MAX_SUBMISSIONS,
			// Null unless the form is a marked quiz; see Quiz::summarize().
			'quiz'   => Quiz::summarize( $form, $submissions ),
			'fields' => [],
		];

		foreach ( $data_fields as $field ) {
			$summary['fields'][] = self::summarize_field( $field, $submissions );
		}

		return $summary;
	}

	/**
	 * @param array  $field       Field definition.
	 * @param array  $submissions Decoded submission records, newest first.
	 * @return array<string,mixed>
	 */
	private static function summarize_field( array $field, array $submissions ): array {
		$name   = (string) ( $field['name'] ?? '' );
		$values = [];

		foreach ( $submissions as $submission ) {
			$value = $submission->data[ $name ] ?? '';
			if ( '' === $value || [] === $value ) {
				continue;
			}
			$values[] = $value;
		}

		$base = [
			'label'    => (string) ( $field['label'] ?? $name ),
			'type'     => (string) ( $field['type'] ?? 'text' ),
			'answered' => count( $values ),
		];

		switch ( $field['type'] ?? 'text' ) {
			case 'dropdown':
			case 'radio':
			case 'checkbox':
				return $base + [ 'kind' => 'choice', 'counts' => self::count_choices( $values, (array) ( $field['options'] ?? [] ) ) ];

			case 'consent':
				// Only ever stored as 'yes', and blanks were dropped above, so
				// every remaining value is an acceptance. Relabel for display
				// rather than charting a raw 'yes'.
				$accepted = __( 'Accepted', 'localform' );
				$values   = array_fill( 0, count( $values ), $accepted );
				return $base + [ 'kind' => 'choice', 'counts' => self::count_choices( $values, [ $accepted ] ) ];

			case 'number':
			case 'slider':
				// A slider is a number with a track drawn round it, so it is
				// summarized as one.
				return $base + [ 'kind' => 'number' ] + self::number_stats( $values );

			case 'rating':
				$rating_min = (int) ( $field['rating_min'] ?? 1 );
				$rating_max = (int) ( $field['rating_max'] ?? 5 );

				// A Net Promoter question is a rating with a report of its
				// own: the number people quote is not the average score but
				// the share of promoters less the share of detractors.
				if ( 'nps' === ( $field['rating_style'] ?? '' ) ) {
					return $base + [ 'kind' => 'nps' ]
						+ self::nps_stats( $values )
						+ self::rating_stats( $values, $rating_min, $rating_max );
				}

				return $base + [ 'kind' => 'rating' ] + self::rating_stats( $values, $rating_min, $rating_max );

			case 'likert':
			case 'grid':
			case 'checkbox_grid':
			case 'ranking':
			case 'allocation':
				// One kind, whatever the columns are: a Likert adds means to
				// the counts, a choice grid has none to add, and the card that
				// draws them handles both.
				return $base + [ 'kind' => 'matrix' ] + Matrix::summarize( $values, $field );

			case 'date':
				return $base + [ 'kind' => 'date', 'counts' => self::count_dates( $values ) ];

			default:
				return $base + [ 'kind' => 'text', 'samples' => self::text_samples( $values ) ];
		}
	}

	/**
	 * Counts how often each option was chosen. The form's configured options
	 * come first (in form order, including zero counts); answers that no
	 * longer match an option (edited forms) are appended by frequency.
	 *
	 * @param array $values  Submitted values (strings, or arrays for checkbox).
	 * @param array $options Configured options in form order.
	 * @return array<string,int>
	 */
	private static function count_choices( array $values, array $options ): array {
		$counts = array_fill_keys( array_map( 'strval', $options ), 0 );
		$extra  = [];

		foreach ( $values as $value ) {
			foreach ( (array) $value as $choice ) {
				$choice = (string) $choice;
				if ( array_key_exists( $choice, $counts ) ) {
					++$counts[ $choice ];
				} else {
					$extra[ $choice ] = ( $extra[ $choice ] ?? 0 ) + 1;
				}
			}
		}

		arsort( $extra );

		return $counts + $extra;
	}

	/**
	 * @param array $values Submitted values.
	 * @return array{min:float,max:float,avg:float}|array{}
	 */
	private static function number_stats( array $values ): array {
		$numbers = [];
		foreach ( $values as $value ) {
			if ( is_numeric( $value ) ) {
				$numbers[] = (float) $value;
			}
		}

		if ( empty( $numbers ) ) {
			return [];
		}

		return [
			'min' => min( $numbers ),
			'max' => max( $numbers ),
			'avg' => array_sum( $numbers ) / count( $numbers ),
		];
	}

	/**
	 * @param array $values     Submitted values.
	 * @param int   $rating_min Lowest selectable rating.
	 * @param int   $rating_max Highest selectable rating.
	 * @return array{avg:float,counts:array<int,int>}|array{}
	 */
	private static function rating_stats( array $values, int $rating_min, int $rating_max ): array {
		$numbers = [];
		foreach ( $values as $value ) {
			if ( is_numeric( $value ) ) {
				$numbers[] = (float) $value;
			}
		}

		if ( empty( $numbers ) ) {
			return [];
		}

		$counts = array_fill_keys( range( $rating_min, $rating_max ), 0 );
		foreach ( $numbers as $number ) {
			$rounded = (int) round( $number );
			if ( array_key_exists( $rounded, $counts ) ) {
				++$counts[ $rounded ];
			}
		}

		return [
			'avg'    => array_sum( $numbers ) / count( $numbers ),
			'counts' => $counts,
		];
	}

	/**
	 * Net Promoter Score: the share of promoters less the share of detractors,
	 * as a whole number between -100 and 100.
	 *
	 * The bands are the standard ones and are not configurable, because the
	 * number is only comparable with anybody else's if they are: 9-10 promotes,
	 * 7-8 is passive, and everything at or below 6 detracts. Passives count
	 * towards the total and towards neither share, which is what pulls a score
	 * down when most people are merely content.
	 *
	 * @param array $values Submitted values.
	 * @return array{score:int,promoters:int,passives:int,detractors:int}|array{}
	 */
	private static function nps_stats( array $values ): array {
		$promoters  = 0;
		$passives   = 0;
		$detractors = 0;
		$total      = 0;

		foreach ( $values as $value ) {
			if ( ! is_numeric( $value ) ) {
				continue;
			}

			$score = (int) round( (float) $value );

			if ( $score < 0 || $score > 10 ) {
				continue;
			}

			++$total;

			if ( $score >= 9 ) {
				++$promoters;
			} elseif ( $score >= 7 ) {
				++$passives;
			} else {
				++$detractors;
			}
		}

		if ( 0 === $total ) {
			return [];
		}

		return [
			'score'      => (int) round( 100 * ( $promoters - $detractors ) / $total ),
			'promoters'  => $promoters,
			'passives'   => $passives,
			'detractors' => $detractors,
		];
	}

	/**
	 * @param array $values Submitted values.
	 * @return array<string,int> Counts keyed by Y-m-d date, ascending.
	 */
	private static function count_dates( array $values ): array {
		$counts = [];
		foreach ( $values as $value ) {
			$day = substr( (string) $value, 0, 10 );
			if ( '' === $day ) {
				continue;
			}
			$counts[ $day ] = ( $counts[ $day ] ?? 0 ) + 1;
		}

		ksort( $counts );

		return $counts;
	}

	/**
	 * @param array $values Submitted values, newest first.
	 * @return string[] The latest answers.
	 */
	private static function text_samples( array $values ): array {
		$samples = [];
		foreach ( $values as $value ) {
			$samples[] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			if ( count( $samples ) >= self::TEXT_SAMPLE_SIZE ) {
				break;
			}
		}

		return $samples;
	}
}
