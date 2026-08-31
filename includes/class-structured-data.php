<?php
namespace LocalForm;

/**
 * The schema.org Event description of a form's own page.
 *
 * A registration form already knows everything a search engine wants to be
 * told about an event - what it is called, when it runs, where, what it costs
 * and whether there are places left - and until now said none of it in a form
 * a machine could read. The facts were printed for people and nothing else,
 * which is the difference between an event that turns up in a search for
 * "workshop near me" and one that does not.
 *
 * Written on the form's own page only. A form embedded in a page of the site's
 * own is somebody else's markup to own: that page may already describe the
 * event, and two descriptions of one event is worse than one.
 *
 * Nothing here is fetched, sent or tracked - it is the form's own settings,
 * printed in a second format on a page that was already showing them.
 *
 * @package LocalForm
 */
class Structured_Data {

	public static function init(): void {
		add_action( 'wp_head', [ self::class, 'render' ] );
	}

	/**
	 * Print the event description for the form page being viewed.
	 * Action: wp_head.
	 */
	public static function render(): void {
		$form = Page::get_form_by_query();

		if ( ! $form ) {
			return;
		}

		$nodes = self::nodes( $form );

		if ( ! $nodes ) {
			return;
		}

		$json = wp_json_encode( 1 === count( $nodes ) ? $nodes[0] : $nodes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( ! is_string( $json ) ) {
			return;
		}

		wp_print_inline_script_tag( $json, [ 'type' => 'application/ld+json' ] );
	}

	/**
	 * The Event nodes describing a form, or none when it describes no event.
	 *
	 * A form with no event date is a form, not an event, and a form whose
	 * event facts are hidden on its own page has had its answer about
	 * publishing them already: `show_event_card` is off, and this is the same
	 * facts in another format.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function nodes( object $form ): array {
		$date = trim( (string) ( $form->event_date ?? '' ) );

		if ( '' === $date || ( isset( $form->show_event_card ) && ! $form->show_event_card ) ) {
			$nodes = [];
		} else {
			$nodes = [ self::event( $form ) ];
		}

		/**
		 * Filters the schema.org nodes printed on a form's own page.
		 *
		 * Each entry is one JSON-LD node - an `Event`, as core writes it, or
		 * whatever an add-on has to say about the same page. Return an empty
		 * array to print nothing at all. Add-ons with a schedule of their own
		 * use this to describe each date as an event in its own right, which
		 * is how a series is listed as a series rather than as its first
		 * evening.
		 *
		 * Careful what goes in: everything here is published on a public page,
		 * so nothing that is only meant for the people who registered belongs
		 * in it. Core leaves the joining link of an online event out for
		 * exactly that reason.
		 *
		 * @since 2.7.0
		 *
		 * @param array  $nodes Nodes, each an associative array.
		 * @param object $form  The form record.
		 */
		$nodes = (array) apply_filters( 'localform_structured_data', $nodes, $form );

		return array_values( array_filter( $nodes, 'is_array' ) );
	}

	/**
	 * The Event node for a form's own event.
	 *
	 * @return array<string, mixed>
	 */
	public static function event( object $form ): array {
		$node = [
			'@context'         => 'https://schema.org',
			'@type'            => 'Event',
			'name'             => (string) ( $form->title ?? '' ),
			'eventStatus'      => 'https://schema.org/EventScheduled',
			'startDate'        => self::iso( (string) ( $form->event_date ?? '' ), (string) ( $form->event_time ?? '' ) ),
			'organizer'        => self::organizer( $form ),
			'location'         => self::location( $form ),
			'eventAttendanceMode' => self::attendance_mode( $form ),
		];

		$end = self::iso(
			(string) ( $form->event_end_date ?? '' ) ?: (string) ( $form->event_date ?? '' ),
			(string) ( $form->event_end_time ?? '' )
		);

		// Only worth saying when it says something the start does not: an end
		// equal to the start is what a search engine assumes anyway.
		if ( '' !== $end && $end !== $node['startDate'] ) {
			$node['endDate'] = $end;
		}

		$description = trim( wp_strip_all_tags( (string) ( $form->description ?? '' ) ) );
		if ( '' !== $description ) {
			$node['description'] = $description;
		}

		$url = Page::form_url( $form );
		if ( '' !== $url ) {
			$node['url'] = $url;
		}

		$offers = self::offers( $form );
		if ( $offers ) {
			$node['offers'] = $offers;
		}

		// The event's own facts, minus the ones this form does not carry: an
		// empty value in structured data is a claim that there is none.
		return array_filter( $node, static fn( $value ) => '' !== $value && [] !== $value );
	}

	/**
	 * A date and time as ISO 8601 in the site's own timezone, or the bare date
	 * when the form gives no time.
	 */
	public static function iso( string $date, string $time ): string {
		$date = trim( $date );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return '';
		}

		if ( '' === trim( $time ) ) {
			return $date;
		}

		$moment = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . trim( $time ), wp_timezone() );

		// A time that will not parse is worse than no time: a search engine
		// reading a wrong hour shows a wrong hour.
		return $moment ? $moment->format( 'c' ) : $date;
	}

	/**
	 * Where the event happens.
	 *
	 * An online event's joining link is deliberately not published - it goes
	 * to the people who registered, in their confirmation and their calendar
	 * file, and a link printed here would be a link anybody could walk into.
	 * The page people register on is named instead, which is where a reader
	 * of this actually needs to be sent.
	 *
	 * @return array<string, mixed>
	 */
	private static function location( object $form ): array {
		$place = trim( (string) ( $form->event_location ?? '' ) );

		if ( '' !== $place ) {
			return [
				'@type'   => 'Place',
				'name'    => $place,
				'address' => $place,
			];
		}

		if ( ! empty( $form->event_url ) ) {
			$url = Page::form_url( $form );

			return $url ? [ '@type' => 'VirtualLocation', 'url' => $url ] : [];
		}

		return [];
	}

	/**
	 * Whether the event is attended in a room, online, or both.
	 */
	private static function attendance_mode( object $form ): string {
		$place  = '' !== trim( (string) ( $form->event_location ?? '' ) );
		$online = ! empty( $form->event_url );

		if ( $place && $online ) {
			return 'https://schema.org/MixedEventAttendanceMode';
		}

		if ( $online ) {
			return 'https://schema.org/OnlineEventAttendanceMode';
		}

		return $place ? 'https://schema.org/OfflineEventAttendanceMode' : '';
	}

	/**
	 * @return array<string, string>
	 */
	private static function organizer( object $form ): array {
		$name = trim( (string) ( $form->event_organizer ?? '' ) );

		return '' === $name ? [] : [ '@type' => 'Organization', 'name' => $name ];
	}

	/**
	 * What it costs to attend, and whether there are places left.
	 *
	 * A form with no price still gets an offer: "free, and you can still
	 * register" is a fact worth publishing, and it is the availability that
	 * decides whether a search engine goes on showing a sold-out event as
	 * though it were open.
	 *
	 * @return array<string, mixed>
	 */
	private static function offers( object $form ): array {
		$accepting = Form::is_accepting( $form );
		$url       = Page::form_url( $form );
		$offer     = [
			'@type'        => 'Offer',
			'availability' => 'full' === ( $accepting['reason'] ?? null )
				? 'https://schema.org/SoldOut'
				: ( empty( $accepting['open'] ) ? 'https://schema.org/PreOrder' : 'https://schema.org/InStock' ),
		];

		// A price without a currency is a number nobody can act on, and the
		// site's own setting is a symbol rather than a code - so an amount is
		// only published where the symbol names a currency for certain.
		$code = Settings::get_currency_code();

		if ( '' !== $code ) {
			$offer['price']         = isset( $form->payment_price ) && '' !== $form->payment_price
				? number_format( (float) $form->payment_price, 2, '.', '' )
				: '0';
			$offer['priceCurrency'] = $code;
		}

		// A form whose page has been deleted still costs what it costs and is
		// still open or full; only the address to register at is missing.
		if ( '' !== $url ) {
			$offer['url'] = $url;
		}

		if ( ! empty( $form->registration_opens ) ) {
			$offer['validFrom'] = str_replace( ' ', 'T', (string) $form->registration_opens );
		}

		return $offer;
	}
}
