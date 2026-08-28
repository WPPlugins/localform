<?php
/**
 * CSV writer for exporting tabular data.
 *
 * Streams straight to the browser: a CSV export is a row at a time all the
 * way down, so the whole sheet never has to fit in memory the way the zipped
 * XML of an XLSX does.
 *
 * @package LocalForm
 */

namespace LocalForm;

class CSV_Export {

	/**
	 * Excel decides a .csv is UTF-8 only when it opens with a byte order
	 * mark. Without it every accented character in a name arrives mangled.
	 */
	private const BOM = "\xEF\xBB\xBF";

	/**
	 * Write a CSV file to the browser and exit.
	 *
	 * @param string   $filename  Output filename without extension.
	 * @param array    $headers   Column headers.
	 * @param iterable $rows      Row arrays; a Generator is fine and preferred.
	 * @param string   $delimiter Field separator. Excel in a locale whose
	 *                            decimal mark is a comma reads `;`, and shows
	 *                            a comma-separated file as one column.
	 */
	public static function download( string $filename, array $headers, iterable $rows, string $delimiter = ',' ): void {
		$filename  = sanitize_file_name( $filename ) . '.csv';
		$delimiter = self::sanitize_delimiter( $delimiter );

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Cache-Control: max-age=0' );

		// No Content-Length: the row count isn't known until the last row is
		// written, and the rows are streamed rather than buffered.
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the response body, not a file on disk: WP_Filesystem cannot stream to it.

		echo self::BOM; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed byte order mark, not HTML.

		self::write_row( $out, $headers, $delimiter );

		foreach ( $rows as $row ) {
			self::write_row( $out, (array) $row, $delimiter );
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream, not a file on disk.
		exit;
	}

	/**
	 * The whole CSV as a string, for callers that need it in hand rather than
	 * sent - the test suite, above all.
	 *
	 * @param array    $headers   Column headers.
	 * @param iterable $rows      Row arrays.
	 * @param string   $delimiter Field separator.
	 */
	public static function generate( array $headers, iterable $rows, string $delimiter = ',' ): string {
		$delimiter = self::sanitize_delimiter( $delimiter );

		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream, not a file on disk.

		self::write_row( $handle, $headers, $delimiter );

		foreach ( $rows as $row ) {
			self::write_row( $handle, (array) $row, $delimiter );
		}

		rewind( $handle );
		$csv = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream, not a file on disk.

		return self::BOM . $csv;
	}

	/**
	 * Writes one row, with every cell defused against formula injection and
	 * flattened to a single line's worth of text.
	 *
	 * @param resource $handle    Stream to write to.
	 * @param array    $cells     Cell values.
	 * @param string   $delimiter Field separator.
	 */
	private static function write_row( $handle, array $cells, string $delimiter ): void {
		$clean = [];

		foreach ( $cells as $cell ) {
			if ( is_array( $cell ) ) {
				$cell = implode( ', ', $cell );
			}

			$clean[] = Export::neutralize_formula( self::normalize_newlines( (string) $cell ) );
		}

		fputcsv( $handle, $clean, $delimiter, '"', '' );
	}

	/**
	 * A textarea answer arrives with whatever line endings the browser sent.
	 * fputcsv() quotes them faithfully, but enough consumers of a CSV split
	 * on a bare CR that normalizing to LF inside a quoted cell is the safer
	 * shape to hand out.
	 */
	private static function normalize_newlines( string $value ): string {
		return str_replace( [ "\r\n", "\r" ], "\n", $value );
	}

	/**
	 * A delimiter has to be exactly one byte; anything else falls back to a
	 * comma rather than making fputcsv() fatal.
	 */
	private static function sanitize_delimiter( string $delimiter ): string {
		return 1 === strlen( $delimiter ) ? $delimiter : ',';
	}
}
