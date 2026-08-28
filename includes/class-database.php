<?php
namespace LocalForm;

class Database {

	public static function init(): void {
		add_action( 'init', [ self::class, 'maybe_upgrade' ] );
	}

	public static function maybe_upgrade(): void {
		$installed = get_option( 'localform_db_version' );
		if ( $installed === LOCALFORM_VERSION ) {
			return;
		}

		// Upgrading a live site, not installing a new one: its pages may still
		// be cached with the JavaScript of the previous version, which does not
		// know to ask for a submission token. Let those through for a day so
		// turning the check on cannot break a form mid-campaign. A fresh
		// install has no such pages and gets the full check immediately.
		if ( $installed ) {
			Security::start_token_grace_period();
		}

		self::migrate_legacy_data();
		self::install();
	}

	/**
	 * One-time migration from the plugin's former name.
	 *
	 * Releases before 1.4.0 shipped under a different slug and stored their
	 * data in `{prefix}flowform_*` tables, `flowform_*` options and
	 * `_flowform_form_id` post meta. Adopt that data on first run under the
	 * new name so existing forms, submissions and settings survive the
	 * rename; sites that never ran the old plugin skip every branch below.
	 */
	public static function migrate_legacy_data(): void {
		global $wpdb;

		$tables = [
			'flowform_forms'        => LOCALFORM_TABLE_FORMS,
			'flowform_submissions'  => LOCALFORM_TABLE_SUBMISSIONS,
			'flowform_webhook_logs' => LOCALFORM_TABLE_WEBHOOK_LOGS,
		];

		$renamed_webhook_logs = false;

		foreach ( $tables as $legacy_suffix => $new_suffix ) {
			$legacy_table = $wpdb->prefix . $legacy_suffix;
			$new_table    = $wpdb->prefix . $new_suffix;

			if ( ! self::table_exists( $legacy_table ) || self::table_exists( $new_table ) ) {
				continue;
			}

			// Table identifiers cannot be parameterized; both names are built
			// from the site's own table prefix and plugin constants.
			$wpdb->query( "RENAME TABLE `{$legacy_table}` TO `{$new_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

			if ( $new_suffix === LOCALFORM_TABLE_WEBHOOK_LOGS ) {
				$renamed_webhook_logs = true;
			}
		}

		$legacy_settings = get_option( 'flowform_settings' );
		if ( $legacy_settings !== false ) {
			if ( get_option( 'localform_settings' ) === false ) {
				add_option( 'localform_settings', $legacy_settings );
			}
			delete_option( 'flowform_settings' );
		}
		delete_option( 'flowform_db_version' );

		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time rename of the plugin's own meta key, not a meta query.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->postmeta,
			[ 'meta_key' => '_localform_form_id' ],
			[ 'meta_key' => '_flowform_form_id' ]
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key

		// Drop every cron event still registered under the old hook names.
		foreach ( [ 'flowform_cleanup_submissions', 'flowform_cleanup_webhook_logs', 'flowform_deliver_webhook' ] as $hook ) {
			wp_unschedule_hook( $hook );
		}

		// Those unscheduled events included any webhook deliveries that were
		// still in flight. Re-queue them under the new hook name so the rename
		// does not silently swallow them. Guarded on having just renamed the
		// table, so an ordinary version upgrade never double-schedules.
		if ( $renamed_webhook_logs ) {
			$webhook_table = $wpdb->prefix . LOCALFORM_TABLE_WEBHOOK_LOGS;
			$pending       = $wpdb->get_col( "SELECT id FROM `{$webhook_table}` WHERE status IN ( 'pending', 'sending' )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			foreach ( (array) $pending as $log_id ) {
				Webhook::schedule_delivery( (int) $log_id );
			}
		}

		wp_cache_flush();
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$forms_table      = $wpdb->prefix . LOCALFORM_TABLE_FORMS;
		$submissions_table = $wpdb->prefix . LOCALFORM_TABLE_SUBMISSIONS;
		$webhook_table    = $wpdb->prefix . LOCALFORM_TABLE_WEBHOOK_LOGS;
		$email_log_table  = $wpdb->prefix . LOCALFORM_TABLE_EMAIL_LOGS;

		$sql_forms = "CREATE TABLE {$forms_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(255) NOT NULL,
			description text,
			slug varchar(200) NOT NULL,
			fields longtext NOT NULL,
			success_message text NOT NULL,
			webhook_url varchar(500) DEFAULT NULL,
			save_submissions tinyint(1) NOT NULL DEFAULT 1,
			use_theme_style tinyint(1) NOT NULL DEFAULT 0,
			show_event_card tinyint(1) NOT NULL DEFAULT 1,
			style_settings longtext,
			custom_fields longtext,
			tags longtext,
			event_date date DEFAULT NULL,
			event_time varchar(5) DEFAULT NULL,
			event_location varchar(500) DEFAULT NULL,
			event_organizer varchar(255) DEFAULT NULL,
			payment_price decimal(10,2) DEFAULT NULL,
			max_submissions int(10) unsigned DEFAULT NULL,
			registration_opens datetime DEFAULT NULL,
			registration_closes datetime DEFAULT NULL,
			accepting_responses tinyint(1) NOT NULL DEFAULT 1,
			access varchar(20) NOT NULL DEFAULT 'public',
			access_roles longtext,
			access_message text,
			closed_message text,
			notifications longtext,
			quiz longtext,
			redirect_url varchar(500) DEFAULT NULL,
			light_mode tinyint(1) DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'publish',
			page_id bigint(20) unsigned DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY slug (slug),
			KEY page_id (page_id)
		) {$charset_collate};";

		$sql_submissions = "CREATE TABLE {$submissions_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			data longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY form_id (form_id),
			KEY user_id (user_id),
			KEY created_at (created_at),
			KEY form_created (form_id, created_at)
		) {$charset_collate};";

		$sql_webhook = "CREATE TABLE {$webhook_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			submission_id bigint(20) unsigned DEFAULT NULL,
			form_id bigint(20) unsigned DEFAULT NULL,
			url varchar(500) NOT NULL,
			payload longtext NOT NULL,
			response_code smallint(6) DEFAULT NULL,
			response_body text DEFAULT NULL,
			redirect_url varchar(500) DEFAULT NULL,
			client_token varchar(64) DEFAULT NULL,
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'pending',
			scheduled_at datetime DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY submission_id (submission_id),
			KEY client_token (client_token),
			KEY form_id (form_id),
			KEY status (status),
			KEY scheduled_at (scheduled_at),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql_email_log = "CREATE TABLE {$email_log_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id bigint(20) unsigned DEFAULT NULL,
			submission_id bigint(20) unsigned DEFAULT NULL,
			type varchar(20) NOT NULL DEFAULT 'admin',
			recipient varchar(255) NOT NULL,
			subject varchar(500) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'sent',
			error text DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY form_id (form_id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_forms );
		dbDelta( $sql_submissions );
		dbDelta( $sql_webhook );
		dbDelta( $sql_email_log );

		/*
		 * Schema maintenance for the plugin's own tables: table names are built
		 * from the site prefix plus a plugin constant and cannot be passed as
		 * placeholders, the statements are DDL by definition, and installer
		 * queries have nothing to cache.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Ensure columns added after the initial release exist.
		$existing_columns = $wpdb->get_col( $wpdb->prepare(
			"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
			DB_NAME,
			$webhook_table
		) );
		$existing_columns = is_array( $existing_columns ) ? array_map( 'strtolower', $existing_columns ) : [];

		if ( ! in_array( 'redirect_url', $existing_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$webhook_table} ADD COLUMN redirect_url varchar(500) DEFAULT NULL AFTER response_body" );
		}
		if ( ! in_array( 'client_token', $existing_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$webhook_table} ADD COLUMN client_token varchar(64) DEFAULT NULL AFTER redirect_url" );
		}

		// Ensure columns added to the forms table after the initial release exist.
		$existing_form_columns = $wpdb->get_col( $wpdb->prepare(
			"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
			DB_NAME,
			$forms_table
		) );
		$existing_form_columns = is_array( $existing_form_columns ) ? array_map( 'strtolower', $existing_form_columns ) : [];

		if ( ! in_array( 'redirect_url', $existing_form_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$forms_table} ADD COLUMN redirect_url varchar(500) DEFAULT NULL AFTER notifications" );
		}
		// NULL rather than 0: a form that has never chosen follows the global default.
		if ( ! in_array( 'light_mode', $existing_form_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$forms_table} ADD COLUMN light_mode tinyint(1) DEFAULT NULL AFTER redirect_url" );
		}
		// Quiz mode's answer-key settings. NULL on every form that predates it,
		// which Quiz::sanitize_settings() reads as "not a quiz".
		if ( ! in_array( 'quiz', $existing_form_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$forms_table} ADD COLUMN quiz longtext AFTER notifications" );
		}
		// The accepting-responses switch. Existing forms default to 1, which is
		// what they were doing before the column existed.
		if ( ! in_array( 'accepting_responses', $existing_form_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$forms_table} ADD COLUMN accepting_responses tinyint(1) NOT NULL DEFAULT 1 AFTER registration_closes" );
		}
		// Who may fill the form in. 'public' on every existing form, which is
		// what they were all doing before the column existed.
		if ( ! in_array( 'access', $existing_form_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$forms_table} ADD COLUMN access varchar(20) NOT NULL DEFAULT 'public' AFTER accepting_responses" );
		}
		if ( ! in_array( 'access_roles', $existing_form_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$forms_table} ADD COLUMN access_roles longtext AFTER access" );
		}
		if ( ! in_array( 'access_message', $existing_form_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$forms_table} ADD COLUMN access_message text AFTER access_roles" );
		}

		// `require_login` was the boolean this three-state column replaced,
		// between two development builds and never in a release. Carry any
		// value it holds across rather than silently reopening a form
		// somebody had already closed, then drop it.
		if ( in_array( 'require_login', $existing_form_columns, true ) ) {
			$wpdb->query( "UPDATE {$forms_table} SET access = 'members' WHERE require_login = 1 AND access = 'public'" );
			$wpdb->query( "ALTER TABLE {$forms_table} DROP COLUMN require_login" );
		}

		// Who submitted, on a form that requires signing in. 0 means nobody
		// was signed in - which is every response collected before the column
		// existed, and every response to a form that stayed public.
		$existing_submission_columns = $wpdb->get_col( $wpdb->prepare(
			"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
			DB_NAME,
			$submissions_table
		) );
		$existing_submission_columns = is_array( $existing_submission_columns ) ? array_map( 'strtolower', $existing_submission_columns ) : [];

		if ( ! in_array( 'user_id', $existing_submission_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$submissions_table} ADD COLUMN user_id bigint(20) unsigned NOT NULL DEFAULT 0 AFTER form_id" );
			$wpdb->query( "ALTER TABLE {$submissions_table} ADD KEY user_id (user_id)" );
		}

		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Idempotent, and reached on upgrade as well as on activation - an
		// existing site never runs the activation hook again.
		Email_Log::schedule_cleanup();
		Capabilities::install();

		update_option( 'localform_db_version', LOCALFORM_VERSION );
	}
}
