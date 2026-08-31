<?php
/**
 * Importing a Contact Form 7 form.
 *
 * Contact Form 7 keeps a form as one block of HTML with its own tags written
 * into it - `[email* your-email]` sitting inside whatever markup the author
 * wrapped it in. There is no field list to read, so this reads the template:
 * every tag becomes a question, and the words immediately before it become its
 * label, because that is where Contact Form 7's own examples put them.
 *
 * That last part is a guess, and it is the reason an import lands as a draft.
 * A label the parser got wrong is one edit in the builder; a form published
 * with it would be one nobody proof-read.
 *
 * The form is read from the posts table, not through Contact Form 7's own API,
 * so a site that deactivated the plugin months ago can still bring its forms
 * across - which is the case this importer exists for.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Importer_CF7 extends Importer_Source {

	/** Contact Form 7's post type. */
	private const POST_TYPE = 'wpcf7_contact_form';

	/** Where Contact Form 7 keeps the form template. */
	private const TEMPLATE_META = '_form';

	/**
	 * One Contact Form 7 tag: name, optional `*` for required, field name, and
	 * whatever options and quoted values follow.
	 *
	 * Tags without a field name - `[submit "Send"]`, `[recaptcha]`,
	 * `[response]` - do not match, which is exactly right: none of them asks
	 * the visitor anything.
	 */
	private const TAG_PATTERN = '/\[([a-z][a-z0-9_]*)(\*?)\s+([a-zA-Z][a-zA-Z0-9_:.\-]*)((?:\s[^\]]*)?)\]/';

	/** Contact Form 7 tag name => LocalForm field type. */
	private const TYPE_MAP = [
		'text'       => 'text',
		'email'      => 'email',
		'tel'        => 'phone',
		'url'        => 'text',
		'number'     => 'number',
		'range'      => 'number',
		'textarea'   => 'textarea',
		'select'     => 'dropdown',
		'radio'      => 'radio',
		'checkbox'   => 'checkbox',
		'acceptance' => 'consent',
		'date'       => 'date',
	];

	/** Tags with no LocalForm equivalent, and what to call them in the report. */
	private static function unsupported(): array {
		return [
			'file' => __( 'file upload', 'localform' ),
			'quiz' => __( 'quiz challenge', 'localform' ),
		];
	}

	/**
	 * Tags that are dropped without comment: they collect nothing a visitor
	 * typed, so nobody goes looking for them afterwards.
	 *
	 * @var list<string>
	 */
	private const IGNORED = [ 'submit', 'hidden', 'captchac', 'captchar', 'recaptcha', 'response', 'count', 'honeypot', 'akismet' ];

	/** Longest label taken from the surrounding markup. */
	private const MAX_LABEL_LENGTH = 200;

	public function slug(): string {
		return 'cf7';
	}

	public function label(): string {
		return __( 'Contact Form 7', 'localform' );
	}

	public function description(): string {
		return __( 'Reads the forms Contact Form 7 has on this site. The plugin does not need to be active - forms it left behind can still be brought across.', 'localform' );
	}

	public function available_forms(): array {
		return Importer::posts_of_type( self::POST_TYPE );
	}

	/**
	 * @param string $reference A Contact Form 7 post id.
	 */
	public function to_definition( string $reference ): array {
		$post_id = absint( $reference );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			throw new \Exception( esc_html__( 'That Contact Form 7 form could not be found.', 'localform' ) );
		}

		$template = (string) get_post_meta( $post_id, self::TEMPLATE_META, true );

		if ( '' === trim( $template ) ) {
			throw new \Exception( esc_html__( 'That Contact Form 7 form has no questions in it.', 'localform' ) );
		}

		$parsed = $this->parse_template( $template );

		return [
			'title'       => (string) $post->post_title,
			'description' => '',
			'fields'      => $parsed['fields'],
			'notes'       => $parsed['notes'],
		];
	}

	/**
	 * Walks the template and turns every tag into a field.
	 *
	 * @return array{fields: array<int, array<string, mixed>>, notes: list<string>}
	 */
	private function parse_template( string $template ): array {
		$fields = [];
		$notes  = [];

		if ( ! preg_match_all( self::TAG_PATTERN, $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return [
				'fields' => [],
				'notes'  => [],
			];
		}

		$unsupported = self::unsupported();
		$cursor      = 0;

		foreach ( $matches as $match ) {
			[ $whole, $offset ] = $match[0];

			$tag      = $match[1][0];
			$required = '*' === $match[2][0];
			$name     = $match[3][0];
			$params   = $match[4][0];

			$before = substr( $template, $cursor, $offset - $cursor );
			$cursor = $offset + strlen( $whole );

			if ( in_array( $tag, self::IGNORED, true ) ) {
				continue;
			}

			// A consent tick box is labelled by the sentence that follows it,
			// not the one before: "[acceptance accept-1] I agree to the terms".
			$label = '';

			if ( 'acceptance' === $tag ) {
				// The statement is consumed as well as read: left in place it
				// would be picked up a second time, as the label of whichever
				// tag comes next.
				[ $label, $cursor ] = $this->consume_after( $template, $cursor );
			}

			if ( '' === $label ) {
				$label = $this->text_before( $before );
			}

			if ( isset( $unsupported[ $tag ] ) ) {
				$notes[] = $this->skipped( $label, $unsupported[ $tag ] );
				continue;
			}

			if ( ! isset( self::TYPE_MAP[ $tag ] ) ) {
				continue;
			}

			$type   = self::TYPE_MAP[ $tag ];
			$values = $this->quoted_values( $params );

			$field = [
				'label'    => '' !== $label ? $label : $this->label_from_name( $name ),
				'name'     => $name,
				'type'     => $type,
				'required' => $required,
			];

			if ( in_array( $type, [ 'dropdown', 'radio', 'checkbox' ], true ) ) {
				$field['options'] = $values;
			} elseif ( 'consent' === $type ) {
				// The statement is what the tick box says, and what the
				// response records having been agreed to.
				$field['content'] = $field['label'];
			} elseif ( $values && false !== strpos( $params, 'placeholder' ) ) {
				$field['placeholder'] = $values[0];
			}

			if ( 'number' === $type ) {
				if ( preg_match( '/\bmin:(-?[0-9.]+)/', $params, $min ) ) {
					$field['min_value'] = (float) $min[1];
				}
				if ( preg_match( '/\bmax:(-?[0-9.]+)/', $params, $max ) ) {
					$field['max_value'] = (float) $max[1];
				}
			}

			if ( 'url' === $tag ) {
				$notes[] = $this->converted( $field['label'], __( 'text', 'localform' ) );
			}

			$fields[] = $field;
		}

		return [
			'fields' => $fields,
			'notes'  => $notes,
		];
	}

	/**
	 * The label written immediately before a tag.
	 *
	 * Markup is stripped and the last non-empty line is taken, because that is
	 * the line the tag sits under however the author laid the template out -
	 * `<label>Your name` on the line above, or `Your name<br />` on the same
	 * one.
	 */
	private function text_before( string $markup ): string {
		$lines = $this->text_lines( $markup );

		return $lines ? (string) end( $lines ) : '';
	}

	/**
	 * The sentence written immediately after a tag, and where it ends.
	 *
	 * Only the first line is taken and only the first line is consumed, so the
	 * label belonging to the next question - which is very often on the line
	 * below - is still there when its own tag comes round.
	 *
	 * @return array{0: string, 1: int} The sentence, and the new cursor.
	 */
	private function consume_after( string $template, int $offset ): array {
		$rest = substr( $template, $offset );
		$next = strpos( $rest, '[' );
		$span = false !== $next ? substr( $rest, 0, $next ) : $rest;

		$lines = $this->text_lines( $span );

		if ( ! $lines ) {
			return [ '', $offset ];
		}

		$break = strpos( $span, "\n" );

		return [ (string) reset( $lines ), $offset + ( false === $break ? strlen( $span ) : $break ) ];
	}

	/**
	 * Readable lines of text inside a chunk of the template.
	 *
	 * @return list<string>
	 */
	private function text_lines( string $markup ): array {
		// Line breaks written as markup are line breaks to the reader too, so
		// they have to survive tag stripping or two labels become one.
		$text = preg_replace( '#<(br|/p|/div|/label|/li|/h[1-6])\s*/?>#i', "\n", $markup );
		$text = wp_strip_all_tags( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES, get_bloginfo( 'charset' ) ?: 'UTF-8' );

		$lines = [];
		foreach ( preg_split( '/\R/', $text ) ?: [] as $line ) {
			$line = trim( preg_replace( '/\s+/u', ' ', $line ) ?? '' );
			if ( '' !== $line ) {
				$lines[] = substr( $line, 0, self::MAX_LABEL_LENGTH );
			}
		}

		return $lines;
	}

	/**
	 * The quoted values in a tag's option list.
	 *
	 * Contact Form 7 writes a select's choices, a checkbox's boxes and a
	 * placeholder all as quoted strings; everything else in the option list is
	 * a bare word or a `key:value`.
	 *
	 * @return list<string>
	 */
	private function quoted_values( string $params ): array {
		if ( ! preg_match_all( '/"([^"]*)"|\'([^\']*)\'/', $params, $matches, PREG_SET_ORDER ) ) {
			return [];
		}

		$values = [];
		foreach ( $matches as $match ) {
			$value = trim( '' !== $match[1] ? $match[1] : ( $match[2] ?? '' ) );
			if ( '' !== $value ) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/**
	 * A readable label for a tag whose template gave us nothing.
	 *
	 * `your-email` reads as "Your email", which is what its author meant by it.
	 */
	private function label_from_name( string $name ): string {
		return ucfirst( trim( str_replace( [ '-', '_' ], ' ', $name ) ) );
	}
}
