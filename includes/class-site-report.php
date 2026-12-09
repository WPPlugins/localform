<?php
/**
 * The site report: what this install looks like, in text somebody can paste.
 *
 * LocalForm makes no outbound request of its own, so there is no telemetry to
 * read and no dashboard on the author's side showing which features get used.
 * This is the honest substitute. Everything below is computed on demand, on
 * screen, and stays on the site until the person reading it decides to copy it
 * somewhere - into a support thread, usually, which is the moment the answer
 * is worth having to both sides.
 *
 * That framing is the whole design constraint, and it is what keeps the
 * report from quietly becoming the thing the readme promises it is not:
 *
 * - Nothing here is sent anywhere. There is no request, no queue, no cron.
 * - Nothing here identifies the site or anyone who used it. No site name, no
 *   URL, no form titles or slugs, no webhook endpoints, no email addresses,
 *   no submitted answers. Counts and settings only - see the PII guard in
 *   `tests/site-report-test.php`, which exists to keep it that way.
 *
 * Two surfaces read it: WordPress's own Tools -> Site Health -> Info, where a
 * site owner already looks for this kind of thing, and LocalForm's Settings ->
 * Support section, where the copy button is.
 *
 * @package LocalForm
 */

namespace LocalForm;

class Site_Report {

	/**
	 * Forms read per query while walking the whole table.
	 *
	 * Every row carries its questions as JSON in a longtext column, so reading
	 * them all at once is the one way this screen could cost real memory on a
	 * site with hundreds of forms. Counting is per-form anyway, so a batch is
	 * as good as the lot.
	 */
	private const BATCH = 100;

	/**
	 * Window, in days, for the "recently" figures.
	 */
	private const RECENT_DAYS = 30;

	public static function init(): void {
		add_filter( 'debug_information', [ self::class, 'add_debug_information' ] );
		// Late, so Support stays the last item in the settings menu even on a
		// site whose add-ons register sections of their own.
		add_filter( 'localform_settings_sections', [ self::class, 'register_section' ], 20 );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
	}

	/**
	 * The whole report, as sections of labelled fields.
	 *
	 * Shaped like WordPress's own `debug_information` entries so that handing
	 * it to Site Health is a filter of this array rather than a second copy of
	 * it built from the same data.
	 *
	 * @return array<string, array{label: string, fields: array<string, array{label: string, value: string}>}>
	 */
	public static function report(): array {
		$forms = self::form_stats();

		$sections = [
			'localform'   => [
				'label'  => __( 'LocalForm', 'localform' ),
				'fields' => self::plugin_fields( $forms ),
			],
			'field_types' => [
				'label'  => __( 'Question types in use', 'localform' ),
				'fields' => self::count_fields( $forms['field_types'], Form::allowed_field_types() ),
			],
			'features'    => [
				'label'  => __( 'Features in use', 'localform' ),
				'fields' => self::count_fields( $forms['features'], array_keys( self::feature_labels() ), self::feature_labels() ),
			],
			'settings'    => [
				'label'  => __( 'Settings', 'localform' ),
				'fields' => self::settings_fields(),
			],
			'environment' => [
				'label'  => __( 'Environment', 'localform' ),
				'fields' => self::environment_fields(),
			],
		];

		/**
		 * Filters the LocalForm site report.
		 *
		 * An add-on appends a section of its own - which of its providers are
		 * connected, how its own features are used - so that a support thread
		 * about it arrives with the same context. Two rules, both of them the
		 * reason the report is allowed to exist at all: report counts and
		 * settings, never identifiers, and never anything that had to be
		 * fetched over the network to know.
		 *
		 * @since 2.9.0
		 *
		 * @param array<string, array{label: string, fields: array<string, array{label: string, value: string}>}> $sections
		 */
		return self::normalize( (array) apply_filters( 'localform_site_report', $sections ) );
	}

	/**
	 * Reduces whatever came back from the filter to the documented shape.
	 *
	 * Both readers below walk `$section['fields']` without looking first, and
	 * one of them is Site Health - a screen whose whole purpose is to work on
	 * a site where something is already wrong. An add-on returning a section
	 * with no fields in it should cost that add-on its section, not the panel.
	 *
	 * @param array $sections Sections as the filter left them.
	 * @return array<string, array{label: string, fields: array<string, array{label: string, value: string}>}>
	 */
	private static function normalize( array $sections ): array {
		$clean = [];

		foreach ( $sections as $key => $section ) {
			if ( ! is_array( $section ) || ! is_array( $section['fields'] ?? null ) ) {
				continue;
			}

			$fields = [];

			foreach ( $section['fields'] as $field_key => $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				$fields[ (string) $field_key ] = [
					'label' => (string) ( $field['label'] ?? $field_key ),
					'value' => (string) ( $field['value'] ?? '' ),
				];
			}

			$clean[ (string) $key ] = [
				'label'  => (string) ( $section['label'] ?? $key ),
				'fields' => $fields,
			];
		}

		return $clean;
	}

	/**
	 * The report as the plain text the copy button puts on the clipboard.
	 *
	 * Deliberately not JSON: it is read by a person in a forum thread before
	 * it is read by anyone else, and it has to survive being pasted into a box
	 * that may or may not preserve formatting.
	 */
	public static function to_text(): string {
		$lines = [
			'LocalForm site report',
			'Generated ' . gmdate( 'Y-m-d H:i' ) . ' UTC',
		];

		foreach ( self::report() as $section ) {
			$fields = $section['fields'];
			if ( ! $fields ) {
				continue;
			}

			$lines[] = '';
			$lines[] = '## ' . $section['label'];

			foreach ( $fields as $field ) {
				$lines[] = $field['label'] . ': ' . $field['value'];
			}
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Adds LocalForm's own panel to Tools -> Site Health -> Info.
	 *
	 * The environment section is dropped on the way in: WordPress reports its
	 * own version, PHP's, the server's and the active theme's a few panels
	 * further up that same screen, and a second opinion on all of it would
	 * only be a chance to disagree. It stays in the copy-paste text, which has
	 * to stand on its own in a forum post.
	 *
	 * @param array $info Panels keyed by slug.
	 */
	public static function add_debug_information( array $info ): array {
		$fields = [];

		foreach ( self::report() as $key => $section ) {
			if ( 'environment' === $key ) {
				continue;
			}

			foreach ( $section['fields'] as $field_key => $field ) {
				// Section-scoped so a question type called "text" and a
				// setting called "text" cannot collide.
				$fields[ $key . '_' . $field_key ] = [
					'label' => $section['label'] . ': ' . $field['label'],
					'value' => $field['value'],
				];
			}
		}

		$info['localform'] = [
			'label'       => __( 'LocalForm', 'localform' ),
			'description' => __( 'How this site uses LocalForm: how many forms and responses it has, which question types and features they use, and how the plugin is configured. Counts and settings only - no form titles, no responses and nothing identifying anyone. LocalForm sends none of this anywhere; it is here so you can copy it into a support request yourself.', 'localform' ),
			'fields'      => $fields,
		];

		return $info;
	}

	/**
	 * Walks every form once, tallying what its questions and settings use.
	 *
	 * One pass rather than a query per feature: the interesting numbers are
	 * nearly all "how many forms have X set", and X lives in a column or in
	 * the questions JSON, so the row has to be read either way.
	 *
	 * @return array{forms:int, published:int, drafts:int, fields:int, max_fields:int, field_types:array<string,int>, features:array<string,int>}
	 */
	private static function form_stats(): array {
		$stats = [
			'forms'       => 0,
			'published'   => 0,
			'drafts'      => 0,
			'fields'      => 0,
			'max_fields'  => 0,
			'field_types' => [],
			'features'    => [],
		];

		$offset = 0;

		do {
			$forms = Form::all(
				[
					'orderby' => 'id',
					'order'   => 'ASC',
					'limit'   => self::BATCH,
					'offset'  => $offset,
				]
			);

			foreach ( $forms as $form ) {
				++$stats['forms'];

				if ( 'publish' === ( $form->status ?? 'publish' ) ) {
					++$stats['published'];
				} else {
					++$stats['drafts'];
				}

				$fields             = is_array( $form->fields ) ? $form->fields : [];
				$stats['fields']   += count( $fields );
				$stats['max_fields'] = max( $stats['max_fields'], count( $fields ) );

				foreach ( $fields as $field ) {
					$type = (string) ( $field['type'] ?? 'text' );
					$stats['field_types'][ $type ] = ( $stats['field_types'][ $type ] ?? 0 ) + 1;
				}

				foreach ( self::form_features( $form, $fields ) as $feature ) {
					$stats['features'][ $feature ] = ( $stats['features'][ $feature ] ?? 0 ) + 1;
				}
			}

			$offset += self::BATCH;
		} while ( count( $forms ) === self::BATCH );

		return $stats;
	}

	/**
	 * Which of the builder's optional features one form actually uses.
	 *
	 * @param object $form   Hydrated form row.
	 * @param array  $fields Its questions.
	 * @return string[] Feature slugs, matching self::feature_labels().
	 */
	private static function form_features( object $form, array $fields ): array {
		$types = wp_list_pluck( $fields, 'type' );

		$used = [
			'multi_step'     => in_array( 'section', $types, true ),
			'text_block'     => in_array( 'text_block', $types, true ),
			'image_block'    => in_array( 'image_block', $types, true ),
			// Both of these columns are always written as a full settings
			// array, defaults and all, so "is the column non-empty" would
			// count every form ever saved. Ask whether the feature is on.
			'quiz'           => Quiz::is_enabled( $form ),
			'webhook'        => '' !== (string) ( $form->webhook_url ?? '' ),
			'webhook_only'   => empty( $form->save_submissions ),
			// Worth reporting on its own: it is the answer to "the default
			// webhook is set and this form is not delivering to it".
			'no_default_webhook' => ! empty( $form->disable_default_webhook ),
			'notifications'  => ! empty( $form->notifications['admin_enabled'] )
				|| ! empty( $form->notifications['confirmation_enabled'] ),
			'redirect'       => '' !== (string) ( $form->redirect_url ?? '' ),
			'custom_fields'  => ! empty( $form->custom_fields ),
			'tags'           => ! empty( $form->tags ),
			'design'         => ! empty( $form->style_settings ),
			'submit_label'   => '' !== (string) ( $form->submit_label ?? '' ),
			'theme_template' => ! empty( $form->use_theme_style ),
			'event'          => ! empty( $form->event_date ),
			'event_end'      => ! empty( $form->event_end_date ) || ! empty( $form->event_end_time ),
			'price'          => null !== ( $form->payment_price ?? null ),
			'cap'            => null !== ( $form->max_submissions ?? null ),
			'places_left'    => ! empty( $form->show_places_left ),
			'schedule'       => ! empty( $form->registration_opens ) || ! empty( $form->registration_closes ),
			'closed'         => empty( $form->accepting_responses ),
			'restricted'     => 'public' !== (string) ( $form->access ?? 'public' ),
			'security'       => ! empty( $form->security ),
			'light_mode'     => null !== ( $form->light_mode ?? null ),
			'embedded_only'  => empty( $form->page_id ),
		];

		return array_keys( array_filter( $used ) );
	}

	/**
	 * Turns a tally into report fields, in a fixed order, dropping the zeroes.
	 *
	 * Order comes from the known list rather than from the tally so two sites
	 * produce comparable reports; anything counted that the list does not know
	 * about - a question type from an add-on that did not register itself -
	 * still gets reported, at the end, rather than vanishing.
	 *
	 * @param array<string,int>    $counts Tally, keyed by slug.
	 * @param string[]             $known  Slugs in the order they should appear.
	 * @param array<string,string> $labels Optional human labels, keyed by slug.
	 * @return array<string, array{label: string, value: string}>
	 */
	private static function count_fields( array $counts, array $known, array $labels = [] ): array {
		$ordered = array_merge( $known, array_diff( array_keys( $counts ), $known ) );
		$fields  = [];

		foreach ( $ordered as $slug ) {
			$count = (int) ( $counts[ $slug ] ?? 0 );
			if ( 0 === $count ) {
				continue;
			}

			$fields[ $slug ] = [
				'label' => (string) ( $labels[ $slug ] ?? $slug ),
				'value' => (string) $count,
			];
		}

		if ( ! $fields ) {
			$fields['none'] = [
				'label' => __( 'None', 'localform' ),
				'value' => '-',
			];
		}

		return $fields;
	}

	/**
	 * Human labels for the per-form features, and the order they report in.
	 *
	 * @return array<string, string>
	 */
	private static function feature_labels(): array {
		return [
			'multi_step'     => __( 'Multi-step (sections)', 'localform' ),
			'text_block'     => __( 'Text blocks', 'localform' ),
			'image_block'    => __( 'Image blocks', 'localform' ),
			'quiz'           => __( 'Quiz answer key', 'localform' ),
			'event'          => __( 'Event details', 'localform' ),
			'event_end'      => __( 'Event end date/time', 'localform' ),
			'price'          => __( 'Price set', 'localform' ),
			'cap'            => __( 'Registration cap', 'localform' ),
			'places_left'    => __( 'Places left shown', 'localform' ),
			'schedule'       => __( 'Opens/closes on a schedule', 'localform' ),
			'closed'         => __( 'Closed to responses', 'localform' ),
			'restricted'     => __( 'Restricted access', 'localform' ),
			'webhook'        => __( 'Webhook URL', 'localform' ),
			'webhook_only'   => __( 'Webhook-only (responses not stored)', 'localform' ),
			'no_default_webhook' => __( 'Default webhook switched off', 'localform' ),
			'notifications'  => __( 'Email notifications', 'localform' ),
			'redirect'       => __( 'Redirect after submit', 'localform' ),
			'custom_fields'  => __( 'Custom fields', 'localform' ),
			'tags'           => __( 'Tags', 'localform' ),
			'design'         => __( 'Custom design', 'localform' ),
			'submit_label'   => __( 'Custom submit label', 'localform' ),
			'theme_template' => __( "Theme's page template", 'localform' ),
			'light_mode'     => __( 'Light mode set per form', 'localform' ),
			'security'       => __( 'Per-form spam override', 'localform' ),
			'embedded_only'  => __( 'No page of its own', 'localform' ),
		];
	}

	/**
	 * @param array $forms Output of self::form_stats().
	 * @return array<string, array{label: string, value: string}>
	 */
	private static function plugin_fields( array $forms ): array {
		$total = (int) $forms['forms'];

		$fields = [
			'version'    => [
				'label' => __( 'Version', 'localform' ),
				'value' => LOCALFORM_VERSION,
			],
			'db_version' => [
				'label' => __( 'Database version', 'localform' ),
				'value' => (string) ( get_option( 'localform_db_version' ) ?: __( 'not recorded', 'localform' ) ),
			],
			'pro'        => [
				'label' => __( 'Pro add-on', 'localform' ),
				'value' => Promotion::is_pro_active()
					? sprintf( /* translators: %s: version number */ __( 'active (%s)', 'localform' ), LOCALFORM_PRO_VERSION )
					: __( 'not active', 'localform' ),
			],
			'forms'      => [
				'label' => __( 'Forms', 'localform' ),
				'value' => sprintf(
					/* translators: 1: total forms, 2: published forms, 3: draft forms */
					__( '%1$d (%2$d published, %3$d draft)', 'localform' ),
					$total,
					(int) $forms['published'],
					(int) $forms['drafts']
				),
			],
		];

		if ( $total > 0 ) {
			$fields['questions'] = [
				'label' => __( 'Questions per form', 'localform' ),
				'value' => sprintf(
					/* translators: 1: average number of questions, 2: largest number of questions on one form */
					__( '%1$s average, %2$d at most', 'localform' ),
					number_format_i18n( $forms['fields'] / $total, 1 ),
					(int) $forms['max_fields']
				),
			];
		}

		$fields['responses'] = [
			'label' => __( 'Responses stored', 'localform' ),
			'value' => sprintf(
				/* translators: 1: total responses, 2: responses in the last 30 days, 3: number of days */
				__( '%1$d (%2$d in the last %3$d days)', 'localform' ),
				Submission::count_all(),
				self::count_recent( LOCALFORM_TABLE_SUBMISSIONS ),
				self::RECENT_DAYS
			),
		];

		$fields['blocked'] = [
			'label' => __( 'Blocked attempts', 'localform' ),
			'value' => sprintf(
				/* translators: 1: number of blocked attempts, 2: number of days */
				__( '%1$d in the last %2$d days', 'localform' ),
				self::count_recent( LOCALFORM_TABLE_SPAM_LOG ),
				self::RECENT_DAYS
			),
		];

		$failed = self::count_recent( LOCALFORM_TABLE_WEBHOOK_LOGS, "status = 'failed'" );

		$fields['webhooks'] = [
			'label' => __( 'Webhook deliveries', 'localform' ),
			'value' => sprintf(
				/* translators: 1: total deliveries, 2: number that failed, 3: number of days */
				__( '%1$d in the last %3$d days, %2$d failed', 'localform' ),
				self::count_recent( LOCALFORM_TABLE_WEBHOOK_LOGS ),
				$failed,
				self::RECENT_DAYS
			),
		];

		return $fields;
	}

	/**
	 * Rows written to one of the plugin's tables in the recent window.
	 *
	 * The tables all keep a `created_at`, and all of them are pruned on a
	 * schedule, so an absolute total says as much about the retention settings
	 * as about the site. The window makes the logs comparable with each other
	 * and with the response count beside them.
	 *
	 * @param string $table_suffix One of the LOCALFORM_TABLE_* constants.
	 * @param string $and          Optional extra condition, built from literals only.
	 */
	private static function count_recent( string $table_suffix, string $and = '' ): int {
		global $wpdb;

		$table = $wpdb->prefix . $table_suffix;
		$where = $and ? ' AND ' . $and : '';

		// The table name is built from the site's prefix and a plugin
		// constant, and $and is only ever passed a literal from this file.
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE created_at >= %s{$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				gmdate( 'Y-m-d H:i:s', time() - ( self::RECENT_DAYS * DAY_IN_SECONDS ) )
			)
		);
	}

	/**
	 * @return array<string, array{label: string, value: string}>
	 */
	private static function settings_fields(): array {
		$settings = Settings::get_settings();
		$security = Security::settings();

		$provider = Captcha::provider();
		$mode     = Captcha::mode();

		$fields = [
			'challenge'      => [
				'label' => __( 'Spam challenge', 'localform' ),
				'value' => '' === $provider
					? __( 'no provider selected', 'localform' )
					: sprintf(
						/* translators: 1: provider slug, 2: mode - off, escalate or always */
						__( '%1$s, mode: %2$s', 'localform' ),
						$provider,
						$mode
					),
			],
			'honeypot'       => [
				'label' => __( 'Honeypot', 'localform' ),
				'value' => self::yes_no( ! empty( $security['enable_honeypot'] ) ),
			],
			'bot_token'      => [
				'label' => __( 'Submission token', 'localform' ),
				'value' => self::yes_no( ! empty( $security['enable_bot_token'] ) ),
			],
			'rate_limit'     => [
				'label' => __( 'Rate limiting', 'localform' ),
				'value' => empty( $security['rate_limit_enabled'] )
					? self::yes_no( false )
					: sprintf(
						/* translators: 1: number of attempts, 2: window in seconds */
						__( 'on, %1$d per %2$ds', 'localform' ),
						(int) ( $security['rate_limit_max_attempts'] ?? 10 ),
						(int) ( $security['rate_limit_window'] ?? 3600 )
					),
			],
			'duplicates'     => [
				'label' => __( 'Duplicate check', 'localform' ),
				'value' => self::yes_no( ! empty( $security['duplicate_check_enabled'] ) ),
			],
			'emails'         => [
				'label' => __( 'Notification emails', 'localform' ),
				'value' => self::yes_no( Settings::emails_enabled() ),
			],
			'default_hook'   => [
				// Whether one is set, never what it is: a webhook URL is an
				// address on somebody else's system and often carries its own
				// secret in the path.
				'label' => __( 'Site-wide webhook URL', 'localform' ),
				'value' => '' !== Settings::get_default_webhook_url()
					? __( 'set', 'localform' )
					: __( 'not set', 'localform' ),
			],
			'encryption'     => [
				'label' => __( 'Encryption at rest', 'localform' ),
				'value' => Encryption::is_enabled()
					? self::yes_no( true )
					: ( Encryption::is_available() ? __( 'off (key present)', 'localform' ) : __( 'off (no key)', 'localform' ) ),
			],
			'retention'      => [
				'label' => __( 'Retention (responses/webhook/email logs)', 'localform' ),
				'value' => sprintf(
					'%s / %d / %d',
					Settings::get_submission_retention_days() > 0
						? (string) Settings::get_submission_retention_days()
						: __( 'forever', 'localform' ),
					Settings::get_webhook_log_retention_days(),
					Settings::get_email_log_retention_days()
				),
			],
			'keep_data'      => [
				'label' => __( 'Keep data when the plugin is deleted', 'localform' ),
				'value' => self::yes_no( Settings::keep_data_on_uninstall() ),
			],
			'light_mode'     => [
				'label' => __( 'Light mode by default', 'localform' ),
				'value' => self::yes_no( Settings::default_light_mode() ),
			],
			'site_design'    => [
				'label' => __( 'Site-wide design changed', 'localform' ),
				'value' => self::yes_no(
					Settings::get_default_colors() !== Settings::default_colors()
					|| ! empty( $settings['default_style'] )
				),
			],
			'credit'         => [
				'label' => __( 'Credit link under forms', 'localform' ),
				'value' => self::yes_no( Settings::credit_enabled() ),
			],
			'review_request' => [
				'label' => __( 'Review request', 'localform' ),
				'value' => self::yes_no( Settings::review_requests_enabled() ),
			],
		];

		$off = array_diff( array_keys( Builder_Features::registry() ), Builder_Features::enabled() );

		$fields['builder_features'] = [
			'label' => __( 'Builder features switched off', 'localform' ),
			'value' => $off ? implode( ', ', $off ) : __( 'none', 'localform' ),
		];

		return $fields;
	}

	/**
	 * @return array<string, array{label: string, value: string}>
	 */
	private static function environment_fields(): array {
		global $wpdb;

		$theme = wp_get_theme();

		return [
			'wp'         => [
				'label' => __( 'WordPress', 'localform' ),
				'value' => get_bloginfo( 'version' ) . ( is_multisite() ? ' (multisite)' : '' ),
			],
			'locale'     => [
				'label' => __( 'Locale', 'localform' ),
				'value' => get_locale(),
			],
			'permalinks' => [
				// A form's own page needs pretty permalinks, so "plain" is the
				// single likeliest explanation for a form that 404s - worth
				// having in front of whoever reads the report first.
				'label' => __( 'Permalinks', 'localform' ),
				'value' => get_option( 'permalink_structure' ) ? __( 'pretty', 'localform' ) : __( 'plain', 'localform' ),
			],
			'https'      => [
				'label' => __( 'HTTPS', 'localform' ),
				'value' => self::yes_no( is_ssl() ),
			],
			'php'        => [
				'label' => __( 'PHP', 'localform' ),
				'value' => PHP_VERSION,
			],
			'php_limits' => [
				'label' => __( 'PHP memory / execution / upload', 'localform' ),
				'value' => sprintf(
					'%s / %ss / %s',
					(string) ini_get( 'memory_limit' ),
					(string) ini_get( 'max_execution_time' ),
					(string) ini_get( 'upload_max_filesize' )
				),
			],
			'database'   => [
				'label' => __( 'Database', 'localform' ),
				'value' => (string) $wpdb->db_server_info(),
			],
			'server'     => [
				'label' => __( 'Web server', 'localform' ),
				// Absent under WP-CLI, and a blank line here reads as a report
				// that failed rather than a fact nobody could know.
				'value' => self::blank_to_unknown(
					isset( $_SERVER['SERVER_SOFTWARE'] )
						? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) )
						: ''
				),
			],
			'theme'      => [
				'label' => __( 'Active theme', 'localform' ),
				'value' => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) . ( $theme->parent() ? ' (child theme)' : '' ),
			],
			'plugins'    => [
				// A count, not a list. Whoever is reporting a conflict knows
				// which other plugin they suspect and can say so; the full
				// list is on the Site Health screen this report points at.
				'label' => __( 'Active plugins', 'localform' ),
				'value' => (string) count( (array) get_option( 'active_plugins', [] ) ),
			],
			'object_cache' => [
				'label' => __( 'Persistent object cache', 'localform' ),
				// Cast: the global behind this is null until something sets it,
				// which on a site with no drop-in is every request.
				'value' => self::yes_no( (bool) wp_using_ext_object_cache() ),
			],
			'debug'      => [
				'label' => __( 'WP_DEBUG', 'localform' ),
				'value' => self::yes_no( defined( 'WP_DEBUG' ) && (bool) WP_DEBUG ),
			],
		];
	}

	private static function blank_to_unknown( string $value ): string {
		return '' !== trim( $value ) ? $value : __( 'unknown', 'localform' );
	}

	private static function yes_no( bool $value ): string {
		return $value ? __( 'on', 'localform' ) : __( 'off', 'localform' );
	}

	/**
	 * Adds the Support section to the LocalForm Settings page.
	 *
	 * @param array $sections Sections keyed by slug.
	 */
	public static function register_section( array $sections ): array {
		$sections['support'] = [
			'label'    => __( 'Support', 'localform' ),
			'icon'     => 'sos',
			'callback' => [ self::class, 'render_section' ],
		];

		return $sections;
	}

	/**
	 * Loads the copy button, and only on the screen that has one.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( ! str_contains( $hook, 'localform-settings' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which tab is on screen, to decide whether to load a script.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		if ( 'support' !== $section ) {
			return;
		}

		wp_enqueue_script(
			'localform-site-report',
			LOCALFORM_PLUGIN_URL . 'assets/admin/site-report.js',
			[],
			LOCALFORM_VERSION,
			true
		);

		wp_localize_script(
			'localform-site-report',
			'localform_site_report',
			[
				'strings' => [
					'copied' => __( 'Copied', 'localform' ),
					'failed' => __( 'Press Ctrl+C to copy', 'localform' ),
				],
			]
		);
	}

	/**
	 * Renders Settings -> Support.
	 */
	public static function render_section(): void {
		$report = self::to_text();
		?>
		<div class="localform-settings-card" id="localform-section-site-report">
			<h3><?php esc_html_e( 'Site report', 'localform' ); ?></h3>
			<div class="localform-form-settings">
				<p class="description">
					<?php esc_html_e( 'A summary of how this site uses LocalForm: how many forms and responses you have, which question types and features they use, how the plugin is configured, and what it is running on. Paste it into a support request and whoever answers can skip the first three questions.', 'localform' ); ?>
				</p>
				<p class="description">
					<strong><?php esc_html_e( 'Nothing here is sent anywhere.', 'localform' ); ?></strong>
					<?php esc_html_e( 'LocalForm has no analytics and makes no request of its own - this report is worked out on this screen, and it goes no further than the clipboard unless you paste it somewhere. It holds counts and settings only: no site name or address, no form titles, no webhook URLs, no email addresses and none of your responses.', 'localform' ); ?>
				</p>

				<p>
					<label class="screen-reader-text" for="localform-site-report-text"><?php esc_html_e( 'Site report', 'localform' ); ?></label>
					<textarea id="localform-site-report-text" class="localform-site-report" rows="18" readonly><?php echo esc_textarea( $report ); ?></textarea>
				</p>
				<p>
					<button type="button" class="button button-primary" id="localform-site-report-copy" data-target="localform-site-report-text">
						<?php esc_html_e( 'Copy report', 'localform' ); ?>
					</button>
				</p>
				<p class="description">
					<?php
					printf(
						/* translators: %s: link to the Site Health screen, with "Tools - Site Health" as its text */
						esc_html__( 'The same figures are on %s, under LocalForm - along with the full list of your active plugins, which is worth adding if you are reporting a conflict with another one.', 'localform' ),
						'<a href="' . esc_url( admin_url( 'site-health.php?tab=debug' ) ) . '">' . esc_html__( 'Tools - Site Health - Info', 'localform' ) . '</a>'
					);
					?>
				</p>
			</div>
		</div>
		<?php
	}
}
