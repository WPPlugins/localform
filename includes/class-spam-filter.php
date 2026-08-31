<?php
namespace LocalForm;

/**
 * Content checks on what was actually submitted.
 *
 * Everything in Security answers "did this come from a browser that opened the
 * form?" - which a headless browser can say yes to as easily as a person can.
 * This class asks the other question: does what arrived look like spam? Three
 * cheap signals cover almost all of it in practice - a wall of links, a word
 * from the site's own blocklist, and a sender domain the site has had enough
 * of - plus an IP blocklist for the one client that keeps coming back.
 *
 * Every check is off unless it is configured, except the link limit, which
 * starts at a number no honest submission reaches. A trip is recorded in
 * Spam_Log, so a site owner can see what the filter is doing and tune it
 * rather than guess.
 */
class Spam_Filter {

	public static function init(): void {
		add_filter( 'localform_default_settings', [ self::class, 'default_settings' ] );
	}

	/**
	 * @param array $settings Existing defaults.
	 * @return array Updated defaults.
	 */
	public static function default_settings( array $settings ): array {
		return array_merge(
			$settings,
			[
				'content_filter_enabled' => 1,
				// Five links in one submission is a number no honest answer
				// reaches and every link-farm bot blows past. 0 switches the
				// link check off while leaving the blocklists on.
				'max_links'              => 5,
				'blocked_words'          => '',
				'blocked_email_domains'  => '',
				'blocked_ips'            => '',
			]
		);
	}

	/**
	 * Whether the content checks run for a given form.
	 */
	public static function is_enabled( int $form_id = 0 ): bool {
		return ! empty( Security::settings( $form_id )['content_filter_enabled'] );
	}

	/**
	 * Whether the submitting client is on the site's IP blocklist.
	 *
	 * Site-wide rather than per-form: a blocked address is blocked everywhere,
	 * which is the only reading of "block this address" that makes sense.
	 */
	public static function is_blocked_ip(): bool {
		$list = self::lines( Settings::get_settings()['blocked_ips'] ?? '' );
		if ( ! $list ) {
			return false;
		}

		$ip = Security::get_client_ip();
		if ( '' === $ip ) {
			return false;
		}

		foreach ( $list as $entry ) {
			if ( $entry === $ip ) {
				return true;
			}

			// A trailing wildcard: `192.0.2.*` blocks the whole range without
			// asking anyone to write out a netmask.
			$star = strpos( $entry, '*' );
			if ( false !== $star && 0 === strncmp( $entry, $ip, $star ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Run the content checks over a validated submission.
	 *
	 * @param array $data    Sanitized, validated submission data.
	 * @param int   $form_id Form the submission targets.
	 * @return array{reason: string, detail: string}|null Null when the
	 *         submission is clean.
	 */
	public static function check( array $data, int $form_id = 0 ): ?array {
		$result = null;

		if ( self::is_enabled( $form_id ) ) {
			$text = self::flatten( $data );

			$max_links = (int) ( Security::settings( $form_id )['max_links'] ?? 5 );
			if ( $max_links > 0 ) {
				$links = self::count_links( $text );
				if ( $links > $max_links ) {
					$result = [
						'reason' => 'links',
						/* translators: 1: number of links found, 2: configured maximum. */
						'detail' => sprintf( __( '%1$d links, limit is %2$d', 'localform' ), $links, $max_links ),
					];
				}
			}

			if ( ! $result ) {
				$word = self::matched_word( $text, $form_id );
				if ( null !== $word ) {
					$result = [
						'reason' => 'keyword',
						'detail' => $word,
					];
				}
			}

			if ( ! $result ) {
				$domain = self::matched_email_domain( $data, $form_id );
				if ( null !== $domain ) {
					$result = [
						'reason' => 'email_domain',
						'detail' => $domain,
					];
				}
			}
		}

		/**
		 * Filters the outcome of the content spam checks.
		 *
		 * Return an array shaped ['reason' => string, 'detail' => string] to
		 * reject a submission core would have accepted, or null to let one
		 * through that core flagged. 'reason' is recorded in the blocked-
		 * attempts log; use one of LocalForm\Spam_Log::REASONS, or anything
		 * else and it is logged as a generic block.
		 *
		 * @since 2.7.0
		 *
		 * @param array|null $result  ['reason' => string, 'detail' => string], or null when clean.
		 * @param array      $data    Sanitized, validated submission data.
		 * @param int        $form_id Form the submission targets.
		 */
		$result = apply_filters( 'localform_spam_filter_result', $result, $data, $form_id );

		return is_array( $result ) && ! empty( $result['reason'] )
			? [ 'reason' => (string) $result['reason'], 'detail' => (string) ( $result['detail'] ?? '' ) ]
			: null;
	}

	/**
	 * How many links a piece of text contains.
	 *
	 * Counts bare hostnames (`www.example.com`) as well as full URLs, since a
	 * link-farm payload routinely leaves the scheme off, and BBCode/Markdown
	 * wrappers do not hide either from this.
	 */
	public static function count_links( string $text ): int {
		return (int) preg_match_all( '#(?:https?://|www\.)[^\s<>"\']+#i', $text );
	}

	/**
	 * The first blocklisted word the text contains, or null.
	 */
	private static function matched_word( string $text, int $form_id ): ?string {
		$words = self::lines( Security::settings( $form_id )['blocked_words'] ?? '' );
		if ( ! $words ) {
			return null;
		}

		$haystack = self::lower( $text );

		foreach ( $words as $word ) {
			$needle = self::lower( $word );
			if ( '' === $needle ) {
				continue;
			}

			// A single plain word is matched on its own boundaries, so
			// blocking "cialis" does not also block "specialist". Anything
			// with punctuation or spaces in it is matched as written, which is
			// what someone blocking a phrase or a URL fragment expects.
			$bounded = (bool) preg_match( '/^[\p{L}\p{N}]+$/u', $needle );
			$pattern = $bounded
				? '/\b' . preg_quote( $needle, '/' ) . '\b/u'
				: '/' . preg_quote( $needle, '/' ) . '/u';

			if ( preg_match( $pattern, $haystack ) ) {
				return $word;
			}
		}

		return null;
	}

	/**
	 * The first blocklisted email domain the submission contains, or null.
	 *
	 * Every address the submission mentions is checked, not only the ones in
	 * `email` fields: a bot happily puts its address in the middle of a
	 * message, where a check on whole field values would never see it.
	 */
	private static function matched_email_domain( array $data, int $form_id ): ?string {
		$domains = self::lines( Security::settings( $form_id )['blocked_email_domains'] ?? '' );
		if ( ! $domains ) {
			return null;
		}

		$domains = array_map(
			static fn( string $entry ) => ltrim( self::lower( $entry ), '@' ),
			$domains
		);

		foreach ( self::email_domains( $data ) as $domain ) {
			foreach ( $domains as $blocked ) {
				// Blocking `example.com` blocks its subdomains too - otherwise
				// a throwaway provider sidesteps the entry with one host name.
				if ( $domain === $blocked || str_ends_with( $domain, '.' . $blocked ) ) {
					return $blocked;
				}
			}
		}

		return null;
	}

	/**
	 * Every email domain a submission mentions.
	 *
	 * Addresses are pulled out of the text rather than matched against whole
	 * values: a bot's address arrives inside the message as often as it
	 * arrives in the email field, and a rule that only looked at whole values
	 * would miss every one of those.
	 *
	 * @return string[] Lowercased domains, in the order they appear.
	 */
	private static function email_domains( array $data ): array {
		$domains = [];

		foreach ( self::values( $data ) as $value ) {
			if ( ! preg_match_all( '/[^\s<>()\[\],;:"\']+@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/u', $value, $matches ) ) {
				continue;
			}

			foreach ( $matches[1] as $domain ) {
				$domains[] = self::lower( rtrim( $domain, '.' ) );
			}
		}

		return $domains;
	}

	/**
	 * Every scalar value in a submission, flattened to one searchable string.
	 */
	private static function flatten( array $data ): string {
		return implode( "\n", self::values( $data ) );
	}

	/**
	 * @return string[] Every scalar value in the submission, nested ones included.
	 */
	private static function values( array $data ): array {
		$values = [];

		array_walk_recursive(
			$data,
			static function ( $value ) use ( &$values ) {
				if ( is_scalar( $value ) ) {
					$values[] = (string) $value;
				}
			}
		);

		return $values;
	}

	/**
	 * Lowercase, in whatever alphabet the text is written in.
	 *
	 * WordPress polyfills mb_substr() and mb_strlen() but not this one, and a
	 * blocklist that only folds case for ASCII would quietly stop working for
	 * anyone whose spam is not in English.
	 */
	private static function lower( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Split a textarea setting into its non-empty, trimmed lines.
	 *
	 * @param mixed $value Raw setting value.
	 * @return string[]
	 */
	public static function lines( $value ): array {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return [];
		}

		$lines = preg_split( '/\r\n|\r|\n/', $value ) ?: [];

		return array_values( array_filter( array_map( 'trim', $lines ), static fn( $line ) => '' !== $line ) );
	}
}
