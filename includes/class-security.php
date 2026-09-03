<?php
namespace LocalForm;

/**
 * Security utilities: honeypot, bot tokens, rate limiting, and duplicate
 * submission prevention.
 */
class Security {

	/**
	 * Honeypot field name used before 2.2.0, when it was a compile-time
	 * constant and therefore identical on every LocalForm install.
	 *
	 * Still accepted by verify_honeypot() so a page cached before the upgrade
	 * keeps working; new markup uses honeypot_field_name() instead.
	 */
	public const HONEYPOT_NAME = 'localform_website';

	/** Name of the hidden field carrying the signed submission token. */
	public const TOKEN_FIELD = 'localform_token';

	/** Salt scheme for every HMAC in this class. */
	private const SALT_SCHEME = 'localform_spam';

	/**
	 * What a stored secret looks like in a settings field.
	 *
	 * Credentials used to be printed back into their own inputs on every
	 * settings page load - a `type="password"` field hides a value from the
	 * person looking at the screen, and from nobody else. The Stripe live key
	 * sat in the DOM for any browser extension, any devtools pane, any
	 * screen-share, and any cross-site scripting bug anywhere in wp-admin,
	 * including ones in other plugins.
	 *
	 * So the field carries this instead, and the save path swaps it back for
	 * whatever is stored. Three gestures, all of them the obvious one:
	 * leaving the field alone keeps the key, typing over it replaces the key,
	 * and clearing it removes the key.
	 *
	 * The bullets are deliberate: a placeholder attribute on an empty field
	 * looks identical whether a key is set or not, which is exactly the
	 * question somebody opening this screen is trying to answer.
	 */
	public const SECRET_MASK = '••••••••••••';

	public static function init(): void {
		add_filter( 'localform_default_settings', [ self::class, 'default_settings' ] );
		add_filter( 'allowed_http_origins', [ self::class, 'allow_own_origin_with_port' ] );
	}

	/**
	 * Add this site's own origin, port and all, to the list core will accept.
	 *
	 * Core's get_allowed_http_origins() rebuilds the origin from the host
	 * alone and drops the port - there is a `@todo Preserve port?` sitting in
	 * the function to that effect. A browser does not drop it, so on a site
	 * reached at `localhost:8888`, or behind any proxy on a non-standard port,
	 * every origin check would compare `http://localhost:8888` against
	 * `http://localhost` and reject the site's own pages.
	 *
	 * @param string[] $origins Origins core will accept.
	 * @return string[] The same list, plus this site's own with its port.
	 */
	public static function allow_own_origin_with_port( array $origins ): array {
		foreach ( [ home_url(), admin_url() ] as $url ) {
			$parts = wp_parse_url( $url );

			if ( empty( $parts['host'] ) || empty( $parts['port'] ) ) {
				continue;
			}

			foreach ( [ 'http', 'https' ] as $scheme ) {
				$origins[] = $scheme . '://' . $parts['host'] . ':' . $parts['port'];
			}
		}

		return array_values( array_unique( $origins ) );
	}

	/**
	 * Whether this request came from a page on this site.
	 *
	 * The answer to the one gap a WordPress nonce leaves on a public form. A
	 * nonce is derived from the current user and their session, which makes it
	 * a genuine per-person secret for somebody signed in - and for a signed-out
	 * visitor there is no user and no session, so every anonymous visitor
	 * receives the identical value. Anyone can load the public form page, read
	 * that value, and put it in a form on their own site.
	 *
	 * What that buys an attacker is small but not nothing: a submission made
	 * from a visitor's browser rather than their own carries that visitor's IP
	 * address, so a page that quietly posts to somebody else's form can spend a
	 * stranger's rate limit and get their address blocked by the spam filter.
	 *
	 * The Origin header closes it without a cookie, which matters here - the
	 * plugin sets none, and a CSRF cookie would be the first. A browser sends
	 * Origin on every cross-origin POST and cannot be talked out of it by the
	 * page making the request, so a mismatch is conclusive.
	 *
	 * Absent is not a mismatch. A header that never arrived means an old
	 * browser or a proxy that strips it, and turning those visitors away would
	 * trade a small abuse for a real one. Only a header that is present and
	 * wrong is refused.
	 */
	public static function origin_is_allowed(): bool {
		$origin = get_http_origin();

		if ( '' === (string) $origin ) {
			return true;
		}

		return '' !== is_allowed_http_origin( $origin );
	}

	/**
	 * Default security-related settings.
	 *
	 * @param array $settings Existing defaults.
	 * @return array Updated defaults.
	 */
	public static function default_settings( array $settings ): array {
		return array_merge(
			$settings,
			[
				'enable_honeypot'          => 1,
				'enable_bot_token'         => 1,
				'rate_limit_enabled'       => 1,
				'rate_limit_max_attempts'  => 10,
				'rate_limit_window'        => 3600,
				'duplicate_check_enabled'  => 1,
				'duplicate_check_window'   => 300,
				'min_fill_seconds'         => 3,
			]
		);
	}

	/**
	 * The security settings in force for a form.
	 *
	 * The site-wide settings, unless the form carries overrides of its own -
	 * see Form::security_overrides(). Per-form overrides exist because one
	 * number cannot fit every form on a site: a public contact form and an
	 * internal request form that ten colleagues share one office IP address
	 * want opposite rate limits, and before this they had to share one.
	 *
	 * @param int $form_id Form to resolve for, or 0 for the site-wide values.
	 * @return array Settings array.
	 */
	public static function settings( int $form_id = 0 ): array {
		$settings = Settings::get_settings();

		if ( $form_id > 0 ) {
			$form = Form::get( $form_id );

			if ( $form ) {
				$overrides = Form::security_overrides( $form );

				if ( $overrides ) {
					$settings = array_merge( $settings, $overrides );
				}
			}
		}

		/**
		 * Filters the security settings in force for a form.
		 *
		 * Runs after any per-form overrides have been merged over the
		 * site-wide values, so a callback here has the final say.
		 *
		 * @since 2.7.0
		 *
		 * @param array $settings Resolved settings.
		 * @param int   $form_id  Form being resolved for, or 0 site-wide.
		 */
		return (array) apply_filters( 'localform_security_settings', $settings, $form_id );
	}

	/**
	 * Largest submitted payload the plugin will look at, in bytes.
	 *
	 * PHP's own post_max_size decides what arrives; this decides what is worth
	 * storing, emailing and posting to a webhook. Without it, one request can
	 * put megabytes into a submission row, and every notification and webhook
	 * delivery carries it again.
	 */
	public static function max_request_bytes(): int {
		/**
		 * Filters the largest accepted submission payload, in bytes.
		 *
		 * Measured over the submitted answers only. Raise it on a form that
		 * legitimately collects very long answers.
		 *
		 * @since 2.7.0
		 *
		 * @param int $bytes Maximum payload size. Default 512 KB.
		 */
		return max( 1024, (int) apply_filters( 'localform_max_request_bytes', 512 * KB_IN_BYTES ) );
	}

	/**
	 * Most submitted values a single request may contain.
	 *
	 * A long survey is a hundred questions, not thousands; anything past this
	 * is a request built to make the sanitizer walk a huge structure.
	 */
	public static function max_request_fields(): int {
		/**
		 * Filters how many submitted values one request may contain.
		 *
		 * @since 2.7.0
		 *
		 * @param int $count Maximum number of values. Default 500.
		 */
		return max( 1, (int) apply_filters( 'localform_max_request_fields', 500 ) );
	}

	/**
	 * How deeply a submitted payload may nest.
	 *
	 * Core's own deepest field is two levels (`localform[dates][start]`); an
	 * add-on field type might use three. Anything past this is a payload
	 * shaped to make a recursive walk expensive.
	 */
	public static function max_request_depth(): int {
		/**
		 * Filters the maximum nesting depth of a submitted payload.
		 *
		 * @since 2.7.0
		 *
		 * @param int $depth Maximum depth. Default 6.
		 */
		return max( 1, (int) apply_filters( 'localform_max_request_depth', 6 ) );
	}

	/**
	 * Whether a raw submitted payload is small enough to process.
	 *
	 * Runs before sanitize_request(), which is itself a recursive walk over
	 * whatever arrived - so this has to be the cheap check that decides
	 * whether the expensive one runs at all. It counts as it goes and stops at
	 * the first limit it passes rather than measuring the whole structure.
	 *
	 * @param mixed $value Raw submitted value, straight from $_POST.
	 * @return bool True when the payload is within every limit.
	 */
	public static function request_within_limits( $value ): bool {
		$bytes  = 0;
		$fields = 0;

		return self::walk_within_limits(
			$value,
			1,
			self::max_request_depth(),
			self::max_request_bytes(),
			self::max_request_fields(),
			$bytes,
			$fields
		);
	}

	/**
	 * @param mixed $value      Value being measured.
	 * @param int   $depth      Current nesting level, 1-based.
	 * @param int   $max_depth  Deepest level allowed.
	 * @param int   $max_bytes  Total byte budget.
	 * @param int   $max_fields Total value-count budget.
	 * @param int   $bytes      Running byte total, by reference.
	 * @param int   $fields     Running value count, by reference.
	 */
	private static function walk_within_limits( $value, int $depth, int $max_depth, int $max_bytes, int $max_fields, int &$bytes, int &$fields ): bool {
		if ( $depth > $max_depth ) {
			return false;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				// Keys count too: they become field names, and a payload can
				// be made of nothing but them.
				$bytes += strlen( (string) $key );

				if ( $bytes > $max_bytes ) {
					return false;
				}

				if ( ! self::walk_within_limits( $item, $depth + 1, $max_depth, $max_bytes, $max_fields, $bytes, $fields ) ) {
					return false;
				}
			}

			return true;
		}

		++$fields;
		if ( $fields > $max_fields ) {
			return false;
		}

		if ( is_scalar( $value ) ) {
			$bytes += strlen( (string) $value );
		}

		return $bytes <= $max_bytes;
	}

	/**
	 * The longest answer a field accepts, in characters.
	 *
	 * A field can set its own limit in the builder; without one it falls back
	 * to a per-type default. Enforced on the server and mirrored into the
	 * rendered control's maxlength attribute, so somebody typing runs out of
	 * room rather than being told off after submitting.
	 *
	 * @param array $field Sanitized field definition.
	 * @return int Maximum length in characters, or 0 for no limit.
	 */
	public static function field_max_length( array $field ): int {
		$own = isset( $field['max_length'] ) ? (int) $field['max_length'] : 0;

		if ( $own > 0 ) {
			return $own;
		}

		$defaults = [
			'textarea' => 5000,
			// The longest address RFC 5321 allows, so a valid one always fits.
			'email'    => 254,
			'phone'    => 25,
		];

		$default = $defaults[ $field['type'] ?? '' ] ?? 1000;

		/**
		 * Filters the maximum length accepted for a field's answer.
		 *
		 * Return 0 to accept any length. A field with its own limit set in the
		 * builder never reaches this filter.
		 *
		 * @since 2.7.0
		 *
		 * @param int   $length Maximum length in characters.
		 * @param array $field  Sanitized field definition.
		 */
		return max( 0, (int) apply_filters( 'localform_field_max_length', $default, $field ) );
	}

	/**
	 * Allowed tags/attributes for wp_kses() when outputting field markup that
	 * came back through an add-on filter (e.g. `localform_render_field`).
	 * wp_kses_post() isn't usable there since its 'post' context strips form
	 * controls like <input>/<select>/<textarea> entirely; this list mirrors
	 * the vocabulary core's own field rendering already uses.
	 *
	 * @return array<string, array<string, bool>> wp_kses() allowed-html array.
	 */
	public static function allowed_field_html(): array {
		return [
			'div'      => [
				'class'            => true,
				'id'               => true,
				'data-field-name'  => true,
				'data-required'    => true,
				'role'             => true,
				'aria-labelledby'  => true,
				'aria-describedby' => true,
				'aria-required'    => true,
			],
			'span'     => [
				'class'       => true,
				'id'          => true,
				'aria-hidden' => true,
				'aria-live'   => true,
				'role'        => true,
			],
			'label'    => [
				'class' => true,
				'for'   => true,
				'id'    => true,
			],
			'input'    => [
				'type'          => true,
				'class'         => true,
				'id'            => true,
				'name'          => true,
				'value'         => true,
				'placeholder'   => true,
				'required'         => true,
				'aria-required'    => true,
				'aria-describedby' => true,
				'aria-labelledby'  => true,
				'aria-label'       => true,
				'aria-invalid'     => true,
				'checked'          => true,
				'min'           => true,
				'max'           => true,
				'step'          => true,
				'accept'        => true,
				'multiple'      => true,
				'tabindex'      => true,
				'autocomplete'  => true,
				'pattern'       => true,
				'maxlength'     => true,
			],
			'select'   => [
				'class'            => true,
				'id'               => true,
				'name'             => true,
				'required'         => true,
				'aria-required'    => true,
				'aria-describedby' => true,
				'aria-label'       => true,
				'aria-invalid'     => true,
			],
			'option'   => [
				'value'    => true,
				'selected' => true,
			],
			'textarea' => [
				'class'            => true,
				'id'               => true,
				'name'             => true,
				'placeholder'      => true,
				'required'         => true,
				'aria-required'    => true,
				'aria-describedby' => true,
				'aria-label'       => true,
				'aria-invalid'     => true,
				'rows'             => true,
				'maxlength'        => true,
			],
			// A question asking the same thing about several statements is a
			// table, and core's Likert grid renders one - a matrix from an
			// add-on has the same vocabulary available to it.
			'table'    => [
				'class'            => true,
				'id'               => true,
				'aria-labelledby'  => true,
				'aria-describedby' => true,
			],
			'thead'    => [],
			'tbody'    => [],
			'tr'       => [ 'class' => true ],
			'th'       => [
				'class' => true,
				'id'    => true,
				'scope' => true,
			],
			'td'       => [
				'class' => true,
				'id'    => true,
			],
		];
	}

	/**
	 * Prefix shared by every honeypot field this site renders.
	 *
	 * Derived from the site's salts, so it is stable here (verify_honeypot()
	 * finds the field by prefix, without needing to know which name was
	 * rendered) but differs between installs - a spam bot cannot carry a
	 * "skip the field called X" rule from one LocalForm site to the next, the
	 * way it could when the name was a constant.
	 *
	 * @return string Field-name prefix, including its trailing underscore.
	 */
	public static function honeypot_prefix(): string {
		return 'lf_' . substr( hash_hmac( 'sha256', 'honeypot-prefix', wp_salt( self::SALT_SCHEME ) ), 0, 10 ) . '_';
	}

	/**
	 * The honeypot field name to render for a form right now.
	 *
	 * The suffix rotates daily and is scoped to the form, so a name harvested
	 * from one form goes stale rather than unlocking the whole site. Rotation
	 * is safe under a full-page cache because verification matches on the
	 * prefix alone - a page cached last week still submits a field we
	 * recognise.
	 *
	 * @param int $form_id Form the field is being rendered for.
	 * @return string Field name.
	 */
	public static function honeypot_field_name( int $form_id ): string {
		$window = (int) floor( time() / DAY_IN_SECONDS );

		return self::honeypot_prefix() . substr(
			hash_hmac( 'sha256', 'honeypot-field|' . $form_id . '|' . $window, wp_salt( self::SALT_SCHEME ) ),
			0,
			10
		);
	}

	/**
	 * Render a hidden honeypot field.
	 *
	 * @param int $form_id Form the field belongs to.
	 * @return string HTML markup.
	 */
	public static function render_honeypot( int $form_id = 0 ): string {
		if ( ! self::is_honeypot_enabled( $form_id ) ) {
			return '';
		}

		return sprintf(
			'<div class="localform-honeypot" aria-hidden="true">' .
			'<label for="%1$s">%2$s</label>' .
			'<input type="text" name="%1$s" id="%1$s" value="" tabindex="-1" autocomplete="off">' .
			'</div>',
			esc_attr( self::honeypot_field_name( $form_id ) ),
			/*
			 * A plausible label, not an instruction: the old "Do not fill in
			 * this field" told any bot reading the markup exactly which field
			 * to leave alone. Sighted and screen-reader users never meet it -
			 * the wrapper is aria-hidden and positioned off-canvas, and the
			 * input is out of the tab order.
			 */
			esc_html__( 'Website', 'localform' )
		);
	}

	/**
	 * Verify no honeypot field was filled in.
	 *
	 * Matches on the field-name prefix rather than an exact name, so a form
	 * rendered under a previous day's name - or served from a page cache
	 * predating the upgrade to rotating names - is still checked.
	 *
	 * @return bool True if clean, false if a bot filled it.
	 */
	public static function verify_honeypot( int $form_id = 0 ): bool {
		if ( ! self::is_honeypot_enabled( $form_id ) ) {
			return true;
		}

		$prefix = self::honeypot_prefix();

		// Nonce verification happens in Submission_Handler before this runs.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		foreach ( (array) $_POST as $key => $value ) {
			$key = (string) $key;

			if ( ! str_starts_with( $key, $prefix ) && self::HONEYPOT_NAME !== $key ) {
				continue;
			}

			// Arrays are never something core renders here; treat one as a fill.
			if ( is_array( $value ) ) {
				return false;
			}

			if ( '' !== trim( sanitize_text_field( wp_unslash( $value ) ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether submissions must carry a valid token issued by issue_token().
	 */
	public static function is_bot_token_enabled( int $form_id = 0 ): bool {
		return ! empty( self::settings( $form_id )['enable_bot_token'] );
	}

	/**
	 * Issue a signed submission token for a form.
	 *
	 * The token is handed out over AJAX when the form's JavaScript starts up,
	 * never printed into the form markup. That buys three things at once:
	 *
	 * - it proves the client ran JavaScript, which the submission endpoint
	 *   already requires anyway, so it costs no real visitor anything;
	 * - the issue time is signed by the server, so the fill-time check below
	 *   cannot be forged the way a client-supplied timestamp can;
	 * - nothing time-sensitive ends up in the HTML, so a full-page cache
	 *   cannot serve a stale token to every visitor for a week.
	 *
	 * Stateless by design - there is no server-side store to verify against,
	 * which keeps a busy form page off the options table.
	 *
	 * @param int $form_id Form the token is valid for.
	 * @return string Token in the form `<issued_at>.<signature>`.
	 */
	public static function issue_token( int $form_id ): string {
		$issued_at = time();

		return $issued_at . '.' . self::token_signature( $form_id, $issued_at );
	}

	/**
	 * Verify a submission token.
	 *
	 * @param int    $form_id Form the submission targets.
	 * @param string $token   Token as submitted.
	 * @return string Empty string when valid, otherwise one of the failure
	 *                codes 'missing', 'invalid', 'too_fast' or 'expired'.
	 */
	public static function verify_token( int $form_id, string $token ): string {
		if ( ! self::is_bot_token_enabled( $form_id ) ) {
			return '';
		}

		if ( '' === trim( $token ) ) {
			// A site upgrading into this feature may still be serving cached
			// pages whose JavaScript predates it and never asks for a token.
			// Those submissions are let through until the caches cycle.
			return self::in_token_grace_period() ? '' : 'missing';
		}

		$parts = explode( '.', $token, 2 );
		if ( count( $parts ) !== 2 || ! ctype_digit( $parts[0] ) ) {
			return 'invalid';
		}

		$issued_at = (int) $parts[0];
		if ( ! hash_equals( self::token_signature( $form_id, $issued_at ), $parts[1] ) ) {
			return 'invalid';
		}

		$elapsed = time() - $issued_at;

		// Clock skew, or a token minted in the future: not something a real
		// browser produces.
		if ( $elapsed < 0 ) {
			return 'invalid';
		}

		if ( $elapsed > self::token_max_age() ) {
			return 'expired';
		}

		if ( $elapsed < self::min_fill_seconds( $form_id ) ) {
			return 'too_fast';
		}

		return '';
	}

	/**
	 * Shortest time a real visitor could plausibly take between the form
	 * loading and submitting it. Scripts routinely post in well under a
	 * second; people do not.
	 */
	public static function min_fill_seconds( int $form_id = 0 ): int {
		$seconds = (int) ( self::settings( $form_id )['min_fill_seconds'] ?? 3 );

		/**
		 * Filters the minimum seconds between a form loading and being submitted.
		 *
		 * Submissions faster than this are rejected as automated. Raise it on a
		 * form that always takes a while to fill in; lower it (or set 0 to
		 * disable the timing check alone) if legitimate submissions are caught.
		 * The value passed in is the site setting, or the form's own override.
		 *
		 * @since 2.2.0
		 * @since 2.7.0 Carries the configured value and the form id.
		 *
		 * @param int $seconds Minimum fill time. Default 3.
		 * @param int $form_id Form being submitted, or 0 when not known.
		 */
		return max( 0, (int) apply_filters( 'localform_min_fill_seconds', $seconds, $form_id ) );
	}

	/**
	 * How long an issued token stays valid. Long enough that a form left open
	 * in a background tab still submits; the frontend also refreshes the token
	 * and retries once when this does lapse.
	 */
	public static function token_max_age(): int {
		/**
		 * Filters how long a submission token remains valid, in seconds.
		 *
		 * @since 2.2.0
		 *
		 * @param int $seconds Token lifetime. Default 12 hours.
		 */
		return max( 60, (int) apply_filters( 'localform_token_max_age', 12 * HOUR_IN_SECONDS ) );
	}

	/**
	 * Open a window during which a submission with no token at all is still
	 * accepted, so enabling the check cannot break forms that are being served
	 * from a page cache built before it existed.
	 *
	 * A token that is present but *invalid* is rejected throughout - the grace
	 * only covers markup old enough not to know about tokens.
	 */
	public static function start_token_grace_period(): void {
		set_transient( 'localform_token_grace', 1, DAY_IN_SECONDS );
	}

	public static function in_token_grace_period(): bool {
		return false !== get_transient( 'localform_token_grace' );
	}

	private static function token_signature( int $form_id, int $issued_at ): string {
		return hash_hmac( 'sha256', $issued_at . '|' . $form_id, wp_salt( self::SALT_SCHEME ) );
	}

	/**
	 * Recursively sanitize a raw (already unslashed) request array.
	 *
	 * This is the plugin's outermost sanitization boundary: it runs before a
	 * request is shaped, stored, or passed to any filter, so an add-on hooked
	 * into those filters never receives untrusted input. Scalars are reduced
	 * to plain text with sanitize_textarea_field() (which keeps newlines, so
	 * textarea answers survive intact), except values stored under one of
	 * $rich_text_keys, where wp_kses_post() preserves the safe HTML subset.
	 * Array keys are sanitized too, since they become custom-field and
	 * settings names.
	 *
	 * @param mixed    $value          Value to sanitize.
	 * @param string   $parent_key     Key this value was stored under, used for
	 *                                 the rich-text carve-out. Numeric keys pass
	 *                                 their parent's key down, so
	 *                                 `fields[0][content]` is still recognized.
	 * @param string[] $rich_text_keys Keys allowed to keep wp_kses_post() markup.
	 * @return mixed Sanitized array, or a string for anything scalar.
	 */
	public static function sanitize_request( $value, string $parent_key = '', array $rich_text_keys = [] ) {
		if ( is_array( $value ) ) {
			$clean = [];
			foreach ( $value as $key => $item ) {
				$clean_key           = is_int( $key ) ? $key : sanitize_text_field( $key );
				$clean[ $clean_key ] = self::sanitize_request( $item, is_int( $key ) ? $parent_key : (string) $key, $rich_text_keys );
			}
			return $clean;
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || is_string( $value ) ) {
			return in_array( $parent_key, $rich_text_keys, true )
				? wp_kses_post( (string) $value )
				: sanitize_textarea_field( (string) $value );
		}

		return '';
	}

	/**
	 * Check whether the current IP is rate-limited for a given form.
	 *
	 * @param int $form_id Form ID.
	 * @return bool True if the submission should be blocked.
	 */
	public static function is_rate_limited( int $form_id ): bool {
		$settings = self::settings( $form_id );
		if ( empty( $settings['rate_limit_enabled'] ) ) {
			return false;
		}

		$key = self::rate_limit_key( $form_id );
		if ( '' === $key ) {
			return false;
		}

		$max     = max( 1, (int) ( $settings['rate_limit_max_attempts'] ?? 10 ) );
		$current = (int) get_transient( $key );

		return $current >= $max;
	}

	/**
	 * Record a submission for rate-limiting purposes.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function record_rate_limit( int $form_id ): void {
		$settings = self::settings( $form_id );
		if ( empty( $settings['rate_limit_enabled'] ) ) {
			return;
		}

		$key = self::rate_limit_key( $form_id );
		if ( '' === $key ) {
			return;
		}

		$window  = max( 60, (int) ( $settings['rate_limit_window'] ?? 3600 ) );
		$current = (int) get_transient( $key );

		set_transient( $key, $current + 1, $window );
	}

	/**
	 * Record that a submission was rejected for a reason only automation
	 * produces - a filled honeypot, or a missing/forged/too-fast token.
	 *
	 * The configurable rate limit above counts *accepted* submissions, which
	 * on its own left the door open: every rejection path returns before
	 * record_rate_limit() runs, so a bot tripping the honeypot was never
	 * throttled no matter how many times it tried. This is the counter that
	 * closes that off. It is deliberately separate from the rate limit so the
	 * threshold can be tight without a confused human - who generates ordinary
	 * validation errors, never these - ever reaching it.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function record_spam_signal( int $form_id ): void {
		$key = self::spam_signal_key( $form_id );
		if ( '' === $key ) {
			return;
		}

		$window  = max( 60, (int) ( self::settings( $form_id )['rate_limit_window'] ?? 3600 ) );
		$current = (int) get_transient( $key );

		set_transient( $key, $current + 1, $window );
	}

	/**
	 * How many automation-shaped rejections this client has collected for a
	 * form, within the rate-limiting window.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function spam_signal_count( int $form_id ): int {
		$key = self::spam_signal_key( $form_id );

		return '' === $key ? 0 : (int) get_transient( $key );
	}

	/**
	 * Whether this client has tripped enough spam signals to be turned away
	 * outright, before any of its input is looked at.
	 *
	 * @param int $form_id Form ID.
	 * @return bool True if the submission should be blocked.
	 */
	public static function is_blocked( int $form_id ): bool {
		return self::spam_signal_count( $form_id ) >= self::spam_block_threshold( $form_id );
	}

	/**
	 * Number of spam signals from one client before it is blocked outright.
	 */
	public static function spam_block_threshold( int $form_id = 0 ): int {
		/**
		 * Filters how many spam signals a client may trip before being blocked.
		 *
		 * Counted per form, per client, over the rate-limiting window. Only
		 * automation-shaped rejections count - see record_spam_signal().
		 *
		 * @since 2.2.0
		 * @since 2.7.0 Carries the form id.
		 *
		 * @param int $threshold Number of signals. Default 5.
		 * @param int $form_id   Form being submitted, or 0 when not known.
		 */
		return max( 1, (int) apply_filters( 'localform_spam_block_threshold', 5, $form_id ) );
	}

	/**
	 * Check whether the same data was submitted recently.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $data    Sanitized submission data.
	 * @return bool True if this looks like a duplicate.
	 */
	public static function is_duplicate( int $form_id, array $data ): bool {
		$settings = self::settings( $form_id );
		if ( empty( $settings['duplicate_check_enabled'] ) ) {
			return false;
		}

		$key = self::duplicate_key( $form_id, $data );
		return false !== get_transient( $key );
	}

	/**
	 * Record a submission hash to prevent rapid duplicates.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $data    Sanitized submission data.
	 */
	public static function record_duplicate( int $form_id, array $data ): void {
		$settings = self::settings( $form_id );
		if ( empty( $settings['duplicate_check_enabled'] ) ) {
			return;
		}

		$window = max( 30, (int) ( $settings['duplicate_check_window'] ?? 300 ) );
		$key    = self::duplicate_key( $form_id, $data );

		set_transient( $key, 1, $window );
	}

	/**
	 * What to render in a settings field for a stored secret.
	 *
	 * @param string $stored The secret as saved, or '' when none is set.
	 * @return string The mask when there is something to hide, otherwise ''.
	 */
	public static function mask_secret( string $stored ): string {
		return '' === $stored ? '' : self::SECRET_MASK;
	}

	/**
	 * Resolve what a settings form posted back for a secret field.
	 *
	 * Must run *before* the value is sanitized: every credential sanitizer
	 * here checks the shape of the thing it is given (`sk_live_...`,
	 * `whsec_...`), and would throw the mask away as malformed - saving the
	 * screen would then silently disconnect the site's payment provider.
	 *
	 * @param mixed  $posted What the form sent for this field.
	 * @param string $stored The secret as currently saved.
	 * @return string The value to save.
	 */
	public static function unmask_secret( $posted, string $stored ): string {
		$posted = is_scalar( $posted ) ? trim( (string) $posted ) : '';

		return self::SECRET_MASK === $posted ? $stored : $posted;
	}

	/**
	 * Get the current client IP address.
	 *
	 * Security: By default, only $_SERVER['REMOTE_ADDR'] is used. Proxy headers
	 * (X-Forwarded-For, CF-Connecting-IP, etc.) are spoofable by any attacker and
	 * must not be trusted unless the site is configured behind a known proxy.
	 * Use the 'localform_trusted_proxy_headers' filter to enable specific headers.
	 *
	 * @return string IP address or empty string.
	 */
	public static function get_client_ip(): string {
		// Check trusted proxy headers if explicitly enabled via filter.
		$trusted_headers = apply_filters( 'localform_trusted_proxy_headers', [] );
		if ( is_array( $trusted_headers ) && ! empty( $trusted_headers ) ) {
			foreach ( $trusted_headers as $header_key ) {
				if ( ! empty( $_SERVER[ $header_key ] ) ) {
					$candidate = sanitize_text_field( wp_unslash( $_SERVER[ $header_key ] ) );

					// Handle comma-separated IPs (e.g., X-Forwarded-For).
					if ( str_contains( $candidate, ',' ) ) {
						$ips = array_map( 'trim', explode( ',', $candidate ) );
						$candidate = reset( $ips );
					}

					// Validate the IP.
					if ( filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
						return $candidate;
					}
				}
			}
		}

		// Fall back to REMOTE_ADDR.
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}

		return '';
	}

	private static function is_honeypot_enabled( int $form_id = 0 ): bool {
		return ! empty( self::settings( $form_id )['enable_honeypot'] );
	}

	/**
	 * Transient key identifying this client for a per-form counter, or an
	 * empty string when the client cannot be identified.
	 *
	 * With no IP there is nobody to attribute the count to, and bucketing
	 * every such request together under a shared 'unknown' key would let one
	 * of them lock out all the others. REMOTE_ADDR comes from the TCP
	 * connection and is not forgeable, so in practice this is only empty off
	 * the web request path (WP-CLI, cron).
	 *
	 * @param string $bucket Counter name, e.g. 'rate' or 'spam'.
	 * @param int    $form_id Form ID.
	 */
	private static function client_key( string $bucket, int $form_id ): string {
		$ip = self::normalize_ip( self::get_client_ip() );
		if ( '' === $ip ) {
			return '';
		}

		return 'localform_' . $bucket . '_' . $form_id . '_' . md5( $ip );
	}

	/**
	 * Collapse an IPv6 address to its /64 prefix.
	 *
	 * A single IPv6 allocation routinely carries 2^64 addresses, so counting
	 * per exact address means a bot can rotate out of any limit for free.
	 * Providers hand out a /64 to one subscriber, which makes it the closest
	 * IPv6 equivalent of "one IPv4 address". IPv4 is returned unchanged.
	 *
	 * @param string $ip Validated IP address, or an empty string.
	 * @return string Normalized IP, or an empty string.
	 */
	private static function normalize_ip( string $ip ): string {
		if ( '' === $ip || ! str_contains( $ip, ':' ) ) {
			return $ip;
		}

		$packed = @inet_pton( $ip );
		if ( false === $packed || strlen( $packed ) !== 16 ) {
			return $ip;
		}

		// Keep the leading 64 bits, zero the interface identifier.
		return (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) );
	}

	private static function rate_limit_key( int $form_id ): string {
		return self::client_key( 'rate', $form_id );
	}

	private static function spam_signal_key( int $form_id ): string {
		return self::client_key( 'spam', $form_id );
	}

	private static function duplicate_key( int $form_id, array $data ): string {
		$ip   = self::get_client_ip();
		$hash = md5( wp_json_encode( $data ) . '|' . $ip );
		return 'localform_dup_' . $form_id . '_' . $hash;
	}
}
