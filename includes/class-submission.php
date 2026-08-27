<?php
/**
 * Submission storage.
 *
 * Every query below runs against the plugin's own `{prefix}localform_submissions`
 * table: the name is built from the site prefix plus a plugin constant, so it can
 * never be a placeholder; all user-supplied values go through $wpdb->prepare(),
 * and ORDER BY parts are matched against a hard-coded allow-list first. There is
 * no core API for a custom table and no object cache to consult, so the direct
 * call and no-caching sniffs are silenced for the whole file rather than on each
 * of a dozen otherwise identical lines.
 *
 * @package LocalForm
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace LocalForm;

class Submission {

	public static function init(): void {
		add_action( 'localform_cleanup_submissions', [ self::class, 'cleanup_old_submissions' ] );
	}

	public static function schedule_cleanup(): void {
		if ( ! wp_next_scheduled( 'localform_cleanup_submissions' ) ) {
			wp_schedule_event( time(), 'daily', 'localform_cleanup_submissions' );
		}
	}

	public static function unschedule_cleanup(): void {
		wp_clear_scheduled_hook( 'localform_cleanup_submissions' );
	}

	/**
	 * How many expired submissions the retention purge loads at once. Each
	 * batch is read before it is deleted so `localform_submission_deleted`
	 * can fire per row - an add-on holding a file for a submission has no
	 * other way to learn the row went away.
	 */
	private const PURGE_BATCH_SIZE = 100;

	public static function cleanup_old_submissions(): void {
		$days = Settings::get_submission_retention_days();
		if ( $days <= 0 ) {
			return;
		}

		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

		do {
			$batch = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE created_at < %s ORDER BY id ASC LIMIT %d",
					$cutoff,
					self::PURGE_BATCH_SIZE
				)
			);

			if ( ! $batch ) {
				return;
			}

			foreach ( $batch as $row ) {
				$row->data = json_decode( (string) $row->data, true ) ?: [];
			}

			$ids          = array_map( static fn( $row ) => (int) $row->id, $batch );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) );

			foreach ( $batch as $row ) {
				self::fire_deleted( (int) $row->id, $row );
			}
		} while ( count( $batch ) === self::PURGE_BATCH_SIZE );
	}

	/**
	 * Announce that a submission row is gone, so anything stored outside the
	 * table on its behalf - Pro's uploaded files, above all - can go with it.
	 *
	 * @param int    $id  The deleted submission's ID.
	 * @param object $row The submission as it was, with `data` already decoded.
	 */
	private static function fire_deleted( int $id, object $row ): void {
		/**
		 * Fires after a single submission row was deleted, by hand or by the
		 * retention purge. Deleting a form does not fire this per row - it
		 * drops its submissions in one query; use `localform_form_deleted`.
		 *
		 * The row is already gone: `$submission` is the last copy of it, and
		 * is the only way to reach data an add-on stored under a value the
		 * row was holding.
		 *
		 * @since 2.4.0
		 *
		 * @param int    $id         The deleted submission's ID.
		 * @param object $submission The submission as it was, `data` decoded.
		 */
		do_action( 'localform_submission_deleted', $id, $row );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . LOCALFORM_TABLE_SUBMISSIONS;
	}

	/**
	 * @param int         $form_id    Owning form.
	 * @param array       $data       Submitted values.
	 * @param string|null $created_at Explicit MySQL datetime, used when
	 *                                restoring a backup so the original
	 *                                submission date survives. Null lets the
	 *                                column default to the current time.
	 * @return int Inserted ID, or 0 on failure.
	 */
	public static function save( int $form_id, array $data, ?string $created_at = null ): int {
		global $wpdb;
		$table = self::table();

		$row     = [
			'form_id' => $form_id,
			'data'    => wp_json_encode( $data ),
		];
		$formats = [ '%d', '%s' ];

		if ( null !== $created_at ) {
			$row['created_at'] = $created_at;
			$formats[]         = '%s';
		}

		$result = $wpdb->insert( $table, $row, $formats );

		if ( false === $result || ! $wpdb->insert_id ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'LocalForm: submission insert failed: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only reached with WP_DEBUG on.
			}
			return 0;
		}

		Response_Summary::invalidate( $form_id );

		return (int) $wpdb->insert_id;
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );

		if ( $row ) {
			$row->data = json_decode( (string) $row->data, true ) ?: [];
		}

		return $row ?: null;
	}

	/**
	 * The filters `get_by_form()`, `count_by_form()` and `stream_by_form()`
	 * all understand, and their defaults.
	 *
	 * `date_from`/`date_to` are inclusive Y-m-d days, compared against
	 * `created_at` as-is - the same space `mysql2date()` reads it back in for
	 * the admin table, so a day picked on screen matches the dates shown
	 * there. `search` is a substring match against the stored JSON, so it
	 * spans every answer of a submission at once.
	 *
	 * `since` is the exclusive datetime version of `date_from`, for a caller
	 * resuming where it left off - a scheduled export asking for what arrived
	 * after the last one it sent, which a whole-day bound would hand back
	 * twice.
	 */
	private const FILTER_DEFAULTS = [
		'date_from' => '',
		'date_to'   => '',
		'search'    => '',
		'since'     => '',
	];

	/**
	 * Builds the shared WHERE clause for a form's submissions.
	 *
	 * @param int   $form_id Owning form.
	 * @param array $args    Any of self::FILTER_DEFAULTS.
	 * @return array{0:string,1:array} SQL fragment (with %s/%d placeholders) and its values.
	 */
	private static function where_clauses( int $form_id, array $args ): array {
		global $wpdb;

		$args = wp_parse_args( $args, self::FILTER_DEFAULTS );

		$sql    = 'WHERE form_id = %d';
		$params = [ $form_id ];

		$from = self::sanitize_filter_date( (string) $args['date_from'] );
		if ( '' !== $from ) {
			$sql     .= ' AND created_at >= %s';
			$params[] = $from . ' 00:00:00';
		}

		$to = self::sanitize_filter_date( (string) $args['date_to'] );
		if ( '' !== $to ) {
			$sql     .= ' AND created_at <= %s';
			$params[] = $to . ' 23:59:59';
		}

		$since = trim( (string) $args['since'] );
		if ( '' !== $since ) {
			$sql     .= ' AND created_at > %s';
			$params[] = $since;
		}

		$search = trim( (string) $args['search'] );
		if ( '' !== $search ) {
			$sql     .= ' AND data LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		return [ $sql, $params ];
	}

	/**
	 * Accepts a Y-m-d day, and only a real one - anything else filters nothing
	 * rather than narrowing the query to a date MySQL would read as zero.
	 */
	public static function sanitize_filter_date( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return ( $date && $date->format( 'Y-m-d' ) === $value ) ? $value : '';
	}

	/**
	 * @param int   $form_id Owning form.
	 * @param array $args    self::FILTER_DEFAULTS, plus orderby/order/limit/offset.
	 *                       A `limit` of -1 returns every matching row.
	 */
	public static function get_by_form( int $form_id, array $args = [] ): array {
		global $wpdb;
		$table = self::table();

		$defaults = self::FILTER_DEFAULTS + [
			'orderby' => 'id',
			'order'   => 'DESC',
			'limit'   => 50,
			'offset'  => 0,
		];
		$args     = wp_parse_args( $args, $defaults );

		$orderby = in_array( $args['orderby'], [ 'id', 'created_at' ], true ) ? $args['orderby'] : 'id';
		$order   = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';
		$offset  = max( 0, (int) $args['offset'] );

		[ $where, $params ] = self::where_clauses( $form_id, $args );

		$limit_sql = '';
		if ( -1 !== (int) $args['limit'] ) {
			$limit_sql = ' LIMIT %d OFFSET %d';
			$params[]  = max( 1, (int) $args['limit'] );
			$params[]  = $offset;
		} elseif ( $offset > 0 ) {
			// MySQL has no OFFSET without a LIMIT; the documented maximum stands in.
			$limit_sql = ' LIMIT 18446744073709551615 OFFSET %d';
			$params[]  = $offset;
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} {$where} ORDER BY {$orderby} {$order}{$limit_sql}",
				$params
			)
		);

		foreach ( $results as $row ) {
			$row->data = json_decode( (string) $row->data, true ) ?: [];
		}

		return $results ?: [];
	}

	/**
	 * Walks every submission matching $args without holding them all in
	 * memory, so an export can be as large as the form actually is.
	 *
	 * Pages by ID rather than OFFSET: a submission arriving mid-export shifts
	 * every later OFFSET page by one, which silently skips a row. Ordering is
	 * always by ID - within a form it matches created_at order anyway.
	 *
	 * @param int   $form_id Owning form.
	 * @param array $args    self::FILTER_DEFAULTS, plus `order`.
	 * @param int   $batch   Rows to load per query.
	 * @return \Generator<object> Submissions, `data` already decoded.
	 */
	public static function stream_by_form( int $form_id, array $args = [], int $batch = 500 ): \Generator {
		global $wpdb;
		$table = self::table();

		$args  = wp_parse_args( $args, self::FILTER_DEFAULTS + [ 'order' => 'DESC' ] );
		$asc   = strtoupper( (string) $args['order'] ) === 'ASC';
		$batch = max( 1, $batch );

		[ $base_where, $base_params ] = self::where_clauses( $form_id, $args );

		$cursor = null;

		do {
			$where  = $base_where;
			$params = $base_params;

			if ( null !== $cursor ) {
				$where   .= $asc ? ' AND id > %d' : ' AND id < %d';
				$params[] = $cursor;
			}

			$params[] = $batch;

			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} {$where} ORDER BY id " . ( $asc ? 'ASC' : 'DESC' ) . ' LIMIT %d',
					$params
				)
			);

			if ( ! $rows ) {
				return;
			}

			foreach ( $rows as $row ) {
				$row->data = json_decode( (string) $row->data, true ) ?: [];
				$cursor    = (int) $row->id;
				yield $row;
			}
		} while ( count( $rows ) === $batch );
	}

	/**
	 * @param int   $form_id Owning form.
	 * @param array $args    self::FILTER_DEFAULTS. Empty counts the whole form.
	 */
	public static function count_by_form( int $form_id, array $args = [] ): int {
		global $wpdb;
		$table = self::table();

		[ $where, $params ] = self::where_clauses( $form_id, $args );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $params ) );
	}

	/**
	 * Finds submissions holding a string, across every form.
	 *
	 * Only the privacy exporter and eraser need this: a data request arrives
	 * as an email address with no form attached to it.
	 *
	 * @param string $term   Substring to match against the stored JSON.
	 * @param int    $limit  Maximum rows.
	 * @param int    $offset Rows to skip.
	 * @return object[] Submissions, `data` already decoded, oldest first.
	 */
	public static function search_all_forms( string $term, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$table = self::table();

		$term = trim( $term );
		if ( '' === $term ) {
			return [];
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE data LIKE %s ORDER BY id ASC LIMIT %d OFFSET %d",
				'%' . $wpdb->esc_like( $term ) . '%',
				max( 1, $limit ),
				max( 0, $offset )
			)
		);

		foreach ( $results as $row ) {
			$row->data = json_decode( (string) $row->data, true ) ?: [];
		}

		return $results ?: [];
	}

	/**
	 * How many submissions this site has stored, across every form.
	 */
	public static function count_all(): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	public static function counts_by_form(): array {
		global $wpdb;
		$table = self::table();
		$results = $wpdb->get_results( "SELECT form_id, COUNT(*) AS total FROM {$table} GROUP BY form_id" );

		$counts = [];
		if ( is_array( $results ) ) {
			foreach ( $results as $row ) {
				$counts[ (int) $row->form_id ] = (int) $row->total;
			}
		}
		return $counts;
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		$table = self::table();

		// Look up the owning form before the row disappears, so its cached
		// response summary can be invalidated.
		$submission = self::get( $id );

		$deleted = (bool) $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );

		if ( $deleted && $submission ) {
			Response_Summary::invalidate( (int) $submission->form_id );
			self::fire_deleted( $id, $submission );
		}

		return $deleted;
	}
}
