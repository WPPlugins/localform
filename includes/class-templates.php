<?php
namespace LocalForm;

/**
 * Starter templates for the form builder.
 *
 * A template is a starting point, not a form type: choosing one prefills the
 * builder with a set of ordinary fields and nothing is written to the database
 * until the user saves. Every field it inserts can be renamed, reordered or
 * deleted afterwards, and a saved form keeps no memory of the template it came
 * from.
 *
 * Field definitions here are deliberately partial - they carry only what makes
 * a template distinctive, and Form::sanitize_fields() fills in the rest (ids,
 * ordering, the empty option/content keys) exactly as it does for a field the
 * user dragged in by hand.
 */
class Templates {

	/**
	 * Every available template, keyed by slug.
	 *
	 * @return array<string, array{label: string, description: string, title: string, fields: array<int, array<string, mixed>>}>
	 */
	public static function all(): array {
		$templates = [
			'contact'    => [
				'label'       => __( 'Contact form', 'localform' ),
				'description' => __( 'Name, email and a message. The classic "get in touch" form.', 'localform' ),
				'title'       => __( 'Contact us', 'localform' ),
				'fields'      => [
					[
						'label'    => __( 'Your name', 'localform' ),
						'name'     => 'name',
						'type'     => 'text',
						'required' => true,
					],
					[
						'label'    => __( 'Your email', 'localform' ),
						'name'     => 'email',
						'type'     => 'email',
						'required' => true,
					],
					[
						'label'    => __( 'Subject', 'localform' ),
						'name'     => 'subject',
						'type'     => 'text',
						'required' => false,
					],
					[
						'label'    => __( 'Message', 'localform' ),
						'name'     => 'message',
						'type'     => 'textarea',
						'required' => true,
					],
				],
			],
			'feedback'   => [
				'label'       => __( 'Feedback survey', 'localform' ),
				'description' => __( 'A rating and room to explain it, so the summary charts something.', 'localform' ),
				'title'       => __( 'Tell us what you think', 'localform' ),
				'fields'      => [
					[
						'label'        => __( 'How would you rate your experience?', 'localform' ),
						'name'         => 'rating',
						'type'         => 'rating',
						'required'     => true,
						'rating_min'   => 1,
						'rating_max'   => 5,
						'rating_style' => 'stars',
					],
					[
						'label'    => __( 'What went well?', 'localform' ),
						'name'     => 'went_well',
						'type'     => 'textarea',
						'required' => false,
					],
					[
						'label'    => __( 'What could we do better?', 'localform' ),
						'name'     => 'could_improve',
						'type'     => 'textarea',
						'required' => false,
					],
					[
						'label'    => __( 'May we contact you about your answers?', 'localform' ),
						'name'     => 'contact_ok',
						'type'     => 'radio',
						'required' => false,
						'options'  => [ __( 'Yes', 'localform' ), __( 'No', 'localform' ) ],
					],
				],
			],
			'event'      => [
				'label'       => __( 'Event registration', 'localform' ),
				'description' => __( 'Who is coming, how to reach them, and what they need on the day.', 'localform' ),
				'title'       => __( 'Event registration', 'localform' ),
				'fields'      => [
					[
						'label'    => __( 'Full name', 'localform' ),
						'name'     => 'full_name',
						'type'     => 'text',
						'required' => true,
					],
					[
						'label'    => __( 'Email', 'localform' ),
						'name'     => 'email',
						'type'     => 'email',
						'required' => true,
					],
					[
						'label'    => __( 'Phone', 'localform' ),
						'name'     => 'phone',
						'type'     => 'phone',
						'required' => false,
					],
					[
						'label'    => __( 'Number of people', 'localform' ),
						'name'     => 'guests',
						'type'     => 'number',
						'required' => true,
						'min_value' => 1,
						'max_value' => 10,
					],
					[
						'label'    => __( 'Dietary requirements or accessibility needs', 'localform' ),
						'name'     => 'requirements',
						'type'     => 'textarea',
						'required' => false,
					],
				],
			],
			'rsvp'       => [
				'label'       => __( 'RSVP', 'localform' ),
				'description' => __( 'The short version: are you coming, and who with?', 'localform' ),
				'title'       => __( 'Can you make it?', 'localform' ),
				'fields'      => [
					[
						'label'    => __( 'Your name', 'localform' ),
						'name'     => 'name',
						'type'     => 'text',
						'required' => true,
					],
					[
						'label'    => __( 'Will you be there?', 'localform' ),
						'name'     => 'attending',
						'type'     => 'radio',
						'required' => true,
						'options'  => [
							__( 'Yes, count me in', 'localform' ),
							__( 'No, I cannot make it', 'localform' ),
							__( 'Not sure yet', 'localform' ),
						],
					],
					[
						'label'    => __( 'How many people, including you?', 'localform' ),
						'name'     => 'party_size',
						'type'     => 'number',
						'required' => false,
						'min_value' => 1,
						'max_value' => 10,
					],
					[
						'label'    => __( 'Anything we should know?', 'localform' ),
						'name'     => 'notes',
						'type'     => 'textarea',
						'required' => false,
					],
				],
			],
		];

		/**
		 * Filters the starter templates offered when creating a form.
		 *
		 * Field definitions are passed through Form::sanitize_fields() before
		 * they reach the builder, so an added template cannot introduce a
		 * field type the site does not have.
		 *
		 * @since 2.4.0
		 *
		 * @param array<string, array<string, mixed>> $templates Templates keyed by slug.
		 */
		return apply_filters( 'localform_form_templates', $templates );
	}

	/**
	 * One template by slug, or null when the slug is unknown.
	 *
	 * @return array{label: string, description: string, title: string, fields: array<int, array<string, mixed>>}|null
	 */
	public static function get( string $slug ): ?array {
		$templates = self::all();

		return isset( $templates[ $slug ] ) ? $templates[ $slug ] : null;
	}

	/**
	 * A template's fields, sanitized exactly as saved fields are.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function fields( string $slug ): array {
		$template = self::get( $slug );

		return $template ? Form::sanitize_fields( $template['fields'] ) : [];
	}
}
