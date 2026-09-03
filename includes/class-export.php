<?php
/**
 * Submission exports.
 *
 * One place builds the header row and the data rows; the format writers
 * (XLSX_Export, CSV_Export) only decide how to serialize them. Anything
 * teaching LocalForm a new export format should add a writer and register it
 * on `localform_export_formats` rather than rebuild the rows.
 *
 * @package LocalForm
 */

namespace LocalForm;

class Export {

	/**
	 * Rows loaded per query while streaming a form's submissions.
	 */
	private const BATCH_SIZE = 500;

	/**
	 * The formats the Responses screen offers, as slug => label.
	 *
	 * @param object|null $form The form being exported, when one is known. An
	 *                          add-on uses it to offer a format only where it
	 *                          means something - Pro's attendance list needs a
	 *                          form with event dates on it.
	 * @return array<string, string>
	 */
	public static function formats( ?object $form = null ): array {
		$formats = [
			'xlsx'          => __( 'Excel (.xlsx)', 'localform' ),
			'xlsx-summary'  => __( 'Excel, with a summary sheet (.xlsx)', 'localform' ),
			'csv'           => __( 'CSV, comma separated', 'localform' ),
			'csv-semicolon' => __( 'CSV, semicolon separated (Excel NL/BE/DE)', 'localform' ),
		];

		/**
		 * Filters the export formats offered on the Responses screen.
		 *
		 * A format added here must also answer `localform_export_download`
		 * with the same slug, or choosing it does nothing.
		 *
		 * @since 2.5.0
		 *
		 * @param array<string, string> $formats Human-readable labels, keyed by slug.
		 * @param object|null           $form    The form being exported, or null.
		 */
		return (array) apply_filters( 'localform_export_formats', $formats, $form );
	}

	/**
	 * Whether a slug names a format that can be written for this form.
	 *
	 * @param string      $format Slug to check.
	 * @param object|null $form   The form being exported, when one is known.
	 */
	public static function is_valid_format( string $format, ?object $form = null ): bool {
		return array_key_exists( $format, self::formats( $form ) );
	}

	/**
	 * The form's fields that hold a submitted value.
	 *
	 * Text blocks and the like are static content, not answers - they get no
	 * column.
	 *
	 * @param object $form The form record.
	 * @return array Field definitions, in form order.
	 */
	public static function data_fields( object $form ): array {
		return array_filter(
			$form->fields,
			fn( $field ) => ! in_array( $field['type'], Form::static_field_types(), true )
		);
	}

	/**
	 * The export's header row.
	 *
	 * @param object $form The form record.
	 * @return string[] Column headers.
	 */
	/**
	 * Whether this export carries a "Submitted by" column.
	 *
	 * headers() and row() must agree on this for every row of one file, so
	 * rows() settles it once and hands the answer down - like data_fields(),
	 * and for the same reason: a streamed export would otherwise ask the
	 * database again for every response it writes.
	 *
	 * @param object $form The form record.
	 */
	public static function includes_submitter( object $form ): bool {
		return Submission::has_attributed_responses( (int) $form->id );
	}

	public static function headers( object $form ): array {
		$headers = [ __( 'Submission ID', 'localform' ), __( 'Date', 'localform' ) ];

		if ( self::includes_submitter( $form ) ) {
			$headers[] = __( 'Submitted by', 'localform' );
		}

		foreach ( self::data_fields( $form ) as $field ) {
			foreach ( self::field_columns( $field ) as $column ) {
				$headers[] = $column['label'];
			}
		}

		/**
		 * Filters the column headers of a submissions export.
		 *
		 * Must stay in sync with `localform_export_row` - both receive the
		 * same $form so an add-on can append matching columns to each.
		 *
		 * @since 0.6.0
		 *
		 * @param string[] $headers Column headers.
		 * @param object   $form    The form record.
		 */
		return (array) apply_filters( 'localform_export_headers', $headers, $form );
	}

	/**
	 * One submission as a row of cells, aligned with headers().
	 *
	 * @param object     $submission  The submission record (data already decoded).
	 * @param object     $form        The form record.
	 * @param array|null $data_fields Pre-computed data_fields(), to save
	 *                                recomputing it per row while streaming.
	 * @param bool|null  $with_submitter Pre-computed includes_submitter(), for
	 *                                the same reason. Must match what
	 *                                headers() decided for this form.
	 * @return array Cell values.
	 */
	public static function row( object $submission, object $form, ?array $data_fields = null, ?bool $with_submitter = null ): array {
		$data_fields    = $data_fields ?? self::data_fields( $form );
		$with_submitter = $with_submitter ?? self::includes_submitter( $form );

		$row = [
			$submission->id,
			mysql2date( 'Y-m-d H:i:s', $submission->created_at ),
		];

		if ( $with_submitter ) {
			$row[] = Submission::submitter_name( $submission );
		}

		foreach ( $data_fields as $field ) {
			$value = $submission->data[ $field['name'] ] ?? '';

			foreach ( self::field_columns( $field ) as $column ) {
				$display = self::column_value( $value, $column, $field, $submission );
				// Export cells are plain text - undo the HTML-escaping/markup
				// format_field_value() applies for the (HTML) submissions table.
				$row[] = html_entity_decode( wp_strip_all_tags( $display ), ENT_QUOTES );
			}
		}

		/**
		 * Filters a single row of a submissions export.
		 *
		 * @since 0.6.0
		 *
		 * @param array  $row        Cell values, aligned with `localform_export_headers`.
		 * @param object $submission The submission record (data already decoded).
		 * @param object $form       The form record.
		 */
		return (array) apply_filters( 'localform_export_row', $row, $submission, $form );
	}

	/**
	 * Every matching submission as an export row, loaded a batch at a time.
	 *
	 * @param object $form The form record.
	 * @param array  $args Submission filters: date_from, date_to, search.
	 * @return \Generator<array> Cell rows.
	 */
	public static function rows( object $form, array $args = [] ): \Generator {
		$data_fields    = self::data_fields( $form );
		$with_submitter = self::includes_submitter( $form );

		foreach ( Submission::stream_by_form( (int) $form->id, $args, self::BATCH_SIZE ) as $submission ) {
			yield self::row( $submission, $form, $data_fields, $with_submitter );
		}
	}

	/**
	 * The columns one question contributes to an export.
	 *
	 * Almost every question is one column, so that is the default. A question
	 * that holds several answers at once - a Likert grid asks the same thing
	 * about several statements - spreads across one column per answer instead,
	 * because a single cell reading "4; 2; 5" is not something anybody can
	 * sort, filter or average, and one variable per column is the shape every
	 * spreadsheet and stats package expects.
	 *
	 * headers() and row() both walk this, so the two cannot drift out of
	 * alignment: a column added here appears in the header row and in every
	 * data row, or in neither.
	 *
	 * @since 2.9.0
	 *
	 * @param array $field Sanitized field definition.
	 * @return list<array{key:string,label:string,row?:string}>
	 */
	public static function field_columns( array $field ): array {
		$columns = Matrix::is_matrix( (string) ( $field['type'] ?? '' ) )
			? Matrix::export_columns( $field )
			: [
				[
					'key'   => (string) ( $field['name'] ?? '' ),
					'label' => (string) ( $field['label'] ?? ( $field['name'] ?? '' ) ),
				],
			];

		/**
		 * Filters the export columns one field contributes.
		 *
		 * Each column is `['key' => string, 'label' => string]`, plus whatever
		 * else the field type needs to fill it in. An add-on returning more
		 * than one column must also handle `localform_export_column_value`,
		 * or its extra columns come out empty.
		 *
		 * @since 2.9.0
		 *
		 * @param array $columns Column definitions.
		 * @param array $field   Sanitized field definition.
		 */
		return (array) apply_filters( 'localform_export_field_columns', $columns, $field );
	}

	/**
	 * One cell: what this field's stored value reads as in one of its columns.
	 *
	 * A single-column field is just its formatted value, so nothing changes
	 * for any type that was here before the seam existed.
	 *
	 * @param mixed  $value      Raw stored value for the whole field.
	 * @param array  $column     Column definition from field_columns().
	 * @param array  $field      Sanitized field definition.
	 * @param object $submission The submission record (data already decoded).
	 * @return string HTML-safe string, as format_field_value() returns.
	 */
	public static function column_value( $value, array $column, array $field, object $submission ): string {
		$display = null;

		if ( Matrix::is_matrix( (string) ( $field['type'] ?? '' ) ) && isset( $column['row'] ) ) {
			$display = esc_html( Matrix::answer_label( $value, (string) $column['row'], $field ) );
		}

		/**
		 * Filters one export cell of a multi-column field.
		 *
		 * Return a string to fill the cell; null falls through to the whole
		 * field's formatted value. See format_field_value() for the escaping
		 * contract - an export strips markup back to plain text either way.
		 *
		 * @since 2.9.0
		 *
		 * @param string|null $display    Cell text, or null for the default.
		 * @param mixed       $value      Raw stored value for the whole field.
		 * @param array       $column     Column definition from field_columns().
		 * @param array       $field      Sanitized field definition.
		 * @param object      $submission The submission record.
		 */
		$display = apply_filters( 'localform_export_column_value', $display, $value, $column, $field, $submission );

		return is_string( $display ) ? $display : self::format_field_value( $value, $field, $submission );
	}

	/**
	 * Formats a submitted value for display in the submissions table and in
	 * exports. Default output is the value's plain text, HTML-escaped - safe
	 * to echo directly. An add-on may return safe HTML instead (e.g. a
	 * download link for a file upload field); the table cell echoes it as-is,
	 * while an export cell has any markup stripped back to plain text
	 * automatically, so one callback serves both call sites.
	 *
	 * @param mixed  $value      Raw stored value for this field/submission.
	 * @param array  $field      Sanitized field definition.
	 * @param object $submission The submission record (data already decoded).
	 * @return string HTML-safe string (plain text, or simple markup).
	 */
	public static function format_field_value( $value, array $field, object $submission ): string {
		// A matrix names its statements: the answers alone ("4, 2, 5") are
		// unreadable away from the question, which is all the generic array
		// fallback below could produce.
		$display = Matrix::is_matrix( (string) ( $field['type'] ?? '' ) )
			? esc_html( Matrix::format_value( $value, $field ) )
			: esc_html( is_array( $value ) ? implode( ', ', $value ) : (string) $value );

		/**
		 * Filters a submitted value formatted for display. See
		 * format_field_value() docblock for the escaping contract.
		 *
		 * @since 0.7.0
		 *
		 * @param string $display    Escaped display value (default: plain text).
		 * @param mixed  $value      Raw stored value for this field/submission.
		 * @param array  $field      Sanitized field definition.
		 * @param object $submission The submission record (data already decoded).
		 */
		return (string) apply_filters( 'localform_format_field_value', $display, $value, $field, $submission );
	}

	/**
	 * The download's filename, without extension. Any active filter is named
	 * in it, so two exports of the same form don't land on top of each other
	 * in a downloads folder.
	 *
	 * @param object $form The form record.
	 * @param array  $args Submission filters.
	 */
	public static function filename( object $form, array $args = [] ): string {
		$parts = [ $form->title ];

		$from = Submission::sanitize_filter_date( (string) ( $args['date_from'] ?? '' ) );
		$to   = Submission::sanitize_filter_date( (string) ( $args['date_to'] ?? '' ) );

		if ( '' !== $from || '' !== $to ) {
			$parts[] = ( '' !== $from ? $from : 'start' ) . '_' . ( '' !== $to ? $to : 'now' );
		} else {
			$parts[] = gmdate( 'Y-m-d' );
		}

		if ( '' !== trim( (string) ( $args['search'] ?? '' ) ) ) {
			$parts[] = 'filtered';
		}

		return sanitize_file_name( implode( '-', $parts ) );
	}

	/**
	 * Writes a form's submissions to the browser in the chosen format and
	 * exits. Never returns.
	 *
	 * @param object $form   The form record.
	 * @param string $format A slug from formats().
	 * @param array  $args   Submission filters: date_from, date_to, search.
	 */
	public static function download( object $form, string $format, array $args = [] ): void {
		$headers  = self::headers( $form );
		$rows     = self::rows( $form, $args );
		$filename = self::filename( $form, $args );

		/**
		 * Fires before a submissions export is written, so an add-on can
		 * serve a format of its own. A callback that writes output must
		 * exit; returning lets the built-in formats run.
		 *
		 * @since 2.5.0
		 *
		 * @param string     $format   Format slug the admin chose.
		 * @param object     $form     The form record.
		 * @param string[]   $headers  Column headers.
		 * @param \Generator $rows     Export rows. A Generator - walk it once,
		 *                             and only if you intend to serve this format.
		 * @param string     $filename Filename without extension.
		 * @param array      $args     The submission filters this export covers.
		 */
		do_action( 'localform_export_download', $format, $form, $headers, $rows, $filename, $args );

		switch ( $format ) {
			case 'csv':
				CSV_Export::download( $filename, $headers, $rows, ',' );
				break;

			case 'csv-semicolon':
				CSV_Export::download( $filename, $headers, $rows, ';' );
				break;

			case 'xlsx-summary':
				XLSX_Export::download_sheets(
					$filename,
					[
						[
							'name'    => __( 'Summary', 'localform' ),
							'headers' => [],
							'rows'    => self::summary_rows( $form, $args ),
						],
						[
							'name'    => __( 'Responses', 'localform' ),
							'headers' => $headers,
							'rows'    => $rows,
						],
					]
				);
				break;

			case 'xlsx':
			default:
				XLSX_Export::download( $filename, $headers, $rows );
				break;
		}
	}

	/**
	 * The per-question aggregates as spreadsheet rows: the same numbers the
	 * Responses screen's Summary tab shows, in a shape that can be pivoted or
	 * pasted into a report.
	 *
	 * Aggregating means holding the answers in memory, so unlike the rows
	 * sheet this one has a ceiling - `Response_Summary::MAX_SUBMISSIONS`. When
	 * it bites, the sheet says so instead of presenting a partial count as the
	 * whole.
	 *
	 * @param object $form The form record.
	 * @param array  $args Submission filters: date_from, date_to, search.
	 * @return array Row arrays.
	 */
	public static function summary_rows( object $form, array $args = [] ): array {
		$submissions = Response_Summary::read_for_summary( (int) $form->id, $args );
		$summary     = Response_Summary::summarize_submissions( $form, $submissions );

		$rows = [
			[ __( 'Form', 'localform' ), $form->title ],
			[ __( 'Responses', 'localform' ), $summary['total'] ],
			[ __( 'Exported', 'localform' ), gmdate( 'Y-m-d H:i' ) ],
		];

		$described = self::describe_filters( $args );
		if ( '' !== $described ) {
			$rows[] = [ __( 'Filtered', 'localform' ), $described ];
		}

		if ( ! empty( $summary['capped'] ) ) {
			$rows[] = [
				__( 'Note', 'localform' ),
				sprintf(
					/* translators: %s: number of responses. */
					__( 'Summarized from the newest %s responses. The Responses sheet holds every one of them.', 'localform' ),
					number_format_i18n( Response_Summary::MAX_SUBMISSIONS )
				),
			];
		}

		if ( ! empty( $summary['quiz'] ) ) {
			foreach ( self::summary_quiz_rows( $summary['quiz'] ) as $row ) {
				$rows[] = $row;
			}
		}

		$rows[] = [];
		$rows[] = [
			__( 'Question', 'localform' ),
			__( 'Answer', 'localform' ),
			__( 'Count', 'localform' ),
			__( 'Share of answers', 'localform' ),
		];

		foreach ( $summary['fields'] as $field ) {
			foreach ( self::summary_field_rows( $field ) as $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * A quiz's results as summary rows: how the group did, then how each
	 * marked question fared.
	 *
	 * Percentages go out as numbers, not as "80%" strings - this sheet is
	 * where someone charts a pass rate over four intakes, and a string will
	 * not average.
	 *
	 * @param array $quiz A result from `Quiz::summarize()`.
	 * @return array Row arrays.
	 */
	private static function summary_quiz_rows( array $quiz ): array {
		$graded = (int) $quiz['graded'];

		$rows = [
			[],
			[ __( 'Quiz', 'localform' ), '', '', '' ],
			[ __( 'Graded responses', 'localform' ), $graded, '', '' ],
			[ __( 'Average score', 'localform' ), $quiz['average'], '', '' ],
			[ __( 'Lowest score', 'localform' ), $quiz['lowest'], '', '' ],
			[ __( 'Highest score', 'localform' ), $quiz['highest'], '', '' ],
		];

		if ( (int) $quiz['pass_mark'] > 0 ) {
			$rows[] = [ __( 'Pass mark', 'localform' ), (int) $quiz['pass_mark'], '', '' ];
			$rows[] = [ __( 'Passed', 'localform' ), (int) $quiz['passed'], '', '' ];
			$rows[] = [ __( 'Not passed', 'localform' ), (int) $quiz['failed'], '', '' ];
		}

		if ( ! empty( $quiz['questions'] ) ) {
			$rows[] = [];
			$rows[] = [
				__( 'Marked question', 'localform' ),
				__( 'Correct', 'localform' ),
				__( 'Graded', 'localform' ),
				__( 'Share correct', 'localform' ),
			];

			foreach ( $quiz['questions'] as $question ) {
				$rows[] = [
					(string) $question['label'],
					(int) $question['correct'],
					$graded,
					$graded > 0 ? round( 100 * $question['correct'] / $graded ) : 0,
				];
			}
		}

		return $rows;
	}

	/**
	 * One question's block of summary rows.
	 *
	 * @param array $field A `Response_Summary` field entry.
	 * @return array Row arrays.
	 */
	private static function summary_field_rows( array $field ): array {
		$label    = (string) ( $field['label'] ?? '' );
		$answered = (int) ( $field['answered'] ?? 0 );
		$rows     = [];

		$share = static function ( int $count ) use ( $answered ): string {
			// Share of the people who answered this question, matching the
			// percentages on the Summary tab rather than a second definition.
			return $answered > 0 ? round( 100 * $count / $answered ) . '%' : '';
		};

		switch ( $field['kind'] ?? 'text' ) {
			case 'choice':
				foreach ( (array) ( $field['counts'] ?? [] ) as $option => $count ) {
					$rows[] = [ $label, (string) $option, (int) $count, $share( (int) $count ) ];
				}
				break;

			case 'number':
				if ( isset( $field['min'] ) ) {
					$rows[] = [ $label, __( 'Lowest', 'localform' ), $field['min'], '' ];
					$rows[] = [ $label, __( 'Average', 'localform' ), round( (float) $field['avg'], 2 ), '' ];
					$rows[] = [ $label, __( 'Highest', 'localform' ), $field['max'], '' ];
				}
				break;

			case 'nps':
				// The score is the headline; the spread of answers behind it is
				// worth the same rows a rating gets, so both are written out.
				if ( isset( $field['score'] ) ) {
					$rows[] = [ $label, __( 'Net Promoter Score', 'localform' ), (int) $field['score'], '' ];
					$rows[] = [ $label, __( 'Promoters (9-10)', 'localform' ), (int) $field['promoters'], $share( (int) $field['promoters'] ) ];
					$rows[] = [ $label, __( 'Passives (7-8)', 'localform' ), (int) $field['passives'], $share( (int) $field['passives'] ) ];
					$rows[] = [ $label, __( 'Detractors (0-6)', 'localform' ), (int) $field['detractors'], $share( (int) $field['detractors'] ) ];
				}
				foreach ( (array) ( $field['counts'] ?? [] ) as $score => $count ) {
					$rows[] = [ $label, (string) $score, (int) $count, $share( (int) $count ) ];
				}
				break;

			case 'rating':
				if ( isset( $field['avg'] ) ) {
					$rows[] = [ $label, __( 'Average rating', 'localform' ), round( (float) $field['avg'], 2 ), '' ];
					foreach ( (array) ( $field['counts'] ?? [] ) as $rating => $count ) {
						$rows[] = [ $label, (string) $rating, (int) $count, $share( (int) $count ) ];
					}
				}
				break;

			case 'date':
				foreach ( (array) ( $field['counts'] ?? [] ) as $day => $count ) {
					$rows[] = [ $label, (string) $day, (int) $count, $share( (int) $count ) ];
				}
				break;

			case 'matrix':
				// Counts come back in the same order as the column labels, for
				// every matrix type, so the two are zipped by position rather
				// than by key - a Likert counts by point number and a grid by
				// the option's own wording.
				$labels = array_values( (array) ( $field['labels'] ?? [] ) );

				foreach ( (array) ( $field['rows'] ?? [] ) as $statement ) {
					$heading  = $label . ' - ' . (string) ( $statement['label'] ?? '' );
					$answered = (int) ( $statement['answered'] ?? 0 );
					// Shares are of the people who answered *this statement*,
					// not the question: a grid where half the statements were
					// skipped would otherwise report percentages that do not
					// add up to anything.
					$row_share = static fn( int $count ): string => $answered > 0 ? round( 100 * $count / $answered ) . '%' : '';

					if ( isset( $statement['avg'] ) ) {
						$rows[] = [ $heading, __( 'Average', 'localform' ), round( (float) $statement['avg'], 2 ), '' ];
					}

					foreach ( array_values( (array) ( $statement['counts'] ?? [] ) ) as $index => $count ) {
						$rows[] = [ $heading, (string) ( $labels[ $index ] ?? $index + 1 ), (int) $count, $row_share( (int) $count ) ];
					}

					if ( ! empty( $statement['na'] ) ) {
						$rows[] = [ $heading, __( 'N/A', 'localform' ), (int) $statement['na'], $row_share( (int) $statement['na'] ) ];
					}
				}
				break;

			default:
				foreach ( (array) ( $field['samples'] ?? [] ) as $sample ) {
					$rows[] = [ $label, (string) $sample, '', '' ];
				}
				break;
		}

		if ( empty( $rows ) ) {
			$rows[] = [ $label, __( 'No answers', 'localform' ), 0, '' ];
		}

		return $rows;
	}

	/**
	 * The active filters in words, for a summary sheet or a notification.
	 *
	 * @param array $args Submission filters.
	 */
	public static function describe_filters( array $args ): string {
		$parts = [];

		$from = Submission::sanitize_filter_date( (string) ( $args['date_from'] ?? '' ) );
		$to   = Submission::sanitize_filter_date( (string) ( $args['date_to'] ?? '' ) );

		if ( '' !== $from && '' !== $to ) {
			/* translators: 1: start date, 2: end date. */
			$parts[] = sprintf( __( 'from %1$s until %2$s', 'localform' ), $from, $to );
		} elseif ( '' !== $from ) {
			/* translators: %s: start date. */
			$parts[] = sprintf( __( 'from %s onwards', 'localform' ), $from );
		} elseif ( '' !== $to ) {
			/* translators: %s: end date. */
			$parts[] = sprintf( __( 'up to %s', 'localform' ), $to );
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			/* translators: %s: search term. */
			$parts[] = sprintf( __( 'matching "%s"', 'localform' ), $search );
		}

		return implode( ', ', $parts );
	}

	/**
	 * The file extension a format writes.
	 *
	 * @param string $format A slug from formats().
	 */
	public static function extension( string $format ): string {
		return str_starts_with( $format, 'csv' ) ? 'csv' : 'xlsx';
	}

	/**
	 * The same export `download()` sends, returned instead of streamed.
	 *
	 * For the callers that need the bytes in hand rather than on their way to
	 * a browser: WP-CLI writing a file, and a scheduled export attaching one
	 * to an email. Buffers the whole export, so `download()` stays the way to
	 * serve one to a person.
	 *
	 * @param object $form   The form record.
	 * @param string $format A slug from formats().
	 * @param array  $args   Submission filters: date_from, date_to, search.
	 */
	public static function to_string( object $form, string $format, array $args = [] ): string {
		$headers = self::headers( $form );
		$rows    = self::rows( $form, $args );

		/**
		 * Filters an export rendered to a string, so a format registered on
		 * `localform_export_formats` also works where nothing is being sent to
		 * a browser - WP-CLI writing a file, or an export emailed on a
		 * schedule. Return a string to serve the format; leave it null and the
		 * built-in writers run.
		 *
		 * The counterpart of `localform_export_download`, and an add-on
		 * offering a format should answer both.
		 *
		 * @since 2.5.0
		 *
		 * @param string|null $contents The rendered export, null by default.
		 * @param string      $format   Format slug requested.
		 * @param object      $form     The form record.
		 * @param string[]    $headers  Column headers.
		 * @param \Generator   $rows     Export rows; walk it once.
		 * @param array       $args     The submission filters this export covers.
		 */
		$custom = apply_filters( 'localform_export_string', null, $format, $form, $headers, $rows, $args );

		if ( is_string( $custom ) ) {
			return $custom;
		}

		switch ( $format ) {
			case 'csv':
				return CSV_Export::generate( $headers, $rows, ',' );

			case 'csv-semicolon':
				return CSV_Export::generate( $headers, $rows, ';' );

			case 'xlsx-summary':
				return XLSX_Export::generate_sheets(
					[
						[
							'name'    => __( 'Summary', 'localform' ),
							'headers' => [],
							'rows'    => self::summary_rows( $form, $args ),
						],
						[
							'name'    => __( 'Responses', 'localform' ),
							'headers' => $headers,
							'rows'    => $rows,
						],
					]
				);

			case 'xlsx':
			default:
				return XLSX_Export::generate( $headers, $rows );
		}
	}

	/**
	 * Defuses a cell a spreadsheet would otherwise run as a formula.
	 *
	 * A submitted answer starting `=`, `+`, `-` or `@` is executed on open by
	 * Excel and by LibreOffice; the leading control characters are how that
	 * gets smuggled past a naive check. A leading apostrophe makes the cell
	 * literal text, and is not itself displayed.
	 */
	public static function neutralize_formula( string $value ): string {
		if ( '' === $value ) {
			return $value;
		}

		$first = $value[0];

		if ( in_array( $first, [ '=', '+', '-', '@' ], true ) || "\t" === $first || "\r" === $first ) {
			return "'" . $value;
		}

		return $value;
	}
}
