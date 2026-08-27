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

	public static function get_by_form( int $form_id, array $args = [] ): array {
		global $wpdb;
		$table = self::table();

		$defaults = [
			'orderby' => 'id',
			'order'   => 'DESC',
			'limit'   => 50,
			'offset'  => 0,
		];
		$args     = wp_parse_args( $args, $defaults );

		$orderby = in_array( $args['orderby'], [ 'id', 'created_at' ], true ) ? $args['orderby'] : 'id';
		$order   = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';
		$limit   = max( 1, (int) $args['limit'] );
		$offset  = max( 0, (int) $args['offset'] );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE form_id = %d ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
				$form_id,
				$limit,
				$offset
			)
		);

		foreach ( $results as $row ) {
			$row->data = json_decode( (string) $row->data, true ) ?: [];
		}

		return $results ?: [];
	}

	public static function count_by_form( int $form_id ): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE form_id = %d", $form_id ) );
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
