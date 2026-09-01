<?php
namespace LocalForm;

/**
 * A record of submissions that were turned away.
 *
 * Every spam check the plugin runs used to fail silently: the visitor saw
 * "Submission rejected", and nobody on the site ever learned that it had
 * happened. That cuts both ways - an owner cannot tell that the protection is
 * working, and cannot tell that it is misfiring on a real person whose browser
 * blocks the token request. This log is what makes both visible, and what the
 * link limit and blocklist below it can be tuned from.
 *
 * Deliberately not personal data: the client is recorded as a keyed hash of
 * its IP, so repeat attempts from one client group together on screen while
 * the address itself is never stored. Nothing here identifies a person, which
 * is why it needs no privacy exporter or eraser of its own.
 */
class Spam_Log {

	/** Reasons a submission can be turned away, in the order they are checked. */
	public const REASONS = [
		'blocked',
		'ip_blocked',
		'too_large',
		'honeypot',
		'origin',
		'token',
		'too_fast',
		'rate_limited',
		'captcha',
		'links',
		'keyword',
		'email_domain',
		'duplicate',
	];

	public static function init(): void {
		add_filter( 'localform_default_settings', [ self::class, 'default_settings' ] );
		add_action( 'localform_cleanup_submissions', [ self::class, 'cleanup' ] );
	}

	/**
	 * @param array $settings Existing defaults.
	 * @return array Updated defaults.
	 */
	public static function default_settings( array $settings ): array {
		return array_merge(
			$settings,
			[
				'spam_log_enabled'         => 1,
				'spam_log_retention_days'  => 30,
			]
		);
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . LOCALFORM_TABLE_SPAM_LOG;
	}

	public static function is_enabled(): bool {
		return ! empty( Settings::get_settings()['spam_log_enabled'] );
	}

	/**
	 * Record one rejected submission.
	 *
	 * Never throws and never blocks the response: a log that cannot be written
	 * is not a reason to change what the visitor is told.
	 *
	 * @param int    $form_id Form the attempt targeted.
	 * @param string $reason  One of self::REASONS.
	 * @param string $detail  Short human-readable specifics, e.g. the matched
	 *                        blocklist term. Truncated; never the submitted
	 *                        answers themselves.
	 */
	public static function record( int $form_id, string $reason, string $detail = '' ): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		if ( ! in_array( $reason, self::REASONS, true ) ) {
			$reason = 'blocked';
		}

		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::table(),
			[
				'form_id' => $form_id,
				'reason'  => $reason,
				'detail'  => mb_substr( sanitize_text_field( $detail ), 0, 190 ),
				'ip_hash' => self::client_hash(),
			],
			[ '%d', '%s', '%s', '%s' ]
		);
	}

	/**
	 * A stable, non-reversible handle for the client behind an attempt.
	 *
	 * Keyed with the site's own salt, so the hashes cannot be matched against
	 * a precomputed table of every IPv4 address - which a plain md5() of an
	 * address would be, and which would make this personal data again.
	 */
	private static function client_hash(): string {
		$ip = Security::get_client_ip();

		if ( '' === $ip ) {
			return '';
		}

		return hash_hmac( 'sha256', $ip, wp_salt( 'localform_spam' ) );
	}

	/**
	 * @param array $args form_id, reason, limit, offset.
	 * @return object[]
	 */
	public static function get_entries( array $args = [] ): array {
		global $wpdb;

		$table  = self::table();
		$where  = [ '1=1' ];
		$params = [];

		if ( ! empty( $args['form_id'] ) ) {
			$where[]  = 'form_id = %d';
			$params[] = (int) $args['form_id'];
		}

		if ( ! empty( $args['reason'] ) && in_array( $args['reason'], self::REASONS, true ) ) {
			$where[]  = 'reason = %s';
			$params[] = $args['reason'];
		}

		$limit  = max( 1, (int) ( $args['limit'] ?? 50 ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$sql = 'SELECT * FROM ' . $table . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d';

		$params[] = $limit;
		$params[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * @param array $args form_id, reason, since (MySQL datetime, site time).
	 */
	public static function count_entries( array $args = [] ): int {
		global $wpdb;

		$table  = self::table();
		$where  = [ '1=1' ];
		$params = [];

		if ( ! empty( $args['form_id'] ) ) {
			$where[]  = 'form_id = %d';
			$params[] = (int) $args['form_id'];
		}

		if ( ! empty( $args['reason'] ) && in_array( $args['reason'], self::REASONS, true ) ) {
			$where[]  = 'reason = %s';
			$params[] = $args['reason'];
		}

		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = (string) $args['since'];
		}

		$sql = 'SELECT COUNT(*) FROM ' . $table . ' WHERE ' . implode( ' AND ', $where );

		if ( ! $params ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return (int) $wpdb->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * How many attempts were turned away in the last N days, by reason.
	 *
	 * @return array<string, int> Reason => count, highest first.
	 */
	public static function summary( int $days = 7, int $form_id = 0 ): array {
		global $wpdb;

		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, $days ) * DAY_IN_SECONDS ) );

		if ( $form_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT reason, COUNT(*) AS total FROM ' . $table . ' WHERE created_at >= %s AND form_id = %d GROUP BY reason', $since, $form_id ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT reason, COUNT(*) AS total FROM ' . $table . ' WHERE created_at >= %s GROUP BY reason', $since ) );
		}

		$summary = [];
		foreach ( (array) $rows as $row ) {
			$summary[ (string) $row->reason ] = (int) $row->total;
		}

		arsort( $summary );

		return $summary;
	}

	/**
	 * Human-readable labels for the reasons above.
	 *
	 * @return array<string, string>
	 */
	public static function reason_labels(): array {
		return [
			'blocked'      => __( 'Blocked client', 'localform' ),
			'ip_blocked'   => __( 'Blocked IP address', 'localform' ),
			'too_large'    => __( 'Submission too large', 'localform' ),
			'honeypot'     => __( 'Honeypot filled in', 'localform' ),
			'origin'       => __( 'Came from another website', 'localform' ),
			'token'        => __( 'Failed the browser check', 'localform' ),
			'too_fast'     => __( 'Submitted too quickly', 'localform' ),
			'rate_limited' => __( 'Rate limited', 'localform' ),
			'captcha'      => __( 'Failed the challenge', 'localform' ),
			'links'        => __( 'Too many links', 'localform' ),
			'keyword'      => __( 'Blocked word', 'localform' ),
			'email_domain' => __( 'Blocked email domain', 'localform' ),
			'duplicate'    => __( 'Duplicate submission', 'localform' ),
		];
	}

	public static function reason_label( string $reason ): string {
		$labels = self::reason_labels();
		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * Delete every entry, whatever its age. Used by the "clear the log" button.
	 */
	public static function clear( int $form_id = 0 ): int {
		global $wpdb;

		$table = self::table();

		if ( $form_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $table . ' WHERE form_id = %d', $form_id ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->query( 'DELETE FROM ' . $table );
	}

	/**
	 * Drop entries past the retention window. Runs on the plugin's existing
	 * daily cleanup event rather than a schedule of its own.
	 */
	public static function cleanup(): void {
		global $wpdb;

		$days = max( 1, (int) ( Settings::get_settings()['spam_log_retention_days'] ?? 30 ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) ) ) );
	}
}
