<?php
/**
 * Webhook delivery log.
 *
 * Every query below runs against the plugin's own `{prefix}localform_webhook_logs`
 * table: the name is built from the site prefix plus a plugin constant, so it can
 * never be a placeholder; all user-supplied values go through $wpdb->prepare(),
 * and ORDER BY parts are matched against a hard-coded allow-list first. There is
 * no core API for a custom table, and the delivery lease in deliver() depends on
 * reading the row's committed state, so caching is deliberately absent.
 *
 * @package LocalForm
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace LocalForm;

class Webhook {

	private const MAX_ATTEMPTS = 3;

	/** How long a claimed delivery stays leased before another worker may retry it. */
	private const LEASE_SECONDS = 60;

	public static function init(): void {
		add_action( 'localform_deliver_webhook', [ self::class, 'deliver' ], 10, 1 );
		add_action( 'localform_cleanup_webhook_logs', [ self::class, 'cleanup_old_logs' ] );
	}

	/**
	 * Schedule the cleanup cron event.
	 */
	public static function schedule_cleanup(): void {
		if ( ! wp_next_scheduled( 'localform_cleanup_webhook_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'localform_cleanup_webhook_logs' );
		}
	}

	/**
	 * Unschedule the cleanup cron event.
	 */
	public static function unschedule_cleanup(): void {
		wp_clear_scheduled_hook( 'localform_cleanup_webhook_logs' );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . LOCALFORM_TABLE_WEBHOOK_LOGS;
	}

	/**
	 * Queue a webhook delivery.
	 *
	 * @param int|null    $submission_id The submission ID.
	 * @param string      $url           The webhook URL.
	 * @param array       $payload       The webhook payload.
	 * @param int|null    $form_id       Optional form ID.
	 * @param string|null $client_token  Optional client token.
	 *
	 * @return int The webhook log ID on success, 0 on failure.
	 */
	public static function queue( ?int $submission_id, string $url, array $payload, ?int $form_id = null, ?string $client_token = null ): int {
		global $wpdb;
		$table = self::table();

		$inserted = $wpdb->insert(
			$table,
			[
				'submission_id' => $submission_id,
				'form_id'       => $form_id,
				'url'           => $url,
				'payload'       => wp_json_encode( $payload ),
				'client_token'  => $client_token,
				'status'        => 'pending',
			],
			[ '%d', '%d', '%s', '%s', '%s', '%s' ]
		);

		$log_id = (int) $wpdb->insert_id;

		// Check if insert failed or no insert_id was generated.
		if ( ! $inserted || ! $log_id ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'LocalForm: Failed to insert webhook log for URL: ' . $url ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only reached with WP_DEBUG on.
			}
			return 0;
		}

		self::schedule_delivery( $log_id, 0 );

		// Register immediate delivery attempt on shutdown.
		add_action(
			'shutdown',
			function () use ( $log_id ) {
				self::deliver( $log_id );
			}
		);

		return $log_id;
	}

	public static function schedule_delivery( int $log_id, ?int $attempts = null ): void {
		// Use provided attempts value, otherwise fetch from log.
		if ( $attempts === null ) {
			$log = self::get( $log_id );
			if ( ! $log || $log->status === 'completed' ) {
				return;
			}
			$attempts = (int) $log->attempts;
		}

		$delay = self::backoff_delay( $attempts );
		$when  = time() + $delay;

		wp_schedule_single_event( $when, 'localform_deliver_webhook', [ $log_id ] );

		global $wpdb;
		$table = self::table();
		$wpdb->update(
			$table,
			[
				'scheduled_at' => gmdate( 'Y-m-d H:i:s', $when ),
			],
			[ 'id' => $log_id ],
			[ '%s' ],
			[ '%d' ]
		);
	}

	public static function deliver( int $log_id ): void {
		$log = self::get( $log_id );
		if ( ! $log || $log->status === 'completed' ) {
			return;
		}

		global $wpdb;
		$table    = self::table();
		$attempts = (int) $log->attempts + 1;
		$now      = time();

		// Claim the log for the duration of the POST. queue() arms both a
		// due-now cron event and a shutdown callback, so two workers can reach
		// the same log; the status check above is a read-then-write, and the
		// row stays 'pending' for the whole 15s request, so both would POST it.
		// 'sending' is a lease: a second worker finds no row to claim and bails.
		// scheduled_at doubles as the lease timestamp so a worker that dies
		// mid-flight doesn't wedge the log - after LEASE_SECONDS it is retryable.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'sending', attempts = %d, scheduled_at = %s
				 WHERE id = %d AND ( status = 'pending' OR ( status = 'sending' AND scheduled_at < %s ) )",
				$attempts,
				gmdate( 'Y-m-d H:i:s', $now ),
				$log_id,
				gmdate( 'Y-m-d H:i:s', $now - self::LEASE_SECONDS )
			)
		);

		if ( ! $claimed ) {
			return;
		}

		$secret  = Settings::get_webhook_secret();
		$payload = is_array( $log->payload ) ? wp_json_encode( $log->payload ) : (string) $log->payload;

		$args = [
			'body'      => $payload,
			'timeout'   => 15,
			'headers'   => [
				'Content-Type' => 'application/json',
			],
			'sslverify' => true,
		];

		if ( $secret ) {
			$args['headers']['X-LocalForm-Signature'] = hash_hmac( 'sha256', $payload, $secret );
		}

		/*
		 * wp_safe_remote_post(), not wp_remote_post(): the URL is an
		 * administrator's to set, but "an administrator set it" is a weaker
		 * guarantee than it sounds. It is one stolen session, one over-trusted
		 * editor, or one bug in any plugin that can write a form away from
		 * being a request this server makes to an address of somebody else's
		 * choosing - and the interesting addresses are the ones only this
		 * server can reach. 169.254.169.254 hands out cloud credentials to
		 * anything on the instance that asks.
		 *
		 * The safe variant runs the URL through wp_http_validate_url(), which
		 * refuses loopback, private and link-local addresses. A site that
		 * genuinely does deliver to an internal endpoint can allow that with
		 * core's own `http_request_host_is_external` filter - a decision made
		 * once, in code, rather than a door left open for every URL the
		 * settings accept.
		 */
		add_filter( 'http_allowed_safe_ports', [ self::class, 'allow_this_webhooks_port' ], 10, 3 );

		$response = wp_safe_remote_post( $log->url, $args );

		remove_filter( 'http_allowed_safe_ports', [ self::class, 'allow_this_webhooks_port' ], 10 );

		$code = 0;
		$body = '';

		if ( is_wp_error( $response ) ) {
			$body = $response->get_error_message();
		} else {
			$code = wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );
		}

		$success      = $code >= 200 && $code < 300;
		$status       = $success ? 'completed' : ( $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending' );
		$redirect_url = $success ? self::extract_redirect_url( $response, $body ) : null;

		$wpdb->update(
			$table,
			[
				'response_code' => $code,
				'response_body' => $body,
				'redirect_url'  => $redirect_url,
				'attempts'      => $attempts,
				'status'        => $status,
			],
			[ 'id' => $log_id ],
			[ '%d', '%s', '%s', '%d', '%s' ],
			[ '%d' ]
		);

		if ( ! $success && $attempts < self::MAX_ATTEMPTS ) {
			self::schedule_delivery( $log_id );
		}
	}

	/**
	 * Let a webhook be delivered to a port outside core's short safe list.
	 *
	 * The safe list is 80, 443 and 8080, which is right for the general case
	 * and wrong for this one. Half of what people point a webhook at is
	 * something they run themselves on the port its own documentation gave it
	 * - n8n on 5678, Node-RED on 1880, Home Assistant on 8123 - and every one
	 * of those is an ordinary public host that happens not to be on 443.
	 * Refusing them buys nothing: the address this check exists to keep the
	 * server away from is an internal one, and an internal address is no less
	 * internal for being on port 80.
	 *
	 * So the port rule is relaxed and the private-address rule is not. This is
	 * added around one call and removed straight after, so it changes nothing
	 * about any other request this site makes.
	 *
	 * @param int[]  $ports Ports core considers safe.
	 * @param string $host  Host being requested.
	 * @param string $url   The full URL.
	 * @return int[] Ports to accept for this request.
	 */
	public static function allow_this_webhooks_port( $ports, $host = '', $url = '' ): array {
		$ports = (array) $ports;
		$port  = wp_parse_url( (string) $url, PHP_URL_PORT );

		if ( $port ) {
			$ports[] = (int) $port;
		}

		return $ports;
	}

	public static function extract_redirect_url( $response, string $body ): ?string {
		$redirect_url   = '';
		$header_name    = Settings::get_webhook_redirect_header();
		$response_key   = Settings::get_webhook_redirect_key();

		if ( ! is_wp_error( $response ) ) {
			$redirect_header = wp_remote_retrieve_header( $response, $header_name );
			if ( $redirect_header ) {
				$redirect_url = is_array( $redirect_header ) ? reset( $redirect_header ) : (string) $redirect_header;
			}
		}

		if ( ! $redirect_url ) {
			$data = json_decode( $body, true );
			if ( is_array( $data ) && ! empty( $data[ $response_key ] ) ) {
				$redirect_url = (string) $data[ $response_key ];
			}
		}

		if ( ! $redirect_url ) {
			return null;
		}

		$redirect_url = esc_url_raw( $redirect_url );
		$scheme       = wp_parse_url( $redirect_url, PHP_URL_SCHEME );

		return in_array( $scheme, [ 'http', 'https' ], true ) ? $redirect_url : null;
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );

		if ( $row ) {
			$row->payload = json_decode( (string) $row->payload, true ) ?: [];
		}

		return $row ?: null;
	}

	public static function get_by_submission( int $submission_id ): array {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE submission_id = %d ORDER BY id ASC", $submission_id ) ) ?: [];
	}

	public static function get_by_client_token( string $client_token ): array {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE client_token = %s ORDER BY id ASC", $client_token ) ) ?: [];
	}

	public static function get_logs( array $args = [] ): array {
		global $wpdb;
		$table = self::table();

		$defaults = [
			'form_id' => 0,
			'status'  => '',
			'orderby' => 'id',
			'order'   => 'DESC',
			'limit'   => 50,
			'offset'  => 0,
		];
		$args     = wp_parse_args( $args, $defaults );

		$where = [ '1=1' ];
		if ( ! empty( $args['form_id'] ) ) {
			$where[] = $wpdb->prepare( 'form_id = %d', (int) $args['form_id'] );
		}
		if ( ! empty( $args['status'] ) ) {
			$where[] = $wpdb->prepare( 'status = %s', sanitize_text_field( $args['status'] ) );
		}

		$orderby = in_array( $args['orderby'], [ 'id', 'created_at' ], true ) ? $args['orderby'] : 'id';
		$order   = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';
		$limit   = max( 1, (int) $args['limit'] );
		$offset  = max( 0, (int) $args['offset'] );

		$where_sql = implode( ' AND ', $where );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		foreach ( $results as $row ) {
			$row->payload = json_decode( (string) $row->payload, true ) ?: [];
		}

		return $results ?: [];
	}

	public static function count_logs( array $args = [] ): int {
		global $wpdb;
		$table = self::table();

		$defaults = [
			'form_id' => 0,
			'status'  => '',
		];
		$args     = wp_parse_args( $args, $defaults );

		$where = [ '1=1' ];
		if ( ! empty( $args['form_id'] ) ) {
			$where[] = $wpdb->prepare( 'form_id = %d', (int) $args['form_id'] );
		}
		if ( ! empty( $args['status'] ) ) {
			$where[] = $wpdb->prepare( 'status = %s', sanitize_text_field( $args['status'] ) );
		}

		$where_sql = implode( ' AND ', $where );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}" );
	}

	public static function cleanup_old_logs(): void {
		global $wpdb;
		$table  = self::table();
		$days   = Settings::get_webhook_log_retention_days();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	private static function backoff_delay( int $attempts ): int {
		$delays = [ 0, 60, 300 ]; // 0s, 1m, 5m
		return $delays[ min( $attempts, count( $delays ) - 1 ) ];
	}
}
