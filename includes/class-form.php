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
	public const RICH_TEXT_KEYS = [ 'description', 'content', 'success_message', 'closed_message', 'access_message' ];

	/**
	 * Who may fill a form in.
	 *
	 * - `public`  - anyone with the link. The default, and what every form was
	 *               before there was a choice.
	 * - `members` - anyone signed in to this site, whatever their role.
	 * - `roles`   - only the roles listed in `access_roles`.
	 *
	 * @var list<string>
	 */
	public const ACCESS_MODES = [ 'public', 'members', 'roles' ];

	/**
	 * How many addresses one form's admin notification may be sent to.
	 *
	 * There is a cap at all because this box is reachable by anybody holding
	 * `localform_manage_forms`, which is not necessarily an administrator,
	 * and a list with no ceiling is a mail relay with a text field in front
	 * of it. Ten is the same ceiling Pro's scheduled export mails to, so the
	 * two features answer "how many people can this reach?" the same way.
	 */
	public const MAX_NOTIFICATION_RECIPIENTS = 10;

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
		$row->quiz           = json_decode( (string) ( $row->quiz ?? '' ), true ) ?: [];
		$row->access_roles   = json_decode( (string) ( $row->access_roles ?? '' ), true ) ?: [];
		$row->security       = json_decode( (string) ( $row->security ?? '' ), true ) ?: [];
		return $row;
	}

	/**
	 * Object cache group for form records.
	 *
	 * Every front-end render of a form reads its row, and a form changes far
	 * less often than it is read - so on a site with a persistent object cache
	 * this turns the commonest query the plugin makes into a cache hit. With no
	 * persistent cache behind it, wp_cache_* is per-request memoization, which
	 * still saves the repeat lookups a single render does.
	 */
	private const CACHE_GROUP = 'localform_forms';

	/**
	 * Read a form row through the object cache.
	 *
	 * Keys are salted with the group's last-changed stamp rather than deleted
	 * one by one: any write moves the stamp, so every key derived from the old
	 * one is unreachable at once. That costs a little cache space until the
	 * entries expire, and buys not having to know which keys a write should
	 * have invalidated - the mistake that makes hand-rolled caches serve stale
	 * rows.
	 *
	 * @param string   $key   Cache key, unique within the group before salting.
	 * @param callable $query Runs on a miss; returns the row or null.
	 */
	private static function cached( string $key, callable $query ): ?object {
		$salted = $key . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$cached = wp_cache_get( $salted, self::CACHE_GROUP );

		// A form that does not exist is cached too, as the sentinel below: a
		// page still pointing at a deleted form would otherwise query for it
		// on every request forever.
		if ( 'none' === $cached ) {
			return null;
		}
		if ( is_object( $cached ) ) {
			return $cached;
		}

		$row = $query();
		$row = $row ? self::hydrate( $row ) : null;

		wp_cache_set( $salted, $row ?? 'none', self::CACHE_GROUP );

		return $row;
	}

	/**
	 * Invalidate every cached form row.
	 *
	 * Called by anything that writes to the forms table. Deliberately not
	 * per-form: a save can change a form's slug or its page, which are what
	 * two of the three lookups below are keyed on, so the entry to remove is
	 * not always the one for the id that changed.
	 */
	public static function flush_cache(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	public static function get( int $id ): ?object {
		return self::cached(
			'form:' . $id,
			static function () use ( $id ) {
				global $wpdb;
				$table = self::table();

				return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
			}
		);
	}

	public static function get_by_slug( string $slug ): ?object {
		return self::cached(
			'slug:' . $slug,
			static function () use ( $slug ) {
				global $wpdb;
				$table = self::table();

				return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s", $slug ) );
			}
		);
	}

	public static function get_by_page_id( int $page_id ): ?object {
		return self::cached(
			'page:' . $page_id,
			static function () use ( $page_id ) {
				global $wpdb;
				$table = self::table();

				return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE page_id = %d", $page_id ) );
			}
		);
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

	/**
	 * Reduce arbitrary form data to the columns the forms table actually has,
	 * each value sanitized the way its own column expects it.
	 *
	 * Split out of save() so a caller that wants a sanitized form without
	 * storing one reads the same rules rather than a second copy of them that
	 * can drift. The builder's preview is that caller: it renders unsaved
	 * edits through the front-end renderer a visitor gets, so what it sanitizes
	 * has to be what save() would have sanitized. Nothing here touches the
	 * database or throws - the requirements that only apply to a row about to
	 * be written (a title, a slug nobody else holds) stay in save().
	 *
	 * @param array $data Raw form data.
	 * @return array Column name => sanitized value, JSON-encoded where the column holds JSON.
	 */
	public static function sanitize_columns( array $data ): array {
		$event_end = self::sanitize_event_end( $data );

		return [
			'title'             => sanitize_text_field( $data['title'] ?? '' ),
			'description'       => wp_kses_post( $data['description'] ?? '' ),
			'slug'              => sanitize_title( $data['slug'] ?? '' ),
			'fields'            => wp_json_encode( self::sanitize_fields( (array) ( $data['fields'] ?? [] ) ) ),
			'success_message'   => wp_kses_post( $data['success_message'] ?? __( 'Thank you for your registration.', 'localform' ) ),
			// NULL means "no label of its own": the form follows the one set
			// under Settings, including when that changes. An empty box
			// means the same thing - there is nothing a blank button says
			// that the site-wide label does not say better.
			'submit_label'      => '' !== trim( (string) ( $data['submit_label'] ?? '' ) ) ? sanitize_text_field( $data['submit_label'] ) : null,
			'webhook_url'       => ! empty( $data['webhook_url'] ) ? esc_url_raw( $data['webhook_url'] ) : null,
			// Absent means the form still follows the site-wide address: an
			// import, a template, a restored backup written before this
			// existed and an older API caller are none of them asking to stop
			// delivering.
			'disable_default_webhook' => isset( $data['disable_default_webhook'] ) ? (int) (bool) $data['disable_default_webhook'] : 0,
			'save_submissions'  => isset( $data['save_submissions'] ) ? (int) (bool) $data['save_submissions'] : 1,
			'use_theme_style'   => isset( $data['use_theme_style'] ) ? (int) (bool) $data['use_theme_style'] : 0,
			'show_event_card'   => isset( $data['show_event_card'] ) ? (int) (bool) $data['show_event_card'] : 1,
			'style_settings'    => wp_json_encode( self::sanitize_style_settings( (array) ( $data['style_settings'] ?? [] ) ) ),
			'custom_fields'     => wp_json_encode( self::sanitize_custom_fields( $data['custom_fields'] ?? [] ) ),
			'tags'              => wp_json_encode( self::sanitize_tags( (array) ( $data['tags'] ?? [] ) ) ),
			'event_date'        => ! empty( $data['event_date'] ) ? sanitize_text_field( $data['event_date'] ) : null,
			'event_time'        => ! empty( $data['event_time'] ) ? sanitize_text_field( $data['event_time'] ) : null,
			'event_end_date'    => $event_end['date'],
			'event_end_time'    => $event_end['time'],
			'event_url'         => ! empty( $data['event_url'] ) ? esc_url_raw( $data['event_url'] ) : null,
			'event_location'    => ! empty( $data['event_location'] ) ? sanitize_text_field( $data['event_location'] ) : null,
			'event_organizer'   => ! empty( $data['event_organizer'] ) ? sanitize_text_field( $data['event_organizer'] ) : null,
			'payment_price'     => isset( $data['payment_price'] ) && is_numeric( $data['payment_price'] ) ? (float) $data['payment_price'] : null,
			'max_submissions'   => ! empty( $data['max_submissions'] ) && (int) $data['max_submissions'] > 0 ? (int) $data['max_submissions'] : null,
			'show_places_left'  => isset( $data['show_places_left'] ) ? (int) (bool) $data['show_places_left'] : 0,
			'registration_opens'  => self::sanitize_datetime( $data['registration_opens'] ?? '' ),
			'registration_closes' => self::sanitize_datetime( $data['registration_closes'] ?? '' ),
			// Absent means yes: a form built by an import, a template or an
			// older API caller is one nobody asked to close.
			'accepting_responses' => isset( $data['accepting_responses'] ) ? (int) (bool) $data['accepting_responses'] : 1,
			// Absent means public: a restriction nobody asked for is never
			// added to a form by an import, a template or an older API caller.
			'access'            => self::sanitize_access( $data['access'] ?? '' ),
			'access_roles'      => wp_json_encode( self::sanitize_access_roles( $data['access_roles'] ?? [] ) ),
			'access_message'    => wp_kses_post( $data['access_message'] ?? '' ),
			'closed_message'    => wp_kses_post( $data['closed_message'] ?? '' ),
			'notifications'     => wp_json_encode( self::sanitize_notifications( (array) ( $data['notifications'] ?? [] ) ) ),
			'quiz'              => wp_json_encode( Quiz::sanitize_settings( $data['quiz'] ?? [] ) ),
			'security'          => wp_json_encode( self::sanitize_security( $data['security'] ?? [] ) ),
			'redirect_url'      => ! empty( $data['redirect_url'] ) ? esc_url_raw( $data['redirect_url'] ) : null,
			// NULL means "no choice made": the form follows the global default.
			'light_mode'        => ( ! isset( $data['light_mode'] ) || '' === $data['light_mode'] ) ? null : (int) (bool) $data['light_mode'],
			'status'            => in_array( $data['status'] ?? '', [ 'publish', 'draft' ], true ) ? $data['status'] : 'publish',
		];
	}

	/**
	 * A form object built from data that was never saved.
	 *
	 * Shaped exactly like a row read back through get(): the same columns,
	 * sanitized by the same rules, with the JSON ones decoded again. That is
	 * what lets the builder's preview hand unsaved edits straight to
	 * Frontend::render_form() and get back what a visitor would see, instead of
	 * a second renderer that would have to be kept in step with the real one.
	 *
	 * @param array $data Raw form data, as save() takes it.
	 * @param int   $id   The form's ID if it already exists, 0 while it is being created.
	 */
	public static function from_data( array $data, int $id = 0 ): object {
		$row = (object) self::sanitize_columns( $data );

		$row->id      = $id;
		$row->page_id = 0;

		// The page is the one thing a preview cannot derive from the builder:
		// it belongs to the saved form, and the renderer uses it to work out
		// where a sign-in link should return somebody to.
		if ( $id ) {
			$saved = self::get( $id );
			if ( $saved ) {
				$row->page_id = (int) $saved->page_id;
			}
		}

		return self::hydrate( $row );
	}

	public static function save( array $data, ?int $id = null ): int {
		global $wpdb;
		$table = self::table();

		$fields = self::sanitize_columns( $data );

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

			// The summary is built from the form as much as from the answers -
			// its labels, its options and, on a quiz, its answer key. Editing
			// any of them makes the cached one wrong, and correcting a key is
			// exactly when someone goes to look at the summary again.
			Response_Summary::invalidate( $id );
			self::flush_cache();

			return $id;
		}

		$result = $wpdb->insert( $table, $fields );
		if ( false === $result || ! $wpdb->insert_id ) {
			throw new \Exception( esc_html__( 'Failed to save the form in the database.', 'localform' ) );
		}

		// An insert as much as an update: get_by_slug() caches the miss for a
		// slug that did not resolve, and a newly created form is exactly a
		// slug that has just started resolving.
		self::flush_cache();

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
			'submit_label'      => $form->submit_label ?? '',
			'webhook_url'       => $form->webhook_url,
			'disable_default_webhook' => ! empty( $form->disable_default_webhook ),
			'save_submissions'  => (bool) $form->save_submissions,
			'use_theme_style'   => (bool) $form->use_theme_style,
			'style_settings'    => $form->style_settings,
			'custom_fields'     => $form->custom_fields,
			'tags'              => $form->tags,
			'show_event_card'   => isset( $form->show_event_card ) ? (bool) $form->show_event_card : true,
			'event_date'        => $form->event_date,
			'event_time'        => $form->event_time ?? null,
			'event_end_date'    => $form->event_end_date ?? null,
			'event_end_time'    => $form->event_end_time ?? null,
			'event_url'         => $form->event_url ?? null,
			'event_location'    => $form->event_location ?? null,
			'event_organizer'   => $form->event_organizer ?? null,
			'payment_price'     => $form->payment_price,
			'max_submissions'   => $form->max_submissions ?? null,
			'show_places_left'  => ! empty( $form->show_places_left ),
			'registration_opens'  => $form->registration_opens ?? '',
			'registration_closes' => $form->registration_closes ?? '',
			'accepting_responses' => ! isset( $form->accepting_responses ) || (bool) $form->accepting_responses,
			'access'            => self::access_mode( $form ),
			'access_roles'      => self::access_roles( $form ),
			'access_message'    => $form->access_message ?? '',
			'closed_message'    => $form->closed_message ?? '',
			'notifications'     => $form->notifications ?? [],
			'quiz'              => $form->quiz ?? [],
			'security'          => $form->security ?? [],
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
		Submission::flush_cache();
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
		self::flush_cache();

		do_action( 'localform_form_deleted', $id );

		return true;
	}

	public static function update_page_id( int $form_id, int $page_id ): void {
		global $wpdb;
		$table = self::table();
		$wpdb->update( $table, [ 'page_id' => $page_id ], [ 'id' => $form_id ] );
		self::flush_cache();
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
			'admin_email'          => self::sanitize_email_list( (string) ( $notifications['admin_email'] ?? '' ) ),
			'confirmation_enabled' => ! empty( $notifications['confirmation_enabled'] ),
			'confirmation_field'   => sanitize_key( $notifications['confirmation_field'] ?? '' ),
			'confirmation_subject' => sanitize_text_field( $notifications['confirmation_subject'] ?? '' ),
			'confirmation_message' => sanitize_textarea_field( $notifications['confirmation_message'] ?? '' ),
			'confirmation_ics'     => ! empty( $notifications['confirmation_ics'] ),
		];
	}

	/**
	 * Normalize a typed list of email addresses to a comma-separated string.
	 *
	 * Stored in the one `admin_email` string it has always been stored in, so
	 * a form saved before this existed needs no migration and a form saved
	 * after it needs no new column - and everything downstream that reads the
	 * setting keeps reading one value.
	 *
	 * Takes whatever separator somebody pastes, because the thing being
	 * pasted is usually a line out of a mail client: commas, semicolons and
	 * newlines all split. Order is kept, duplicates are dropped case-blind,
	 * and the list stops at MAX_NOTIFICATION_RECIPIENTS.
	 *
	 * An address that is not one is dropped rather than failing the save. The
	 * rest of a form's notification settings are worth keeping over a typo,
	 * and the field shows what survived the moment the builder reloads, which
	 * is a plainer answer than an error message about a box that still holds
	 * the mistake.
	 *
	 * @param string $value Raw field value.
	 * @return string Valid addresses, comma-separated, or '' when none were.
	 */
	public static function sanitize_email_list( string $value ): string {
		$parts = preg_split( '/[,;\s]+/', $value ) ?: [];
		$valid = [];

		foreach ( $parts as $part ) {
			$email = sanitize_email( $part );
			if ( '' === $email || ! is_email( $email ) ) {
				continue;
			}

			$key = strtolower( $email );
			if ( isset( $valid[ $key ] ) ) {
				continue;
			}

			$valid[ $key ] = $email;

			if ( count( $valid ) >= self::MAX_NOTIFICATION_RECIPIENTS ) {
				break;
			}
		}

		return implode( ', ', $valid );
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
	 * The label on this form's submit button.
	 *
	 * A form that set one of its own overrides the site-wide label; a form
	 * that did not (submit_label NULL, which is every form that predates the
	 * column and every form whose box is empty) follows Settings, including
	 * when that changes.
	 *
	 * @param object|null $form The form record, or null where no form is known.
	 */
	public static function submit_label( ?object $form ): string {
		$label = trim( (string) ( $form->submit_label ?? '' ) );

		return '' !== $label ? $label : Settings::get_submit_label();
	}

	/**
	 * Whether this form still delivers to the site-wide webhook URL when it
	 * has none of its own.
	 *
	 * The default is yes, which is what every form did before the switch
	 * existed. A form that turns it off is saying the site-wide address is not
	 * for it - so it delivers to its own URL if it has one, and nowhere if it
	 * does not.
	 *
	 * @param object|null $form The form record, or null where no form is known.
	 */
	public static function uses_default_webhook( ?object $form ): bool {
		return empty( $form->disable_default_webhook );
	}

	/**
	 * Where this form's submissions are delivered, or '' for nowhere.
	 *
	 * The one place the two halves of the question are answered together - a
	 * form's own address, and whether the site-wide one stands in for it. Every
	 * caller that POSTs on a form's behalf reads it here, so a form that has
	 * opted out of the default cannot keep receiving deliveries through a
	 * second copy of the fallback somewhere else.
	 *
	 * @param object|null $form The form record, or null where no form is known.
	 */
	public static function webhook_url( ?object $form ): string {
		$own = trim( (string) ( $form->webhook_url ?? '' ) );

		if ( '' !== $own ) {
			return $own;
		}

		return self::uses_default_webhook( $form ) ? Settings::get_default_webhook_url() : '';
	}

	/**
	 * When an event ends, kept only where it says something.
	 *
	 * An end that is not after the start describes no event at all, and one
	 * without a start has nothing to be the end of - both are dropped rather
	 * than stored to confuse the calendar file and the listing later. An end
	 * time on the event's own day is only meaningful once there is a start
	 * time for it to run to.
	 *
	 * @param array $data Raw form data.
	 * @return array{date: string|null, time: string|null}
	 */
	private static function sanitize_event_end( array $data ): array {
		$start_date = self::sanitize_event_date( (string) ( $data['event_date'] ?? '' ) );
		$start_time = self::sanitize_event_time( (string) ( $data['event_time'] ?? '' ) );

		if ( '' === $start_date ) {
			return [ 'date' => null, 'time' => null ];
		}

		$end_date = self::sanitize_event_date( (string) ( $data['event_end_date'] ?? '' ) );
		$end_time = self::sanitize_event_time( (string) ( $data['event_end_time'] ?? '' ) );

		// An end before the start is the commonest typo here, and the one that
		// would otherwise reach an .ics file as an event of negative length.
		if ( '' !== $end_date && $end_date < $start_date ) {
			$end_date = '';
		}

		$last_day = '' !== $end_date ? $end_date : $start_date;

		if ( $last_day === $start_date && ( '' === $start_time || $end_time <= $start_time ) ) {
			$end_time = '';
		}

		// A last day that is the first day, with no time to distinguish it,
		// says only that the event ends when it ends.
		if ( $end_date === $start_date ) {
			$end_date = '';
		}

		return [
			'date' => '' !== $end_date ? $end_date : null,
			'time' => '' !== $end_time ? $end_time : null,
		];
	}

	/** A "Y-m-d" date, or '' when absent or not a real day. */
	private static function sanitize_event_date( string $value ): string {
		$value = trim( sanitize_text_field( $value ) );

		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return '';
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : '';
	}

	/** An "H:i" 24-hour time, or '' when absent or invalid. */
	private static function sanitize_event_time( string $value ): string {
		$value = trim( sanitize_text_field( $value ) );

		return preg_match( '/^([01]\d|2[0-3]):([0-5]\d)/', $value, $m ) ? $m[1] . ':' . $m[2] : '';
	}

	/**
	 * When the event runs, split into the day it starts on and everything
	 * else the form says about when - a time, an end time, a last day.
	 *
	 * Two parts rather than one string because the front end sets the date in
	 * bold and the rest beside it, while an email, a calendar file and the
	 * structured data want the whole thing as one line.
	 *
	 * @return array{date: string, rest: string}
	 */
	public static function event_when_parts( object $form ): array {
		$parts = [ 'date' => '', 'rest' => '' ];
		$start = trim( (string) ( $form->event_date ?? '' ) );

		if ( '' === $start ) {
			return $parts;
		}

		$format         = get_option( 'date_format' );
		$parts['date']  = mysql2date( $format, $start );
		$start_time     = trim( (string) ( $form->event_time ?? '' ) );
		$end_date       = trim( (string) ( $form->event_end_date ?? '' ) );
		$end_time       = trim( (string) ( $form->event_end_time ?? '' ) );
		$rest           = '' !== $start_time ? self::format_time( $start_time ) : '';

		if ( '' !== $end_date && $end_date !== $start ) {
			// A span of days reads as one range, so the last day carries its
			// own time rather than the two times running together.
			$rest .= ( '' !== $rest ? ' ' : '' ) . '– ' . mysql2date( $format, $end_date );

			if ( '' !== $end_time ) {
				$rest .= ' ' . self::format_time( $end_time );
			}
		} elseif ( '' !== $end_time ) {
			$rest .= '–' . self::format_time( $end_time );
		}

		$parts['rest'] = $rest;

		return $parts;
	}

	/**
	 * When the event runs, as one line of plain text.
	 */
	public static function format_event_when( object $form ): string {
		$parts = self::event_when_parts( $form );

		return trim( $parts['date'] . ' ' . $parts['rest'] );
	}

	/**
	 * How many places are left on a form, or null when it is not counting.
	 *
	 * A form with no maximum has no number to report, and one in
	 * webhook-only mode has no local count to work it out from - the same
	 * blind spot is_accepting() has, and for the same reason.
	 *
	 * Never negative: a form that went over its maximum (a race between two
	 * submissions, an administrator adding a response by hand) has no places
	 * left, which is what 0 says.
	 */
	public static function places_left( object $form ): ?int {
		$max = (int) ( $form->max_submissions ?? 0 );

		if ( $max <= 0 || empty( $form->save_submissions ) ) {
			return null;
		}

		$left = $max - Submission::count_by_form( (int) ( $form->id ?? 0 ) );

		/**
		 * Filters how many places a form has left.
		 *
		 * Core counts stored responses against the maximum, which is the
		 * right number until an add-on knows better - one booking that is
		 * four people, a response that has not been paid for, somebody on a
		 * waiting list who holds no place. Return null to say nothing at all.
		 *
		 * @since 2.7.0
		 *
		 * @param int|null $left How many places are left.
		 * @param object   $form The form record.
		 */
		$left = apply_filters( 'localform_places_left', max( 0, $left ), $form );

		return null === $left ? null : max( 0, (int) $left );
	}

	/**
	 * Whether this form says out loud how many places are left.
	 *
	 * Off unless asked for: on an event with two hundred seats and three
	 * registrations, counting down in public advertises how empty it is.
	 */
	public static function shows_places_left( object $form ): bool {
		return ! empty( $form->show_places_left ) && null !== self::places_left( $form );
	}

	/**
	 * Whether a form currently accepts submissions, and why not.
	 *
	 * This is the single gate: the renderers consult it before drawing a form
	 * and Submission_Handler consults it again before accepting one, so a rule
	 * added here is enforced on the server as well as hidden in the page. A
	 * check that only ran at render time would leave the AJAX endpoint open.
	 *
	 * The capacity check only applies when submissions are saved - in
	 * webhook-only mode there is no local count to compare against.
	 *
	 * @return array{open: bool, reason: string|null} Reason is one of
	 *               'login_required', 'role_required', 'not_open', 'closed',
	 *               'full', or null when open.
	 */
	public static function is_accepting( object $form ): array {
		$now       = current_time( 'mysql' );
		$accepting = [ 'open' => true, 'reason' => null ];

		// First, and before anything that would describe the form: a visitor
		// who may not see this form at all should not be told from the closed
		// message whether it is full, or when it opens.
		//
		// Two reasons rather than one, because the remedy differs. Somebody
		// signed out can do something about it; somebody signed in with the
		// wrong role cannot, and offering them a sign-in link would send them
		// round a loop they are already at the end of.
		//
		// Anyone who can manage forms is let through either way, so a
		// restricted form can be previewed without keeping a test account -
		// access_bypassed() is how the renderer knows to say so.
		if ( self::is_restricted( $form ) && ! self::user_may_submit( $form ) && ! Capabilities::can_manage() ) {
			$accepting = [
				'open'   => false,
				'reason' => is_user_logged_in() ? 'role_required' : 'login_required',
			];
		} elseif ( isset( $form->accepting_responses ) && ! (int) $form->accepting_responses ) {
			$accepting = [ 'open' => false, 'reason' => 'closed' ];
		} elseif ( ! empty( $form->registration_opens ) && $now < $form->registration_opens ) {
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
	 * Whether the form's own accepting-responses switch is on.
	 *
	 * Separate from is_accepting(), which answers the wider question of
	 * whether a visitor can submit right now - dates and capacity included.
	 * This one is just the switch, which is what a list screen labels and what
	 * the toggle flips.
	 */
	public static function accepts_responses( object $form ): bool {
		return ! isset( $form->accepting_responses ) || (bool) (int) $form->accepting_responses;
	}

	/**
	 * A form's access mode, always one of ACCESS_MODES.
	 *
	 * The setting alone - it says nothing about who is asking. user_may_submit()
	 * is what pairs it with the current visitor.
	 */
	public static function access_mode( object $form ): string {
		$mode = (string) ( $form->access ?? 'public' );

		return in_array( $mode, self::ACCESS_MODES, true ) ? $mode : 'public';
	}

	/**
	 * Whether this form is closed to some visitors - anything but `public`.
	 */
	public static function is_restricted( object $form ): bool {
		return 'public' !== self::access_mode( $form );
	}

	/**
	 * The role slugs a `roles` form is limited to.
	 *
	 * @return list<string>
	 */
	public static function access_roles( object $form ): array {
		return array_values( (array) ( $form->access_roles ?? [] ) );
	}

	/**
	 * The form's roles as people read them, translated, in the site's own
	 * order. A slug with no role behind it any more is shown as the slug, so a
	 * deleted role is visible rather than silently missing from the list.
	 *
	 * @return list<string>
	 */
	public static function access_role_names( object $form ): array {
		$names = wp_roles()->get_names();
		$out   = [];

		foreach ( self::access_roles( $form ) as $slug ) {
			$out[] = isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : $slug;
		}

		return $out;
	}

	/**
	 * Role slugs on this form that no longer exist on the site.
	 *
	 * A role can be deleted, or come from a plugin that has since been turned
	 * off, and a form left pointing only at those matches nobody - it is shut
	 * without anybody having shut it. The builder warns rather than letting
	 * that happen quietly.
	 *
	 * @return list<string>
	 */
	public static function missing_access_roles( object $form ): array {
		if ( 'roles' !== self::access_mode( $form ) ) {
			return [];
		}

		$known = array_keys( wp_roles()->get_names() );

		return array_values( array_diff( self::access_roles( $form ), $known ) );
	}

	/**
	 * Whether this visitor is allowed to fill this form in.
	 *
	 * The rule itself, with no allowance for who is asking beyond their roles -
	 * is_accepting() is where the manage-forms bypass is applied, so that this
	 * stays the honest answer to "would an ordinary visitor get in?" and can be
	 * used to decide whether to warn someone that they are being let through.
	 *
	 * @param object   $form    The form record.
	 * @param int|null $user_id Whose access to test. Null means the current
	 *                          visitor.
	 */
	public static function user_may_submit( object $form, ?int $user_id = null ): bool {
		$mode = self::access_mode( $form );

		if ( 'public' === $mode ) {
			return true;
		}

		$user = null === $user_id ? wp_get_current_user() : get_userdata( $user_id );

		if ( ! $user || ! $user->exists() ) {
			return false;
		}

		if ( 'members' === $mode ) {
			return true;
		}

		$allowed = self::access_roles( $form );

		// A `roles` form that names none is not a form everybody may fill in -
		// it is one nobody has finished configuring. Treat it as members-only
		// rather than throwing the doors open on an empty list.
		if ( ! $allowed ) {
			return true;
		}

		// Users can hold several roles; holding any one of the listed ones is
		// enough.
		$may = (bool) array_intersect( (array) $user->roles, $allowed );

		/**
		 * Filters whether one visitor may fill in a restricted form.
		 *
		 * For a rule roles cannot express - a membership tier, a group, a
		 * course enrolment. Runs only on a restricted form, after the role
		 * check, and never on a public one.
		 *
		 * @since 2.6.0
		 *
		 * @param bool     $may  Whether the role check let them through.
		 * @param object   $form The form record.
		 * @param \WP_User $user The visitor.
		 */
		return (bool) apply_filters( 'localform_user_may_submit', $may, $form, $user );
	}

	/**
	 * Whether this visitor is only getting in because they manage forms.
	 *
	 * True for somebody who would otherwise be turned away, so the renderer can
	 * say so: an administrator who could not preview a members-only form would
	 * have to make a test account to see their own work, but one who is quietly
	 * let through has no way to tell that everybody else is being refused.
	 */
	public static function access_bypassed( object $form ): bool {
		return self::is_restricted( $form )
			&& ! self::user_may_submit( $form )
			&& Capabilities::can_manage();
	}

	/**
	 * Reduce an access mode to one this code recognizes.
	 */
	public static function sanitize_access( $mode ): string {
		$mode = is_string( $mode ) ? strtolower( trim( $mode ) ) : '';

		return in_array( $mode, self::ACCESS_MODES, true ) ? $mode : 'public';
	}

	/**
	 * Reduce a list of role slugs to sanitized, unique keys.
	 *
	 * Roles that do not exist are kept rather than dropped: a role can be
	 * missing because its plugin is temporarily off, and silently editing the
	 * list on every save would lose the setting for good. missing_access_roles()
	 * is what surfaces them.
	 *
	 * @param mixed $roles Raw role slugs.
	 * @return list<string>
	 */
	public static function sanitize_access_roles( $roles ): array {
		if ( ! is_array( $roles ) ) {
			return [];
		}

		$clean = [];

		foreach ( $roles as $role ) {
			if ( ! is_scalar( $role ) ) {
				continue;
			}
			$slug = sanitize_key( (string) $role );
			if ( '' !== $slug ) {
				$clean[ $slug ] = true;
			}
		}

		return array_keys( $clean );
	}

	/**
	 * Flip the accepting-responses switch without rewriting the whole form.
	 *
	 * A one-column update rather than a save(): the switch is reached from a
	 * list screen that never loaded the questions, and round-tripping them
	 * through save() to change a boolean is how a form loses a field.
	 */
	public static function set_accepting( int $id, bool $accepting ): bool {
		global $wpdb;

		$updated = $wpdb->update(
			self::table(),
			[ 'accepting_responses' => $accepting ? 1 : 0 ],
			[ 'id' => $id ],
			[ '%d' ],
			[ '%d' ]
		);

		self::flush_cache();

		return false !== $updated;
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
		// Ahead of the form's own closed message, which is written about
		// registration being closed and would read as a lie to someone who is
		// simply not signed in yet. The form is not closed; they are not in.
		if ( 'login_required' === $reason || 'role_required' === $reason ) {
			if ( ! empty( $form->access_message ) ) {
				return $form->access_message;
			}

			// An add-on narrowing the gate through `localform_is_accepting`
			// can raise login_required for somebody already signed in, so the
			// wording follows the visitor rather than the reason alone.
			return ( 'role_required' === $reason || is_user_logged_in() )
				? __( 'You do not have access to this form.', 'localform' )
				: __( 'You need to be signed in to fill in this form.', 'localform' );
		}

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
	 * renderers accept: four hex colors, two booleans, three image URLs, and a
	 * font family/size from the allow-lists.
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

		// Three pictures, all stored the same way: the page behind the form,
		// the banner across the top of it, and a logo of this form's own in
		// place of the site's. Each is a URL the renderer prints - into a
		// `url()` token for the first, a `src` for the other two - so each goes
		// through the same URL sanitizer, and an empty one is simply absent.
		foreach ( [ 'background_image', 'cover_image', 'logo_image' ] as $image_key ) {
			if ( empty( $settings[ $image_key ] ) || ! is_string( $settings[ $image_key ] ) ) {
				continue;
			}

			$image = esc_url_raw( $settings[ $image_key ] );
			if ( '' !== $image ) {
				$output[ $image_key ] = $image;
			}
		}

		if ( in_array( $settings['font_family'] ?? '', Fonts::allowed_slugs(), true ) ) {
			$output['font_family'] = $settings['font_family'];
		}

		if ( in_array( $settings['font_size'] ?? '', [ 'sm', 'md', 'lg' ], true ) ) {
			$output['font_size'] = $settings['font_size'];
		}

		// Corner style, shadow, width and layout. Each is one slug from a list
		// Styles owns, kept out of this method so a choice added there needs no
		// change here. Absence is preserved the same way the flags above are:
		// a payload that never mentions one means "no opinion", which the
		// renderers already read as the default.
		foreach ( array_keys( Styles::registries() ) as $setting ) {
			if ( ! array_key_exists( $setting, $settings ) ) {
				continue;
			}
			if ( in_array( $settings[ $setting ], Styles::allowed( $setting ), true ) ) {
				$output[ $setting ] = $settings[ $setting ];
			}
		}

		// A class for a theme's own stylesheet to hang off. The one place here
		// that takes free text, which is why it goes through
		// sanitize_html_class() per word and silently drops anything that
		// survives as empty - the value lands in a class attribute.
		if ( isset( $settings['css_class'] ) && is_string( $settings['css_class'] ) ) {
			$classes = array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', trim( $settings['css_class'] ) ) ?: [] ) );
			if ( $classes ) {
				$output['css_class'] = implode( ' ', array_unique( $classes ) );
			}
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

			// A per-field cap on how much can be typed in. Absent (or 0) means
			// the type's own default from Security::field_max_length().
			if ( in_array( $type, [ 'text', 'textarea', 'email', 'phone' ], true ) ) {
				$max_length = isset( $field['max_length'] ) ? (int) $field['max_length'] : 0;
				if ( $max_length > 0 ) {
					$clean['max_length'] = min( 100000, $max_length );
				}
			}

			if ( 'slider' === $type ) {
				$min = $field['min_value'] ?? '';
				$max = $field['max_value'] ?? '';

				$clean['min_value'] = ( '' !== $min && is_numeric( $min ) ) ? (float) $min : 0.0;
				$clean['max_value'] = ( '' !== $max && is_numeric( $max ) ) ? (float) $max : 100.0;

				// A track whose ends are the same point cannot be moved along,
				// and one that runs backwards is a range nobody can express.
				if ( $clean['max_value'] <= $clean['min_value'] ) {
					$clean['max_value'] = $clean['min_value'] + 1;
				}

				$step                 = $field['slider_step'] ?? '';
				$clean['slider_step'] = ( '' !== $step && is_numeric( $step ) && (float) $step > 0 )
					? min( (float) $step, $clean['max_value'] - $clean['min_value'] )
					: 1.0;

				$clean['slider_min_label'] = sanitize_text_field( (string) ( $field['slider_min_label'] ?? '' ) );
				$clean['slider_max_label'] = sanitize_text_field( (string) ( $field['slider_max_label'] ?? '' ) );
			}

			if ( 'number' === $type ) {
				$min = $field['min_value'] ?? '';
				$max = $field['max_value'] ?? '';
				if ( '' !== $min && is_numeric( $min ) ) {
					$clean['min_value'] = (float) $min;
				}
				if ( '' !== $max && is_numeric( $max ) ) {
					$clean['max_value'] = (float) $max;
				}
				// Only a positive step means anything: left empty, zero or
				// negative, the question takes any number as it always has.
				$step = $field['number_step'] ?? '';
				if ( '' !== $step && is_numeric( $step ) && (float) $step > 0 ) {
					$clean['number_step'] = (float) $step;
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
				$clean['rating_style'] = in_array( $field['rating_style'] ?? '', [ 'numbers', 'stars', 'nps' ], true ) ? $field['rating_style'] : 'numbers';

				// Net Promoter Score is a question with a fixed shape: nought
				// to ten, or the score computed from it is not an NPS at all.
				// The range is settled here rather than left to the builder,
				// so a question marked NPS cannot be stored saying otherwise.
				if ( 'nps' === $clean['rating_style'] ) {
					$clean['rating_min'] = 0.0;
					$clean['rating_max'] = 10.0;
				}
			}

			if ( 'date_range' === $type ) {
				$clean['date_range_both_required'] = ! isset( $field['date_range_both_required'] ) || ! empty( $field['date_range_both_required'] );
			}

			if ( Matrix::is_matrix( $type ) ) {
				$clean = Matrix::sanitize_field( $clean, $field, $type );
			}

			$clean = Quiz::sanitize_field( $clean, $field, $type );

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

	/**
	 * Sanitize a form's own security overrides.
	 *
	 * Stored whole or not at all: the builder's switch is "use this form's own
	 * settings", and when it is off nothing here is kept, so a form that has
	 * never been given overrides is indistinguishable from one whose overrides
	 * were switched back off. That is deliberate - a half-stored override set
	 * is the kind of state nobody can reason about from the screen.
	 *
	 * @param mixed $input Raw override input.
	 * @return array Sanitized overrides, or an empty array for "follow the site".
	 */
	public static function sanitize_security( $input ): array {
		$input = (array) $input;

		if ( empty( $input['override'] ) ) {
			return [];
		}

		$clean = [
			'override'                => 1,
			'enable_honeypot'         => ! empty( $input['enable_honeypot'] ) ? 1 : 0,
			'enable_bot_token'        => ! empty( $input['enable_bot_token'] ) ? 1 : 0,
			'min_fill_seconds'        => max( 0, min( 600, (int) ( $input['min_fill_seconds'] ?? 3 ) ) ),
			'rate_limit_enabled'      => ! empty( $input['rate_limit_enabled'] ) ? 1 : 0,
			'rate_limit_max_attempts' => max( 1, (int) ( $input['rate_limit_max_attempts'] ?? 10 ) ),
			'rate_limit_window'       => max( 60, (int) ( $input['rate_limit_window'] ?? 3600 ) ),
			'duplicate_check_enabled' => ! empty( $input['duplicate_check_enabled'] ) ? 1 : 0,
			'duplicate_check_window'  => max( 30, (int) ( $input['duplicate_check_window'] ?? 300 ) ),
			'content_filter_enabled'  => ! empty( $input['content_filter_enabled'] ) ? 1 : 0,
			'max_links'               => max( 0, (int) ( $input['max_links'] ?? 5 ) ),
			'captcha_mode'            => in_array( $input['captcha_mode'] ?? '', [ 'off', 'escalate', 'always' ], true ) ? $input['captcha_mode'] : 'off',
		];

		return $clean;
	}

	/**
	 * The security settings a form overrides, or an empty array when it
	 * follows the site-wide ones.
	 *
	 * @param object|null $form Form record.
	 * @return array Overrides, keyed as the settings array is.
	 */
	public static function security_overrides( ?object $form ): array {
		$security = (array) ( $form->security ?? [] );

		if ( empty( $security['override'] ) ) {
			return [];
		}

		unset( $security['override'] );

		return $security;
	}

	public static function allowed_field_types(): array {
		$types = [ 'text', 'email', 'phone', 'dropdown', 'radio', 'number', 'checkbox', 'consent', 'date', 'date_range', 'rating', 'likert', 'grid', 'checkbox_grid', 'ranking', 'allocation', 'slider', 'textarea', 'text_block', 'image_block', 'section' ];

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
