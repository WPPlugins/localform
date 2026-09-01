<?php
/**
 * Email delivery log.
 *
 * The webhook side of the plugin has always been able to answer "did it go
 * out?" - every delivery is recorded, retried and shown back on a Logs tab.
 * Email had nothing of the sort: `wp_mail()` returns a boolean and both calls
 * in `Email` threw it away, so a site whose host silently refuses mail looked
 * exactly like a site with no registrations. That is the single most common
 * way a form plugin looks broken, and it is a reliability question rather than
 * a feature, so it belongs in core beside the webhook log it mirrors.
 *
 * What is stored is deliberately thin: who it went to, what it was about, and
 * whether the mailer accepted it. Never the body - a confirmation email
 * repeats the whole submission back, and a copy of it in a second table is a
 * second thing to purge on an erasure request for no gain.
 *
 * Every query below runs against the plugin's own
 * `{prefix}localform_email_logs` table: the name is built from the site prefix
 * plus a plugin constant, all user-supplied values go through
 * $wpdb->prepare(), and there is no core API for a custom table.
 *
 * @package LocalForm
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Email_Log {

	/** Message kinds, matching the three places LocalForm sends mail from. */
	public const TYPES = [ 'admin', 'confirmation', 'test' ];

	/** Per-user meta: the highest failed log id this user has dismissed. */
	public const DISMISSED_META = 'localform_email_failure_dismissed';

	public static function init(): void {
		add_action( 'localform_cleanup_email_logs', [ self::class, 'cleanup_old_logs' ] );
	}

	public static function schedule_cleanup(): void {
		if ( ! wp_next_scheduled( 'localform_cleanup_email_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'localform_cleanup_email_logs' );
		}
	}

	public static function unschedule_cleanup(): void {
		wp_clear_scheduled_hook( 'localform_cleanup_email_logs' );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . LOCALFORM_TABLE_EMAIL_LOGS;
	}

	/**
	 * Send one email and record what happened to it.
	 *
	 * The only place the plugin calls `wp_mail()`. `wp_mail_failed` is hooked
	 * for the duration of the call rather than globally, so the message
	 * recorded is this send's own error and not one left over from something
	 * else on the site - and so LocalForm never sees another plugin's failures.
	 *
	 * @param string          $type          One of self::TYPES.
	 * @param string|string[] $to            Recipient(s).
	 * @param string          $subject       Subject line.
	 * @param string          $body          Message body.
	 * @param string[]        $headers       Mail headers.
	 * @param string[]        $attachments   Attachment paths.
	 * @param int|null        $form_id       Form the mail belongs to, if any.
	 * @param int|null        $submission_id Submission it was triggered by, if any.
	 * @return bool Whether the mailer accepted the message.
	 */
	public static function send( string $type, $to, string $subject, string $body, array $headers = [], array $attachments = [], ?int $form_id = null, ?int $submission_id = null ): bool {
		$error   = '';
		$capture = static function ( $wp_error ) use ( &$error ) {
			if ( is_wp_error( $wp_error ) ) {
				$error = $wp_error->get_error_message();
			}
		};

		add_action( 'wp_mail_failed', $capture );

		try {
			$sent = (bool) wp_mail( $to, $subject, $body, $headers, $attachments );
		} finally {
			remove_action( 'wp_mail_failed', $capture );
		}

		if ( ! $sent && '' === $error ) {
			// wp_mail() can also return false without firing the action - a
			// filter short-circuiting it, or an empty recipient list.
			$error = __( 'The mailer rejected the message without reporting a reason.', 'localform' );
		}

		self::record( $type, $to, $subject, $sent, $error, $form_id, $submission_id );

		return $sent;
	}

	/**
	 * Write one delivery attempt to the log.
	 *
	 * @param string|string[] $to Recipient(s).
	 */
	public static function record( string $type, $to, string $subject, bool $sent, string $error = '', ?int $form_id = null, ?int $submission_id = null ): int {
		global $wpdb;

		// A form's admin notification may name up to ten people, which is a
		// longer string than this column holds. Trimming it here is a trim of
		// the *record*, after wp_mail() has already been handed the whole
		// list - the email goes to everybody either way, and the log is
		// deliberately a thin index rather than a copy of what was sent.
		$recipient = is_array( $to ) ? implode( ', ', array_map( 'strval', $to ) ) : (string) $to;

		$wpdb->insert(
			self::table(),
			[
				'form_id'       => $form_id ?: null,
				'submission_id' => $submission_id ?: null,
				'type'          => in_array( $type, self::TYPES, true ) ? $type : 'admin',
				'recipient'     => mb_substr( $recipient, 0, 255 ),
				'subject'       => mb_substr( $subject, 0, 500 ),
				'status'        => $sent ? 'sent' : 'failed',
				'error'         => '' === $error ? null : mb_substr( $error, 0, 1000 ),
			],
			[ '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array{form_id?: int, status?: string, limit?: int, offset?: int} $args
	 * @return array<int, object>
	 */
	public static function get_logs( array $args = [] ): array {
		global $wpdb;
		$table = self::table();

		$args = wp_parse_args( $args, [ 'form_id' => 0, 'status' => '', 'limit' => 25, 'offset' => 0 ] );

		$where_sql = self::where_sql( $args );
		$limit     = max( 1, (int) $args['limit'] );
		$offset    = max( 0, (int) $args['offset'] );

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		) ?: [];
	}

	/**
	 * @param array{form_id?: int, status?: string} $args
	 */
	public static function count_logs( array $args = [] ): int {
		global $wpdb;
		$table = self::table();

		$args      = wp_parse_args( $args, [ 'form_id' => 0, 'status' => '' ] );
		$where_sql = self::where_sql( $args );

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}" );
	}

	/**
	 * The most recent failure still in the log, or null when nothing failed.
	 */
	public static function latest_failure(): ?object {
		global $wpdb;
		$table = self::table();

		return $wpdb->get_row( "SELECT * FROM {$table} WHERE status = 'failed' ORDER BY id DESC LIMIT 1" ) ?: null;
	}

	/**
	 * Whether this user should be shown the "email is not going out" notice.
	 *
	 * Dismissing records the failure the user dismissed, not a date: a later
	 * failure is news again and says so, while re-reading the same one does
	 * not. Per user, because the person who saw the notice is the one who
	 * decided they had dealt with it.
	 */
	public static function unseen_failure( int $user_id ): ?object {
		if ( ! $user_id ) {
			return null;
		}

		$failure = self::latest_failure();
		if ( ! $failure ) {
			return null;
		}

		$dismissed = (int) get_user_meta( $user_id, self::DISMISSED_META, true );

		return (int) $failure->id > $dismissed ? $failure : null;
	}

	/**
	 * Remember that this user has seen every failure logged so far.
	 */
	public static function dismiss_failures( int $user_id ): void {
		$failure = self::latest_failure();

		update_user_meta( $user_id, self::DISMISSED_META, $failure ? (int) $failure->id : 0 );
	}

	public static function cleanup_old_logs(): void {
		global $wpdb;
		$table  = self::table();
		$days   = Settings::get_email_log_retention_days();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * @param array{form_id?: int, status?: string} $args
	 */
	private static function where_sql( array $args ): string {
		global $wpdb;

		$where = [ '1=1' ];

		if ( ! empty( $args['form_id'] ) ) {
			$where[] = $wpdb->prepare( 'form_id = %d', (int) $args['form_id'] );
		}
		if ( ! empty( $args['status'] ) && in_array( $args['status'], [ 'sent', 'failed' ], true ) ) {
			$where[] = $wpdb->prepare( 'status = %s', $args['status'] );
		}

		return implode( ' AND ', $where );
	}
}
