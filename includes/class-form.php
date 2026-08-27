<?php
/**
 * Form storage.
 *
 * Every query below runs against the plugin's own `{prefix}localform_forms` table
 * (plus the submission and webhook tables when a form is deleted): the names are
 * built from the site prefix plus a plugin constant, so they can never be
 * placeholders; all user-supplied values go through $wpdb->prepare(), and ORDER BY
 * parts are matched against a hard-coded allow-list first. There is no core API
 * for a custom table and no object cache to consult, so the direct call and
 * no-caching sniffs are silenced for the whole file rather than on each of a dozen
 * otherwise identical lines.
 *
 * @package LocalForm
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace LocalForm;

class Form {

	/**
	 * Form keys written through a rich-text editor in the admin, and therefore
	 * kept as their safe HTML subset (wp_kses_post) rather than flattened to
	 * plain text when a request is sanitized.
	 *
	 * Every path that writes a form names this list - the builder's own save
	 * in Admin::save_form(), and Backup::import(), which is also what the
	 * save-form ability goes through - so a form that was typed and a form
	 * that was imported agree on what survives. Nothing a visitor submits is
	 * ever sanitized against it: Submission_Handler passes no rich-text keys
	 * at all, so an answer can never arrive as markup. Each of these is
	 * escaped with wp_kses_post() again on output.
	 *
	 * @var list<string>
	 */
	public const RICH_TEXT_KEYS = [ 'description', 'content', 'success_message', 'closed_message' ];

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . LOCALFORM_TABLE_FORMS;
	}

	private static function hydrate( object $row ): object {
		$row->fields         = json_decode( (string) $row->fields, true ) ?: [];
		$row->style_settings = json_decode( (string) $row->style_settings, true ) ?: [];
		$row->custom_fields  = json_decode( (string) $row->custom_fields, true ) ?: [];
		$row->tags           = json_decode( (string) $row->tags, true ) ?: [];
		$row->notifications  = json_decode( (string) ( $row->notifications ?? '' ), true ) ?: [];
		return $row;
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );

		return $row ? self::hydrate( $row ) : null;
	}

	public static function get_by_slug( string $slug ): ?object {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s", $slug ) );

		return $row ? self::hydrate( $row ) : null;
	}

	public static function get_by_page_id( int $page_id ): ?object {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE page_id = %d", $page_id ) );

		return $row ? self::hydrate( $row ) : null;
	}

	public static function all( array $args = [] ): array {
		global $wpdb;
		$table = self::table();

		$defaults = [
			'orderby' => 'id',
			'order'   => 'DESC',
			'limit'   => 100,
			'offset'  => 0,
		];
		$args     = wp_parse_args( $args, $defaults );

		$orderby = in_array( $args['orderby'], [ 'id', 'title', 'created_at', 'updated_at' ], true ) ? $args['orderby'] : 'id';
		$order   = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';
		$limit   = max( 1, (int) $args['limit'] );
		$offset  = max( 0, (int) $args['offset'] );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		foreach ( $results as $row ) {
			self::hydrate( $row );
		}

		return $results ?: [];
	}

	/**
	 * How many forms exist, regardless of status.
	 *
	 * @return int
	 */
	public static function count(): int {
		global $wpdb;
		$table = self::table();

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	public static function save( array $data, ?int $id = null ): int {
		global $wpdb;
		$table = self::table();

		$fields = [
			'title'             => sanitize_text_field( $data['title'] ?? '' ),
			'description'       => wp_kses_post( $data['description'] ?? '' ),
			'slug'              => sanitize_title( $data['slug'] ?? '' ),
			'fields'            => wp_json_encode( self::sanitize_fields( (array) ( $data['fields'] ?? [] ) ) ),
			'success_message'   => wp_kses_post( $data['success_message'] ?? __( 'Thank you for your registration.', 'localform' ) ),
			'webhook_url'       => ! empty( $data['webhook_url'] ) ? esc_url_raw( $data['webhook_url'] ) : null,
			'save_submissions'  => isset( $data['save_submissions'] ) ? (int) (bool) $data['save_submissions'] : 1,
			'use_theme_style'   => isset( $data['use_theme_style'] ) ? (int) (bool) $data['use_theme_style'] : 0,
			'show_event_card'   => isset( $data['show_event_card'] ) ? (int) (bool) $data['show_event_card'] : 1,
			'style_settings'    => wp_json_encode( self::sanitize_style_settings( (array) ( $data['style_settings'] ?? [] ) ) ),
			'custom_fields'     => wp_json_encode( self::sanitize_custom_fields( $data['custom_fields'] ?? [] ) ),
			'tags'              => wp_json_encode( self::sanitize_tags( (array) ( $data['tags'] ?? [] ) ) ),
			'event_date'        => ! empty( $data['event_date'] ) ? sanitize_text_field( $data['event_date'] ) : null,
			'event_time'        => ! empty( $data['event_time'] ) ? sanitize_text_field( $data['event_time'] ) : null,
			'event_location'    => ! empty( $data['event_location'] ) ? sanitize_text_field( $data['event_location'] ) : null,
			'event_organizer'   => ! empty( $data['event_organizer'] ) ? sanitize_text_field( $data['event_organizer'] ) : null,
			'payment_price'     => isset( $data['payment_price'] ) && is_numeric( $data['payment_price'] ) ? (float) $data['payment_price'] : null,
			'max_submissions'   => ! empty( $data['max_submissions'] ) && (int) $data['max_submissions'] > 0 ? (int) $data['max_submissions'] : null,
			'registration_opens'  => self::sanitize_datetime( $data['registration_opens'] ?? '' ),
			'registration_closes' => self::sanitize_datetime( $data['registration_closes'] ?? '' ),
			'closed_message'    => wp_kses_post( $data['closed_message'] ?? '' ),
			'notifications'     => wp_json_encode( self::sanitize_notifications( (array) ( $data['notifications'] ?? [] ) ) ),
			'redirect_url'      => ! empty( $data['redirect_url'] ) ? esc_url_raw( $data['redirect_url'] ) : null,
			// NULL means "no choice made": the form follows the global default.
			'light_mode'        => ( ! isset( $data['light_mode'] ) || '' === $data['light_mode'] ) ? null : (int) (bool) $data['light_mode'],
			'status'            => in_array( $data['status'] ?? '', [ 'publish', 'draft' ], true ) ? $data['status'] : 'publish',
		];

		if ( empty( $fields['title'] ) ) {
			throw new \Exception( esc_html__( 'Form title is required.', 'localform' ) );
		}

		if ( empty( $fields['slug'] ) ) {
			$fields['slug'] = sanitize_title( $fields['title'] );
		}

		// Ensure unique slug.
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id != %d", $fields['slug'], (int) $id ) );
		if ( $existing ) {
			$fields['slug'] .= '-' . wp_rand( 1000, 9999 );
		}

		if ( $id ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", $id ) );
			if ( ! $exists ) {
				throw new \Exception( esc_html__( 'Form not found.', 'localform' ) );
			}

			$result = $wpdb->update( $table, $fields, [ 'id' => $id ] );
			if ( false === $result ) {
				throw new \Exception( esc_html__( 'Failed to update the form in the database.', 'localform' ) );
			}
			return $id;
		}

		$result = $wpdb->insert( $table, $fields );
		if ( false === $result || ! $wpdb->insert_id ) {
			throw new \Exception( esc_html__( 'Failed to save the form in the database.', 'localform' ) );
		}
		return (int) $wpdb->insert_id;
	}

	public static function duplicate( int $id ): int {
		$form = self::get( $id );
		if ( ! $form ) {
			throw new \Exception( esc_html__( 'Form not found.', 'localform' ) );
		}

		$data = [
			'title'             => $form->title . ' ' . __( '(Copy)', 'localform' ),
			'description'       => $form->description ?? '',
			'slug'              => $form->slug . '-' . __( 'copy', 'localform' ),
			'fields'            => $form->fields,
			'success_message'   => $form->success_message,
			'webhook_url'       => $form->webhook_url,
			'save_submissions'  => (bool) $form->save_submissions,
			'use_theme_style'   => (bool) $form->use_theme_style,
			'style_settings'    => $form->style_settings,
			'custom_fields'     => $form->custom_fields,
			'tags'              => $form->tags,
			'show_event_card'   => isset( $form->show_event_card ) ? (bool) $form->show_event_card : true,
			'event_date'        => $form->event_date,
			'event_time'        => $form->event_time ?? null,
			'event_location'    => $form->event_location ?? null,
			'event_organizer'   => $form->event_organizer ?? null,
			'payment_price'     => $form->payment_price,
			'max_submissions'   => $form->max_submissions ?? null,
			'registration_opens'  => $form->registration_opens ?? '',
			'registration_closes' => $form->registration_closes ?? '',
			'closed_message'    => $form->closed_message ?? '',
			'notifications'     => $form->notifications ?? [],
			'redirect_url'      => $form->redirect_url ?? '',
			'light_mode'        => $form->light_mode ?? null,
			'status'            => 'draft',
		];

		$new_id = self::save( $data );
		Page::create_or_update( $new_id, $data['slug'] );

		/**
		 * Fires after a form was duplicated.
		 *
		 * Lets an add-on copy whatever per-form settings it keeps outside the
		 * forms table onto the new form.
		 *
		 * @since 1.5.0
		 *
		 * @param int $new_id      The new form's ID.
		 * @param int $source_id   The form that was copied.
		 */
		do_action( 'localform_form_duplicated', $new_id, $id );

		return $new_id;
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		$table = self::table();

		$form = self::get( $id );
		if ( ! $form ) {
			return false;
		}

		if ( $form->page_id ) {
			wp_delete_post( $form->page_id, true );
		}

		$wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );

		$submissions_table = $wpdb->prefix . LOCALFORM_TABLE_SUBMISSIONS;
		$webhook_table     = $wpdb->prefix . LOCALFORM_TABLE_WEBHOOK_LOGS;

		$wpdb->delete( $submissions_table, [ 'form_id' => $id ], [ '%d' ] );
		$wpdb->delete( $webhook_table, [ 'form_id' => $id ], [ '%d' ] );

		/**
		 * Fires after a form and its submissions were deleted.
		 *
		 * Lets an add-on clean up per-form settings it keeps outside the forms
		 * table.
		 *
		 * @since 1.5.0
		 *
		 * @param int $id The deleted form's ID.
		 */
		do_action( 'localform_form_deleted', $id );

		return true;
	}

	public static function update_page_id( int $form_id, int $page_id ): void {
		global $wpdb;
		$table = self::table();
		$wpdb->update( $table, [ 'page_id' => $page_id ], [ 'id' => $form_id ] );
	}

	public static function sanitize_custom_fields( array $custom_fields ): array {
		$sanitized = [];
		foreach ( $custom_fields as $key => $value ) {
			$key = sanitize_key( $key );
			if ( $key === '' ) {
				continue;
			}
			$sanitized[ $key ] = sanitize_text_field( $value );
		}
		return $sanitized;
	}

	/**
	 * Normalize a datetime coming from a datetime-local input ("Y-m-d\TH:i")
	 * or an already-stored MySQL datetime into "Y-m-d H:i:s" (site-local
	 * time), or null when empty/unparseable.
	 */
	public static function sanitize_datetime( string $value ): ?string {
		$value = str_replace( 'T', ' ', trim( sanitize_text_field( $value ) ) );
		if ( '' === $value ) {
			return null;
		}

		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	public static function sanitize_notifications( array $notifications ): array {
		return [
			'admin_enabled'        => ! empty( $notifications['admin_enabled'] ),
			'admin_email'          => sanitize_email( $notifications['admin_email'] ?? '' ),
			'confirmation_enabled' => ! empty( $notifications['confirmation_enabled'] ),
			'confirmation_field'   => sanitize_key( $notifications['confirmation_field'] ?? '' ),
			'confirmation_subject' => sanitize_text_field( $notifications['confirmation_subject'] ?? '' ),
			'confirmation_message' => sanitize_textarea_field( $notifications['confirmation_message'] ?? '' ),
			'confirmation_ics'     => ! empty( $notifications['confirmation_ics'] ),
		];
	}

	/**
	 * Whether the builder shows this form's settings in light mode, with the
	 * delivery details - webhook URL, redirect URL and custom fields - hidden.
	 *
	 * A form that never made a choice of its own (light_mode NULL, which is
	 * every form until it is saved once) follows the site-wide default, so
	 * changing that default moves all of them at once.
	 *
	 * @param object|null $form The form record, or null for a form being created.
	 */
	public static function is_light_mode( ?object $form ): bool {
		$choice = $form->light_mode ?? null;

		return null === $choice ? Settings::default_light_mode() : (bool) $choice;
	}

	/**
	 * Whether a form currently accepts submissions, and why not.
	 *
	 * The capacity check only applies when submissions are saved - in
	 * webhook-only mode there is no local count to compare against.
	 *
	 * @return array{open: bool, reason: string|null} Reason is one of
	 *               'not_open', 'closed', 'full', or null when open.
	 */
	public static function is_accepting( object $form ): array {
		$now       = current_time( 'mysql' );
		$accepting = [ 'open' => true, 'reason' => null ];

		if ( ! empty( $form->registration_opens ) && $now < $form->registration_opens ) {
			$accepting = [ 'open' => false, 'reason' => 'not_open' ];
		} elseif ( ! empty( $form->registration_closes ) && $now >= $form->registration_closes ) {
			$accepting = [ 'open' => false, 'reason' => 'closed' ];
		} elseif ( ! empty( $form->max_submissions ) && ! empty( $form->save_submissions )
			&& Submission::count_by_form( (int) $form->id ) >= (int) $form->max_submissions ) {
			$accepting = [ 'open' => false, 'reason' => 'full' ];
		}

		/**
		 * Filters whether a form is currently accepting submissions.
		 *
		 * The filter has the final say, including over the checks above: it
		 * runs whatever they decided, so a callback can reopen a form core
		 * closed as well as close one core left open. That matters for a rule
		 * core cannot know about - an add-on that only counts registrations
		 * somebody actually paid for, say, where core's own count of stored
		 * responses is the wrong number to compare against the maximum.
		 *
		 * @since 0.6.0
		 *
		 * @param array  $accepting ['open' => bool, 'reason' => string|null].
		 * @param object $form      The form record.
		 */
		return (array) apply_filters( 'localform_is_accepting', $accepting, $form );
	}

	/**
	 * A stored "H:i" event time shown in the site's own time format
	 * (Settings → General), so times read the way the rest of the site does.
	 *
	 * Only for display - stored and delivered values stay "H:i".
	 */
	public static function format_time( string $time ): string {
		$time = trim( $time );
		if ( '' === $time ) {
			return '';
		}

		// Any date will do; only the time part is formatted.
		$formatted = mysql2date( get_option( 'time_format' ), '2000-01-01 ' . $time );

		return $formatted ?: $time;
	}

	/**
	 * An amount as visitors should read it: the site's currency
	 * (Settings → General) in front of the localized number.
	 */
	public static function format_price( float $amount ): string {
		return Settings::get_currency() . ' ' . number_format_i18n( $amount, 2 );
	}

	/**
	 * Message shown (and returned on submit attempts) when a form is not
	 * accepting submissions. The per-form closed message wins when set.
	 */
	public static function closed_message( object $form, ?string $reason ): string {
		if ( ! empty( $form->closed_message ) ) {
			return $form->closed_message;
		}

		switch ( $reason ) {
			case 'not_open':
				return sprintf(
					/* translators: %s: date and time registration opens */
					__( 'Registration opens on %s.', 'localform' ),
					mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $form->registration_opens )
				);
			case 'full':
				return __( 'This event is fully booked.', 'localform' );
			case 'closed':
			default:
				return __( 'Registration is closed.', 'localform' );
		}
	}

	/**
	 * Reduce a form's presentation settings to the closed vocabulary the
	 * renderers accept: four hex colors, two booleans, a URL, and a font
	 * family/size from the allow-lists.
	 *
	 * Runs here, in save(), rather than only in the builder's own POST
	 * handler, because the builder is not the only writer: a restored backup,
	 * the `localform/save-form` ability an MCP or AI client calls, and any
	 * add-on calling save() directly all land in the same column. Values from
	 * those paths reach an inline `style` attribute in the admin and a
	 * stylesheet rule on the front end, where escaping stops a value breaking
	 * out of the attribute but not a value smuggling extra CSS declarations
	 * into it. Anything unrecognized is dropped, so the renderer's fallback
	 * applies.
	 *
	 * @param array $settings Raw style settings.
	 * @return array Sanitized settings, unknown keys removed.
	 */
	public static function sanitize_style_settings( array $settings ): array {
		$output = [];

		foreach ( [ 'primary_color', 'background_color', 'card_color', 'text_color' ] as $color ) {
			if ( ! isset( $settings[ $color ] ) ) {
				continue;
			}
			$sanitized = sanitize_hex_color( is_string( $settings[ $color ] ) ? $settings[ $color ] : '' );
			if ( $sanitized ) {
				$output[ $color ] = $sanitized;
			}
		}

		// Presence is preserved rather than defaulted: an absent flag means
		// "no choice recorded", which the renderers already read as their own
		// default (logo off, footer on). Inventing a value here would answer
		// that question on the caller's behalf.
		foreach ( [ 'show_logo', 'show_footer' ] as $flag ) {
			if ( array_key_exists( $flag, $settings ) ) {
				$output[ $flag ] = ! empty( $settings[ $flag ] );
			}
		}

		if ( ! empty( $settings['background_image'] ) && is_string( $settings['background_image'] ) ) {
			$image = esc_url_raw( $settings['background_image'] );
			if ( '' !== $image ) {
				$output['background_image'] = $image;
			}
		}

		if ( in_array( $settings['font_family'] ?? '', Fonts::allowed_slugs(), true ) ) {
			$output['font_family'] = $settings['font_family'];
		}

		if ( in_array( $settings['font_size'] ?? '', [ 'sm', 'md', 'lg' ], true ) ) {
			$output['font_size'] = $settings['font_size'];
		}

		return $output;
	}

	public static function sanitize_tags( array $tags ): array {
		$sanitized = [];
		foreach ( $tags as $tag ) {
			$tag = sanitize_text_field( (string) $tag );
			if ( '' === $tag || in_array( $tag, $sanitized, true ) ) {
				continue;
			}
			$sanitized[] = $tag;
		}
		return $sanitized;
	}

	/**
	 * Distinct tags across all forms, for filter dropdowns and tag-input
	 * suggestions. Reads every form's tags column - fine at plugin scale,
	 * no separate tags table is warranted.
	 */
	public static function all_tags(): array {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_col( "SELECT tags FROM {$table} WHERE tags IS NOT NULL AND tags != ''" );

		$tags = [];
		foreach ( $rows as $row ) {
			$decoded = json_decode( (string) $row, true );
			if ( is_array( $decoded ) ) {
				$tags = array_merge( $tags, $decoded );
			}
		}

		$tags = array_unique( $tags );
		sort( $tags, SORT_NATURAL | SORT_FLAG_CASE );

		return $tags;
	}

	public static function sanitize_fields( array $fields ): array {
		$sanitized = [];
		$order     = 0;
		foreach ( $fields as $field ) {
			$type      = in_array( $field['type'] ?? '', self::allowed_field_types(), true ) ? $field['type'] : 'text';
			$is_static = in_array( $type, self::static_field_types(), true );
			$field_id  = sanitize_text_field( $field['id'] ?? '' ) ?: uniqid( 'field_' );

			// Static blocks (text/image) have no submitted value, so they don't
			// need a user-provided database field name - derive a stable one
			// from their own id instead of requiring one.
			$name = $is_static ? $type . '_' . $field_id : sanitize_key( $field['name'] ?? '' );

			if ( ! $is_static && '' === $name ) {
				continue;
			}

			$clean = [
				'id'          => $field_id,
				'label'       => sanitize_text_field( $field['label'] ?? '' ),
				'name'        => $name,
				'type'        => $type,
				'required'    => $is_static ? false : ! empty( $field['required'] ),
				'placeholder' => sanitize_text_field( $field['placeholder'] ?? '' ),
				'options'     => isset( $field['options'] ) ? array_map( 'sanitize_text_field', (array) $field['options'] ) : [],
				'content'     => in_array( $type, [ 'text_block', 'section', 'consent' ], true ) ? wp_kses_post( $field['content'] ?? '' ) : '',
				'images'      => 'image_block' === $type ? array_values( array_unique( array_filter( array_map( 'absint', (array) ( $field['images'] ?? [] ) ) ) ) ) : [],
				// Order is derived from array position, not trusted client input.
				'order'       => $order++,
			];

			if ( 'number' === $type ) {
				$min = $field['min_value'] ?? '';
				$max = $field['max_value'] ?? '';
				if ( '' !== $min && is_numeric( $min ) ) {
					$clean['min_value'] = (float) $min;
				}
				if ( '' !== $max && is_numeric( $max ) ) {
					$clean['max_value'] = (float) $max;
				}
			}

			if ( 'rating' === $type ) {
				$min = $field['rating_min'] ?? '';
				$max = $field['rating_max'] ?? '';

				$clean['rating_min'] = ( '' !== $min && is_numeric( $min ) ) ? (float) max( 0, min( 9, (float) $min ) ) : 1.0;
				$clean['rating_max'] = ( '' !== $max && is_numeric( $max ) ) ? (float) max( 1, min( 10, (float) $max ) ) : 5.0;
				if ( $clean['rating_max'] <= $clean['rating_min'] ) {
					$clean['rating_max'] = $clean['rating_min'] + 1;
				}
				$clean['rating_style'] = in_array( $field['rating_style'] ?? '', [ 'numbers', 'stars' ], true ) ? $field['rating_style'] : 'numbers';
			}

			if ( 'date_range' === $type ) {
				$clean['date_range_both_required'] = ! isset( $field['date_range_both_required'] ) || ! empty( $field['date_range_both_required'] );
			}

			/**
			 * Filters a field definition after core sanitization, before it is
			 * persisted. Lets an add-on carry extra per-type config (e.g. a
			 * date field's min/max) - the add-on MUST sanitize any raw value
			 * it copies over from $field.
			 *
			 * @since 0.6.0
			 *
			 * @param array  $clean Sanitized field definition.
			 * @param array  $field Raw (unsanitized) field input.
			 * @param string $type  Field type slug.
			 */
			$sanitized[] = (array) apply_filters( 'localform_sanitize_field', $clean, $field, $type );
		}

		usort( $sanitized, fn( $a, $b ) => $a['order'] <=> $b['order'] );

		return $sanitized;
	}

	public static function allowed_field_types(): array {
		$types = [ 'text', 'email', 'phone', 'dropdown', 'radio', 'number', 'checkbox', 'consent', 'date', 'date_range', 'rating', 'textarea', 'text_block', 'image_block', 'section' ];

		/**
		 * Filters the list of field types available in the form builder.
		 *
		 * A Pro add-on appends its own type slugs here. Any added type must
		 * also handle the `localform_sanitize_field`, `localform_render_field`
		 * and `localform_validate_field` extension points, or it will fall
		 * back to plain-text behavior.
		 *
		 * @since 0.6.0
		 *
		 * @param string[] $types Field type slugs.
		 */
		return apply_filters( 'localform_field_types', $types );
	}

	/**
	 * Field types that display static content instead of collecting a
	 * submitted value (no name/required/validation, nothing stored in
	 * submission data).
	 */
	public static function static_field_types(): array {
		/**
		 * Filters the list of static (non-input) field types.
		 *
		 * Types listed here are rendered but never validated, never included
		 * in submission data, exports or webhook payloads.
		 *
		 * @since 0.6.0
		 *
		 * @param string[] $types Static field type slugs.
		 */
		return apply_filters( 'localform_static_field_types', [ 'text_block', 'image_block', 'section' ] );
	}
}
