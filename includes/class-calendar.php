<?php
namespace LocalForm;

/**
 * Builds the iCalendar (.ics) file attached to a registrant's confirmation
 * email, so the event lands in their own calendar straight from the message
 * rather than being copied out of it by hand.
 *
 * Only the event date, time, location and organizer a form already carries
 * go into it; nothing is asked of the registrant that the form did not
 * already ask.
 */
class Calendar {

	/**
	 * How long an event runs when the form gives a start time but no end.
	 * The event fields hold a single time, so the length has to be assumed.
	 */
	private const DEFAULT_DURATION_MINUTES = 60;

	/** Longest filename stem, before the .ics extension. */
	private const MAX_FILENAME_LENGTH = 60;

	/**
	 * The iCalendar document for a form's event.
	 *
	 * @param object $form The form record.
	 * @return string|null The .ics content, or null when the form has no
	 *                     event date and there is nothing to put in a calendar.
	 */
	public static function build( object $form ): ?string {
		$date = trim( (string) ( $form->event_date ?? '' ) );
		if ( '' === $date ) {
			return null;
		}

		$timezone = wp_timezone();
		$time     = trim( (string) ( $form->event_time ?? '' ) );

		if ( '' !== $time ) {
			$start = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . $time, $timezone );
			if ( ! $start ) {
				return null;
			}

			/**
			 * Filters how many minutes an event runs for in the calendar file.
			 *
			 * A form carries one time, so the end has to be assumed. Pro's
			 * per-date start and end times override this.
			 *
			 * @since 2.5.0
			 *
			 * @param int    $minutes Event length in minutes.
			 * @param object $form    The form record.
			 */
			$minutes = (int) apply_filters( 'localform_ics_duration_minutes', self::DEFAULT_DURATION_MINUTES, $form );
			$minutes = max( 1, $minutes );

			$end = $start->add( new \DateInterval( 'PT' . $minutes . 'M' ) );

			// Times are written in UTC rather than against a TZID, because a
			// TZID has to name a VTIMEZONE block this file does not carry and
			// a client is within its rights to reject the event without one.
			$utc     = new \DateTimeZone( 'UTC' );
			$dtstart = 'DTSTART:' . $start->setTimezone( $utc )->format( 'Ymd\THis\Z' );
			$dtend   = 'DTEND:' . $end->setTimezone( $utc )->format( 'Ymd\THis\Z' );
		} else {
			$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone );
			if ( ! $start ) {
				return null;
			}

			// DTEND on an all-day event is exclusive, so it names the day after.
			$dtstart = 'DTSTART;VALUE=DATE:' . $start->format( 'Ymd' );
			$dtend   = 'DTEND;VALUE=DATE:' . $start->add( new \DateInterval( 'P1D' ) )->format( 'Ymd' );
		}

		$lines = [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//LocalForm//LocalForm ' . LOCALFORM_VERSION . '//EN',
			'CALSCALE:GREGORIAN',
			// PUBLISH rather than REQUEST: this is an event to add, not an
			// invitation to accept, and there is no ATTENDEE to reply as.
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . self::uid( $form ),
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			$dtstart,
			$dtend,
			'SUMMARY:' . self::escape( (string) ( $form->title ?? '' ) ),
		];

		$description = self::description( $form );
		if ( '' !== $description ) {
			$lines[] = 'DESCRIPTION:' . self::escape( $description );
		}

		if ( ! empty( $form->event_location ) ) {
			$lines[] = 'LOCATION:' . self::escape( (string) $form->event_location );
		}

		$url = self::form_url( $form );
		if ( '' !== $url ) {
			$lines[] = 'URL:' . self::escape( $url );
		}

		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", array_map( [ self::class, 'fold' ], $lines ) ) . "\r\n";
	}

	/**
	 * Write the form's .ics to a temporary file and return its path.
	 *
	 * wp_mail() takes attachments as paths and shows the basename to the
	 * recipient, so the file gets a directory of its own and a readable name
	 * rather than the random one wp_tempnam() would give it. Pass the path
	 * back to self::discard() once the mail has gone out.
	 *
	 * @param object $form The form record.
	 * @return string|null Path to the written file, or null if there was
	 *                     nothing to write or it could not be written.
	 */
	public static function write_temp_file( object $form ): ?string {
		$content = self::build( $form );
		if ( null === $content ) {
			return null;
		}

		$dir = trailingslashit( get_temp_dir() ) . 'localform-ics-' . wp_generate_password( 12, false, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		$path = trailingslashit( $dir ) . self::filename( $form );

		if ( false === file_put_contents( $path, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Own temp path, not the site's filesystem; WP_Filesystem would fail here on a host without the direct transport.
			self::discard( $path );
			return null;
		}

		return $path;
	}

	/**
	 * The filename the registrant sees on the attachment.
	 */
	public static function filename( object $form ): string {
		$name = sanitize_file_name( (string) ( $form->title ?? '' ) );
		$name = trim( str_replace( '.', '-', $name ), '-' );
		$name = trim( mb_substr( $name, 0, self::MAX_FILENAME_LENGTH ), '-' );

		if ( '' === $name ) {
			$name = 'event';
		}

		return $name . '.ics';
	}

	/**
	 * Remove a file written by self::write_temp_file(), along with the
	 * directory it was given to itself.
	 *
	 * @param string $path Path returned by self::write_temp_file().
	 */
	public static function discard( string $path ): void {
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}

		// Guarded on the prefix so this only ever removes a directory this
		// class made, never whatever a caller happened to pass a path into.
		$dir = dirname( $path );
		if ( is_dir( $dir ) && 0 === strpos( basename( $dir ), 'localform-ics-' ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Pairs with the wp_mkdir_p() above on our own temp directory.
		}
	}

	/**
	 * A stable identifier for the form's event.
	 *
	 * Keyed to the form rather than the submission on purpose: someone who
	 * registers twice, or is sent the confirmation again, gets the same
	 * calendar entry updated instead of a second copy of the event.
	 */
	private static function uid( object $form ): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			$host = 'localform.invalid';
		}

		return 'localform-form-' . (int) ( $form->id ?? 0 ) . '@' . $host;
	}

	/**
	 * The event description: the form's own description, and the organizer
	 * if one is set.
	 *
	 * The organizer goes here rather than into an ORGANIZER property, which
	 * needs an email address LocalForm does not ask for - and filling it with
	 * the site admin's address would hand that address to every registrant.
	 */
	private static function description( object $form ): string {
		$parts = [];

		$description = trim( wp_strip_all_tags( (string) ( $form->description ?? '' ) ) );
		if ( '' !== $description ) {
			$parts[] = $description;
		}

		if ( ! empty( $form->event_organizer ) ) {
			/* translators: %s: event organizer */
			$parts[] = sprintf( __( 'Organizer: %s', 'localform' ), $form->event_organizer );
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * The public address of the form's own page, if it still has one.
	 */
	private static function form_url( object $form ): string {
		if ( empty( $form->page_id ) ) {
			return '';
		}

		$url = get_permalink( (int) $form->page_id );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Escape a value for a property line, per RFC 5545 section 3.3.11.
	 *
	 * The backslash is replaced first, or it would escape the escapes added
	 * after it.
	 */
	private static function escape( string $value ): string {
		$value = str_replace( "\r\n", "\n", $value );

		return str_replace(
			[ '\\', ';', ',', "\n", "\r" ],
			[ '\\\\', '\;', '\,', '\n', '\n' ],
			$value
		);
	}

	/**
	 * Fold a line to 75 octets, per RFC 5545 section 3.1.
	 *
	 * The limit counts bytes rather than characters, but a fold may not fall
	 * inside a multi-byte character, so the line is walked one character at a
	 * time. Continuation lines open with a space, which counts towards the
	 * 75 as well.
	 */
	private static function fold( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}

		$out     = '';
		$current = '';
		$limit   = 75;

		foreach ( self::characters( $line ) as $character ) {
			if ( strlen( $current ) + strlen( $character ) > $limit ) {
				$out    .= $current . "\r\n ";
				$current = '';
				$limit   = 74;
			}

			$current .= $character;
		}

		return $out . $current;
	}

	/**
	 * Split a line into characters, falling back to bytes if it is not the
	 * valid UTF-8 everything upstream should have made it.
	 *
	 * @return string[]
	 */
	private static function characters( string $line ): array {
		$characters = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $characters ) ? $characters : str_split( $line );
	}
}
