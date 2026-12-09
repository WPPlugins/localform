<?php
namespace LocalForm;

class Database {

	public static function init(): void {
		add_action( 'init', [ self::class, 'maybe_upgrade' ] );
	}

	public static function maybe_upgrade(): void {
		$installed = get_option( 'localform_db_version' );
		if ( $installed === LOCALFORM_VERSION ) {
			// The plugin version is unchanged, but a schema step can still be
			// outstanding: a build that added one without bumping the version,
			// or an upgrade that did not finish. Before the ledger there was no
			// way to ask that cheaply and the answer had to wait for the next
			// release; now it is one option read that stops immediately when
			// there is nothing to do.
			self::run_migrations();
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
		$spam_log_table   = $wpdb->prefix . LOCALFORM_TABLE_SPAM_LOG;

		$sql_forms = "CREATE TABLE {$forms_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(255) NOT NULL,
			description text,
			slug varchar(200) NOT NULL,
			fields longtext NOT NULL,
			success_message text NOT NULL,
			submit_label varchar(255) DEFAULT NULL,
			webhook_url varchar(500) DEFAULT NULL,
			disable_default_webhook tinyint(1) NOT NULL DEFAULT 0,
			save_submissions tinyint(1) NOT NULL DEFAULT 1,
			use_theme_style tinyint(1) NOT NULL DEFAULT 0,
			show_event_card tinyint(1) NOT NULL DEFAULT 1,
			style_settings longtext,
			custom_fields longtext,
			tags longtext,
			event_date date DEFAULT NULL,
			event_time varchar(5) DEFAULT NULL,
			event_end_date date DEFAULT NULL,
			event_end_time varchar(5) DEFAULT NULL,
			event_url varchar(500) DEFAULT NULL,
			event_location varchar(500) DEFAULT NULL,
			event_organizer varchar(255) DEFAULT NULL,
			payment_price decimal(10,2) DEFAULT NULL,
			max_submissions int(10) unsigned DEFAULT NULL,
			show_places_left tinyint(1) NOT NULL DEFAULT 0,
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
			security longtext,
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

		$sql_spam_log = "CREATE TABLE {$spam_log_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id bigint(20) unsigned DEFAULT NULL,
			reason varchar(32) NOT NULL,
			detail varchar(191) DEFAULT NULL,
			ip_hash char(64) DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY form_id (form_id),
			KEY reason (reason),
			KEY ip_hash (ip_hash),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_forms );
		dbDelta( $sql_submissions );
		dbDelta( $sql_webhook );
		dbDelta( $sql_email_log );
		dbDelta( $sql_spam_log );

		self::run_migrations();

		// Idempotent, and reached on upgrade as well as on activation - an
		// existing site never runs the activation hook again.
		Email_Log::schedule_cleanup();
		Capabilities::install();

		update_option( 'localform_db_version', LOCALFORM_VERSION );
	}

	/**
	 * The option recording how far the schema has been migrated.
	 *
	 * Separate from `localform_db_version`, which holds the plugin version and
	 * is what decides whether an upgrade runs at all. This one counts steps,
	 * so a step is not re-examined on every release for the rest of the
	 * plugin's life.
	 */
	private const SCHEMA_VERSION_OPTION = 'localform_schema_version';

	/**
	 * Schema changes that CREATE TABLE alone does not cover, in the order they
	 * shipped.
	 *
	 * dbDelta() above declares the finished shape of every table, which is
	 * what a fresh install gets. These are for the sites that already had the
	 * table before a column existed - dbDelta is not reliable enough about
	 * adding one to be the only thing standing between an existing site and a
	 * missing column.
	 *
	 * Each step is written to be safe to run against a database that already
	 * has it: the ledger says which have run, and the guards mean a wrong
	 * answer from the ledger costs nothing. That matters most for the first
	 * run after this ledger was introduced, where every site is recorded as
	 * being at step 0 whatever its actual schema, and the whole list runs once
	 * to find there is nothing to do.
	 *
	 * Never renumber or remove an entry - the numbers are what sites have
	 * recorded. Add to the end.
	 *
	 * @return array<int, callable(): void>
	 */
	private static function migrations(): array {
		global $wpdb;

		$forms       = $wpdb->prefix . LOCALFORM_TABLE_FORMS;
		$submissions = $wpdb->prefix . LOCALFORM_TABLE_SUBMISSIONS;
		$webhooks    = $wpdb->prefix . LOCALFORM_TABLE_WEBHOOK_LOGS;

		return [
			// Where a delivery came back pointing, and the token the browser
			// polls a queued delivery's outcome with.
			1 => static function () use ( $webhooks ): void {
				self::add_column( $webhooks, 'redirect_url', 'varchar(500) DEFAULT NULL AFTER response_body' );
				self::add_column( $webhooks, 'client_token', 'varchar(64) DEFAULT NULL AFTER redirect_url' );
			},

			// Where to send somebody after they submit this particular form.
			2 => static function () use ( $forms ): void {
				self::add_column( $forms, 'redirect_url', 'varchar(500) DEFAULT NULL AFTER notifications' );
			},

			// NULL rather than 0: a form that has never chosen follows the
			// global default.
			3 => static function () use ( $forms ): void {
				self::add_column( $forms, 'light_mode', 'tinyint(1) DEFAULT NULL AFTER redirect_url' );
			},

			// Quiz mode's answer-key settings. NULL on every form that
			// predates it, which Quiz::sanitize_settings() reads as "not a
			// quiz".
			4 => static function () use ( $forms ): void {
				self::add_column( $forms, 'quiz', 'longtext AFTER notifications' );
			},

			// The accepting-responses switch. Existing forms default to 1,
			// which is what they were doing before the column existed.
			5 => static function () use ( $forms ): void {
				self::add_column( $forms, 'accepting_responses', 'tinyint(1) NOT NULL DEFAULT 1 AFTER registration_closes' );
			},

			// Who may fill the form in. 'public' on every existing form, which
			// is what they were all doing before the column existed.
			6 => static function () use ( $forms ): void {
				self::add_column( $forms, 'access', "varchar(20) NOT NULL DEFAULT 'public' AFTER accepting_responses" );
				self::add_column( $forms, 'access_roles', 'longtext AFTER access' );
				self::add_column( $forms, 'access_message', 'text AFTER access_roles' );

				// `require_login` was the boolean this three-state column
				// replaced, between two development builds and never in a
				// release. Carry any value it holds across rather than
				// silently reopening a form somebody had already closed, then
				// drop it.
				if ( self::has_column( $forms, 'require_login' ) ) {
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
					global $wpdb;
					$wpdb->query( "UPDATE {$forms} SET access = 'members' WHERE require_login = 1 AND access = 'public'" );
					$wpdb->query( "ALTER TABLE {$forms} DROP COLUMN require_login" );
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
					self::forget_columns( $forms );
				}
			},

			// Who submitted, on a form that requires signing in. 0 means
			// nobody was signed in - which is every response collected before
			// the column existed, and every response to a form that stayed
			// public.
			7 => static function () use ( $submissions ): void {
				if ( self::add_column( $submissions, 'user_id', 'bigint(20) unsigned NOT NULL DEFAULT 0 AFTER form_id' ) ) {
					self::add_index( $submissions, 'user_id', 'user_id' );
				}
			},

			// A form's own spam settings, where it does not follow the
			// site-wide ones. NULL on every existing form, which
			// Form::security_overrides() reads as "follow the site".
			8 => static function () use ( $forms ): void {
				self::add_column( $forms, 'security', 'longtext AFTER light_mode' );
			},

			// When the event ends, and where to join it when it is online.
			// NULL on every existing form, which reads as an event that runs
			// on one day, for as long as it always did, in one room.
			9 => static function () use ( $forms ): void {
				self::add_column( $forms, 'event_end_date', 'date DEFAULT NULL AFTER event_time' );
				self::add_column( $forms, 'event_end_time', 'varchar(5) DEFAULT NULL AFTER event_end_date' );
				self::add_column( $forms, 'event_url', 'varchar(500) DEFAULT NULL AFTER event_end_time' );
			},

			// Whether the form counts down its remaining places out loud. Off
			// on every existing form, which is what they were all doing.
			10 => static function () use ( $forms ): void {
				self::add_column( $forms, 'show_places_left', 'tinyint(1) NOT NULL DEFAULT 0 AFTER max_submissions' );
			},

			// This form's own submit button label. NULL on every existing
			// form, which Form::submit_label() reads as "follow the label set
			// under Settings" - what they were all doing already.
			11 => static function () use ( $forms ): void {
				self::add_column( $forms, 'submit_label', 'varchar(255) DEFAULT NULL AFTER success_message' );
			},

			// Whether this form opts out of the site-wide webhook URL. 0 on
			// every existing form, which is what they were all doing: a form
			// without an address of its own delivered to the default one.
			12 => static function () use ( $forms ): void {
				self::add_column( $forms, 'disable_default_webhook', 'tinyint(1) NOT NULL DEFAULT 0 AFTER webhook_url' );
			},
		];
	}

	/**
	 * Run whatever schema steps this site has not recorded, then record how
	 * far it got.
	 */
	public static function run_migrations(): void {
		$migrations = self::migrations();
		if ( ! $migrations ) {
			return;
		}

		$from   = (int) get_option( self::SCHEMA_VERSION_OPTION, 0 );
		$latest = max( array_keys( $migrations ) );

		if ( $from >= $latest ) {
			return;
		}

		// Read the schema as it is now rather than as it was earlier in the
		// request. Nothing else alters these tables mid-request on a live
		// site, but a stale answer here is the one mistake in this file that
		// would silently skip a column a site needs.
		self::$column_cache = [];

		foreach ( $migrations as $version => $migration ) {
			if ( $version > $from ) {
				$migration();
			}
		}

		// A migration writes rows with $wpdb directly - it has to, since the
		// column it is filling in may not have existed when the reading code
		// was written. Nothing about that goes through Form::save(), so the
		// object cache is holding whatever the table said beforehand.
		Form::flush_cache();

		update_option( self::SCHEMA_VERSION_OPTION, $latest );
	}

	/** @var array<string, string[]> Column names per table, for this request. */
	private static $column_cache = [];

	/**
	 * The columns a table currently has, lowercased.
	 *
	 * Cached per request: a migration step asks about several columns of the
	 * same table, and on the run where there is nothing to do that would
	 * otherwise be one INFORMATION_SCHEMA query per question.
	 *
	 * @return string[]
	 */
	private static function columns( string $table ): array {
		global $wpdb;

		if ( isset( self::$column_cache[ $table ] ) ) {
			return self::$column_cache[ $table ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema lookup with no core API, cached for the request in self::$column_cache above.
		$columns = $wpdb->get_col( $wpdb->prepare(
			'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s',
			DB_NAME,
			$table
		) );

		self::$column_cache[ $table ] = is_array( $columns ) ? array_map( 'strtolower', $columns ) : [];

		return self::$column_cache[ $table ];
	}

	/** Drop the cached column list for a table whose shape just changed. */
	private static function forget_columns( string $table ): void {
		unset( self::$column_cache[ $table ] );
	}

	private static function has_column( string $table, string $column ): bool {
		return in_array( strtolower( $column ), self::columns( $table ), true );
	}

	/**
	 * Add a column if the table does not already have one by that name.
	 *
	 * Table and column names and the definition are plugin constants and
	 * literals from the ledger above, never anything a request supplied -
	 * none of them can be passed as a placeholder, and DDL is what these
	 * statements are for.
	 *
	 * @return bool Whether the column was added (false: it was already there).
	 */
	private static function add_column( string $table, string $column, string $definition ): bool {
		global $wpdb;

		if ( self::has_column( $table, $column ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$column} {$definition}" );
		self::forget_columns( $table );

		return true;
	}

	/** Add an index, unless the table already has one by that name. */
	private static function add_index( string $table, string $name, string $columns ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$existing = $wpdb->get_col( $wpdb->prepare(
			'SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s',
			DB_NAME,
			$table
		) );

		if ( is_array( $existing ) && in_array( $name, $existing, true ) ) {
			return;
		}

		$wpdb->query( "ALTER TABLE {$table} ADD KEY {$name} ({$columns})" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}
}
