<?php
namespace LocalForm;

/**
 * Minimal XLSX writer for exporting tabular data.
 *
 * Generates a valid .xlsx file without external dependencies.
 */
class XLSX_Export {

	/**
	 * Create an XLSX file from a data array and send it to the browser.
	 *
	 * @param string $filename Output filename without extension.
	 * @param array  $headers  Column headers.
	 * @param array  $rows     Array of row arrays.
	 */
	public static function download( string $filename, array $headers, array $rows ): void {
		$filename = sanitize_file_name( $filename ) . '.xlsx';
		$xlsx     = self::generate( $headers, $rows );

		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Cache-Control: max-age=0' );
		header( 'Content-Length: ' . strlen( $xlsx ) );

		echo $xlsx; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw binary XLSX file content, not HTML.
		exit;
	}

	/**
	 * Generate the XLSX binary string.
	 *
	 * @param array $headers Column headers.
	 * @param array $rows    Row data.
	 * @return string XLSX contents.
	 */
	public static function generate( array $headers, array $rows ): string {
		// Build worksheet XML.
		$sheet_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$sheet_xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
		$sheet_xml .= '<sheetData>';

		$row_index = 1;
		$sheet_xml .= self::build_row( $row_index, $headers, true );

		foreach ( $rows as $row ) {
			++$row_index;
			$sheet_xml .= self::build_row( $row_index, $row, false );
		}

		$sheet_xml .= '</sheetData></worksheet>';

		// Create ZIP archive with string content.
		$zip_file = wp_tempnam();
		$zip      = new \ZipArchive();
		if ( $zip->open( $zip_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) !== true ) {
			throw new \Exception( esc_html__( 'Unable to create XLSX archive.', 'localform' ) );
		}

		// Add all XML documents directly to the archive.
		$zip->addFromString( '[Content_Types].xml', self::content_types_xml() );
		$zip->addFromString( '_rels/.rels', self::root_rels_xml() );
		$zip->addFromString( 'xl/workbook.xml', self::workbook_xml() );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', self::workbook_rels_xml() );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', $sheet_xml );
		$zip->addFromString( 'xl/styles.xml', self::styles_xml() );

		$zip->close();

		$xlsx = file_get_contents( $zip_file );

		// Clean up temp file.
		wp_delete_file( $zip_file );

		return $xlsx;
	}

	private static function build_row( int $row_index, array $cells, bool $is_header ): string {
		$xml = '<row r="' . $row_index . '">';
		$col = 0;
		foreach ( $cells as $cell ) {
			++$col;
			$ref   = self::column_letter( $col ) . $row_index;
			$style = $is_header ? ' s="1"' : '';

			// Check if value is safe to export as numeric
			$is_safe_numeric = false;
			if ( is_numeric( $cell ) ) {
				$str_value = (string) $cell;
				$len       = strlen( $str_value );

				// Only numeric if: doesn't start with 0 (unless exactly '0' or '0.'), <= 15 chars, doesn't start with '+'
				if ( $len <= 15 && ! str_starts_with( $str_value, '+' ) ) {
					if ( str_starts_with( $str_value, '0' ) ) {
						// Allow '0' exactly or '0.'
						$is_safe_numeric = '0' === $str_value || str_starts_with( $str_value, '0.' );
					} else {
						$is_safe_numeric = true;
					}
				}
			}

			if ( $is_safe_numeric ) {
				$xml .= '<c r="' . $ref . '"' . $style . ' t="n"><v>' . (float) $cell . '</v></c>';
			} else {
				$str_value = (string) $cell;

				// Formula injection guard: prefix with ' if starts with formula chars or control chars
				if ( ! empty( $str_value ) ) {
					$first_char = $str_value[0];
					if ( in_array( $first_char, [ '=', '+', '-', '@' ], true ) || "\t" === $first_char || "\r" === $first_char ) {
						$str_value = "'" . $str_value;
					}
				}

				$xml .= '<c r="' . $ref . '"' . $style . ' t="inlineStr"><is><t>' . self::escape_xml( $str_value ) . '</t></is></c>';
			}
		}
		$xml .= '</row>';
		return $xml;
	}

	private static function column_letter( int $col ): string {
		$letter = '';
		while ( $col > 0 ) {
			$remainder = ( $col - 1 ) % 26;
			$letter    = chr( 65 + $remainder ) . $letter;
			$col       = (int) floor( ( $col - 1 ) / 26 );
		}
		return $letter;
	}

	private static function escape_xml( string $value ): string {
		// Strip invalid XML 1.0 control characters (keeps tab, newline, carriage return)
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value );
		return str_replace( [ '&', '<', '>', '"', "'" ], [ '&amp;', '&lt;', '&gt;', '&quot;', '&apos;' ], $value );
	}

	private static function content_types_xml(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
			'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
			'<Default Extension="xml" ContentType="application/xml"/>' .
			'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' .
			'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' .
			'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' .
			'</Types>';
	}

	private static function root_rels_xml(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
			'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' .
			'</Relationships>';
	}

	private static function workbook_rels_xml(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
			'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' .
			'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' .
			'</Relationships>';
	}

	private static function workbook_xml(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
			'<sheets><sheet name="Submissions" sheetId="1" r:id="rId1"/></sheets>' .
			'</workbook>';
	}

	private static function styles_xml(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
			'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
			'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>' .
			'<fills count="1"><fill><patternFill patternType="none"/></fill></fills>' .
			'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>' .
			'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' .
			'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0"/></cellXfs>' .
			'</styleSheet>';
	}

}
