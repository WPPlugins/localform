<?php
namespace LocalForm;

/**
 * Export and import of the plugin's own data as a single JSON file.
 *
 * The file is a portable snapshot of the forms, their submissions and the
 * plugin settings - everything the uninstall routine would otherwise drop.
 * Webhook logs are deliberately left out: they are a delivery journal, not
 * content, they are pruned on a retention schedule anyway, and they are by far
 * the largest table on a busy site.
 *
 * Records are exported without their database IDs. An import re-creates rows
 * through Form::save() and Submission::save(), so imported data goes through
 * exactly the same validation and sanitization as data entered by hand, and
 * new IDs are assigned by the destination site. That makes a backup safe to
 * restore onto a different site as well as onto the site it came from.
 */
class Backup {

	/**
	 * Identifies the file as ours, so an unrelated JSON upload is rejected
	 * with a clear message rather than a parse failure halfway through.
	 */
	public const FORMAT = 'localform-backup';

	/**
	 * Bumped only when the file layout changes in a way an older importer
	 * cannot read. Files from a newer version are refused.
	 */
	public const FORMAT_VERSION = 1;

	/**
	 * Rows fetched per query while assembling the export.
	 */
	private const BATCH_SIZE = 500;

	/**
	 * Form columns that are never exported: identifiers that only mean
	 * something on the site the backup came from.
	 */
	private const SKIPPED_COLUMNS = [ 'id', 'page_id', 'created_at', 'updated_at' ];

	/**
	 * Build the complete backup payload.
	 *
	 * @return array The structure that gets JSON-encoded into the backup file.
	 */
	public static function build(): array {
		$forms = [];

		foreach ( self::each_form() as $form ) {
			$entry = [];

			foreach ( (array) $form as $column => $value ) {
				if ( in_array( $column, self::SKIPPED_COLUMNS, true ) ) {
					continue;
				}
				$entry[ $column ] = $value;
			}

			$entry['submissions'] = self::export_submissions( (int) $form->id );

			/**
			 * Filters a single form entry on its way into a backup file.
			 *
			 * The place for an add-on to add its own per-form data to the
			 * snapshot. Use a key of your own; anything Form::save() does not
			 * recognize is ignored on import, so pair this with
			 * `localform_backup_form_imported` to read it back.
			 *
			 * @since 1.4.0
			 *
			 * @param array  $entry Exported form data, without database IDs.
			 * @param object $form  The form record being exported.
			 */
			$forms[] = (array) apply_filters( 'localform_backup_form', $entry, $form );
		}

		$backup = [
			'format'         => self::FORMAT,
			'version'        => self::FORMAT_VERSION,
			'plugin_version' => LOCALFORM_VERSION,
			'generated_at'   => gmdate( 'Y-m-d H:i:s' ),
			'site_url'       => home_url(),
			'settings'       => self::exportable_settings(),
			'forms'          => $forms,
		];

		/**
		 * Filters the complete backup payload before it is written out.
		 *
		 * @since 1.4.0
		 *
		 * @param array $backup The backup structure.
		 */
		return (array) apply_filters( 'localform_backup_data', $backup );
	}

	/**
	 * Settings keys that are credentials rather than configuration, and are
	 * therefore left out of a backup file.
	 *
	 * A backup is a plain JSON file somebody downloads, keeps on a laptop,
	 * mails to a colleague and drops in whatever cloud folder is to hand. It
	 * is the last place a live secret should be, and one of these - the
	 * CAPTCHA secret key - used to ride along in every one of them.
	 *
	 * Leaving them out costs a restore very little: they are two fields to
	 * paste back in on a site that has been rebuilt, and pasting them back in
	 * is a decision somebody should be making anyway. The alternative, a
	 * backup that silently carries working credentials for a third-party
	 * account, is not a trade worth making.
	 */
	private const SECRET_SETTINGS = [
		'captcha_secret_key',
		'webhook_secret',
	];

	/**
	 * The plugin settings as a backup should carry them: everything except
	 * the credentials in SECRET_SETTINGS.
	 *
	 * The keys are dropped rather than blanked, which matters on the way back
	 * in. Settings::sanitize() leaves a key alone when the payload does not
	 * mention it - the same rule the email section already relies on - so an
	 * omitted credential means "this backup has nothing to say about your
	 * CAPTCHA key" rather than "clear it".
	 *
	 * Blanking them looked equivalent and was not. Restoring a backup onto the
	 * site it came from would have wiped the CAPTCHA secret while leaving the
	 * provider switched on, and Captcha::verify() checks the provider rather
	 * than the key - so every challenge would have failed, and with it every
	 * submission to every form using one. On a site being rebuilt from scratch
	 * there is no stored key for this to preserve, so nothing is lost there
	 * either way.
	 */
	private static function exportable_settings(): array {
		$settings = (array) get_option( 'localform_settings', [] );

		foreach ( self::SECRET_SETTINGS as $key ) {
			unset( $settings[ $key ] );
		}

		return $settings;
	}

	/**
	 * Send the backup to the browser as a download and end the request.
	 */
	public static function download(): void {
		$json = wp_json_encode( self::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( false === $json ) {
			wp_die( esc_html__( 'The backup could not be encoded. Please try again.', 'localform' ) );
		}

		$host     = wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'site';
		$filename = sanitize_file_name( 'localform-backup-' . $host . '-' . gmdate( 'Y-m-d-His' ) ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $json ) );

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file body, not HTML.
		exit;
	}

	/**
	 * Restore a decoded backup.
	 *
	 * @param array $backup  Decoded backup file.
	 * @param array $options {
	 *     @type string $mode        'skip' to leave forms whose slug already
	 *                               exists untouched, 'replace' to overwrite
	 *                               them. Forms with a new slug are always
	 *                               created.
	 *     @type bool   $submissions Whether to restore submissions.
	 *     @type bool   $settings    Whether to overwrite the plugin settings.
	 * }
	 * @return array Counts keyed 'created', 'replaced', 'skipped', 'submissions', 'failed'.
	 * @throws \Exception If the file is not a readable LocalForm backup.
	 */
	public static function import( array $backup, array $options = [] ): array {
		self::validate( $backup );

		$options = wp_parse_args(
			$options,
			[
				'mode'        => 'skip',
				'submissions' => true,
				'settings'    => false,
			]
		);

		$replace = 'replace' === $options['mode'];
		$result  = [
			'created'     => 0,
			'replaced'    => 0,
			'skipped'     => 0,
			'submissions' => 0,
			'failed'      => 0,
		];

		// The file is untrusted input, so it passes through the same outermost
		// sanitization boundary as an incoming request before anything reads it.
		$forms = Security::sanitize_request( (array) ( $backup['forms'] ?? [] ), '', Form::RICH_TEXT_KEYS );

		foreach ( $forms as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['title'] ) ) {
				++$result['failed'];
				continue;
			}

			$submissions = isset( $entry['submissions'] ) ? (array) $entry['submissions'] : [];
			unset( $entry['submissions'] );

			$existing = ! empty( $entry['slug'] ) ? Form::get_by_slug( sanitize_title( $entry['slug'] ) ) : null;

			if ( $existing && ! $replace ) {
				++$result['skipped'];
				continue;
			}

			try {
				$form_id = Form::save( $entry, $existing ? (int) $existing->id : null );
			} catch ( \Exception $e ) {
				++$result['failed'];
				continue;
			}

			$saved = Form::get( $form_id );
			if ( $saved ) {
				Page::create_or_update( $form_id, $saved->slug );
			}

			if ( $existing ) {
				++$result['replaced'];
			} else {
				++$result['created'];
			}

			if ( $options['submissions'] ) {
				// A replaced form starts from its backed-up submissions rather
				// than merging two histories, which would silently duplicate
				// every row on a second import of the same file.
				if ( $existing ) {
					self::delete_submissions( $form_id );
				}
				$result['submissions'] += self::import_submissions( $form_id, $submissions );
			}

			/**
			 * Fires after a single form was restored from a backup.
			 *
			 * Receives the same entry `localform_backup_form` produced, so an
			 * add-on can read back whatever it added there.
			 *
			 * @since 1.4.0
			 *
			 * @param int   $form_id Restored form ID.
			 * @param array $entry   Sanitized form entry from the backup file.
			 */
			do_action( 'localform_backup_form_imported', $form_id, $entry );
		}

		if ( $options['settings'] && isset( $backup['settings'] ) && is_array( $backup['settings'] ) ) {
			$settings = Security::sanitize_request( $backup['settings'], '', [ 'footer_text', 'default_success_message' ] );
			Settings::restore( $settings );
		}

		return $result;
	}

	/**
	 * Decode a backup file's contents.
	 *
	 * @param string $json Raw file contents.
	 * @return array Decoded backup.
	 * @throws \Exception If the contents are not valid JSON.
	 */
	public static function decode( string $json ): array {
		$data = json_decode( $json, true, 64 );

		if ( ! is_array( $data ) ) {
			throw new \Exception( esc_html__( 'That file is not valid JSON.', 'localform' ) );
		}

		return $data;
	}

	/**
	 * Reject anything that is not a backup this version can read.
	 *
	 * @param array $backup Decoded backup.
	 * @throws \Exception If the file is unusable.
	 */
	private static function validate( array $backup ): void {
		if ( ( $backup['format'] ?? '' ) !== self::FORMAT ) {
			throw new \Exception( esc_html__( 'That file is not a LocalForm backup.', 'localform' ) );
		}

		if ( (int) ( $backup['version'] ?? 0 ) > self::FORMAT_VERSION ) {
			throw new \Exception( esc_html__( 'That backup was made by a newer version of LocalForm. Update the plugin and try again.', 'localform' ) );
		}

		if ( ! isset( $backup['forms'] ) || ! is_array( $backup['forms'] ) ) {
			throw new \Exception( esc_html__( 'That backup contains no forms.', 'localform' ) );
		}
	}

	/**
	 * Yield every form, a page at a time, so a site with many forms never
	 * holds more than one batch of rows in memory at once.
	 *
	 * @return \Generator
	 */
	private static function each_form(): \Generator {
		$offset = 0;

		do {
			$forms = Form::all(
				[
					'orderby' => 'id',
					'order'   => 'ASC',
					'limit'   => self::BATCH_SIZE,
					'offset'  => $offset,
				]
			);

			foreach ( $forms as $form ) {
				yield $form;
			}

			$offset += self::BATCH_SIZE;
		} while ( count( $forms ) === self::BATCH_SIZE );
	}

	/**
	 * Collect a form's submissions in batches.
	 *
	 * @param int $form_id Form ID.
	 * @return array List of ['data' => array, 'created_at' => string].
	 */
	private static function export_submissions( int $form_id ): array {
		$exported = [];
		$offset   = 0;

		do {
			$batch = Submission::get_by_form(
				$form_id,
				[
					'orderby' => 'id',
					'order'   => 'ASC',
					'limit'   => self::BATCH_SIZE,
					'offset'  => $offset,
				]
			);

			foreach ( $batch as $submission ) {
				$exported[] = [
					'data'       => $submission->data,
					'created_at' => $submission->created_at,
					'user_id'    => (int) ( $submission->user_id ?? 0 ),
				];
			}

			$offset += self::BATCH_SIZE;
		} while ( count( $batch ) === self::BATCH_SIZE );

		return $exported;
	}

	/**
	 * Restore submissions for a form.
	 *
	 * @param int   $form_id     Destination form ID.
	 * @param array $submissions Entries from the backup file.
	 * @return int Number of submissions restored.
	 */
	private static function import_submissions( int $form_id, array $submissions ): int {
		$restored = 0;

		foreach ( $submissions as $submission ) {
			if ( ! is_array( $submission ) || ! isset( $submission['data'] ) || ! is_array( $submission['data'] ) ) {
				continue;
			}

			$created_at = Form::sanitize_datetime( (string) ( $submission['created_at'] ?? '' ) );

			// Restored as-is, including onto another site, where the ID may
			// belong to a different account or to none at all. Nothing is
			// granted by it - it is only ever read back as a name to show -
			// and dropping it would lose the attribution on the far more
			// common restore onto the same site.
			$user_id = max( 0, (int) ( $submission['user_id'] ?? 0 ) );

			if ( Submission::save( $form_id, $submission['data'], $created_at, $user_id ) ) {
				++$restored;
			}
		}

		return $restored;
	}

	/**
	 * Drop every submission belonging to a form that is being replaced.
	 *
	 * @param int $form_id Form ID.
	 */
	private static function delete_submissions( int $form_id ): void {
		global $wpdb;

		$table = Submission::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE form_id = %d", $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		Response_Summary::invalidate( $form_id );
		Submission::flush_cache();
	}
}
