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

	/**
	 * Rows read per batch when a search has to be matched after decryption.
	 * Larger than the purge batch because nothing here is written back - it is
	 * a read, a decrypt and a discard.
	 */
	private const SCAN_BATCH_SIZE = 200;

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
				$row->data = Encryption::decode( $row->data );
			}

			$ids          = array_map( static fn( $row ) => (int) $row->id, $batch );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is one %d per id, built on the line above.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) );
			self::flush_cache();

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
	 * @param int         $user_id    Who submitted, or 0 for nobody signed in.
	 *                                Kept in its own column rather than among
	 *                                the answers, where it would collide with
	 *                                a question named "user_id" and show up in
	 *                                exports as one more answer.
	 * @return int Inserted ID, or 0 on failure.
	 */
	public static function save( int $form_id, array $data, ?string $created_at = null, int $user_id = 0 ): int {
		global $wpdb;
		$table = self::table();

		$row     = [
			'form_id' => $form_id,
			'user_id' => max( 0, $user_id ),
			'data'    => Encryption::encode( $data ),
		];
		$formats = [ '%d', '%d', '%s' ];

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
		self::flush_cache();

		return (int) $wpdb->insert_id;
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );

		if ( $row ) {
			$row->data = Encryption::decode( $row->data );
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
		if ( '' !== $search && ! self::search_needs_scan() ) {
			[ $like, $like_params ] = self::like_clause( $search );

			$sql   .= ' AND ' . $like;
			$params = array_merge( $params, $like_params );
		}

		return [ $sql, $params ];
	}

	/**
	 * A search term as the `data` column spells it.
	 *
	 * The column holds JSON, and JSON does not store what was typed: `José`
	 * is in there as `Jos\u00e9`, `https://` as `https:\/\/` and a double
	 * quote as `\"`. Matching the raw term against that finds nothing for a
	 * name with an accent, any URL and any date written with slashes - so the
	 * term is put through the same encoder the answers went through.
	 *
	 * @param string $term Search term as typed.
	 */
	private static function stored_term( string $term ): string {
		$json = wp_json_encode( $term );

		return ( is_string( $json ) && strlen( $json ) >= 2 ) ? substr( $json, 1, -1 ) : $term;
	}

	/**
	 * The `data LIKE` condition for a search term, and its values.
	 *
	 * MySQL folds case for the letters it can see, which stops at the escape:
	 * `\u00e9` and `\u00c9` are different strings to it, so `josé` would not
	 * find `JOSÉ`. A term with anything outside ASCII is therefore also tried
	 * in lower, upper and title case. A plain ASCII term needs none of that
	 * and gets the single condition it always had.
	 *
	 * @param string $term Search term, already known to be non-empty.
	 * @return array{0:string,1:array} Parenthesised SQL fragment and its values.
	 */
	private static function like_clause( string $term ): array {
		global $wpdb;

		$variants = [ $term ];

		if ( function_exists( 'mb_strtolower' ) && preg_match( '/[^\x00-\x7F]/', $term ) ) {
			$variants[] = mb_strtolower( $term, 'UTF-8' );
			$variants[] = mb_strtoupper( $term, 'UTF-8' );
			$variants[] = mb_convert_case( $term, MB_CASE_TITLE, 'UTF-8' );
		}

		$stored = array_values( array_unique( array_map( [ self::class, 'stored_term' ], $variants ) ) );
		$params = [];

		foreach ( $stored as $variant ) {
			$params[] = '%' . $wpdb->esc_like( $variant ) . '%';
		}

		return [ '( ' . implode( ' OR ', array_fill( 0, count( $params ), 'data LIKE %s' ) ) . ' )', $params ];
	}

	/**
	 * Whether a search term has to be matched in PHP rather than by MySQL.
	 *
	 * `data LIKE` is how every search here works, and it matches nothing at
	 * all once the column holds ciphertext - which would quietly report "no
	 * responses found" for a form full of them. So when the table can contain
	 * encrypted rows the term is dropped from the query and applied after
	 * decryption instead: slower, and correct, which is the right way round.
	 *
	 * Keyed on whether anything has *actually* been encrypted rather than on
	 * the setting, so a site that has never switched it on keeps the indexed
	 * path, and so does one that has since converted everything back.
	 */
	private static function search_needs_scan(): bool {
		return Encryption::table_has_ciphertext();
	}

	/**
	 * The search term to apply in PHP, or '' when MySQL already applied it.
	 *
	 * @param array $args Any of self::FILTER_DEFAULTS.
	 */
	private static function scan_term( array $args ): string {
		$search = trim( (string) ( $args['search'] ?? '' ) );

		return ( '' !== $search && self::search_needs_scan() ) ? $search : '';
	}

	/**
	 * Whether a decoded response matches a search term.
	 *
	 * Matched against the answers as JSON, as `data LIKE` does, so a term
	 * spans every answer and behaves the same way whether the column was
	 * encrypted or not. Here the JSON is written without the unicode and
	 * slash escapes, and the term is given the escapes that remain (a quote,
	 * a backslash), so an accented name or a URL is found as typed.
	 *
	 * @param array  $data Decoded answers.
	 * @param string $term Search term, already known to be non-empty.
	 */
	private static function row_matches( array $data, string $term ): bool {
		$flags    = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		$haystack = (string) wp_json_encode( $data, $flags );
		$needle   = wp_json_encode( $term, $flags );
		$needle   = ( is_string( $needle ) && strlen( $needle ) >= 2 ) ? substr( $needle, 1, -1 ) : $term;

		if ( function_exists( 'mb_stripos' ) ) {
			return false !== mb_stripos( $haystack, $needle, 0, 'UTF-8' );
		}

		return false !== stripos( $haystack, $needle );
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

		// A term MySQL cannot match has to be paged in PHP too: LIMIT/OFFSET
		// over rows that were never filtered would page through the wrong set.
		// stream_by_form() walks by id in batches, so this stays bounded by
		// the page being asked for rather than by the size of the form.
		if ( '' !== self::scan_term( $args ) ) {
			return self::scan_page( $form_id, $args, $order, $offset, (int) $args['limit'] );
		}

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
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are in {$where} and {$limit_sql}, built with $params in step beside them.
				"SELECT * FROM {$table} {$where} ORDER BY {$orderby} {$order}{$limit_sql}",
				$params
			)
		);

		foreach ( $results as $row ) {
			$row->data = Encryption::decode( $row->data );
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

		// Non-empty only when the column can hold ciphertext, in which case
		// where_clauses() left the term out of the query for us to apply here.
		$scan = self::scan_term( $args );

		$cursor = null;

		do {
			$where  = $base_where;
			$params = $base_params;

			if ( null !== $cursor ) {
				$where   .= $asc ? ' AND id > %d' : ' AND id < %d';
				$params[] = $cursor;
			}

			$params[] = $batch;

			$direction = $asc ? 'ASC' : 'DESC';

			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are in {$where}, built with $params by where_clauses().
				$wpdb->prepare(
					"SELECT * FROM {$table} {$where} ORDER BY id {$direction} LIMIT %d",
					$params
				)
			);

			if ( ! $rows ) {
				return;
			}

			foreach ( $rows as $row ) {
				$row->data = Encryption::decode( $row->data );
				// Advanced for every row read, matching or not: it is the
				// paging cursor, not a count of what came back.
				$cursor = (int) $row->id;

				if ( '' !== $scan && ! self::row_matches( $row->data, $scan ) ) {
					continue;
				}

				yield $row;
			}
		} while ( count( $rows ) === $batch );
	}

	/**
	 * One page of a search MySQL could not run, taken off the streaming walk.
	 *
	 * @param int    $form_id Owning form.
	 * @param array  $args    self::FILTER_DEFAULTS.
	 * @param string $order   'ASC' or 'DESC'.
	 * @param int    $offset  Matching rows to skip.
	 * @param int    $limit   Rows to return, or -1 for all of them.
	 * @return object[] Submissions, `data` already decoded.
	 */
	private static function scan_page( int $form_id, array $args, string $order, int $offset, int $limit ): array {
		$rows    = [];
		$skipped = 0;
		$wanted  = -1 === $limit ? PHP_INT_MAX : max( 1, $limit );

		foreach ( self::stream_by_form( $form_id, $args + [ 'order' => $order ] ) as $row ) {
			if ( $skipped < $offset ) {
				++$skipped;
				continue;
			}

			$rows[] = $row;

			if ( count( $rows ) >= $wanted ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * @param int   $form_id Owning form.
	 * @param array $args    self::FILTER_DEFAULTS. Empty counts the whole form.
	 */
	public static function count_by_form( int $form_id, array $args = [] ): int {
		global $wpdb;
		$table = self::table();

		// Same reason as get_by_form(): COUNT(*) over an unfiltered query
		// would report every response in the form as a match.
		if ( '' !== self::scan_term( $args ) ) {
			$count = 0;

			foreach ( self::stream_by_form( $form_id, $args ) as $ignored ) {
				++$count;
			}

			return $count;
		}

		[ $where, $params ] = self::where_clauses( $form_id, $args );

		// A form with a capacity limit counts its responses on every render,
		// to decide whether it is full - so this is a COUNT(*) over a growing
		// table on the visitor's critical path. The filtered counts the
		// responses screen asks for go through the same key, distinguished by
		// the arguments they were built from.
		$key = sprintf( 'count:%d:%s:%s', $form_id, md5( (string) wp_json_encode( $args ) ), self::last_changed() );

		$count = wp_cache_get( $key, self::CACHE_GROUP );
		if ( false !== $count ) {
			return (int) $count;
		}

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are in {$where}, built with $params by where_clauses().
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $params ) );

		wp_cache_set( $key, $count, self::CACHE_GROUP );

		return $count;
	}

	/**
	 * Object cache group for response counts.
	 *
	 * Only counts, not the rows themselves: a responses screen reads whole
	 * submissions once and pages through them, while the capacity check reads
	 * the same number over and over on the front end.
	 */
	private const CACHE_GROUP = 'localform_submissions';

	/**
	 * The stamp every cached count is keyed on. Moving it is what a write
	 * does instead of working out which counts it changed - a new response
	 * alters the total for its form and every filter that would have matched
	 * it, which is not knowable without running the queries again.
	 */
	private static function last_changed(): string {
		return (string) wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Invalidate every cached response count. Called by anything that writes
	 * to the submissions table.
	 */
	public static function flush_cache(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Whether any response to this form was left by a signed-in visitor.
	 *
	 * What decides whether the responses list and the exports carry a
	 * "Submitted by" column. Asking the data rather than reading the form's
	 * access setting means relaxing it later does not hide the
	 * names already collected, and a form that never had a signed-in visitor
	 * never grows an empty column.
	 *
	 * @param int $form_id Owning form.
	 */
	public static function has_attributed_responses( int $form_id ): bool {
		global $wpdb;
		$table = self::table();

		return (bool) $wpdb->get_var(
			$wpdb->prepare( "SELECT 1 FROM {$table} WHERE form_id = %d AND user_id > 0 LIMIT 1", $form_id )
		);
	}

	/**
	 * A signed-in submitter as a name to show, or '' when the response was
	 * anonymous or the account has since been deleted.
	 *
	 * @param object $submission The submission record.
	 */
	public static function submitter_name( object $submission ): string {
		$user_id = (int) ( $submission->user_id ?? 0 );
		if ( $user_id <= 0 ) {
			return '';
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			/* translators: %d: WordPress user ID of an account that no longer exists. */
			return sprintf( __( 'Deleted user (#%d)', 'localform' ), $user_id );
		}

		return $user->display_name ? $user->display_name : $user->user_login;
	}

	/**
	 * Finds submissions holding a string, across every form.
	 *
	 * Only the privacy exporter and eraser need this: a data request arrives
	 * as an email address with no form attached to it.
	 *
	 * @param string $term    Substring to match against the stored JSON.
	 * @param int    $limit   Maximum rows.
	 * @param int    $offset  Rows to skip.
	 * @param int    $user_id Also match responses left by this account, whose
	 *                        answers need not mention the address at all - a
	 *                        form behind a login gate can ask for a name and
	 *                        nothing else. Ored into the same query rather
	 *                        than run as a second pass, so one offset still
	 *                        walks the whole result and a response matching
	 *                        both ways is returned once.
	 * @return object[] Submissions, `data` already decoded, oldest first.
	 */
	public static function search_all_forms( string $term, int $limit = 50, int $offset = 0, int $user_id = 0 ): array {
		global $wpdb;
		$table = self::table();

		$term    = trim( $term );
		$user_id = max( 0, $user_id );

		if ( '' === $term ) {
			return [];
		}

		if ( self::search_needs_scan() ) {
			return self::scan_all_forms( $term, $limit, $offset, $user_id );
		}

		[ $where, $params ] = self::like_clause( $term );

		if ( $user_id > 0 ) {
			$where   .= ' OR user_id = %d';
			$params[] = $user_id;
		}

		$params[] = max( 1, $limit );
		$params[] = max( 0, $offset );

		$results = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the placeholders are in {$where}, built with $params just above, and prepare() takes that array as its whole argument list.
			$wpdb->prepare( "SELECT * FROM {$table} WHERE ( {$where} ) ORDER BY id ASC LIMIT %d OFFSET %d", $params )
		);

		foreach ( $results as $row ) {
			$row->data = Encryption::decode( $row->data );
		}

		return $results ?: [];
	}

	/**
	 * search_all_forms() for a table whose answers MySQL cannot read.
	 *
	 * Walks every response by id in batches and matches after decryption. It
	 * is the slow path, and it is the one a subject access request depends on:
	 * an exporter that quietly returned nothing for an encrypted site would be
	 * a compliance failure dressed as an empty result.
	 *
	 * @param string $term    Substring to match against the decoded answers.
	 * @param int    $limit   Maximum rows.
	 * @param int    $offset  Rows to skip.
	 * @param int    $user_id Also match responses left by this account.
	 * @return object[] Submissions, `data` already decoded, oldest first.
	 */
	private static function scan_all_forms( string $term, int $limit, int $offset, int $user_id ): array {
		global $wpdb;
		$table = self::table();

		$rows    = [];
		$skipped = 0;
		$wanted  = max( 1, $limit );
		$offset  = max( 0, $offset );
		$cursor  = 0;

		do {
			$batch = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d",
					$cursor,
					self::SCAN_BATCH_SIZE
				)
			);

			if ( ! $batch ) {
				break;
			}

			foreach ( $batch as $row ) {
				$cursor    = (int) $row->id;
				$row->data = Encryption::decode( $row->data );

				$matches = ( $user_id > 0 && (int) $row->user_id === $user_id )
					|| self::row_matches( $row->data, $term );

				if ( ! $matches ) {
					continue;
				}

				if ( $skipped < $offset ) {
					++$skipped;
					continue;
				}

				$rows[] = $row;

				if ( count( $rows ) >= $wanted ) {
					return $rows;
				}
			}
		} while ( count( $batch ) === self::SCAN_BATCH_SIZE );

		return $rows;
	}

	/**
	 * How many submissions this site has stored, across every form.
	 */
	public static function count_all(): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * The newest submission id, for the whole site or for one form.
	 *
	 * Read markers are kept as ids rather than timestamps: `created_at`
	 * defaults to the database server's clock while everything in PHP reads
	 * the site's, and a badge that depends on those two agreeing is a badge
	 * that is wrong on some hosts.
	 */
	public static function max_id( int $form_id = 0 ): int {
		global $wpdb;
		$table = self::table();

		if ( $form_id ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$table} WHERE form_id = %d", $form_id ) );
		}

		return (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
	}

	/**
	 * How many submissions per form are newer than the id the caller has
	 * already seen for that form.
	 *
	 * One query rather than one per form: the badge is drawn on every admin
	 * page, and a site with forty forms would otherwise pay forty counts for
	 * it. The `id > $floor` clause is what keeps it cheap - it is a range scan
	 * on the primary key that leaves only the submissions newer than the
	 * oldest marker for the CASE to sort into forms.
	 *
	 * @param array<int, int> $thresholds Form id => last seen submission id.
	 * @param int             $baseline   Fallback for forms with no marker.
	 * @return array<int, int> Form id => count, only where the count is above zero.
	 */
	public static function count_new_by_form( array $thresholds, int $baseline ): array {
		global $wpdb;
		$table = self::table();

		$floor = $baseline;
		$cases = '';

		foreach ( $thresholds as $form_id => $seen_id ) {
			$cases .= $wpdb->prepare( ' WHEN %d THEN %d', (int) $form_id, (int) $seen_id );
			$floor  = min( $floor, (int) $seen_id );
		}

		$case_sql = '' === $cases
			? $wpdb->prepare( '%d', $baseline )
			: 'CASE form_id' . $cases . $wpdb->prepare( ' ELSE %d END', $baseline );

		// $case_sql is built entirely from prepare()d integers above.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT form_id, COUNT(*) AS total FROM {$table} WHERE id > %d AND id > {$case_sql} GROUP BY form_id",
				$floor
			)
		);

		$counts = [];
		foreach ( (array) $results as $row ) {
			if ( (int) $row->total > 0 ) {
				$counts[ (int) $row->form_id ] = (int) $row->total;
			}
		}

		return $counts;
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
			self::flush_cache();
			self::fire_deleted( $id, $submission );
		}

		return $deleted;
	}
}
