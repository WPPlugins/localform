<?php
/**
 * WP-CLI commands.
 *
 * Exists so a form's responses can be pulled without a browser: a nightly
 * backup on cron, a one-off pull over SSH, a step in a deployment script.
 * Registered only when WP-CLI is actually running.
 *
 * @package LocalForm
 */

namespace LocalForm;

class CLI {

	public static function init(): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'localform forms', [ self::class, 'forms' ] );
		\WP_CLI::add_command( 'localform export', [ self::class, 'export' ] );
	}

	/**
	 * Lists the forms on this site, with their response counts.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp localform forms
	 *     wp localform forms --format=ids
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public static function forms( array $args, array $assoc_args ): void {
		$counts = Submission::counts_by_form();

		$rows = [];
		foreach ( Form::all( [ 'limit' => 1000 ] ) as $form ) {
			$rows[] = [
				'id'        => (int) $form->id,
				'title'     => $form->title,
				'slug'      => $form->slug,
				'responses' => $counts[ (int) $form->id ] ?? 0,
			];
		}

		if ( empty( $rows ) ) {
			\WP_CLI::warning( 'No forms found.' );
			return;
		}

		$format = $assoc_args['format'] ?? 'table';

		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, [ 'id', 'title', 'slug', 'responses' ] );
	}

	/**
	 * Exports a form's responses.
	 *
	 * ## OPTIONS
	 *
	 * <form>
	 * : The form's numeric ID or its slug.
	 *
	 * [--format=<format>]
	 * : The file format to write.
	 * ---
	 * default: csv
	 * options:
	 *   - csv
	 *   - csv-semicolon
	 *   - xlsx
	 *   - xlsx-summary
	 * ---
	 *
	 * [--from=<date>]
	 * : Only responses on or after this day (YYYY-MM-DD).
	 *
	 * [--to=<date>]
	 * : Only responses on or before this day (YYYY-MM-DD).
	 *
	 * [--search=<term>]
	 * : Only responses with an answer containing this text.
	 *
	 * [--file=<path>]
	 * : Write here instead of standard output. A directory gets the generated
	 * filename; XLSX requires this, being binary.
	 *
	 * [--force]
	 * : Overwrite the file if it already exists.
	 *
	 * ## EXAMPLES
	 *
	 *     # Last month's registrations, straight to a file.
	 *     wp localform export 12 --from=2026-07-01 --to=2026-07-31 --file=july.csv
	 *
	 *     # Pipe a form's responses somewhere else.
	 *     wp localform export contact-us | mail -s "Responses" me@example.com
	 *
	 *     # A spreadsheet with the per-question summary alongside the rows.
	 *     wp localform export 12 --format=xlsx-summary --file=./exports/
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public static function export( array $args, array $assoc_args ): void {
		$form = self::resolve_form( (string) ( $args[0] ?? '' ) );

		$format = (string) ( $assoc_args['format'] ?? 'csv' );
		if ( ! Export::is_valid_format( $format, $form ) ) {
			\WP_CLI::error( sprintf( 'Unknown format "%s". Try: %s', $format, implode( ', ', array_keys( Export::formats( $form ) ) ) ) );
		}

		$filters = [
			'date_from' => self::require_date( $assoc_args['from'] ?? '', 'from' ),
			'date_to'   => self::require_date( $assoc_args['to'] ?? '', 'to' ),
			'search'    => (string) ( $assoc_args['search'] ?? '' ),
		];

		$total = Submission::count_by_form( (int) $form->id, $filters );
		if ( 0 === $total ) {
			\WP_CLI::warning( 'No responses match. Writing headers only.' );
		}

		$extension = Export::extension( $format );
		$path      = self::resolve_path( $assoc_args, $form, $filters, $extension );

		if ( null === $path && 'xlsx' === $extension ) {
			\WP_CLI::error( 'An XLSX is binary and cannot go to standard output. Pass --file=<path>.' );
		}

		$contents = Export::to_string( $form, $format, $filters );

		if ( null === $path ) {
			// Written raw rather than through WP_CLI::line(), which would add
			// a newline to a file already ending in one.
			fwrite( STDOUT, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- standard output, not a file on disk.
			return;
		}

		if ( file_exists( $path ) && ! isset( $assoc_args['force'] ) ) {
			\WP_CLI::error( sprintf( '%s already exists. Pass --force to overwrite it.', $path ) );
		}

		if ( false === file_put_contents( $path, $contents ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a CLI writing where the operator asked, outside the uploads directory.
			\WP_CLI::error( sprintf( 'Could not write %s.', $path ) );
		}

		\WP_CLI::success(
			sprintf(
				'Exported %d %s from "%s" to %s.',
				$total,
				1 === $total ? 'response' : 'responses',
				$form->title,
				$path
			)
		);
	}

	/**
	 * Looks a form up by ID or slug, and stops the command if there isn't one.
	 *
	 * @param string $reference Numeric ID or slug.
	 */
	private static function resolve_form( string $reference ): object {
		$reference = trim( $reference );

		if ( '' === $reference ) {
			\WP_CLI::error( 'Which form? Pass its ID or slug - "wp localform forms" lists them.' );
		}

		$form = ctype_digit( $reference ) ? Form::get( (int) $reference ) : Form::get_by_slug( $reference );

		if ( ! $form ) {
			\WP_CLI::error( sprintf( 'No form found for "%s". Run "wp localform forms" to list them.', $reference ) );
		}

		return $form;
	}

	/**
	 * Rejects a date the query would silently ignore, rather than exporting
	 * the whole form when the operator meant a range.
	 *
	 * @param mixed  $value The flag's value.
	 * @param string $flag  Its name, for the error message.
	 */
	private static function require_date( $value, string $flag ): string {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return '';
		}

		$clean = Submission::sanitize_filter_date( $value );

		if ( '' === $clean ) {
			\WP_CLI::error( sprintf( '--%s=%s is not a real date. Use YYYY-MM-DD.', $flag, $value ) );
		}

		return $clean;
	}

	/**
	 * Where to write, or null for standard output.
	 *
	 * @param array  $assoc_args Flags.
	 * @param object $form       The form being exported.
	 * @param array  $filters    Active filters, for the generated filename.
	 * @param string $extension  File extension the format writes.
	 */
	private static function resolve_path( array $assoc_args, object $form, array $filters, string $extension ): ?string {
		if ( ! isset( $assoc_args['file'] ) ) {
			return null;
		}

		$path = trim( (string) $assoc_args['file'] );

		if ( '' === $path ) {
			\WP_CLI::error( '--file needs a path.' );
		}

		if ( is_dir( $path ) ) {
			return rtrim( $path, '/\\' ) . '/' . Export::filename( $form, $filters ) . '.' . $extension;
		}

		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			\WP_CLI::error( sprintf( 'The directory %s does not exist.', $dir ) );
		}

		return $path;
	}
}
