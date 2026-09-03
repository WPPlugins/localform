<?php
/**
 * Importing a Google Form.
 *
 * A published Google Form carries its own definition in the page it serves: a
 * `FB_PUBLIC_LOAD_DATA_` array holding every question, its type, its options
 * and whether it is required. That array is what this reads. There is no API
 * key, no account and no Google service involved - it is the same public page
 * anyone with the link already sees.
 *
 * ## The one outbound request in the free plugin
 *
 * Everything else in LocalForm reaches the network only through a webhook URL
 * its user typed. This is the second, and it lives by the same rule: nothing
 * happens until someone pastes a link and presses the button, the address is
 * theirs rather than ours, and no part of this site is described to Google
 * beyond the ordinary fact of the request. Nothing is sent back to us, and no
 * form or response ever leaves the site.
 *
 * It is also bounded on purpose. Only Google's own form hosts are fetched
 * {@see self::ALLOWED_HOSTS}, so a URL pasted into this box - by an
 * administrator, or by anyone who talked one into it - can never be used to
 * make the site fetch something on its own network. Anyone who would rather
 * the site made no request at all can paste the page source instead: the
 * parser cannot tell the difference.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Importer_Google_Forms extends Importer_Source {

	/**
	 * The only hosts this will fetch.
	 *
	 * An allow-list rather than a block-list, because the point is not to keep
	 * bad addresses out but to keep every address that is not a Google Form
	 * out - including the ones that only resolve inside this server's network.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_HOSTS = [ 'docs.google.com', 'forms.gle', 'forms.google.com' ];

	/** The variable the form definition is assigned to in the page. */
	private const DATA_VARIABLE = 'FB_PUBLIC_LOAD_DATA_';

	/** Seconds to wait for the form page. */
	private const TIMEOUT = 15;

	/** Largest page body read, in bytes. A form page is a few hundred KB. */
	private const MAX_BODY = 5242880;

	/**
	 * Google's question type codes.
	 *
	 * Numbers rather than names because that is what the page carries; the
	 * constants exist so the switch below reads as something other than
	 * arithmetic.
	 */
	private const SHORT_ANSWER  = 0;
	private const PARAGRAPH     = 1;
	private const MULTIPLE      = 2;
	private const DROPDOWN      = 3;
	private const CHECKBOXES    = 4;
	private const LINEAR_SCALE  = 5;
	private const TITLE_BLOCK   = 6;
	private const GRID          = 7;
	private const PAGE_BREAK    = 8;
	private const DATE          = 9;
	private const TIME          = 10;
	private const IMAGE         = 11;
	private const VIDEO         = 12;
	private const FILE_UPLOAD   = 13;

	public function slug(): string {
		return 'google-forms';
	}

	public function label(): string {
		return __( 'Google Forms', 'localform' );
	}

	public function description(): string {
		return __( 'Rebuilds a Google Form on your own site from its share link. The questions, their options and which ones are required come across; the responses it already collected stay in Google.', 'localform' );
	}

	public function mode(): string {
		return 'paste';
	}

	public function paste_label(): string {
		return __( 'Link to the form', 'localform' );
	}

	/**
	 * @param string $reference A share link, or the page source of one.
	 */
	public function to_definition( string $reference ): array {
		$reference = trim( $reference );

		if ( '' === $reference ) {
			throw new \Exception( esc_html__( 'Paste the link to your Google Form first.', 'localform' ) );
		}

		$html = preg_match( '#^https?://#i', $reference )
			? $this->fetch( $reference )
			: $reference;

		$data = $this->extract_definition( $html );

		$notes  = [];
		$form   = (array) ( $data[1] ?? [] );
		$fields = $this->convert_items( (array) ( $form[1] ?? [] ), $notes );

		return [
			'title'       => $this->title( $form, $html ),
			'description' => is_string( $form[0] ?? null ) ? wp_kses_post( $form[0] ) : '',
			'fields'      => $fields,
			'notes'       => $notes,
		];
	}

	/**
	 * Fetches a published form page.
	 *
	 * @throws \Exception If the address is not a Google Form, or does not answer.
	 */
	private function fetch( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( ! in_array( $host, self::ALLOWED_HOSTS, true ) ) {
			throw new \Exception(
				esc_html__( 'That is not a Google Forms link. Use the address the Send > link button gives you - it starts with docs.google.com or forms.gle.', 'localform' )
			);
		}

		$response = wp_remote_get(
			$url,
			[
				'timeout'     => self::TIMEOUT,
				'redirection' => 5,
				'limit_response_size' => self::MAX_BODY,
			]
		);

		if ( is_wp_error( $response ) ) {
			throw new \Exception(
				esc_html(
					sprintf(
						/* translators: %s: the error the HTTP request returned. */
						__( 'The form page could not be fetched: %s', 'localform' ),
						$response->get_error_message()
					)
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			throw new \Exception(
				esc_html(
					sprintf(
						/* translators: %d: HTTP status code. */
						__( 'The form page answered with status %d. Check that the form is accepting responses and that anyone with the link may open it.', 'localform' ),
						$code
					)
				)
			);
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Pulls the form definition out of the page.
	 *
	 * The array is read by matching brackets rather than by a regular
	 * expression: it is one long line containing every question's wording, so
	 * any pattern that stops at a `]` stops in the middle of somebody's
	 * question.
	 *
	 * @return array<int, mixed>
	 * @throws \Exception If the page carries no form definition.
	 */
	private function extract_definition( string $html ): array {
		$at = strpos( $html, self::DATA_VARIABLE );

		if ( false === $at ) {
			throw new \Exception(
				esc_html__( 'No Google Form was found at that address. A form that requires signing in cannot be read - set it to "anyone with the link" while you import it.', 'localform' )
			);
		}

		$start = strpos( $html, '[', $at );

		if ( false === $start ) {
			throw new \Exception( esc_html__( 'The Google Form page could not be read.', 'localform' ) );
		}

		$json = $this->balanced_array( $html, $start );
		$data = null !== $json ? json_decode( $json, true ) : null;

		if ( ! is_array( $data ) ) {
			throw new \Exception( esc_html__( 'The Google Form page could not be read. Google may have changed the page; paste the questions into a new form by hand, or try again later.', 'localform' ) );
		}

		return $data;
	}

	/**
	 * The JSON array starting at `$start`, up to its matching bracket.
	 *
	 * Quoted strings are skipped over whole, so a `]` inside a question's
	 * wording does not end the array.
	 */
	private function balanced_array( string $html, int $start ): ?string {
		$depth    = 0;
		$in_quote = false;
		$length   = strlen( $html );

		for ( $i = $start; $i < $length; $i++ ) {
			$char = $html[ $i ];

			if ( $in_quote ) {
				if ( '\\' === $char ) {
					++$i;
				} elseif ( '"' === $char ) {
					$in_quote = false;
				}
				continue;
			}

			if ( '"' === $char ) {
				$in_quote = true;
			} elseif ( '[' === $char ) {
				++$depth;
			} elseif ( ']' === $char ) {
				--$depth;
				if ( 0 === $depth ) {
					return substr( $html, $start, $i - $start + 1 );
				}
			}
		}

		return null;
	}

	/**
	 * The form's name.
	 *
	 * The definition carries it, but not always; the page title is the same
	 * string and is always there.
	 *
	 * @param array<int, mixed> $form The definition's form section.
	 */
	private function title( array $form, string $html ): string {
		if ( isset( $form[8] ) && is_string( $form[8] ) && '' !== trim( $form[8] ) ) {
			return trim( $form[8] );
		}

		if ( preg_match( '#<title>(.*?)</title>#is', $html, $match ) ) {
			$title = html_entity_decode( wp_strip_all_tags( $match[1] ), ENT_QUOTES, 'UTF-8' );
			// Google appends its own name to the tab title on some locales.
			$title = trim( preg_replace( '/\s+[-–]\s+Google\s+Forms?$/iu', '', $title ) ?? '' );

			if ( '' !== $title ) {
				return $title;
			}
		}

		return '';
	}

	/**
	 * Converts every item in the form.
	 *
	 * @param array<mixed> $items Raw item records.
	 * @param list<string> $notes Collected report lines, appended to.
	 * @return array<int, array<string, mixed>>
	 */
	private function convert_items( array $items, array &$notes ): array {
		$fields = [];

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$field = $this->convert_item( $item, $notes );

			if ( $field ) {
				$fields[] = $field;
			}
		}

		return $fields;
	}

	/**
	 * One item.
	 *
	 * @param array<int, mixed> $item  Raw item record.
	 * @param list<string>      $notes Collected report lines, appended to.
	 * @return array<string, mixed>|null
	 */
	private function convert_item( array $item, array &$notes ): ?array {
		$label       = is_string( $item[1] ?? null ) ? trim( $item[1] ) : '';
		$description = is_string( $item[2] ?? null ) ? trim( $item[2] ) : '';
		$type        = (int) ( $item[3] ?? -1 );
		$entry       = ( isset( $item[4][0] ) && is_array( $item[4][0] ) ) ? $item[4][0] : [];
		$required    = ! empty( $entry[2] );

		switch ( $type ) {
			case self::TITLE_BLOCK:
				return [
					'label'   => $label,
					'type'    => 'text_block',
					'content' => $description,
				];

			case self::PAGE_BREAK:
				return [
					'label'   => $label,
					'type'    => 'section',
					'content' => $description,
				];

			case self::GRID:
				$grid = $this->grid( $item, $label, $description, $required );

				if ( null === $grid ) {
					$notes[] = $this->skipped( $label, __( 'grid', 'localform' ) );
					return null;
				}

				return $grid;

			case self::FILE_UPLOAD:
				$notes[] = $this->skipped( $label, __( 'file upload', 'localform' ) );
				return null;

			case self::IMAGE:
			case self::VIDEO:
				$notes[] = $this->skipped( $label, self::IMAGE === $type ? __( 'image', 'localform' ) : __( 'video', 'localform' ) );
				return null;

			case self::TIME:
				$notes[] = $this->converted( $label, __( 'text', 'localform' ) );
				return $this->question( 'text', $label, $description, $required );

			case self::LINEAR_SCALE:
				$scale                    = $this->options( $entry );
				$question                 = $this->question( 'rating', $label, $description, $required );
				$question['rating_min']   = $scale ? (float) $scale[0] : 1.0;
				$question['rating_max']   = $scale ? (float) end( $scale ) : 5.0;
				$question['rating_style'] = 'numbers';
				return $question;

			case self::MULTIPLE:
			case self::DROPDOWN:
			case self::CHECKBOXES:
				$question            = $this->question(
					self::CHECKBOXES === $type ? 'checkbox' : ( self::DROPDOWN === $type ? 'dropdown' : 'radio' ),
					$label,
					$description,
					$required
				);
				$question['options'] = $this->options( $entry );
				return $question;

			case self::SHORT_ANSWER:
				return $this->question( 'text', $label, $description, $required );

			case self::PARAGRAPH:
				return $this->question( 'textarea', $label, $description, $required );

			case self::DATE:
				return $this->question( 'date', $label, $description, $required );

			default:
				return null;
		}
	}

	/**
	 * The common shape of a question.
	 *
	 * Google shows a question's help text under its wording; LocalForm has no
	 * separate help text, so it becomes the placeholder - the nearest place a
	 * reader looks for the same hint.
	 *
	 * @return array<string, mixed>
	 */
	private function question( string $type, string $label, string $description, bool $required ): array {
		return [
			'label'       => $label,
			'type'        => $type,
			'required'    => $required,
			'placeholder' => in_array( $type, [ 'text', 'textarea' ], true ) ? $description : '',
		];
	}

	/**
	 * A grid question as one of LocalForm's own grids.
	 *
	 * Google keeps a grid as one entry per row, each carrying the same set of
	 * columns and its own wording. The wording is what this needs: a grid
	 * whose rows have none of it would import as a stack of unlabelled radio
	 * buttons, so it is left out and reported instead - the same answer as
	 * before, for the grids this genuinely cannot read.
	 *
	 * @param array<int, mixed> $item        Raw item record.
	 * @param string            $label       The question's wording.
	 * @param string            $description The question's help text.
	 * @param bool              $required    Whether the first row is required.
	 * @return array<string, mixed>|null
	 */
	private function grid( array $item, string $label, string $description, bool $required ): ?array {
		$entries  = is_array( $item[4] ?? null ) ? $item[4] : [];
		$rows     = [];
		$columns  = [];
		$multiple = false;

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			if ( ! $columns ) {
				$columns = $this->options( $entry );
			}

			$row = is_array( $entry[3] ?? null ) ? ( $entry[3][0] ?? '' ) : '';

			if ( is_string( $row ) && '' !== trim( $row ) ) {
				$rows[] = [ 'label' => trim( $row ) ];
			}

			$required = $required || ! empty( $entry[2] );
			// Google's tick-box grid is a grid whose entries accept several
			// answers; the flag rides along with each row.
			$multiple = $multiple || ! empty( $entry[11] );
		}

		if ( ! $rows || count( $columns ) < 2 ) {
			return null;
		}

		// Google marks a tick-box grid on each of its entries; either kind
		// lands on the matching grid here, so nothing about what the question
		// asks has to change.
		$type = $multiple ? 'checkbox_grid' : 'grid';

		$question            = $this->question( $type, $label, $description, $required );
		$question['matrix_rows'] = $rows;
		$question['options']     = $columns;

		return $question;
	}

	/**
	 * A choice question's options.
	 *
	 * Google keeps an "Other" choice as an empty option with a flag; it has no
	 * wording to import, so it is dropped along with any other blank.
	 *
	 * @param array<int, mixed> $entry The question's entry record.
	 * @return list<string>
	 */
	private function options( array $entry ): array {
		$options = [];

		foreach ( (array) ( $entry[1] ?? [] ) as $option ) {
			$text = is_array( $option ) ? ( $option[0] ?? '' ) : $option;

			if ( is_string( $text ) && '' !== trim( $text ) ) {
				$options[] = trim( $text );
			}
		}

		return $options;
	}
}
