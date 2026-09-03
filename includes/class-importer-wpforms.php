<?php
/**
 * Importing a WPForms form.
 *
 * WPForms keeps a form as JSON in its own post's content, which makes this the
 * easy direction: every question is already a record with a type, a label and
 * its choices, so nothing has to be guessed out of markup the way Contact
 * Form 7's template does.
 *
 * What still needs deciding is the questions WPForms builds out of several
 * inputs at once - a Name split into first and last, an Address split into
 * five lines. LocalForm has no compound question, so each becomes a single
 * one, and the report says so rather than leaving the reader to notice.
 *
 * Read from the posts table rather than through WPForms' own API, for the same
 * reason as Contact Form 7: the plugin being switched off is the case this
 * exists for.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Importer_WPForms extends Importer_Source {

	/** WPForms' post type. */
	private const POST_TYPE = 'wpforms';

	/** WPForms field type => LocalForm field type. */
	private const TYPE_MAP = [
		'text'          => 'text',
		'textarea'      => 'textarea',
		'richtext'      => 'textarea',
		'select'        => 'dropdown',
		'radio'         => 'radio',
		'checkbox'      => 'checkbox',
		'email'         => 'email',
		'url'           => 'text',
		'number'        => 'number',
		'number-slider' => 'number',
		'phone'         => 'phone',
		'rating'        => 'rating',
		'gdpr-checkbox' => 'consent',
		'html'          => 'text_block',
		'content'       => 'text_block',
		'divider'       => 'text_block',
		'pagebreak'     => 'section',
	];

	/**
	 * Field types that collect something LocalForm cannot ask for, and what to
	 * call them in the report.
	 */
	private static function unsupported(): array {
		return [
			'file-upload'        => __( 'file upload', 'localform' ),
			'signature'          => __( 'signature', 'localform' ),
			'password'           => __( 'password', 'localform' ),
			'payment-single'     => __( 'payment', 'localform' ),
			'payment-multiple'   => __( 'payment', 'localform' ),
			'payment-checkbox'   => __( 'payment', 'localform' ),
			'payment-select'     => __( 'payment', 'localform' ),
			'payment-total'      => __( 'payment total', 'localform' ),
			'credit-card'        => __( 'card payment', 'localform' ),
			'stripe-credit-card' => __( 'card payment', 'localform' ),
			'square'             => __( 'card payment', 'localform' ),
			'authorize_net'      => __( 'card payment', 'localform' ),
			'paypal-commerce'    => __( 'card payment', 'localform' ),
		];
	}

	/**
	 * Field types dropped without comment: they ask the visitor nothing, so
	 * nobody looks for them in the imported form.
	 *
	 * @var list<string>
	 */
	private const IGNORED = [ 'captcha', 'hidden', 'entry-preview', 'internal-information' ];

	public function slug(): string {
		return 'wpforms';
	}

	public function label(): string {
		return __( 'WPForms', 'localform' );
	}

	public function description(): string {
		return __( 'Reads the forms WPForms has on this site, including WPForms Lite. The plugin does not need to be active.', 'localform' );
	}

	public function available_forms(): array {
		return Importer::posts_of_type( self::POST_TYPE );
	}

	/**
	 * @param string $reference A WPForms post id.
	 */
	public function to_definition( string $reference ): array {
		$post_id = absint( $reference );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			throw new \Exception( esc_html__( 'That WPForms form could not be found.', 'localform' ) );
		}

		$data = $this->decode( (string) $post->post_content );

		if ( ! is_array( $data ) || empty( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
			throw new \Exception( esc_html__( 'That WPForms form has no questions in it.', 'localform' ) );
		}

		$notes    = [];
		$settings = (array) ( $data['settings'] ?? [] );
		$fields   = $this->convert_fields( $data['fields'], $notes );

		$title = trim( (string) $post->post_title );
		if ( '' === $title ) {
			$title = (string) ( $settings['form_title'] ?? '' );
		}

		return [
			'title'       => $title,
			'description' => wp_kses_post( (string) ( $settings['form_desc'] ?? '' ) ),
			'fields'      => $fields,
			'notes'       => $notes,
		];
	}

	/**
	 * Reads the JSON WPForms stores in the post body.
	 *
	 * Tried unslashed as well as raw: which of the two is in the column
	 * depends on how the form was last written, and a form that will not
	 * decode is one this importer would report as empty.
	 *
	 * @return array<string, mixed>|null
	 */
	private function decode( string $content ): ?array {
		$decoded = json_decode( $content, true );

		if ( ! is_array( $decoded ) ) {
			$decoded = json_decode( wp_unslash( $content ), true );
		}

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Converts a list of WPForms fields, following layout columns into their
	 * children.
	 *
	 * @param array<mixed>  $fields Raw WPForms field records.
	 * @param list<string> $notes  Collected report lines, appended to.
	 * @return array<int, array<string, mixed>>
	 */
	private function convert_fields( array $fields, array &$notes ): array {
		$converted   = [];
		$unsupported = self::unsupported();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$type  = (string) ( $field['type'] ?? '' );
			$label = trim( (string) ( $field['label'] ?? '' ) );

			// A layout or a repeater holds its questions in columns. Their
			// children are ordinary fields, so the arrangement is dropped and
			// the questions inside it are kept in reading order.
			if ( in_array( $type, [ 'layout', 'repeater' ], true ) ) {
				foreach ( (array) ( $field['columns'] ?? [] ) as $column ) {
					$children = (array) ( $column['fields'] ?? [] );
					$children = array_filter( $children, 'is_array' );
					if ( $children ) {
						$converted = array_merge( $converted, $this->convert_fields( $children, $notes ) );
					}
				}
				continue;
			}

			if ( in_array( $type, self::IGNORED, true ) ) {
				continue;
			}

			if ( isset( $unsupported[ $type ] ) ) {
				$notes[] = $this->skipped( $label, $unsupported[ $type ] );
				continue;
			}

			$converted_field = $this->convert_field( $type, $label, $field, $notes );

			if ( $converted_field ) {
				$converted[] = $converted_field;
			}
		}

		return $converted;
	}

	/**
	 * One WPForms field.
	 *
	 * @param array<string, mixed> $field Raw WPForms field record.
	 * @param list<string>         $notes Collected report lines, appended to.
	 * @return array<string, mixed>|null Null when the field carries nothing to import.
	 */
	private function convert_field( string $type, string $label, array $field, array &$notes ): ?array {
		switch ( $type ) {
			case 'html':
			case 'content':
			case 'divider':
				$content = (string) ( $field['code'] ?? $field['content'] ?? $field['description'] ?? '' );
				if ( '' === trim( $content ) && '' === $label ) {
					return null;
				}
				return [
					'label'   => $label,
					'type'    => 'text_block',
					'content' => wp_kses_post( $content ),
				];

			case 'pagebreak':
				// The first page break is WPForms' progress bar, not a break
				// in the questions - it sits above everything and would import
				// as an empty first step.
				if ( 'top' === ( $field['position'] ?? '' ) ) {
					return null;
				}
				return [
					'label'   => trim( (string) ( $field['title'] ?? $label ) ),
					'type'    => 'section',
					'content' => '',
				];

			case 'name':
				if ( 'simple' !== ( $field['format'] ?? 'simple' ) ) {
					$notes[] = $this->converted( $label, __( 'single text', 'localform' ) );
				}
				return $this->question( 'text', $label, $field );

			case 'address':
				$notes[] = $this->converted( $label, __( 'long text', 'localform' ) );
				return $this->question( 'textarea', $label, $field );

			case 'date-time':
				if ( 'time' === ( $field['format'] ?? 'date' ) ) {
					$notes[] = $this->converted( $label, __( 'text', 'localform' ) );
					return $this->question( 'text', $label, $field );
				}
				return $this->question( 'date', $label, $field );

			case 'likert_scale':
				$rows    = $this->likert_side( $field['rows'] ?? [] );
				$columns = $this->likert_side( $field['columns'] ?? [] );

				if ( ! $rows || count( $columns ) < 2 ) {
					$notes[] = $this->skipped( $label, __( 'Likert scale', 'localform' ) );
					return null;
				}

				// WPForms can let one row take several answers, which is a
				// checkbox grid here rather than a change to the question.
				$type = empty( $field['multiple_rows'] ) ? 'grid' : 'checkbox_grid';

				$question                = $this->question( $type, $label, $field );
				$question['matrix_rows'] = array_map( fn( $row ) => [ 'label' => $row ], $rows );
				$question['options']     = $columns;
				return $question;

			case 'net_promoter_score':
				$question = $this->question( 'rating', $label, $field );
				// The score is the question: nought to ten, as it is asked
				// everywhere else, and reported as an NPS rather than as an
				// average out of ten.
				$question['rating_min']   = 0;
				$question['rating_max']   = 10;
				$question['rating_style'] = 'nps';
				return $question;

			case 'rating':
				$scale                    = (int) ( $field['scale'] ?? 5 );
				$question                 = $this->question( 'rating', $label, $field );
				$question['rating_min']   = 1;
				$question['rating_max']   = max( 2, min( 10, $scale ) );
				$question['rating_style'] = 'stars';
				return $question;

			case 'gdpr-checkbox':
				$question            = $this->question( 'consent', $label, $field );
				$question['content'] = wp_kses_post( (string) ( $field['description'] ?? '' ) ?: $label );
				return $question;

			case 'select':
				// A multi-select asks for several answers, which is what a
				// checkbox question is here.
				return $this->question( empty( $field['multiple'] ) ? 'dropdown' : 'checkbox', $label, $field );

			case 'url':
				$notes[] = $this->converted( $label, __( 'text', 'localform' ) );
				return $this->question( 'text', $label, $field );

			default:
				if ( ! isset( self::TYPE_MAP[ $type ] ) ) {
					return null;
				}
				return $this->question( self::TYPE_MAP[ $type ], $label, $field );
		}
	}

	/**
	 * One side of a Likert grid - its rows, or its columns.
	 *
	 * WPForms keys both by an index it hands out, and each entry is either the
	 * wording itself or a record holding it. Blanks are dropped: a statement
	 * or a scale point with no wording has nothing to import.
	 *
	 * @param mixed $side Raw rows or columns record.
	 * @return list<string>
	 */
	private function likert_side( $side ): array {
		$values = [];

		foreach ( (array) $side as $entry ) {
			$text = is_array( $entry ) ? ( $entry['label'] ?? ( $entry['value'] ?? '' ) ) : $entry;

			if ( is_string( $text ) && '' !== trim( $text ) ) {
				$values[] = trim( $text );
			}
		}

		return $values;
	}

	/**
	 * The common shape of a question, whatever it came from.
	 *
	 * @param array<string, mixed> $field Raw WPForms field record.
	 * @return array<string, mixed>
	 */
	private function question( string $type, string $label, array $field ): array {
		$question = [
			'label'       => $label,
			'type'        => $type,
			'required'    => ! empty( $field['required'] ),
			'placeholder' => (string) ( $field['placeholder'] ?? '' ),
		];

		if ( in_array( $type, [ 'dropdown', 'radio', 'checkbox' ], true ) ) {
			$question['options'] = $this->choices( $field );
		}

		if ( 'number' === $type ) {
			foreach ( [ 'min' => 'min_value', 'max' => 'max_value' ] as $from => $to ) {
				if ( isset( $field[ $from ] ) && is_numeric( $field[ $from ] ) ) {
					$question[ $to ] = (float) $field[ $from ];
				}
			}
		}

		return $question;
	}

	/**
	 * A choice question's options, in the order WPForms had them.
	 *
	 * @param array<string, mixed> $field Raw WPForms field record.
	 * @return list<string>
	 */
	private function choices( array $field ): array {
		$options = [];

		foreach ( (array) ( $field['choices'] ?? [] ) as $choice ) {
			if ( ! is_array( $choice ) ) {
				continue;
			}

			$option = trim( (string) ( $choice['label'] ?? '' ) );
			if ( '' === $option ) {
				$option = trim( (string) ( $choice['value'] ?? '' ) );
			}

			if ( '' !== $option ) {
				$options[] = $option;
			}
		}

		return $options;
	}
}
