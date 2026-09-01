<?php
namespace LocalForm;

/**
 * An optional challenge, shown only when the cheaper checks have already run
 * out of road.
 *
 * The plugin's own spam protection is invisible and costs a visitor nothing,
 * and that is the order things should stay in: a challenge is the fallback for
 * the site that is being hit hard enough for the honeypot and the token check
 * not to be enough, not the first line of defence. So this ships switched off,
 * with two ways to switch it on:
 *
 * - **After repeated spam signals** (the recommended mode). Nobody sees a
 *   challenge until their own client has already tripped the automated checks
 *   a few times. The widget is not in the page at all until then - it is asked
 *   for by the form's JavaScript when a submission comes back saying one is
 *   needed, which is also the only way this can work on a page served from a
 *   full-page cache.
 * - **On every submission**, for a form under sustained attack.
 *
 * Both providers are third-party services and neither is contacted unless the
 * site owner has entered keys for one - see the "External services" section of
 * readme.txt.
 */
class Captcha {

	/** The field our own JavaScript posts the solved token under. */
	public const RESPONSE_FIELD = 'localform_captcha';

	/** How long a solved challenge stands for that client, in seconds. */
	private const PASS_TTL = 1800;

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
				// Off, and with no keys: nothing here reaches the network
				// until a site owner has deliberately configured a provider.
				'captcha_provider'       => '',
				'captcha_site_key'       => '',
				'captcha_secret_key'     => '',
				'captcha_mode'           => 'off',
				'captcha_escalate_after' => 2,
			]
		);
	}

	/**
	 * The supported providers and everything that differs between them.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function providers(): array {
		// Every Cloudflare URL below trips the offloading sniff on its domain
		// alone, and none of them is offloading. `script` is the challenge
		// widget itself, which only a site owner who has entered keys and
		// asked for a challenge ever loads (see enqueue()); `verify` is a
		// server-side API call, not an asset; `keys_url` is a link in the
		// settings screen to the page where that site owner gets their keys.
		// The alternative to naming the provider's own endpoints would be not
		// supporting the provider.
		// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
		return [
			'turnstile' => [
				'label'    => __( 'Cloudflare Turnstile', 'localform' ),
				'script'   => 'https://challenges.cloudflare.com/turnstile/v0/api.js',
				'verify'   => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
				'global'   => 'turnstile',
				'field'    => 'cf-turnstile-response',
				'keys_url' => 'https://dash.cloudflare.com/?to=/:account/turnstile',
			],
			'hcaptcha'  => [
				'label'    => __( 'hCaptcha', 'localform' ),
				'script'   => 'https://js.hcaptcha.com/1/api.js',
				'verify'   => 'https://api.hcaptcha.com/siteverify',
				'global'   => 'hcaptcha',
				'field'    => 'h-captcha-response',
				'keys_url' => 'https://dashboard.hcaptcha.com/sites',
			],
		];
		// phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
	}

	/**
	 * The configured provider slug, or an empty string when there is none.
	 */
	public static function provider( int $form_id = 0 ): string {
		$provider = (string) ( Security::settings( $form_id )['captcha_provider'] ?? '' );

		return isset( self::providers()[ $provider ] ) ? $provider : '';
	}

	/**
	 * Whether a provider is selected and both of its keys are present.
	 */
	public static function is_configured( int $form_id = 0 ): bool {
		$settings = Security::settings( $form_id );

		return '' !== self::provider( $form_id )
			&& '' !== trim( (string) ( $settings['captcha_site_key'] ?? '' ) )
			&& '' !== trim( (string) ( $settings['captcha_secret_key'] ?? '' ) );
	}

	/**
	 * When a challenge is asked for: 'off', 'escalate' or 'always'.
	 */
	public static function mode( int $form_id = 0 ): string {
		if ( ! self::is_configured( $form_id ) ) {
			return 'off';
		}

		$mode = (string) ( Security::settings( $form_id )['captcha_mode'] ?? 'off' );

		return in_array( $mode, [ 'off', 'escalate', 'always' ], true ) ? $mode : 'off';
	}

	/**
	 * How many automation-shaped rejections a client may collect before it is
	 * asked to solve a challenge. Kept below the outright block threshold, so
	 * escalating is something that happens on the way there rather than after.
	 */
	public static function escalate_after( int $form_id = 0 ): int {
		return max( 1, (int) ( Security::settings( $form_id )['captcha_escalate_after'] ?? 2 ) );
	}

	/**
	 * Whether this submission has to carry a solved challenge.
	 */
	public static function is_required( int $form_id ): bool {
		$mode = self::mode( $form_id );

		if ( 'off' === $mode ) {
			return false;
		}

		// One solved challenge stands for half an hour, so the resubmit that
		// follows one - and the next form the same person fills in - is not
		// another puzzle.
		if ( self::has_passed( $form_id ) ) {
			return false;
		}

		if ( 'always' === $mode ) {
			return true;
		}

		return Security::spam_signal_count( $form_id ) >= self::escalate_after( $form_id );
	}

	/**
	 * Check a solved challenge with the provider.
	 *
	 * Fails closed: a verification that cannot be completed is not a pass. The
	 * challenge only stands between a submission and the site when a site
	 * owner asked for it, so "we could not check" has to mean "no".
	 *
	 * @param string $token   The provider's response token, as posted.
	 * @param int    $form_id Form the submission targets.
	 * @return bool True when the challenge was solved.
	 */
	public static function verify( string $token, int $form_id = 0 ): bool {
		if ( '' === trim( $token ) ) {
			return false;
		}

		$provider = self::provider( $form_id );
		if ( '' === $provider ) {
			return false;
		}

		$settings = Security::settings( $form_id );
		$body     = [
			'secret'   => (string) $settings['captcha_secret_key'],
			'response' => $token,
		];

		/**
		 * Filters whether the visitor's IP address is sent to the challenge
		 * provider along with the solved token.
		 *
		 * Off by default, and deliberately. `remoteip` is optional in both
		 * Turnstile's and hCaptcha's verify APIs - it lets the provider
		 * sharpen its own scoring a little - and sending it means every
		 * submission hands a third party, in most cases outside the EU, an
		 * address the plugin has gone to some trouble not to keep itself: it
		 * is not in the responses table, and the spam log holds only a salted
		 * hash of it. Leaking it out the side door would have made all of that
		 * decoration.
		 *
		 * Turn it on if the extra signal is worth the transfer on your site,
		 * and say so in your privacy policy if you do.
		 *
		 * @since 2.8.0
		 *
		 * @param bool $send    Whether to send the address. Default false.
		 * @param int  $form_id Form being submitted.
		 */
		if ( apply_filters( 'localform_captcha_send_ip', false, $form_id ) ) {
			$ip = Security::get_client_ip();

			if ( '' !== $ip ) {
				$body['remoteip'] = $ip;
			}
		}

		$response = wp_safe_remote_post(
			self::providers()[ $provider ]['verify'],
			[
				'timeout' => 5,
				'body'    => $body,
			]
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( empty( $decoded['success'] ) ) {
			return false;
		}

		self::mark_passed( $form_id );

		return true;
	}

	/**
	 * Read the solved token out of the request.
	 *
	 * Our own JavaScript posts it under RESPONSE_FIELD; the provider's widget
	 * also writes it into a hidden input of its own, which is what a form
	 * submitted without our script would carry.
	 */
	public static function token_from_request( int $form_id = 0 ): string {
		// Nonce verification happens in Submission_Handler before this runs.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ self::RESPONSE_FIELD ] ) ) {
			return sanitize_text_field( wp_unslash( $_POST[ self::RESPONSE_FIELD ] ) );
		}

		$provider = self::provider( $form_id );
		$field    = '' !== $provider ? self::providers()[ $provider ]['field'] : '';

		if ( '' !== $field && isset( $_POST[ $field ] ) ) {
			return sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return '';
	}

	public static function mark_passed( int $form_id ): void {
		$key = self::pass_key( $form_id );

		if ( '' !== $key ) {
			set_transient( $key, 1, self::PASS_TTL );
		}
	}

	public static function has_passed( int $form_id ): bool {
		$key = self::pass_key( $form_id );

		return '' !== $key && false !== get_transient( $key );
	}

	/**
	 * What the form's JavaScript needs to put a widget on screen, or an empty
	 * array when no challenge can be asked for. Never includes the secret key.
	 *
	 * @return array<string, mixed>
	 */
	public static function client_config( int $form_id ): array {
		$mode = self::mode( $form_id );

		if ( 'off' === $mode ) {
			return [];
		}

		$provider = self::provider( $form_id );
		$config   = self::providers()[ $provider ];

		return [
			'provider' => $provider,
			'mode'     => $mode,
			'script'   => $config['script'],
			'global'   => $config['global'],
			'field'    => self::RESPONSE_FIELD,
			'site_key' => (string) Security::settings( $form_id )['captcha_site_key'],
			'message'  => __( 'Please confirm you are human to continue.', 'localform' ),
		];
	}

	/**
	 * The widget markup for a form that challenges every submission.
	 *
	 * Static markup with no timestamp or token in it, so a full-page cache can
	 * serve it like any other part of the form, and the provider's own script
	 * finds it and fills in its hidden response field. Empty in every other
	 * mode - an escalating challenge is asked for by the form's JavaScript
	 * when a submission comes back needing one, which is the only way it can
	 * work behind a cache.
	 */
	public static function render( int $form_id ): string {
		if ( 'always' !== self::mode( $form_id ) ) {
			return '';
		}

		$provider = self::provider( $form_id );

		return sprintf(
			'<div class="localform-captcha %1$s" data-sitekey="%2$s"></div>',
			esc_attr( 'turnstile' === $provider ? 'cf-turnstile' : 'h-captcha' ),
			esc_attr( (string) Security::settings( $form_id )['captcha_site_key'] )
		);
	}

	/**
	 * Enqueue the provider's script for a form that challenges every
	 * submission.
	 *
	 * The only third-party asset this plugin ever loads, and only once a site
	 * owner has entered keys and asked for a challenge on every submission.
	 * In the escalating mode nothing is loaded until a challenge is actually
	 * needed, so the ordinary visitor's page stays exactly as it was.
	 */
	public static function enqueue( int $form_id ): void {
		if ( 'always' !== self::mode( $form_id ) ) {
			return;
		}

		$provider = self::provider( $form_id );

		wp_enqueue_script(
			'localform-captcha-' . $provider,
			self::providers()[ $provider ]['script'],
			[],
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- a third-party endpoint that versions itself; appending ours would break its cache key.
			true
		);
	}

	private static function pass_key( int $form_id ): string {
		$ip = Security::get_client_ip();

		if ( '' === $ip ) {
			return '';
		}

		return 'localform_captcha_' . $form_id . '_' . md5( $ip );
	}
}
