<?php
namespace LocalForm;

/**
 * WordPress Abilities exposing form building to AI clients.
 *
 * Registered on `wp_abilities_api_init` (WordPress 6.9+). With the MCP Adapter
 * plugin installed, every ability marked `meta.mcp.public` becomes callable by
 * an MCP client such as Claude; on WordPress 7.0 the same abilities can be
 * handed to core's AI client as function declarations. Without either, the
 * abilities are simply registered and never called, so this file costs nothing
 * on a site that uses neither.
 *
 * Nothing here reaches the network. An MCP client connects *to* the site, and
 * the abilities only read and write the plugin's own tables.
 *
 * The wire format is deliberately the backup entry, not a shape of its own: it
 * already carries every column plus whatever add-ons hang off
 * `localform_backup_form`, `Backup::import()` already runs it through the same
 * sanitization and page-creation as the builder, and get/save are therefore
 * exact inverses. A second schema would be a second thing to keep in sync.
 *
 * Round trip: get_form -> edit the JSON -> save_form. A form is identified by
 * its slug, so saving a slug that exists replaces that form (its submissions
 * are left alone) and saving a new slug creates one.
 */
class Abilities {

	/**
	 * Columns that only mean something on the site the form lives on. Mirrors
	 * Backup's own skip list, which is private to it.
	 */
	private const SKIPPED_COLUMNS = [ 'id', 'page_id', 'created_at', 'updated_at' ];

	/**
	 * Our own category, rather than a general-purpose one.
	 *
	 * A category has to be registered before any ability may claim it, and only
	 * the plugin that owns a category can be relied on to register it: naming
	 * one another plugin happens to define means the abilities silently fail to
	 * register on a site without that plugin.
	 */
	private const CATEGORY = 'localform';

	public static function init(): void {
		// Both halves of the API, not just the first: the plugin's floor is
		// WordPress 6.5 and the Abilities API landed in 6.9, so most sites
		// running this have neither function, and a site part-way there (a
		// 6.9 beta, or the API arriving through a feature plugin) would
		// otherwise register the abilities and then fatal on the category.
		// Nothing else in the plugin depends on abilities, so the rest runs
		// either way.
		//
		// Naming both here is also what tells Plugin Check that the calls
		// below are guarded - it matches a function_exists() check against
		// the exact function name, anywhere in the file.
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', [ self::class, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ self::class, 'register' ] );
	}

	public static function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Forms', 'localform' ),
				'description' => __( 'Reading and building LocalForm forms.', 'localform' ),
			]
		);
	}

	/**
	 * The three abilities, in the order a caller uses them: find a form, read
	 * it, write it back.
	 */
	public static function register(): void {
		wp_register_ability(
			'localform/list-forms',
			[
				'label'               => __( 'List LocalForm forms', 'localform' ),
				'description'         => __( 'Lists every form with its slug, title and status. Use the slug to fetch or save a form.', 'localform' ),
				'category'            => self::CATEGORY,
				// No input schema at all, deliberately. Declaring one with an
				// empty `properties` map encodes as `properties: []` in JSON,
				// which Gemini rejects outright; declaring one *without*
				// properties is worse still, because a model then calls the
				// function with no arguments and the Abilities API rejects the
				// resulting null for not being an object. A tool that takes
				// nothing should say it takes nothing.
				'output_schema'       => [
					'type'  => 'array',
					'items' => [
						'type'       => 'object',
						'properties' => [
							'slug'   => [ 'type' => 'string' ],
							'title'  => [ 'type' => 'string' ],
							'status' => [ 'type' => 'string' ],
							'url'    => [ 'type' => 'string' ],
						],
					],
				],
				'execute_callback'    => [ self::class, 'list_forms' ],
				'permission_callback' => [ self::class, 'can_manage' ],
				'meta'                => [ 'mcp' => [ 'public' => true ] ],
			]
		);

		wp_register_ability(
			'localform/get-form',
			[
				'label'               => __( 'Get a LocalForm form', 'localform' ),
				'description'         => __( 'Returns one form in full: its settings, fields and event details. Edit the returned object and hand it back to localform/save-form.', 'localform' ),
				'category'            => self::CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'slug' => [
							'type'        => 'string',
							'description' => __( 'Slug of the form to read.', 'localform' ),
						],
					],
					'required'   => [ 'slug' ],
				],
				'output_schema'       => self::form_schema(),
				'execute_callback'    => [ self::class, 'get_form' ],
				'permission_callback' => [ self::class, 'can_manage' ],
				'meta'                => [ 'mcp' => [ 'public' => true ] ],
			]
		);

		wp_register_ability(
			'localform/save-form',
			[
				'label'               => __( 'Create or update a LocalForm form', 'localform' ),
				'description'         => __( 'Creates a form, or replaces the existing form with the same slug (its submissions are kept). Also creates or updates the public page the form is served on.', 'localform' ),
				'category'            => self::CATEGORY,
				'input_schema'        => self::form_schema(),
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'slug'    => [ 'type' => 'string' ],
						'created' => [ 'type' => 'boolean' ],
						'url'     => [ 'type' => 'string' ],
					],
				],
				'execute_callback'    => [ self::class, 'save_form' ],
				'permission_callback' => [ self::class, 'can_manage' ],
				'meta'                => [ 'mcp' => [ 'public' => true ] ],
			]
		);
	}

	/**
	 * The names of the abilities registered here, for a caller that wants to
	 * hand exactly this set to an AI client.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return [ 'localform/list-forms', 'localform/get-form', 'localform/save-form' ];
	}

	/**
	 * Building and configuring forms is what the builder screen does, so the
	 * abilities require exactly what that screen requires.
	 */
	public static function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE );
	}

	/**
	 * @return array<string, mixed> List of forms, newest first.
	 */
	public static function list_forms(): array {
		return array_map(
			static fn( object $form ): array => [
				'slug'   => (string) $form->slug,
				'title'  => (string) $form->title,
				'status' => (string) $form->status,
				'url'    => (string) get_permalink( (int) $form->page_id ),
			],
			Form::all( [ 'limit' => 500 ] )
		);
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_form( array $input ) {
		$form = Form::get_by_slug( sanitize_title( (string) ( $input['slug'] ?? '' ) ) );

		if ( ! $form ) {
			return new \WP_Error( 'localform_not_found', __( 'No form with that slug.', 'localform' ) );
		}

		$entry = [];
		foreach ( (array) $form as $column => $value ) {
			// Nullable columns come back as null, which matches no type in the
			// schema. Leaving them out says the same thing - save_form's
			// sanitizers default a missing column exactly as they do a null one.
			if ( ! in_array( $column, self::SKIPPED_COLUMNS, true ) && null !== $value ) {
				$entry[ $column ] = $value;
			}
		}

		// `payment_price` is a decimal(10,2) column, and wpdb hands every column
		// back as a string - so left alone the schema's `number` goes out as
		// "25.00". A consumer that infers types from what it receives then reads
		// the price as text, or as a whole 25 once it coerces, and a rate with
		// cents (6.23) either breaks it or is rounded. Cast it to the float the
		// schema promises; Pro's own rates are already floats.
		if ( isset( $entry['payment_price'] ) ) {
			$entry['payment_price'] = (float) $entry['payment_price'];
		}

		// The same filter the export uses, so an add-on's per-form settings
		// (event dates, event prices) come along without knowing about this.
		return (array) apply_filters( 'localform_backup_form', $entry, $form );
	}

	/**
	 * @param array<string, mixed> $input Ability input - one form entry.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function save_form( array $input ) {
		$slug = sanitize_title( (string) ( $input['slug'] ?? '' ) ) ?: sanitize_title( (string) ( $input['title'] ?? '' ) );

		if ( '' === $slug ) {
			return new \WP_Error( 'localform_invalid', __( 'A form needs a title.', 'localform' ) );
		}

		$input['slug'] = $slug;
		$existing      = Form::get_by_slug( $slug );
		$existed       = (bool) $existing;

		/**
		 * Filters one form entry on its way into `Backup::import()` from the
		 * save-form ability.
		 *
		 * The import path does not fire `localform_form_data`, so an add-on
		 * that builds a field of its own in the builder gets its chance here
		 * instead - otherwise a caller who asks for the feature by name would
		 * get the setting stored but no field to go with it.
		 *
		 * @param array<string, mixed> $input       The form entry.
		 * @param int                  $existing_id Id of the form this slug already
		 *                                          belongs to, or 0 when creating.
		 */
		$input = (array) apply_filters( 'localform_ability_form_input', $input, $existing ? (int) $existing->id : 0 );

		try {
			// Submissions off: this is a builder call, not a restore, and an
			// existing form's responses must survive being reconfigured.
			$result = Backup::import(
				[
					'format'  => Backup::FORMAT,
					'version' => Backup::FORMAT_VERSION,
					'forms'   => [ $input ],
				],
				[
					'mode'        => 'replace',
					'submissions' => false,
					'settings'    => false,
				]
			);
		} catch ( \Exception $e ) {
			return new \WP_Error( 'localform_save_failed', $e->getMessage() );
		}

		if ( ! empty( $result['failed'] ) ) {
			return new \WP_Error( 'localform_save_failed', __( 'The form could not be saved. Check that it has a title and at least one field.', 'localform' ) );
		}

		$saved = Form::get_by_slug( $slug );

		return [
			'slug'    => $saved ? (string) $saved->slug : $slug,
			'created' => ! $existed,
			'url'     => $saved ? (string) get_permalink( (int) $saved->page_id ) : '',
		];
	}

	/**
	 * The form entry as JSON Schema. Field types are read from the registry
	 * rather than listed here, so a type added by an add-on shows up in the
	 * schema for free.
	 *
	 * ponytail: the long tail of columns - style_settings, custom_fields,
	 * notifications, tags - is described but left unconstrained. They pass
	 * through Form::save()'s sanitizers either way, and schemaing them here
	 * would be a second copy of rules that already live there.
	 *
	 * @return array<string, mixed>
	 */
	public static function form_schema(): array {
		$schema = [
			'type'       => 'object',
			'properties' => [
				'title'               => [
					'type'        => 'string',
					'description' => __( 'Form title. Required.', 'localform' ),
				],
				'slug'                => [
					'type'        => 'string',
					'description' => __( 'URL slug. Saving an existing slug replaces that form; omit it to derive one from the title.', 'localform' ),
				],
				'description'         => [ 'type' => 'string' ],
				'status'              => [
					'type' => 'string',
					'enum' => [ 'publish', 'draft' ],
				],
				'fields'              => [
					'type'        => 'array',
					'description' => __( 'The form, in order. Keep each field id stable across saves: add-ons reference them.', 'localform' ),
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'id'          => [
								'type'        => 'string',
								'description' => __( 'Stable identifier. Omit on a new field and one is generated.', 'localform' ),
							],
							'type'        => [
								'type' => 'string',
								'enum' => array_values( Form::allowed_field_types() ),
							],
							'name'        => [
								'type'        => 'string',
								'description' => __( 'Key the answer is stored and sent under. Required except on text_block, image_block and section.', 'localform' ),
							],
							'label'       => [ 'type' => 'string' ],
							'required'    => [ 'type' => 'boolean' ],
							'placeholder' => [ 'type' => 'string' ],
							'options'     => [
								'type'        => 'array',
								'description' => __( 'Choices for dropdown, radio and checkbox, and the columns of a grid or checkbox_grid.', 'localform' ),
								'items'       => [ 'type' => 'string' ],
							],
							'content'     => [
								'type'        => 'string',
								'description' => __( 'Body of a text_block or section. Limited HTML allowed.', 'localform' ),
							],

							// A matrix question - likert, grid or
							// checkbox_grid - asks the same thing about
							// several statements. Statements may be given as
							// plain wording; ids are generated for the ones
							// that have none, and answers are stored against
							// them.
							'matrix_rows'   => [
								'type'        => 'array',
								'description' => __( 'Statements for a likert, grid, checkbox_grid, ranking or allocation question, one per row, up to 20. Plain strings, or objects with `id` and `label` - keep an existing id to reword a statement without losing the answers already collected. A grid takes its columns from `options`, a likert from its scale, a ranking from how many statements there are, and an allocation has none.', 'localform' ),
								// Both shapes, because both are real: a caller may
								// write plain strings, and get_form hands back the
								// stored {id, label} records. Declaring only strings
								// made WordPress 7.2's execute() path - which
								// validates input and output against this schema
								// before the callbacks run - reject every matrix
								// question with ability_invalid_input/output.
								'items'       => [
									'anyOf' => [
										[ 'type' => 'string' ],
										[
											'type'       => 'object',
											'properties' => [
												'id'    => [
													'type'        => 'string',
													'description' => __( 'Stable row identifier. Omit on a new statement and one is generated.', 'localform' ),
												],
												'label' => [ 'type' => 'string' ],
											],
										],
									],
								],
							],
							'likert_scale'  => [
								'type'        => 'string',
								'description' => __( 'Scale a likert question is asked on: agreement, frequency, satisfaction, importance, likelihood, or custom with likert_labels.', 'localform' ),
							],
							'likert_points' => [
								'type'        => 'integer',
								'description' => __( 'Points on a preset likert scale: 3, 4, 5 or 7. Defaults to 5.', 'localform' ),
							],
							'likert_labels' => [
								'type'        => 'array',
								'description' => __( 'Labels for a custom likert scale, lowest first.', 'localform' ),
								'items'       => [ 'type' => 'string' ],
							],
							'allocation_total' => [
								'type'        => 'integer',
								'description' => __( 'What an allocation question shares out across its statements. Defaults to 100; an answer has to add up to exactly this.', 'localform' ),
							],
							'allocation_unit'  => [
								'type'        => 'string',
								'description' => __( 'What an allocation question is counted in, e.g. "points". Shown beside each box.', 'localform' ),
							],
							'min_value'        => [
								'type'        => 'number',
								'description' => __( 'Lowest accepted value on a number question, and the low end of a slider.', 'localform' ),
							],
							'max_value'        => [
								'type'        => 'number',
								'description' => __( 'Highest accepted value on a number question, and the high end of a slider.', 'localform' ),
							],
							'number_step'      => [
								'type'        => 'number',
								'description' => __( 'Accepted values on a number question go up in steps of this size, counted from min_value (or 0). E.g. 500 accepts 500, 1000, 1500. Leave out for any number.', 'localform' ),
							],
							'slider_step'      => [
								'type'        => 'number',
								'description' => __( 'How far a slider moves at a time. Defaults to 1.', 'localform' ),
							],
							'slider_min_label' => [
								'type'        => 'string',
								'description' => __( 'Wording printed under the low end of a slider.', 'localform' ),
							],
							'slider_max_label' => [
								'type'        => 'string',
								'description' => __( 'Wording printed under the high end of a slider.', 'localform' ),
							],

							// The answer key. Only read on a gradable type
							// (radio, dropdown, checkbox, text, number), and
							// only marked when the form's `quiz.enabled` is on.
							'quiz_answers'  => [
								'type'        => 'array',
								'description' => __( 'Accepted answers. On radio, dropdown and checkbox these must be options of this question; listing several on a radio or dropdown accepts any of them, while a checkbox is only correct when the full set is selected. On text they are matched ignoring capitals and surrounding spaces, on number as numbers. Omit to ask the question without marking it.', 'localform' ),
								'items'       => [ 'type' => 'string' ],
							],
							'quiz_points'   => [
								'type'        => 'number',
								'description' => __( 'What a correct answer is worth. Defaults to 1.', 'localform' ),
							],
							'quiz_feedback' => [
								'type'        => 'string',
								'description' => __( 'Explanation shown with this question in the result, when the form shows its answers.', 'localform' ),
							],
						],
						'required'   => [ 'type' ],
					],
				],
				'success_message'     => [ 'type' => 'string' ],
				'submit_label'        => [
					'type'        => 'string',
					'description' => __( 'What this form\'s submit button says. Empty follows the site-wide label under LocalForm > Settings, which is "Register" unless that was changed.', 'localform' ),
				],
				'redirect_url'        => [ 'type' => 'string' ],
				'webhook_url'         => [ 'type' => 'string' ],
				'disable_default_webhook' => [
					'type'        => 'boolean',
					'description' => __( 'True stops this form falling back to the default webhook URL under LocalForm > Settings when it has no webhook_url of its own. False (the default) keeps the fallback.', 'localform' ),
				],
				'save_submissions'    => [ 'type' => 'boolean' ],
				'max_submissions'     => [ 'type' => 'integer' ],
				'registration_opens'  => [
					'type'        => 'string',
					'description' => __( 'Y-m-d H:i:s. Before this the form shows its closed message.', 'localform' ),
				],
				'registration_closes' => [
					'type'        => 'string',
					'description' => __( 'Y-m-d H:i:s.', 'localform' ),
				],
				'accepting_responses' => [
					'type'        => 'boolean',
					'description' => __( 'False closes the form now, whatever its dates say. True is the default.', 'localform' ),
				],
				'access'              => [
					'type'        => 'string',
					'enum'        => [ 'public', 'members', 'roles' ],
					'description' => __( 'Who may fill the form in. "public" (the default) is anyone with the link; "members" is anyone signed in to this site, whatever their role; "roles" is only the roles listed in access_roles. On anything but public, each response records which account left it, and anyone who can manage forms is let through so the form can still be previewed.', 'localform' ),
				],
				'access_roles'        => [
					'type'        => 'array',
					'items'       => [ 'type' => 'string' ],
					'description' => __( 'Role slugs allowed to fill the form in, e.g. ["editor","subscriber"]. Only read when access is "roles"; an empty list there behaves like "members".', 'localform' ),
				],
				'access_message'      => [
					'type'        => 'string',
					'description' => __( 'Shown instead of the form to somebody who may not fill it in. Leave empty for the default wording.', 'localform' ),
				],
				'closed_message'      => [ 'type' => 'string' ],

				// The single event, on the forms table itself.
				'event_date'          => [
					'type'        => 'string',
					'description' => __( 'Y-m-d. The event this form registers people for.', 'localform' ),
				],
				'event_time'          => [
					'type'        => 'string',
					'description' => __( 'H:i.', 'localform' ),
				],
				'event_location'      => [ 'type' => 'string' ],
				'show_places_left'    => [
					'type'        => 'boolean',
					'description' => __( 'Print "12 places left" with the event facts, counting down as registrations arrive. Needs max_submissions; off by default.', 'localform' ),
				],
				'event_end_date'      => [
					'type'        => 'string',
					'description' => __( 'Y-m-d, for an event running over more than one day. Dropped when it is before event_date.', 'localform' ),
				],
				'event_end_time'      => [
					'type'        => 'string',
					'description' => __( 'H:i. On the event\'s own day it is kept only when there is an event_time before it.', 'localform' ),
				],
				'event_url'           => [
					'type'        => 'string',
					'description' => __( 'Where an online event is joined. Sent to registrants in their confirmation and calendar file, never shown on the public form page.', 'localform' ),
				],
				'event_organizer'     => [ 'type' => 'string' ],
				'payment_price'       => [
					'type'        => 'number',
					'description' => __( 'Headline price for the event. A decimal amount, not a whole number of currency units: 6.23 is as valid as 25, and is stored to two places.', 'localform' ),
				],
				'show_event_card'     => [ 'type' => 'boolean' ],

				// Quiz mode. The answer key itself lives on the fields above.
				'quiz'                => [
					'type'        => 'object',
					'description' => __( 'Grading. Scores are computed from the answer key on each read, never stored, so changing a key re-marks the responses already collected.', 'localform' ),
					'properties'  => [
						'enabled'      => [
							'type'        => 'boolean',
							'description' => __( 'Whether this form is marked. With it off the answer keys are kept but nothing is graded.', 'localform' ),
						],
						'pass_mark'    => [
							'type'        => 'integer',
							'description' => __( 'Percentage needed to pass, 0-100. 0 reports a score without passing or failing anyone.', 'localform' ),
						],
						'show_score'   => [
							'type'        => 'boolean',
							'description' => __( 'Show the score after submitting.', 'localform' ),
						],
						'show_answers' => [
							'type'        => 'boolean',
							'description' => __( 'Show which answers were right, with the correct one and its explanation.', 'localform' ),
						],
						'email_score'  => [
							'type'        => 'boolean',
							'description' => __( 'Include the score in the confirmation email, when one is sent.', 'localform' ),
						],
					],
				],
			],
			'required'   => [ 'title' ],
		];

		/**
		 * Filters the JSON Schema describing a form for the abilities.
		 *
		 * An add-on that stores per-form settings outside the forms table and
		 * adds them to `localform_backup_form` should describe them here too,
		 * so a caller knows the key exists and what shape it takes.
		 *
		 * @param array<string, mixed> $schema The form entry schema.
		 */
		return (array) apply_filters( 'localform_ability_form_schema', $schema );
	}
}
