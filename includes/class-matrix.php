<?php
/**
 * Matrix questions: one question, several statements, one shared set of answers.
 *
 * Three field types share this shape and therefore share this file:
 *
 *   - `likert`         - answers are an ordered scale, so they are stored as
 *                        point numbers and averaged. See `Likert`, which owns
 *                        everything about scales; this class owns everything
 *                        true of a matrix whatever its columns are.
 *   - `grid`           - answers are ordinary choices, one per statement.
 *   - `checkbox_grid`  - the same, with any number of choices per statement.
 *
 * The two grids take their columns from the question's own `options`, which is
 * the same list a dropdown, radio or checkbox question uses and the same editor
 * in the builder - so a grid is exactly "a choice question asked about several
 * things at once", and stores the chosen option's text just as those types do.
 *
 * What every matrix agrees on:
 *
 *   - **Statements are addressed by id.** Answers are stored against
 *     `matrix_rows[n]['id']`, generated at save time, so rewording a statement
 *     keeps the answers already collected attached to it.
 *   - **A question with no statements is never required.** It renders as an
 *     empty grid, so a required one would reject every submission with no way
 *     to satisfy it.
 *   - **Answers to statements that no longer exist are dropped, not refused.**
 *     The same thing a checkbox question does with an option since removed.
 *
 * @package LocalForm
 */

namespace LocalForm;

class Matrix {

	/** Choices per statement: one. */
	public const GRID = 'grid';

	/** Choices per statement: any number. */
	public const CHECKBOX_GRID = 'checkbox_grid';

	/** Put the statements in order: each rank used once. */
	public const RANKING = 'ranking';

	/** Share a fixed total out across the statements. */
	public const ALLOCATION = 'allocation';

	/** What a constant-sum question adds up to unless told otherwise. */
	public const DEFAULT_TOTAL = 100;

	/** Largest total a constant-sum question may ask to be shared out. */
	public const MAX_TOTAL = 1000000;

	/** Most statements one question may ask about. */
	public const MAX_ROWS = 20;

	/**
	 * Every field type built on a matrix.
	 *
	 * @return list<string>
	 */
	public static function types(): array {
		return [ Likert::TYPE, self::GRID, self::CHECKBOX_GRID, self::RANKING, self::ALLOCATION ];
	}

	public static function is_matrix( string $type ): bool {
		return in_array( $type, self::types(), true );
	}

	/** Whether a type stores a list of answers per statement rather than one. */
	public static function is_multiple( string $type ): bool {
		return self::CHECKBOX_GRID === $type;
	}

	/**
	 * The total a constant-sum question shares out.
	 */
	public static function total( array $field ): int {
		$total = (int) ( $field['allocation_total'] ?? self::DEFAULT_TOTAL );

		return max( 1, min( self::MAX_TOTAL, $total ) );
	}

	// -- Saving ------------------------------------------------------------

	/**
	 * The matrix half of a saved field definition.
	 *
	 * Called from `Form::sanitize_fields()` for every matrix type, the way
	 * `Quiz::sanitize_field()` is called for every gradable one - so the rules
	 * for what a matrix may be live next to the rules for what it means.
	 *
	 * @param array  $clean Field definition sanitized so far.
	 * @param array  $field Raw (unsanitized) field input.
	 * @param string $type  Field type slug.
	 */
	public static function sanitize_field( array $clean, array $field, string $type ): array {
		$clean['matrix_rows']         = self::sanitize_rows( $field['matrix_rows'] ?? [] );
		$clean['matrix_require_all']  = ! isset( $field['matrix_require_all'] ) || ! empty( $field['matrix_require_all'] );

		if ( Likert::TYPE === $type ) {
			$clean = Likert::sanitize_field( $clean, $field );
		}

		if ( self::ALLOCATION === $type ) {
			$clean['allocation_total'] = self::total( $field );
			$clean['allocation_unit']  = sanitize_text_field( (string) ( $field['allocation_unit'] ?? '' ) );
		}

		// A question with nothing to answer cannot be required: it renders as
		// an empty grid, so a required one would reject every submission with
		// "this is required" and no way to satisfy it. The same goes for a
		// grid whose columns were all deleted - there is nothing to pick.
		// A constant-sum question has no columns by design, so only its
		// statements are checked.
		if ( ! $clean['matrix_rows'] || ( self::ALLOCATION !== $type && ! self::columns( $clean, $type ) ) ) {
			$clean['required'] = false;
		}

		return $clean;
	}

	/**
	 * Statements, from any of the three shapes they arrive in.
	 *
	 * The builder posts two parallel arrays (`[id][]` and `[label][]`, the
	 * shape a repeatable row of inputs naturally has); a stored definition, a
	 * restored backup and the REST/ability endpoints carry a list of
	 * `['id' => ..., 'label' => ...]` maps; and a plain list of strings is
	 * accepted so an assistant building a form does not have to invent ids. A
	 * statement with no wording is dropped - it would render as an unlabelled
	 * row of buttons nobody can answer.
	 *
	 * @param mixed $raw Raw statements input.
	 * @return list<array{id:string,label:string}>
	 */
	public static function sanitize_rows( $raw ): array {
		$raw = (array) $raw;

		// The builder's parallel-array shape, transposed into row records.
		if ( isset( $raw['label'] ) && is_array( $raw['label'] ) ) {
			$ids    = array_values( (array) ( $raw['id'] ?? [] ) );
			$labels = array_values( $raw['label'] );
			$raw    = [];

			foreach ( $labels as $index => $label ) {
				$raw[] = [
					'id'    => (string) ( $ids[ $index ] ?? '' ),
					'label' => $label,
				];
			}
		}

		$rows = [];
		$used = [];

		foreach ( $raw as $row ) {
			$label = is_array( $row ) ? ( $row['label'] ?? '' ) : $row;
			$label = sanitize_text_field( (string) $label );

			if ( '' === trim( $label ) ) {
				continue;
			}

			$id = is_array( $row ) ? sanitize_key( (string) ( $row['id'] ?? '' ) ) : '';

			if ( '' === $id || isset( $used[ $id ] ) ) {
				$id = uniqid( 'row_' );
			}

			$used[ $id ] = true;
			$rows[]      = [
				'id'    => $id,
				'label' => $label,
			];

			if ( count( $rows ) >= self::MAX_ROWS ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * The statements a question asks about.
	 *
	 * @return list<array{id:string,label:string}>
	 */
	public static function rows( array $field ): array {
		return self::sanitize_rows( $field['matrix_rows'] ?? [] );
	}

	/**
	 * Whether a required question wants every statement answered, rather than
	 * any one of them. Mirrors a date range's "require both dates".
	 */
	public static function requires_every_row( array $field ): bool {
		return ! isset( $field['matrix_require_all'] ) || ! empty( $field['matrix_require_all'] );
	}

	/**
	 * The columns a question offers, as `[value, label]` pairs in display
	 * order.
	 *
	 * A Likert's columns are its scale, so their value is the point number and
	 * their wording is resolved from the scale on every read. A grid's columns
	 * are its options, so - like every other choice question in the plugin -
	 * the wording *is* the value.
	 *
	 * @param array       $field Sanitized field definition.
	 * @param string|null $type  Field type, when it is not on $field yet.
	 * @return list<array{value:string,label:string}>
	 */
	public static function columns( array $field, ?string $type = null ): array {
		$type = $type ?? (string) ( $field['type'] ?? '' );

		if ( self::ALLOCATION === $type ) {
			// A constant-sum question is typed into, not chosen from.
			return [];
		}

		if ( self::RANKING === $type ) {
			// The places to put the statements in: as many as there are
			// statements, so a ranking is always a complete ordering.
			$columns = [];

			foreach ( range( 1, max( 1, count( self::rows( $field ) ) ) ) as $place ) {
				$columns[] = [
					'value' => (string) $place,
					'label' => (string) $place,
				];
			}

			return $columns;
		}

		if ( Likert::TYPE === $type ) {
			$columns = [];

			foreach ( Likert::scale_labels( $field ) as $index => $label ) {
				$columns[] = [
					'value' => (string) ( $index + 1 ),
					'label' => $label,
				];
			}

			if ( Likert::allows_na( $field ) ) {
				$columns[] = [
					'value' => Likert::NOT_APPLICABLE,
					'label' => __( 'N/A', 'localform' ),
				];
			}

			return $columns;
		}

		$columns = [];

		foreach ( (array) ( $field['options'] ?? [] ) as $option ) {
			$option = (string) $option;

			if ( '' === trim( $option ) ) {
				continue;
			}

			$columns[] = [
				'value' => $option,
				'label' => $option,
			];
		}

		return $columns;
	}

	// -- Submitting --------------------------------------------------------

	/**
	 * Validate a submitted matrix.
	 *
	 * @param mixed $value Submitted value.
	 * @param array $field Sanitized field definition.
	 * @return array{value:array<string,mixed>, error:string|null}
	 */
	public static function validate_value( $value, array $field ): array {
		$type = (string) ( $field['type'] ?? '' );

		if ( Likert::TYPE === $type ) {
			return Likert::validate_value( $value, $field );
		}

		if ( self::RANKING === $type ) {
			return self::validate_ranking( $value, $field );
		}

		if ( self::ALLOCATION === $type ) {
			return self::validate_allocation( $value, $field );
		}

		$rows     = self::rows( $field );
		$allowed  = array_column( self::columns( $field, $type ), 'value' );
		$multiple = self::is_multiple( $type );
		$value    = is_array( $value ) ? $value : [];
		$clean    = [];

		foreach ( $rows as $row ) {
			$answer = $value[ $row['id'] ] ?? '';

			if ( $multiple ) {
				$picked = array_values(
					array_intersect(
						array_map( 'sanitize_text_field', array_filter( (array) $answer, 'is_scalar' ) ),
						$allowed
					)
				);

				if ( $picked ) {
					$clean[ $row['id'] ] = $picked;
				}

				continue;
			}

			if ( is_array( $answer ) || '' === trim( (string) $answer ) ) {
				continue;
			}

			$answer = sanitize_text_field( (string) $answer );

			// A choice that is not on offer can only come from a hand-built
			// request, so it is refused rather than dropped - exactly what a
			// radio or dropdown question does with one.
			if ( ! in_array( $answer, $allowed, true ) ) {
				return [
					'value' => $clean,
					'error' => __( 'Please choose a valid answer for every statement.', 'localform' ),
				];
			}

			$clean[ $row['id'] ] = $answer;
		}

		if ( ! empty( $field['required'] ) && self::requires_every_row( $field ) && count( $clean ) < count( $rows ) ) {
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

	/**
	 * A ranking: a place per statement, each place used once.
	 *
	 * A half-finished ranking is accepted (the question may not be required),
	 * but a contradictory one never is: two statements in the same place is
	 * not an ordering, and silently keeping one of them would record an answer
	 * nobody gave.
	 *
	 * @return array{value:array<string,int>, error:string|null}
	 */
	private static function validate_ranking( $value, array $field ): array {
		$rows  = self::rows( $field );
		$value = is_array( $value ) ? $value : [];
		$clean = [];
		$taken = [];

		foreach ( $rows as $row ) {
			$answer = $value[ $row['id'] ] ?? '';

			if ( is_array( $answer ) || '' === trim( (string) $answer ) ) {
				continue;
			}

			$place = (int) $answer;

			if ( ! is_numeric( $answer ) || $place < 1 || $place > count( $rows ) ) {
				return [
					'value' => $clean,
					'error' => __( 'Please give each item a place in the order.', 'localform' ),
				];
			}

			if ( isset( $taken[ $place ] ) ) {
				return [
					'value' => $clean,
					'error' => __( 'Each place can only be used once. Give every item a different position.', 'localform' ),
				];
			}

			$taken[ $place ]     = true;
			$clean[ $row['id'] ] = $place;
		}

		if ( ! empty( $field['required'] ) && self::requires_every_row( $field ) && count( $clean ) < count( $rows ) ) {
			return [
				'value' => $clean,
				'error' => __( 'Please put every item in order.', 'localform' ),
			];
		}

		return [
			'value' => $clean,
			'error' => null,
		];
	}

	/**
	 * A constant sum: a number per statement, adding up to the question's total.
	 *
	 * The total is the whole point of the question, so a partly-filled answer
	 * is refused rather than stored: "60 of 100 allocated" is not an answer to
	 * "how would you split this". An untouched question is still blank, and a
	 * question that is not required may be left that way.
	 *
	 * @return array{value:array<string,float>, error:string|null}
	 */
	private static function validate_allocation( $value, array $field ): array {
		$rows  = self::rows( $field );
		$total = self::total( $field );
		$value = is_array( $value ) ? $value : [];
		$clean = [];
		$sum   = 0.0;

		foreach ( $rows as $row ) {
			$answer = $value[ $row['id'] ] ?? '';

			if ( is_array( $answer ) || '' === trim( (string) $answer ) ) {
				continue;
			}

			if ( ! is_numeric( $answer ) ) {
				return [
					'value' => $clean,
					'error' => __( 'Please enter a number for each item.', 'localform' ),
				];
			}

			$amount = (float) $answer;

			if ( $amount < 0 || $amount > $total ) {
				return [
					'value' => $clean,
					'error' => sprintf(
						/* translators: %s: the total being shared out. */
						__( 'Please enter a number between 0 and %s.', 'localform' ),
						$total
					),
				];
			}

			$sum                += $amount;
			$clean[ $row['id'] ] = $amount;
		}

		// Compared with a tolerance rather than by equality: the values arrive
		// as text and may be decimals, and rejecting an answer for a rounding
		// error a thousandth of a point wide would be indefensible.
		if ( $clean && abs( $sum - $total ) > 0.0001 ) {
			return [
				'value' => $clean,
				'error' => sprintf(
					/* translators: 1: the total entered so far, 2: the total asked for. */
					__( 'These add up to %1$s. Please make them add up to %2$s.', 'localform' ),
					round( $sum, 2 ),
					$total
				),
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
	 * @return string The answer, or an empty string when the statement was
	 *                left blank. A checkbox grid joins its answers with commas.
	 */
	public static function answer_label( $value, string $row_id, array $field ): string {
		if ( Likert::TYPE === ( $field['type'] ?? '' ) ) {
			return Likert::answer_label( $value, $row_id, $field );
		}

		$answer = is_array( $value ) ? ( $value[ $row_id ] ?? '' ) : '';

		if ( is_array( $answer ) ) {
			return implode( ', ', array_map( 'strval', $answer ) );
		}

		if ( ! is_scalar( $answer ) || '' === (string) $answer ) {
			return '';
		}

		if ( self::RANKING === ( $field['type'] ?? '' ) ) {
			/* translators: %s: the place an item was put in, e.g. "1". */
			return sprintf( __( '#%s', 'localform' ), (string) (int) $answer );
		}

		if ( self::ALLOCATION === ( $field['type'] ?? '' ) ) {
			$unit = trim( (string) ( $field['allocation_unit'] ?? '' ) );

			return '' === $unit
				? (string) ( 0 + $answer )
				: sprintf( '%s %s', 0 + $answer, $unit );
		}

		return (string) $answer;
	}

	/**
	 * The whole matrix on one line, for a submissions table cell, a
	 * notification email or a printed response.
	 *
	 * Statements are named because the answers alone say nothing: "4, 2, 5" -
	 * or "Yes, No, Yes" - is unreadable away from the question, which is all
	 * the generic array fallback could produce.
	 */
	public static function format_value( $value, array $field ): string {
		$parts = [];

		foreach ( self::rows( $field ) as $row ) {
			$answer = self::answer_label( $value, $row['id'], $field );

			if ( '' === $answer ) {
				continue;
			}

			$parts[] = sprintf(
				/* translators: 1: the statement, 2: the answer chosen for it. */
				__( '%1$s: %2$s', 'localform' ),
				$row['label'],
				$answer
			);
		}

		return implode( '; ', $parts );
	}

	/**
	 * The export columns this question contributes: one per statement, so a
	 * spreadsheet gets one variable per column the way any analysis of a grid
	 * expects.
	 *
	 * @return list<array{key:string,label:string,row:string}>
	 */
	public static function export_columns( array $field ): array {
		$columns = [];

		foreach ( self::rows( $field ) as $row ) {
			$columns[] = [
				'key'   => ( $field['name'] ?? '' ) . '.' . $row['id'],
				'label' => sprintf(
					/* translators: 1: the question's label, 2: one statement from it. */
					__( '%1$s - %2$s', 'localform' ),
					(string) ( $field['label'] ?? ( $field['name'] ?? '' ) ),
					$row['label']
				),
				'row'   => $row['id'],
			];
		}

		return $columns;
	}

	// -- Reporting ---------------------------------------------------------

	/**
	 * Per-statement counts over a set of submitted matrices.
	 *
	 * Reported in the same shape as a Likert's summary - an ordered list of
	 * column labels, and a row per statement whose counts are in that same
	 * order - so one card on the Summary tab and one block of export rows
	 * serve every matrix type. A Likert adds means to it; a grid has none to
	 * add, since its columns are choices rather than a scale.
	 *
	 * @param list<mixed> $values Submitted values (already stripped of blanks).
	 * @param array       $field  Sanitized field definition.
	 * @return array{labels:list<string>,rows:list<array<string,mixed>>,avg?:float|null}
	 */
	public static function summarize( array $values, array $field ): array {
		$type = (string) ( $field['type'] ?? '' );

		if ( Likert::TYPE === $type ) {
			return Likert::summarize( $values, $field );
		}

		if ( self::ALLOCATION === $type ) {
			return self::summarize_numbers( $values, $field );
		}

		$columns = self::columns( $field );
		$labels  = array_column( $columns, 'label' );
		$rows    = [];

		foreach ( self::rows( $field ) as $row ) {
			$counts   = array_fill_keys( array_column( $columns, 'value' ), 0 );
			$answered = 0;

			foreach ( $values as $value ) {
				$answer = is_array( $value ) ? ( $value[ $row['id'] ] ?? '' ) : '';
				$picked = array_filter(
					array_map( 'strval', is_array( $answer ) ? $answer : [ $answer ] ),
					static fn( $one ) => '' !== $one
				);

				if ( ! $picked ) {
					continue;
				}

				++$answered;

				foreach ( $picked as $one ) {
					if ( array_key_exists( $one, $counts ) ) {
						++$counts[ $one ];
					}
				}
			}

			$entry = [
				'id'       => $row['id'],
				'label'    => $row['label'],
				'counts'   => $counts,
				'answered' => $answered,
			];

			// A place is a number, so a ranking has a mean the way a scale
			// does - and it is the number that actually orders the results.
			if ( self::RANKING === $type ) {
				$places = [];

				foreach ( $counts as $place => $count ) {
					$places = array_merge( $places, array_fill( 0, $count, (int) $place ) );
				}

				$entry['avg'] = $places ? (float) ( array_sum( $places ) / count( $places ) ) : null;
			}

			$rows[] = $entry;
		}

		return [
			'labels' => $labels,
			'rows'   => $rows,
		];
	}

	/**
	 * A constant-sum question's report: the mean share each statement was
	 * given. It has no columns, so it has no counts - only the averages, which
	 * is the whole reason to ask the question this way.
	 *
	 * @param list<mixed> $values Submitted values.
	 * @param array       $field  Sanitized field definition.
	 * @return array{labels:list<string>,rows:list<array<string,mixed>>}
	 */
	private static function summarize_numbers( array $values, array $field ): array {
		$rows = [];

		foreach ( self::rows( $field ) as $row ) {
			$amounts = [];

			foreach ( $values as $value ) {
				$answer = is_array( $value ) ? ( $value[ $row['id'] ] ?? '' ) : '';

				if ( is_numeric( $answer ) ) {
					$amounts[] = (float) $answer;
				}
			}

			$rows[] = [
				'id'       => $row['id'],
				'label'    => $row['label'],
				'counts'   => [],
				'answered' => count( $amounts ),
				'avg'      => $amounts ? (float) ( array_sum( $amounts ) / count( $amounts ) ) : null,
			];
		}

		return [
			'labels' => [],
			'rows'   => $rows,
		];
	}
}
