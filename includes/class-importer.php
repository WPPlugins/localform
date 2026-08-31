<?php
/**
 * Bringing forms in from somewhere else.
 *
 * The registry and the one path that writes: a source turns its own idea of a
 * form into a definition, and `definition_to_form()` saves that definition
 * through `Form::save()` - the same call the builder makes, with the same
 * validation and the same sanitization. Nothing here writes to the forms table
 * directly, so an imported form can never be a shape the builder could not
 * have produced by hand.
 *
 * Imported forms are always saved as drafts. An import is a first draft of
 * somebody else's form, read by a parser that is guessing at labels and
 * question types; publishing it unread would put a form nobody has looked at
 * on a public URL.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Importer {

	/**
	 * Longest generated field name, before the number that makes it unique.
	 *
	 * Names derived from a question's own wording, which can be a sentence.
	 */
	private const MAX_NAME_LENGTH = 40;

	/**
	 * Most forms listed for one source. A site with more than this many forms
	 * in one plugin is not choosing from a list anyway.
	 */
	private const MAX_LISTED = 200;

	/**
	 * Every import source, keyed by slug.
	 *
	 * @return array<string, Importer_Source>
	 */
	public static function sources(): array {
		$sources = [
			new Importer_CF7(),
			new Importer_WPForms(),
			new Importer_Google_Forms(),
		];

		/**
		 * Filters the import sources offered on the Import screen.
		 *
		 * Append an `Importer_Source` subclass of your own to import from
		 * another plugin or service. Sources whose `is_available()` returns
		 * false are listed but not offered.
		 *
		 * @since 2.7.0
		 *
		 * @param Importer_Source[] $sources Source instances.
		 */
		/** @var array<mixed> $filtered A filter's return is whatever the site made of it. */
		$filtered = apply_filters( 'localform_importers', $sources );

		$keyed = [];
		foreach ( $filtered as $source ) {
			if ( $source instanceof Importer_Source ) {
				$keyed[ $source->slug() ] = $source;
			}
		}

		return $keyed;
	}

	/**
	 * One source by slug, or null if nothing answers to it.
	 */
	public static function get( string $slug ): ?Importer_Source {
		$sources = self::sources();

		return $sources[ $slug ] ?? null;
	}

	/**
	 * Imports one form from one source.
	 *
	 * @param string $slug      Source slug.
	 * @param string $reference A form id from the source, or pasted text.
	 * @return array{form_id: int, title: string, questions: int, notes: list<string>, skipped_kinds: list<string>}
	 * @throws \Exception If the source is unknown, or has nothing to import.
	 */
	public static function import( string $slug, string $reference ): array {
		$source = self::get( $slug );

		if ( ! $source ) {
			throw new \Exception( esc_html__( 'Unknown import source.', 'localform' ) );
		}

		$definition = $source->to_definition( $reference );
		$fields     = self::assign_names( $definition['fields'] );
		$questions  = self::count_questions( $fields );

		if ( 0 === $questions ) {
			throw new \Exception(
				esc_html(
					sprintf(
						/* translators: %s: the name of the plugin or service being imported from. */
						__( 'No questions LocalForm can ask were found in this %s form.', 'localform' ),
						$source->label()
					)
				)
			);
		}

		$definition['fields'] = $fields;
		$form_id              = self::definition_to_form( $definition );

		return [
			'form_id'   => $form_id,
			'title'     => (string) ( $definition['title'] ?? '' ),
			'questions' => $questions,
			'notes'     => array_values( array_filter( (array) ( $definition['notes'] ?? [] ) ) ),
			// What kind of question each note was about, which the notes
			// themselves no longer say in a form anything can read back.
			'skipped_kinds' => $source->skipped_kinds(),
		];
	}

	/**
	 * Saves a definition as a draft form with a page of its own.
	 *
	 * @param array{title?: string, description?: string, fields?: array<int, array<string, mixed>>} $definition
	 * @return int The new form's id.
	 * @throws \Exception If the form could not be saved.
	 */
	public static function definition_to_form( array $definition ): int {
		$title = sanitize_text_field( (string) ( $definition['title'] ?? '' ) );

		if ( '' === $title ) {
			$title = __( 'Imported form', 'localform' );
		}

		$form_id = Form::save(
			[
				'title'       => $title,
				'description' => (string) ( $definition['description'] ?? '' ),
				'fields'      => (array) ( $definition['fields'] ?? [] ),
				// Never published by an import: see the class comment.
				'status'      => 'draft',
			]
		);

		$form = Form::get( $form_id );
		if ( $form ) {
			// The persisted slug, not the one we asked for: Form::save()
			// de-duplicates it, and the page has to match what was stored.
			Page::create_or_update( $form_id, $form->slug );
		}

		/**
		 * Fires after a form was created by an import.
		 *
		 * The definition is the source's output, after field names were
		 * assigned - the place for an add-on to carry over anything it keeps
		 * outside the forms table.
		 *
		 * @since 2.7.0
		 *
		 * @param int   $form_id    The new form's id.
		 * @param array $definition The definition it was built from.
		 */
		do_action( 'localform_form_imported', $form_id, $definition );

		return $form_id;
	}

	/**
	 * The forms one post type holds, as id => title.
	 *
	 * Read straight from the posts table rather than through `get_posts()`, so
	 * a site whose Contact Form 7 or WPForms is *deactivated* can still be
	 * imported: their post types are registered by those plugins, and an
	 * unregistered type is exactly the case where someone has already moved on
	 * and wants their forms brought across.
	 *
	 * @return array<int, string>
	 */
	public static function posts_of_type( string $post_type ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the post type may be unregistered, which is what get_posts() cannot handle; read once per screen.
			$wpdb->prepare(
				"SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY post_title ASC LIMIT %d",
				$post_type,
				self::MAX_LISTED
			)
		);

		$forms = [];
		foreach ( (array) $rows as $row ) {
			$title = trim( (string) $row->post_title );

			$forms[ (int) $row->ID ] = '' !== $title
				? $title
				: sprintf(
					/* translators: %d: the source form's numeric id. */
					__( 'Untitled form #%d', 'localform' ),
					(int) $row->ID
				);
		}

		return $forms;
	}

	/**
	 * Gives every question a database field name.
	 *
	 * A source that has a usable name of its own keeps it - a Contact Form 7
	 * field that was arriving at a webhook as `your-email` goes on arriving as
	 * `your-email`, so an integration built against the old form still works.
	 * Everything else is named after its own wording, and anything that leaves
	 * nothing usable falls back to its position.
	 *
	 * @param array<int, array<string, mixed>> $fields
	 * @return array<int, array<string, mixed>>
	 */
	private static function assign_names( array $fields ): array {
		$fields = array_values( $fields );
		$static = Form::static_field_types();
		$used   = [];

		foreach ( $fields as $index => $field ) {
			if ( in_array( $field['type'] ?? '', $static, true ) ) {
				continue;
			}

			$name = sanitize_key( (string) ( $field['name'] ?? '' ) );

			if ( '' === $name ) {
				$name = self::name_from_label( (string) ( $field['label'] ?? '' ) );
			}

			if ( '' === $name ) {
				$name = 'question_' . ( $index + 1 );
			}

			$base   = $name;
			$suffix = 2;
			while ( isset( $used[ $name ] ) ) {
				$name = $base . '_' . $suffix;
				++$suffix;
			}

			$used[ $name ]            = true;
			$fields[ $index ]['name'] = $name;
		}

		return $fields;
	}

	/**
	 * A field name derived from a question's wording.
	 *
	 * Underscores rather than dashes, because these end up as keys in the
	 * webhook payload and in the export header.
	 */
	private static function name_from_label( string $label ): string {
		$name = sanitize_key( str_replace( '-', '_', sanitize_title( $label ) ) );
		$name = substr( $name, 0, self::MAX_NAME_LENGTH );

		return trim( $name, '_' );
	}

	/**
	 * How many of these fields actually ask something.
	 *
	 * @param array<int, array<string, mixed>> $fields
	 */
	private static function count_questions( array $fields ): int {
		$static = Form::static_field_types();
		$count  = 0;

		foreach ( $fields as $field ) {
			if ( ! in_array( $field['type'] ?? '', $static, true ) ) {
				++$count;
			}
		}

		return $count;
	}
}
