<?php
namespace LocalForm;

/**
 * Security utilities: honeypot, rate limiting, and duplicate submission prevention.
 */
class Security {

	public const HONEYPOT_NAME = 'localform_website';

	public static function init(): void {
		add_filter( 'localform_default_settings', [ self::class, 'default_settings' ] );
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
				'rate_limit_enabled'       => 1,
				'rate_limit_max_attempts'  => 10,
				'rate_limit_window'        => 3600,
				'duplicate_check_enabled'  => 1,
				'duplicate_check_window'   => 300,
			]
		);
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
				'class'           => true,
				'id'              => true,
				'data-field-name' => true,
				'data-required'   => true,
				'role'            => true,
			],
			'span'     => [
				'class'      => true,
				'aria-hidden' => true,
				'role'       => true,
			],
			'label'    => [
				'class' => true,
				'for'   => true,
			],
			'input'    => [
				'type'          => true,
				'class'         => true,
				'id'            => true,
				'name'          => true,
				'value'         => true,
				'placeholder'   => true,
				'required'      => true,
				'aria-required' => true,
				'checked'       => true,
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
				'class'         => true,
				'id'            => true,
				'name'          => true,
				'required'      => true,
				'aria-required' => true,
			],
			'option'   => [
				'value'    => true,
				'selected' => true,
			],
			'textarea' => [
				'class'         => true,
				'id'            => true,
				'name'          => true,
				'placeholder'   => true,
				'required'      => true,
				'aria-required' => true,
				'rows'          => true,
			],
		];
	}

	/**
	 * Render a hidden honeypot field.
	 *
	 * @return string HTML markup.
	 */
	public static function render_honeypot(): string {
		if ( ! self::is_honeypot_enabled() ) {
			return '';
		}

		return sprintf(
			'<div class="localform-honeypot" aria-hidden="true">' .
			'<label for="%1$s">%2$s</label>' .
			'<input type="text" name="%1$s" id="%1$s" value="" tabindex="-1" autocomplete="off">' .
			'</div>',
			esc_attr( self::HONEYPOT_NAME ),
			esc_html__( 'Do not fill in this field', 'localform' )
		);
	}

	/**
	 * Verify the honeypot field is empty.
	 *
	 * @return bool True if clean, false if a bot filled it.
	 */
	public static function verify_honeypot(): bool {
		if ( ! self::is_honeypot_enabled() ) {
			return true;
		}

		// Nonce verification happens in Submission_Handler before this runs.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value = isset( $_POST[ self::HONEYPOT_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::HONEYPOT_NAME ] ) ) : '';
		return '' === trim( $value );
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
		$settings = Settings::get_settings();
		if ( empty( $settings['rate_limit_enabled'] ) ) {
			return false;
		}

		$max     = max( 1, (int) ( $settings['rate_limit_max_attempts'] ?? 10 ) );
		$window  = max( 60, (int) ( $settings['rate_limit_window'] ?? 3600 ) );
		$key     = self::rate_limit_key( $form_id );
		$current = (int) get_transient( $key );

		return $current >= $max;
	}

	/**
	 * Record a submission for rate-limiting purposes.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function record_rate_limit( int $form_id ): void {
		$settings = Settings::get_settings();
		if ( empty( $settings['rate_limit_enabled'] ) ) {
			return;
		}

		$window  = max( 60, (int) ( $settings['rate_limit_window'] ?? 3600 ) );
		$key     = self::rate_limit_key( $form_id );
		$current = (int) get_transient( $key );

		set_transient( $key, $current + 1, $window );
	}

	/**
	 * Check whether the same data was submitted recently.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $data    Sanitized submission data.
	 * @return bool True if this looks like a duplicate.
	 */
	public static function is_duplicate( int $form_id, array $data ): bool {
		$settings = Settings::get_settings();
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
		$settings = Settings::get_settings();
		if ( empty( $settings['duplicate_check_enabled'] ) ) {
			return;
		}

		$window = max( 30, (int) ( $settings['duplicate_check_window'] ?? 300 ) );
		$key    = self::duplicate_key( $form_id, $data );

		set_transient( $key, 1, $window );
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

	private static function is_honeypot_enabled(): bool {
		$settings = Settings::get_settings();
		return ! empty( $settings['enable_honeypot'] );
	}

	private static function rate_limit_key( int $form_id ): string {
		$ip = self::get_client_ip();
		return 'localform_rate_' . $form_id . '_' . md5( $ip ?: 'unknown' );
	}

	private static function duplicate_key( int $form_id, array $data ): string {
		$ip   = self::get_client_ip();
		$hash = md5( wp_json_encode( $data ) . '|' . $ip );
		return 'localform_dup_' . $form_id . '_' . $hash;
	}
}
