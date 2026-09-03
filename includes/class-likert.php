<?php
/**
 * Likert scales: the ordered answer scale a Likert question is asked on.
 *
 * The grid itself - the statements, how they are stored, how they are rendered
 * and reported - is `Matrix`, which a Likert shares with the two choice grids.
 * What is only true of a Likert lives here: its columns are an ordered scale,
 * so they are stored as point numbers and averaged rather than counted as
 * choices.
 *
 * Two decisions follow from that, and both follow rules the plugin already
 * lives by:
 *
 *   - **Answers are stored as a point number**, never as `'Agree'`. It is the
 *     number a mean is computed from, and it is the same number whatever
 *     language the form was filled in - the rule `Boolean_Field` keeps, for the
 *     same reason: a stored value that is a translated label rots the moment
 *     the label is translated. (A grid stores the chosen option's text instead,
 *     because its columns are choices rather than a scale, exactly as a radio
 *     question does.)
 *   - **Scale labels are resolved on every read**, never copied into a
 *     submission. Rewording a scale re-labels the answers already collected,
 *     the same way correcting a `Quiz` answer key re-marks the responses
 *     already collected. The consequence worth knowing: *widening* a scale from
 *     five points to seven does not move the answers already on it, so a stored
 *     4 that read "Agree" now reads "Somewhat agree". Change the number of
 *     points on a question that has collected answers only if you mean to.
 *
 * A statement the visitor marks "Not applicable" is stored as the string `'na'`
 * rather than a number, so it counts as answered without dragging the mean
 * towards the bottom of the scale.
 *
 * @package LocalForm
 */

namespace LocalForm;

class Likert {

	/** The field type slug. */
	public const TYPE = 'likert';

	/** Stored for a statement the visitor marked as not applicable. */
	public const NOT_APPLICABLE = 'na';

	/** Narrowest and widest a custom scale may be. */
	public const MIN_POINTS = 2;
	public const MAX_POINTS = 10;

	/** The scale slug used when a question does not name a usable one. */
	public const DEFAULT_SCALE = 'agreement';

	/** Points used when a preset has nothing for the requested width. */
	public const DEFAULT_POINTS = 5;

	/**
	 * The ready-made scales, each written out per width.
	 *
	 * A Likert scale is not a range with labels bolted on: the wording of a
	 * five-point agreement scale is not the wording of a seven-point one with
	 * two removed, and a four-point scale is four because it deliberately has
	 * no middle. So each width is written out rather than generated.
	 *
	 * @return array<string, array{label:string, scales:array<int, list<string>>}>
	 */
	public static function presets(): array {
		$presets = [
			'agreement'    => [
				'label'  => __( 'Agreement', 'localform' ),
				'scales' => [
					3 => [
						__( 'Disagree', 'localform' ),
						__( 'Neutral', 'localform' ),
						__( 'Agree', 'localform' ),
					],
					4 => [
						__( 'Strongly disagree', 'localform' ),
						__( 'Disagree', 'localform' ),
						__( 'Agree', 'localform' ),
						__( 'Strongly agree', 'localform' ),
					],
					5 => [
						__( 'Strongly disagree', 'localform' ),
						__( 'Disagree', 'localform' ),
						__( 'Neither agree nor disagree', 'localform' ),
						__( 'Agree', 'localform' ),
						__( 'Strongly agree', 'localform' ),
					],
					7 => [
						__( 'Strongly disagree', 'localform' ),
						__( 'Disagree', 'localform' ),
						__( 'Somewhat disagree', 'localform' ),
						__( 'Neither agree nor disagree', 'localform' ),
						__( 'Somewhat agree', 'localform' ),
						__( 'Agree', 'localform' ),
						__( 'Strongly agree', 'localform' ),
					],
				],
			],
			'frequency'    => [
				'label'  => __( 'Frequency', 'localform' ),
				'scales' => [
					3 => [
						__( 'Never', 'localform' ),
						__( 'Sometimes', 'localform' ),
						__( 'Always', 'localform' ),
					],
					4 => [
						__( 'Never', 'localform' ),
						__( 'Rarely', 'localform' ),
						__( 'Often', 'localform' ),
						__( 'Always', 'localform' ),
					],
					5 => [
						__( 'Never', 'localform' ),
						__( 'Rarely', 'localform' ),
						__( 'Sometimes', 'localform' ),
						__( 'Often', 'localform' ),
						__( 'Always', 'localform' ),
					],
					7 => [
						__( 'Never', 'localform' ),
						__( 'Rarely', 'localform' ),
						__( 'Occasionally', 'localform' ),
						__( 'Sometimes', 'localform' ),
						__( 'Frequently', 'localform' ),
						__( 'Usually', 'localform' ),
						__( 'Always', 'localform' ),
					],
				],
			],
			'satisfaction' => [
				'label'  => __( 'Satisfaction', 'localform' ),
				'scales' => [
					3 => [
						__( 'Dissatisfied', 'localform' ),
						__( 'Neutral', 'localform' ),
						__( 'Satisfied', 'localform' ),
					],
					4 => [
						__( 'Very dissatisfied', 'localform' ),
						__( 'Dissatisfied', 'localform' ),
						__( 'Satisfied', 'localform' ),
						__( 'Very satisfied', 'localform' ),
					],
					5 => [
						__( 'Very dissatisfied', 'localform' ),
						__( 'Dissatisfied', 'localform' ),
						__( 'Neither satisfied nor dissatisfied', 'localform' ),
						__( 'Satisfied', 'localform' ),
						__( 'Very satisfied', 'localform' ),
					],
					7 => [
						__( 'Very dissatisfied', 'localform' ),
						__( 'Dissatisfied', 'localform' ),
						__( 'Somewhat dissatisfied', 'localform' ),
						__( 'Neither satisfied nor dissatisfied', 'localform' ),
						__( 'Somewhat satisfied', 'localform' ),
						__( 'Satisfied', 'localform' ),
						__( 'Very satisfied', 'localform' ),
					],
				],
			],
			'importance'   => [
				'label'  => __( 'Importance', 'localform' ),
				'scales' => [
					3 => [
						__( 'Not important', 'localform' ),
						__( 'Moderately important', 'localform' ),
						__( 'Very important', 'localform' ),
					],
					4 => [
						__( 'Not important', 'localform' ),
						__( 'Slightly important', 'localform' ),
						__( 'Important', 'localform' ),
						__( 'Very important', 'localform' ),
					],
					5 => [
						__( 'Not at all important', 'localform' ),
						__( 'Slightly important', 'localform' ),
						__( 'Moderately important', 'localform' ),
						__( 'Important', 'localform' ),
						__( 'Very important', 'localform' ),
					],
					7 => [
						__( 'Not at all important', 'localform' ),
						__( 'Of little importance', 'localform' ),
						__( 'Slightly important', 'localform' ),
						__( 'Moderately important', 'localform' ),
						__( 'Important', 'localform' ),
						__( 'Very important', 'localform' ),
						__( 'Extremely important', 'localform' ),
					],
				],
			],
			'likelihood'   => [
				'label'  => __( 'Likelihood', 'localform' ),
				'scales' => [
					3 => [
						__( 'Unlikely', 'localform' ),
						__( 'Neutral', 'localform' ),
						__( 'Likely', 'localform' ),
					],
					4 => [
						__( 'Very unlikely', 'localform' ),
						__( 'Unlikely', 'localform' ),
						__( 'Likely', 'localform' ),
						__( 'Very likely', 'localform' ),
					],
					5 => [
						__( 'Very unlikely', 'localform' ),
						__( 'Unlikely', 'localform' ),
						__( 'Neither likely nor unlikely', 'localform' ),
						__( 'Likely', 'localform' ),
						__( 'Very likely', 'localform' ),
					],
					7 => [
						__( 'Very unlikely', 'localform' ),
						__( 'Unlikely', 'localform' ),
						__( 'Somewhat unlikely', 'localform' ),
						__( 'Neither likely nor unlikely', 'localform' ),
						__( 'Somewhat likely', 'localform' ),
						__( 'Likely', 'localform' ),
						__( 'Very likely', 'localform' ),
					],
				],
			],
		];

		/**
		 * Filters the ready-made Likert scales offered in the form builder.
		 *
		 * Each entry is keyed by slug and shaped
		 * `['label' => string, 'scales' => [ <points> => [ <label>, ... ] ]]`.
		 * A slug added here is selectable in the builder and resolved on every
		 * read, so removing one later leaves questions using it falling back
		 * to the default scale rather than losing their answers.
		 *
		 * @since 2.9.0
		 *
		 * @param array $presets Scale presets, keyed by slug.
		 */
		$filtered = (array) apply_filters( 'localform_likert_presets', $presets );

		// Shaped before it is trusted. Every reader here treats a preset as
		// having a label and at least one usable scale, and the filter can
		// return anything at all - so this is what makes the return type above
		// true rather than aspirational. A preset that survives has wording
		// and at least one scale wide enough to answer on; one that does not
		// is dropped rather than left to fail at the point somebody picks it.
		$clean = [];

		foreach ( $filtered as $slug => $preset ) {
			if ( ! is_array( $preset ) || empty( $preset['scales'] ) || ! is_array( $preset['scales'] ) ) {
				continue;
			}

			$scales = [];

			foreach ( $preset['scales'] as $points => $labels ) {
				$labels = self::clean_labels( (array) $labels );

				if ( count( $labels ) >= self::MIN_POINTS ) {
					$scales[ (int) $points ] = $labels;
				}
			}

			if ( ! $scales ) {
				continue;
			}

			$clean[ (string) $slug ] = [
				'label'  => sanitize_text_field( (string) ( $preset['label'] ?? $slug ) ),
				'scales' => $scales,
			];
		}

		// Deliberately not backfilled with the built-ins: a filter that clears
		// the list is asking for custom scales only, and every reader below
		// already falls back on its own when there is no preset to be had.
		return $clean;
	}

	/**
	 * The widths a preset scale can be offered at, in the builder's order.
	 *
	 * @return list<int>
	 */
	public static function preset_widths(): array {
		$widths = [];

		foreach ( self::presets() as $preset ) {
			foreach ( array_keys( $preset['scales'] ) as $points ) {
				$widths[] = (int) $points;
			}
		}

		$widths = array_values( array_unique( $widths ) );
		sort( $widths );

		return $widths ?: [ self::DEFAULT_POINTS ];
	}

	/**
	 * The scale a question is asked on: one label per point, in order, with
	 * point 1 first.
	 *
	 * Always resolved from the field definition rather than read off a stored
	 * answer - see the class docblock.
	 *
	 * @param array $field Sanitized field definition.
	 * @return list<string>
	 */
	public static function scale_labels( array $field ): array {
		$scale = (string) ( $field['likert_scale'] ?? self::DEFAULT_SCALE );

		if ( 'custom' === $scale ) {
			$labels = self::clean_labels( (array) ( $field['likert_labels'] ?? [] ) );

			if ( count( $labels ) >= self::MIN_POINTS ) {
				return $labels;
			}
		}

		return self::preset_labels( $scale, (int) ( $field['likert_points'] ?? self::DEFAULT_POINTS ) );
	}

	/**
	 * One preset's labels at a given width, falling back to the widest thing
	 * that preset does have, and then to the default scale.
	 *
	 * @return list<string>
	 */
	public static function preset_labels( string $slug, int $points ): array {
		$presets = self::presets();
		$scales  = (array) ( $presets[ $slug ]['scales'] ?? $presets[ self::DEFAULT_SCALE ]['scales'] ?? [] );

		if ( isset( $scales[ $points ] ) ) {
			return self::clean_labels( (array) $scales[ $points ] );
		}

		if ( isset( $scales[ self::DEFAULT_POINTS ] ) ) {
			return self::clean_labels( (array) $scales[ self::DEFAULT_POINTS ] );
		}

		$first = $scales ? reset( $scales ) : [];

		return self::clean_labels( (array) $first ) ?: [ '1', '2', '3', '4', '5' ];
	}

	/**
	 * How many points a question's scale has.
	 */
	public static function points( array $field ): int {
		return count( self::scale_labels( $field ) );
	}

	/**
	 * Whether a question offers a "Not applicable" column.
	 */
	public static function allows_na( array $field ): bool {
		return ! empty( $field['likert_na'] );
	}

	// -- Saving ------------------------------------------------------------

	/**
	 * The `likert_*` half of a saved field definition.
	 *
	 * Called from `Form::sanitize_fields()` for this type only, the same way
	 * `Quiz::sanitize_field()` is - so the rules for what a Likert may be live
	 * next to the rules for what it means, not in the middle of a switch.
	 *
	 * @param array $clean Field definition sanitized so far.
	 * @param array $field Raw (unsanitized) field input.
	 * @return array The definition with its scale and statements added.
	 */
	public static function sanitize_field( array $clean, array $field ): array {
		$presets = self::presets();
		$scale   = (string) ( $field['likert_scale'] ?? self::DEFAULT_SCALE );
		$scale   = ( 'custom' === $scale || isset( $presets[ $scale ] ) ) ? $scale : self::DEFAULT_SCALE;

		$clean['likert_scale'] = $scale;

		// Custom labels are kept whichever scale is selected, so switching to
		// a preset to see what it reads like and back again does not throw
		// away wording somebody typed out.
		//
		// The builder writes them one per line, the way a quiz answer key is
		// typed out; stored definitions, backups and the API carry the list
		// they became.
		$raw_labels = $field['likert_labels'] ?? [];
		if ( is_string( $raw_labels ) ) {
			$raw_labels = preg_split( '/\r\n|\r|\n/', $raw_labels ) ?: [];
		}

		$labels = self::clean_labels( (array) $raw_labels );
		if ( $labels ) {
			$clean['likert_labels'] = array_slice( $labels, 0, self::MAX_POINTS );
		}

		$requested = (int) ( $field['likert_points'] ?? self::DEFAULT_POINTS );
		$clean['likert_points'] = max( self::MIN_POINTS, min( self::MAX_POINTS, $requested ) );

		// Settle the width against the scale that will actually be used: a
		// preset that has no seven-point version must not be stored claiming
		// one, or every read would resolve a different number of columns than
		// the definition says it has.
		$clean['likert_points'] = count( self::scale_labels( $clean ) );

		$clean['likert_na'] = ! empty( $field['likert_na'] );

		return $clean;
	}

	// -- Submitting --------------------------------------------------------

	/**
	 * Validate a submitted matrix.
	 *
	 * Answers arrive keyed by row id. Keys that match no statement are dropped
	 * rather than rejected - the same thing a checkbox question does with an
	 * option that has since been removed - and a point outside the scale is an
	 * error, because it can only come from a hand-built request.
	 *
	 * @param mixed $value Submitted value.
	 * @param array $field Sanitized field definition.
	 * @return array{value:array<string,int|string>, error:string|null}
	 */
	public static function validate_value( $value, array $field ): array {
		$rows   = Matrix::rows( $field );
		$points = self::points( $field );
		$value  = is_array( $value ) ? $value : [];
		$clean  = [];

		foreach ( $rows as $row ) {
			$answer = $value[ $row['id'] ] ?? '';

			if ( is_array( $answer ) || '' === trim( (string) $answer ) ) {
				continue;
			}

			$answer = trim( (string) $answer );

			if ( self::NOT_APPLICABLE === $answer ) {
				if ( ! self::allows_na( $field ) ) {
					return [
						'value' => $clean,
						'error' => __( 'Please choose an answer for every statement.', 'localform' ),
					];
				}

				$clean[ $row['id'] ] = self::NOT_APPLICABLE;
				continue;
			}

			if ( ! is_numeric( $answer ) || (int) $answer < 1 || (int) $answer > $points ) {
				return [
					'value' => $clean,
					'error' => __( 'Please choose a valid answer for every statement.', 'localform' ),
				];
			}

			$clean[ $row['id'] ] = (int) $answer;
		}

		if ( ! empty( $field['required'] ) && Matrix::requires_every_row( $field ) && count( $clean ) < count( $rows ) ) {
			return [
				'value' => $clean,
				'error' => __( 'Please answer every statement.', 'localform' ),
			];
		}

		return [
			'value' => $clean,
			'error' => null,
		];
	}

	// -- Reading back ------------------------------------------------------

	/**
	 * What one statement's stored answer reads as.
	 *
	 * @param mixed  $value  The whole stored matrix.
	 * @param string $row_id The statement to read.
	 * @param array  $field  Sanitized field definition.
	 * @return string The scale label, "N/A", or an empty string when the
	 *                statement was left blank.
	 */
	public static function answer_label( $value, string $row_id, array $field ): string {
		$answer = is_array( $value ) ? ( $value[ $row_id ] ?? '' ) : '';

		if ( self::NOT_APPLICABLE === $answer ) {
			return __( 'N/A', 'localform' );
		}

		if ( ! is_numeric( $answer ) ) {
			return '';
		}

		$labels = self::scale_labels( $field );
		$point  = (int) $answer;

		return $labels[ $point - 1 ] ?? (string) $point;
	}

	// -- Reporting ---------------------------------------------------------

	/**
	 * Per-statement counts and means over a set of submitted matrices.
	 *
	 * A mean is the point of a Likert, so it is computed per statement and
	 * across the question. "Not applicable" answers count as answered and are
	 * left out of the mean, which is the only reading of them that does not
	 * quietly pull every score down.
	 *
	 * @param list<mixed> $values Submitted values (already stripped of blanks).
	 * @param array       $field  Sanitized field definition.
	 * @return array{labels:list<string>,rows:list<array<string,mixed>>,avg?:float|null}
	 */
	public static function summarize( array $values, array $field ): array {
		$labels  = self::scale_labels( $field );
		$points  = count( $labels );
		$rows    = [];
		$overall = [];

		foreach ( Matrix::rows( $field ) as $row ) {
			$counts = array_fill_keys( range( 1, max( 1, $points ) ), 0 );
			$scores = [];
			$na     = 0;

			foreach ( $values as $value ) {
				$answer = is_array( $value ) ? ( $value[ $row['id'] ] ?? '' ) : '';

				if ( self::NOT_APPLICABLE === $answer ) {
					++$na;
					continue;
				}

				if ( ! is_numeric( $answer ) ) {
					continue;
				}

				$point = (int) $answer;

				if ( $point < 1 || $point > $points ) {
					continue;
				}

				++$counts[ $point ];
				$scores[]  = $point;
				$overall[] = $point;
			}

			$rows[] = [
				'id'       => $row['id'],
				'label'    => $row['label'],
				'counts'   => $counts,
				'na'       => $na,
				'answered' => count( $scores ) + $na,
				'avg'      => $scores ? (float) ( array_sum( $scores ) / count( $scores ) ) : null,
			];
		}

		return [
			'labels' => $labels,
			'rows'   => $rows,
			'avg'    => $overall ? (float) ( array_sum( $overall ) / count( $overall ) ) : null,
		];
	}

	// -- Internals ---------------------------------------------------------

	/**
	 * Scale labels, sanitized, blanks dropped, capped at the widest scale.
	 *
	 * @param array $labels Raw labels.
	 * @return list<string>
	 */
	private static function clean_labels( array $labels ): array {
		$clean = [];

		foreach ( $labels as $label ) {
			if ( is_array( $label ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) $label );

			if ( '' === trim( $label ) ) {
				continue;
			}

			$clean[] = $label;

			if ( count( $clean ) >= self::MAX_POINTS ) {
				break;
			}
		}

		return $clean;
	}
}
