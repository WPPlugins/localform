<?php
/**
 * Quiz mode: an answer key on a form, and the grading that follows from it.
 *
 * A quiz is an ordinary LocalForm form with three extra things: an answer key
 * per question, a points value per question, and a pass mark on the form. The
 * questions, the page, the responses, the export and the emails are the same
 * ones every other form uses - nothing here is a second kind of form.
 *
 * Scores are computed, never stored. A submission holds the answers and
 * nothing else; the score is worked out from the answers and the form's
 * current answer key each time it is read. That has three consequences worth
 * knowing before changing any of it:
 *
 *   - correcting a wrong answer key re-grades every response already
 *     collected, which is what an administrator who spots a mistake wants;
 *   - switching quiz mode on grades the responses a form collected before it
 *     was a quiz, so a survey can become a quiz retroactively;
 *   - a score is only ever as old as the key, so nothing has to be migrated,
 *     backed up or purged on its own.
 *
 * The answer key never reaches the browser before a submission. It lives in
 * the form's field definitions, which only the admin screens and the
 * authenticated REST/ability endpoints read - `Frontend::render_field()`
 * prints labels, options and validation attributes, and none of the `quiz_*`
 * keys.
 *
 * @package LocalForm
 */

namespace LocalForm;

class Quiz {

	/**
	 * Question types that can carry an answer key.
	 *
	 * Deliberately short. A type is here when "right" and "wrong" are
	 * properties of the answer itself: one of a fixed set of choices, or a
	 * value that either matches what was asked for or does not. A date, a
	 * rating or a phone number can be validated but not marked, and pretending
	 * otherwise would produce a score nobody could defend.
	 *
	 * @var list<string>
	 */
	public const GRADABLE_TYPES = [ 'radio', 'dropdown', 'checkbox', 'text', 'number' ];

	/**
	 * Defaults for a form's quiz settings, and the whole vocabulary of them.
	 *
	 * @var array<string, mixed>
	 */
	private const SETTING_DEFAULTS = [
		'enabled'      => false,
		'pass_mark'    => 0,
		'show_score'   => true,
		'show_answers' => true,
		'email_score'  => true,
	];

	public static function init(): void {
		// The score is a column of the responses table and of every export,
		// through the same extension points an add-on would use.
		add_filter( 'localform_submission_columns', [ self::class, 'submission_columns' ], 10, 2 );
		add_filter( 'localform_submission_column', [ self::class, 'submission_column' ], 10, 4 );
		add_filter( 'localform_export_headers', [ self::class, 'export_headers' ], 10, 2 );
		add_filter( 'localform_export_row', [ self::class, 'export_row' ], 10, 3 );

		// What the respondent, the webhook and the confirmation email are told.
		add_filter( 'localform_submission_response', [ self::class, 'submission_response' ], 10, 4 );
		add_filter( 'localform_webhook_payload', [ self::class, 'webhook_payload' ], 10, 3 );
		add_filter( 'localform_confirmation_email', [ self::class, 'confirmation_email' ], 10, 3 );

		add_action( 'localform_print_submission_after', [ self::class, 'print_result' ], 10, 2 );
	}

	/*
	 * -------------------------------------------------------------------
	 * Settings and field configuration
	 * -------------------------------------------------------------------
	 */

	/**
	 * A form's quiz settings, filled in and reduced to the known vocabulary.
	 *
	 * @param object|null $form The form record, or null for a form being created.
	 * @return array{enabled:bool,pass_mark:int,show_score:bool,show_answers:bool,email_score:bool}
	 */
	public static function settings( ?object $form ): array {
		return self::sanitize_settings( (array) ( $form->quiz ?? [] ) );
	}

	/**
	 * Reduce raw quiz settings - from the builder, a backup, or an ability
	 * call - to the closed vocabulary above.
	 *
	 * Accepts the JSON string the column holds as well as the decoded array,
	 * so a backup written before the row was hydrated restores the same way a
	 * builder save does.
	 *
	 * A key that is present is taken at its word. A key that is absent means
	 * one of two things, and the builder's `configured` marker is what tells
	 * them apart:
	 *
	 *   - with the marker, the settings came from the builder, where an
	 *     unticked switch posts nothing at all - so an absent key is a switch
	 *     someone turned off, and is stored as false;
	 *   - without it, the settings are partial by nature - a starter template
	 *     that only says it is a quiz, or a save-form ability call that named
	 *     `enabled` and a pass mark - and an absent key takes its default.
	 *
	 * That second case is the one worth getting right: a caller who asks for
	 * a quiz and says nothing about showing the score means a quiz that shows
	 * the score, not one that grades in silence.
	 *
	 * @param mixed $settings Raw settings.
	 * @return array{enabled:bool,pass_mark:int,show_score:bool,show_answers:bool,email_score:bool}
	 */
	public static function sanitize_settings( $settings ): array {
		if ( is_string( $settings ) ) {
			$settings = json_decode( $settings, true );
		}
		$settings = (array) $settings;

		$from_builder = ! empty( $settings['configured'] );

		$flag = static function ( string $key ) use ( $settings, $from_builder ): bool {
			if ( array_key_exists( $key, $settings ) ) {
				return ! empty( $settings[ $key ] );
			}

			return $from_builder ? false : (bool) self::SETTING_DEFAULTS[ $key ];
		};

		return [
			'enabled'      => $flag( 'enabled' ),
			// 0 means "no pass mark": a score is reported, nothing passes or fails.
			'pass_mark'    => max( 0, min( 100, (int) ( $settings['pass_mark'] ?? self::SETTING_DEFAULTS['pass_mark'] ) ) ),
			'show_score'   => $flag( 'show_score' ),
			'show_answers' => $flag( 'show_answers' ),
			'email_score'  => $flag( 'email_score' ),
		];
	}

	/**
	 * The defaults a form that has never been saved as a quiz starts from.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		return self::SETTING_DEFAULTS;
	}

	public static function is_enabled( ?object $form ): bool {
		$settings = self::settings( $form );

		return ! empty( $settings['enabled'] );
	}

	/**
	 * Whether a question type can carry an answer key at all.
	 */
	public static function is_gradable_type( string $type ): bool {
		/**
		 * Filters the question types that can be given an answer key.
		 *
		 * A type added here must produce a submitted value that
		 * `Quiz::is_correct()` can compare against a list of strings - a
		 * single string, or an array of them. Anything else always marks
		 * wrong.
		 *
		 * @since 2.6.0
		 *
		 * @param list<string> $types Gradable field type slugs.
		 */
		$types = (array) apply_filters( 'localform_quiz_gradable_types', self::GRADABLE_TYPES );

		return in_array( $type, $types, true );
	}

	/**
	 * Whether this field is actually marked: a gradable type that was given
	 * an answer key. A gradable question left without one is asked but not
	 * scored, which is how a quiz carries a name or an email field.
	 *
	 * @param array $field Sanitized field definition.
	 */
	public static function is_graded_field( array $field ): bool {
		return self::is_gradable_type( (string) ( $field['type'] ?? '' ) )
			&& ! empty( $field['quiz_answers'] );
	}

	/**
	 * Normalize the `quiz_*` keys of one field definition.
	 *
	 * Called from `Form::sanitize_fields()`, so it sees input from every
	 * writer, and each of them names the answer key differently:
	 *
	 *   - the builder posts `quiz_correct` - the indices of the ticked
	 *     options - because an option's text can be edited in the same save
	 *     that ticks it, and an index survives that where a copy of the text
	 *     would not;
	 *   - the builder posts `quiz_answers_text` for the free-text types, one
	 *     accepted answer per line;
	 *   - a stored field, a duplicated form, a restored backup and the
	 *     save-form ability all carry `quiz_answers` already: the resolved
	 *     list of strings.
	 *
	 * Whichever arrives, what is stored is the list of strings, so grading
	 * never has to look an index back up against options that may since have
	 * been reordered.
	 *
	 * @param array  $clean Field definition sanitized by core so far.
	 * @param array  $raw   The unsanitized field as it arrived.
	 * @param string $type  Sanitized field type slug.
	 * @return array The field definition, with its quiz keys settled.
	 */
	public static function sanitize_field( array $clean, array $raw, string $type ): array {
		if ( ! self::is_gradable_type( $type ) ) {
			return $clean;
		}

		$answers = [];

		if ( isset( $raw['quiz_correct'] ) ) {
			// Builder, choice types: indices into the options of this save.
			$options = array_values( (array) ( $clean['options'] ?? [] ) );
			foreach ( (array) $raw['quiz_correct'] as $index ) {
				if ( is_numeric( $index ) && isset( $options[ (int) $index ] ) ) {
					$answers[] = (string) $options[ (int) $index ];
				}
			}
		} elseif ( isset( $raw['quiz_answers_text'] ) ) {
			// Builder, free-text types: one accepted answer per line.
			$lines = preg_split( '/\r\n|\r|\n/', (string) $raw['quiz_answers_text'] ) ?: [];
			foreach ( $lines as $line ) {
				$answers[] = sanitize_text_field( $line );
			}
		} elseif ( isset( $raw['quiz_answers'] ) ) {
			// Already-resolved list: stored field, backup, duplicate, ability.
			foreach ( (array) $raw['quiz_answers'] as $answer ) {
				$answers[] = sanitize_text_field( is_scalar( $answer ) ? (string) $answer : '' );
			}
		}

		$answers = array_values( array_unique( array_filter( $answers, static fn( $answer ) => '' !== trim( $answer ) ) ) );

		// A choice question can only be answered with one of its own options,
		// so a key naming something else can never be met - drop it rather
		// than store a question nobody can get right. Answers are matched
		// case-insensitively, so the option's own spelling is what is kept.
		if ( in_array( $type, [ 'radio', 'dropdown', 'checkbox' ], true ) ) {
			$options = array_values( (array) ( $clean['options'] ?? [] ) );
			$lookup  = [];
			foreach ( $options as $option ) {
				$lookup[ self::normalize( (string) $option ) ] = (string) $option;
			}

			$matched = [];
			foreach ( $answers as $answer ) {
				$key = self::normalize( $answer );
				if ( isset( $lookup[ $key ] ) ) {
					$matched[] = $lookup[ $key ];
				}
			}
			$answers = array_values( array_unique( $matched ) );
		}

		if ( ! empty( $answers ) ) {
			$clean['quiz_answers'] = $answers;

			$points = $raw['quiz_points'] ?? 1;
			$points = is_numeric( $points ) ? (float) $points : 1.0;

			$clean['quiz_points'] = max( 0.0, min( 1000.0, $points ) );

			$feedback = sanitize_text_field( (string) ( $raw['quiz_feedback'] ?? '' ) );
			if ( '' !== $feedback ) {
				$clean['quiz_feedback'] = $feedback;
			}
		}

		return $clean;
	}

	/*
	 * -------------------------------------------------------------------
	 * Grading
	 * -------------------------------------------------------------------
	 */

	/**
	 * Grade one submission against the form's current answer key.
	 *
	 * @param object $form The form record.
	 * @param array  $data Submitted values, keyed by field name.
	 * @return array{
	 *     graded:int, correct:int, earned:float, total:float, percent:float,
	 *     pass_mark:int, passed:bool|null,
	 *     questions:array<int, array<string, mixed>>
	 * } `graded` is 0 when the form has no answer key at all, and every
	 *   caller checks that before showing anything.
	 */
	public static function grade( object $form, array $data ): array {
		$settings = self::settings( $form );

		$result = [
			'graded'    => 0,
			'correct'   => 0,
			'earned'    => 0.0,
			'total'     => 0.0,
			'percent'   => 0.0,
			'pass_mark' => (int) $settings['pass_mark'],
			'passed'    => null,
			'questions' => [],
		];

		foreach ( (array) $form->fields as $field ) {
			if ( ! self::is_graded_field( $field ) ) {
				continue;
			}

			$name       = (string) ( $field['name'] ?? '' );
			$given      = $data[ $name ] ?? '';
			$expected   = (array) $field['quiz_answers'];
			$points     = isset( $field['quiz_points'] ) ? (float) $field['quiz_points'] : 1.0;
			$answered   = is_array( $given ) ? ! empty( $given ) : '' !== trim( (string) $given );
			$is_correct = $answered && self::is_correct( $given, $expected, (string) ( $field['type'] ?? '' ) );

			++$result['graded'];
			$result['total'] += $points;

			if ( $is_correct ) {
				++$result['correct'];
				$result['earned'] += $points;
			}

			$result['questions'][] = [
				'name'       => $name,
				'label'      => (string) ( $field['label'] ?? $name ),
				'type'       => (string) ( $field['type'] ?? '' ),
				'points'     => $points,
				'earned'     => $is_correct ? $points : 0.0,
				'is_correct' => $is_correct,
				'answered'   => $answered,
				'given'      => $given,
				'expected'   => array_values( $expected ),
				'feedback'   => (string) ( $field['quiz_feedback'] ?? '' ),
			];
		}

		if ( $result['total'] > 0 ) {
			$result['percent'] = round( 100 * $result['earned'] / $result['total'], 1 );

			if ( $result['pass_mark'] > 0 ) {
				$result['passed'] = $result['percent'] >= $result['pass_mark'];
			}
		}

		/**
		 * Filters a graded submission before anything is shown or sent.
		 *
		 * The place to award partial credit, weight a section, or decide a
		 * pass on something other than the percentage. Keep the shape: the
		 * responses table, the exports, the emails and the webhook payload
		 * all read the same array.
		 *
		 * @since 2.6.0
		 *
		 * @param array  $result The grading result.
		 * @param object $form   The form record.
		 * @param array  $data   Submitted values, keyed by field name.
		 */
		return (array) apply_filters( 'localform_quiz_result', $result, $form, $data );
	}

	/**
	 * Whether one submitted value meets its answer key.
	 *
	 * @param mixed        $given    Submitted value.
	 * @param list<string> $expected Accepted answers.
	 * @param string       $type     Field type slug.
	 */
	public static function is_correct( $given, array $expected, string $type ): bool {
		if ( empty( $expected ) ) {
			return false;
		}

		if ( 'checkbox' === $type ) {
			// All of the key and none besides: a half-ticked answer to "select
			// every one that applies" is not a right answer, and awarding it
			// half a point would need a rule for what half of two is.
			$chosen = array_unique( array_map( [ self::class, 'normalize' ], array_map( 'strval', (array) $given ) ) );
			$key    = array_unique( array_map( [ self::class, 'normalize' ], $expected ) );

			sort( $chosen );
			sort( $key );

			return $chosen === $key;
		}

		if ( is_array( $given ) ) {
			return false;
		}

		if ( 'number' === $type ) {
			if ( ! is_numeric( $given ) ) {
				return false;
			}
			foreach ( $expected as $answer ) {
				// Compared as numbers, so "7", "7.0" and " 7 " are one answer.
				if ( is_numeric( $answer ) && abs( (float) $given - (float) $answer ) < 0.000001 ) {
					return true;
				}
			}
			return false;
		}

		$value = self::normalize( (string) $given );
		foreach ( $expected as $answer ) {
			if ( $value === self::normalize( $answer ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The form an answer is compared in: trimmed, case-folded and with runs
	 * of whitespace collapsed, so "  Paris" and "paris" are the same answer
	 * and a trailing space is never the difference between pass and fail.
	 */
	private static function normalize( string $value ): string {
		$value = trim( preg_replace( '/\s+/u', ' ', $value ) ?? $value );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * A score as it should read wherever one is printed: "8 / 10 (80%)".
	 *
	 * @param array $result A result from `grade()`.
	 */
	public static function format_score( array $result ): string {
		return sprintf(
			/* translators: 1: points scored, 2: points available, 3: percentage. */
			__( '%1$s / %2$s (%3$s%%)', 'localform' ),
			number_format_i18n( $result['earned'], self::decimals( $result['earned'] ) ),
			number_format_i18n( $result['total'], self::decimals( $result['total'] ) ),
			number_format_i18n( $result['percent'], self::decimals( $result['percent'] ) )
		);
	}

	/**
	 * Whole points are written whole; a half point keeps its decimal. Marking
	 * out of 10 should not read "8.00 / 10.00".
	 */
	private static function decimals( float $value ): int {
		return ( abs( $value - round( $value ) ) < 0.000001 ) ? 0 : 1;
	}

	/**
	 * Pass, fail, or nothing at all when the form sets no pass mark.
	 *
	 * @param array $result A result from `grade()`.
	 */
	public static function format_outcome( array $result ): string {
		if ( null === $result['passed'] ) {
			return '';
		}

		return $result['passed'] ? __( 'Passed', 'localform' ) : __( 'Not passed', 'localform' );
	}

	/**
	 * One submitted value as a quiz review should read it.
	 *
	 * @param mixed $value Stored value.
	 */
	public static function format_answer( $value ): string {
		if ( is_array( $value ) ) {
			return implode( ', ', array_map( 'strval', $value ) );
		}

		return (string) $value;
	}

	/*
	 * -------------------------------------------------------------------
	 * What the respondent sees
	 * -------------------------------------------------------------------
	 */

	/**
	 * Append the result to the message shown after a submission.
	 *
	 * @param array    $response_data What the browser is told.
	 * @param object   $form          The form record.
	 * @param int|null $submission_id Saved submission ID, or null.
	 * @param array    $data          Validated submission data.
	 * @return array
	 */
	public static function submission_response( array $response_data, object $form, ?int $submission_id, array $data ): array {
		$settings = self::settings( $form );

		if ( empty( $settings['enabled'] ) || ( empty( $settings['show_score'] ) && empty( $settings['show_answers'] ) ) ) {
			return $response_data;
		}

		$result = self::grade( $form, $data );
		if ( $result['graded'] < 1 ) {
			return $response_data;
		}

		$response_data['message'] = (string) ( $response_data['message'] ?? '' ) . self::render_result( $result, $settings );

		return $response_data;
	}

	/**
	 * The result panel, as HTML, already escaped.
	 *
	 * Echoed into the success message, which the front end writes with
	 * innerHTML - so everything variable in here is escaped at the point it
	 * is put in, and the markup stays to the plain block/inline elements the
	 * success message may already contain.
	 *
	 * @param array $result   A result from `grade()`.
	 * @param array $settings The form's quiz settings.
	 */
	public static function render_result( array $result, array $settings ): string {
		$html = '<div class="localform-quiz-result">';

		if ( ! empty( $settings['show_score'] ) && $result['total'] > 0 ) {
			$state = null === $result['passed'] ? '' : ( $result['passed'] ? ' is-passed' : ' is-failed' );

			$html .= '<div class="localform-quiz-score' . esc_attr( $state ) . '">';
			$html .= '<span class="localform-quiz-score-label">' . esc_html__( 'Your score', 'localform' ) . '</span>';
			$html .= '<span class="localform-quiz-score-value">' . esc_html( self::format_score( $result ) ) . '</span>';

			$outcome = self::format_outcome( $result );
			if ( '' !== $outcome ) {
				$html .= '<span class="localform-quiz-outcome">' . esc_html( $outcome ) . '</span>';
			}

			$html .= '</div>';
		}

		if ( ! empty( $settings['show_answers'] ) ) {
			$html .= '<ul class="localform-quiz-review">';

			foreach ( $result['questions'] as $question ) {
				$html .= '<li class="localform-quiz-review-item ' . ( $question['is_correct'] ? 'is-correct' : 'is-incorrect' ) . '">';
				$html .= '<span class="localform-quiz-review-mark" aria-hidden="true">' . ( $question['is_correct'] ? '&#10003;' : '&#10007;' ) . '</span>';
				$html .= '<span class="localform-quiz-review-body">';
				$html .= '<span class="localform-quiz-review-question">' . esc_html( $question['label'] ) . '</span>';

				$html .= '<span class="localform-quiz-review-answer">'
					. esc_html(
						sprintf(
							/* translators: %s: the answer the respondent gave. */
							__( 'Your answer: %s', 'localform' ),
							$question['answered'] ? self::format_answer( $question['given'] ) : __( 'not answered', 'localform' )
						)
					)
					. '</span>';

				if ( ! $question['is_correct'] ) {
					$html .= '<span class="localform-quiz-review-expected">'
						. esc_html(
							sprintf(
								/* translators: %s: the accepted answer(s). */
								__( 'Correct answer: %s', 'localform' ),
								implode( ', ', $question['expected'] )
							)
						)
						. '</span>';
				}

				if ( '' !== $question['feedback'] ) {
					$html .= '<span class="localform-quiz-review-feedback">' . esc_html( $question['feedback'] ) . '</span>';
				}

				$html .= '</span></li>';
			}

			$html .= '</ul>';
		}

		return $html . '</div>';
	}

	/*
	 * -------------------------------------------------------------------
	 * Where a score turns up elsewhere
	 * -------------------------------------------------------------------
	 */

	/**
	 * Add a Score column to the responses table.
	 *
	 * @param array  $columns Columns so far, slug => label.
	 * @param object $form    The form being listed.
	 * @return array
	 */
	public static function submission_columns( array $columns, object $form ): array {
		if ( ! self::is_enabled( $form ) || ! self::has_answer_key( $form ) ) {
			return $columns;
		}

		$columns['quiz_score'] = __( 'Score', 'localform' );

		return $columns;
	}

	/**
	 * Fill the Score column for one response.
	 *
	 * @param string $content    Cell content so far.
	 * @param string $column     Column slug.
	 * @param object $submission The submission record.
	 * @param object $form       The form being listed.
	 * @return string
	 */
	public static function submission_column( string $content, string $column, object $submission, object $form ): string {
		if ( 'quiz_score' !== $column ) {
			return $content;
		}

		$result = self::grade( $form, (array) $submission->data );
		if ( $result['graded'] < 1 ) {
			return $content;
		}

		$cell    = esc_html( self::format_score( $result ) );
		$outcome = self::format_outcome( $result );

		if ( '' !== $outcome ) {
			$cell .= ' <span class="localform-quiz-badge ' . ( $result['passed'] ? 'is-passed' : 'is-failed' ) . '">'
				. esc_html( $outcome ) . '</span>';
		}

		return $cell;
	}

	/**
	 * Add the score columns to an export.
	 *
	 * @param string[] $headers Column headers.
	 * @param object   $form    The form record.
	 * @return string[]
	 */
	public static function export_headers( array $headers, object $form ): array {
		if ( ! self::is_enabled( $form ) || ! self::has_answer_key( $form ) ) {
			return $headers;
		}

		$headers[] = __( 'Score', 'localform' );
		$headers[] = __( 'Total points', 'localform' );
		$headers[] = __( 'Percentage', 'localform' );

		if ( self::settings( $form )['pass_mark'] > 0 ) {
			$headers[] = __( 'Result', 'localform' );
		}

		return $headers;
	}

	/**
	 * Fill the score columns for one exported row.
	 *
	 * Numbers go out as numbers, not as the formatted score the screen shows:
	 * a spreadsheet is where someone averages a column or sorts by it.
	 *
	 * @param array  $row        Cells so far.
	 * @param object $submission The submission record.
	 * @param object $form       The form record.
	 * @return array
	 */
	public static function export_row( array $row, object $submission, object $form ): array {
		if ( ! self::is_enabled( $form ) || ! self::has_answer_key( $form ) ) {
			return $row;
		}

		$result = self::grade( $form, (array) $submission->data );

		$row[] = $result['earned'];
		$row[] = $result['total'];
		$row[] = $result['percent'];

		if ( $result['pass_mark'] > 0 ) {
			$row[] = self::format_outcome( $result );
		}

		return $row;
	}

	/**
	 * Put the result in the webhook payload, so an automation can route a
	 * failed attempt to whoever follows those up.
	 *
	 * @param array    $payload       Payload so far.
	 * @param object   $form          The form record.
	 * @param int|null $submission_id Saved submission ID, or null.
	 * @return array
	 */
	public static function webhook_payload( array $payload, object $form, ?int $submission_id ): array {
		if ( ! self::is_enabled( $form ) ) {
			return $payload;
		}

		$result = self::grade( $form, (array) ( $payload['fields'] ?? [] ) );
		if ( $result['graded'] < 1 ) {
			return $payload;
		}

		$payload['quiz'] = [
			'earned'    => $result['earned'],
			'total'     => $result['total'],
			'percent'   => $result['percent'],
			'correct'   => $result['correct'],
			'graded'    => $result['graded'],
			'pass_mark' => $result['pass_mark'],
			'passed'    => $result['passed'],
		];

		return $payload;
	}

	/**
	 * Add the score to the confirmation email, so the respondent keeps a copy
	 * of it - the whole point of a training record.
	 *
	 * @param array  $mail ['to', 'subject', 'body', 'attachments'].
	 * @param object $form The form record.
	 * @param array  $data Validated submission data.
	 * @return array
	 */
	public static function confirmation_email( array $mail, object $form, array $data ): array {
		$settings = self::settings( $form );

		if ( empty( $settings['enabled'] ) || empty( $settings['email_score'] ) ) {
			return $mail;
		}

		$result = self::grade( $form, $data );
		if ( $result['graded'] < 1 || $result['total'] <= 0 ) {
			return $mail;
		}

		$lines = [
			'',
			sprintf( /* translators: %s: the score, e.g. "8 / 10 (80%)". */ __( 'Your score: %s', 'localform' ), self::format_score( $result ) ),
		];

		$outcome = self::format_outcome( $result );
		if ( '' !== $outcome ) {
			$lines[] = sprintf( /* translators: %s: "Passed" or "Not passed". */ __( 'Result: %s', 'localform' ), $outcome );
		}

		$mail['body'] = (string) ( $mail['body'] ?? '' ) . implode( "\n", $lines ) . "\n";

		return $mail;
	}

	/**
	 * Print the score on a printed response, under the answers.
	 *
	 * @param object $submission The submission record.
	 * @param object $form       The form record.
	 */
	public static function print_result( object $submission, object $form ): void {
		if ( ! self::is_enabled( $form ) ) {
			return;
		}

		$result = self::grade( $form, (array) $submission->data );
		if ( $result['graded'] < 1 || $result['total'] <= 0 ) {
			return;
		}

		$outcome = self::format_outcome( $result );
		?>
		<div class="lf-print-quiz">
			<p class="lf-print-question"><?php esc_html_e( 'Score', 'localform' ); ?></p>
			<div class="lf-print-value">
				<?php
				echo esc_html( self::format_score( $result ) );
				if ( '' !== $outcome ) {
					echo ' - ' . esc_html( $outcome );
				}
				?>
			</div>
		</div>
		<?php
	}

	/*
	 * -------------------------------------------------------------------
	 * Aggregates
	 * -------------------------------------------------------------------
	 */

	/**
	 * Whether the form marks anything at all.
	 *
	 * @param object $form The form record.
	 */
	public static function has_answer_key( object $form ): bool {
		foreach ( (array) $form->fields as $field ) {
			if ( self::is_graded_field( (array) $field ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How a set of responses did, as the Responses summary reports it.
	 *
	 * Answers the two questions a quiz is run to answer: how the group did,
	 * and which question it was that everybody got wrong.
	 *
	 * @param object $form        The form record.
	 * @param array  $submissions Decoded submission records.
	 * @return array{
	 *     graded:int, responses:int, average:float, highest:float, lowest:float,
	 *     pass_mark:int, passed:int, failed:int,
	 *     questions:array<int, array{label:string, correct:int, answered:int, points:float}>
	 * }|null Null when the form is not a marked quiz, or nothing was graded.
	 */
	public static function summarize( object $form, array $submissions ): ?array {
		if ( ! self::is_enabled( $form ) || ! self::has_answer_key( $form ) ) {
			return null;
		}

		$settings  = self::settings( $form );
		$percents  = [];
		$passed    = 0;
		$failed    = 0;
		$questions = [];

		foreach ( $submissions as $submission ) {
			$result = self::grade( $form, (array) $submission->data );
			if ( $result['graded'] < 1 || $result['total'] <= 0 ) {
				continue;
			}

			$percents[] = $result['percent'];

			if ( null !== $result['passed'] ) {
				if ( $result['passed'] ) {
					++$passed;
				} else {
					++$failed;
				}
			}

			foreach ( $result['questions'] as $index => $question ) {
				if ( ! isset( $questions[ $index ] ) ) {
					$questions[ $index ] = [
						'label'    => $question['label'],
						'correct'  => 0,
						'answered' => 0,
						'points'   => $question['points'],
					];
				}
				if ( $question['answered'] ) {
					++$questions[ $index ]['answered'];
				}
				if ( $question['is_correct'] ) {
					++$questions[ $index ]['correct'];
				}
			}
		}

		if ( empty( $percents ) ) {
			return null;
		}

		return [
			'graded'    => count( $percents ),
			'responses' => count( $submissions ),
			'average'   => round( array_sum( $percents ) / count( $percents ), 1 ),
			'highest'   => max( $percents ),
			'lowest'    => min( $percents ),
			'pass_mark' => (int) $settings['pass_mark'],
			'passed'    => $passed,
			'failed'    => $failed,
			'questions' => array_values( $questions ),
		];
	}
}
