<?php
namespace LocalForm;

class Settings {

	public static function init(): void {
		add_action( 'admin_init', [ self::class, 'register_settings' ] );
	}

	public static function register_settings(): void {
		register_setting(
			'localform_settings',
			'localform_settings',
			[
				'sanitize_callback' => [ self::class, 'sanitize' ],
			]
		);

		add_settings_section( 'localform_webhook_section', __( 'Webhook Defaults', 'localform' ), '__return_empty_string', 'localform-settings' );

		add_settings_field(
			'localform_default_webhook_url',
			__( 'Default Webhook URL', 'localform' ),
			[ self::class, 'render_webhook_url_field' ],
			'localform-settings',
			'localform_webhook_section'
		);

		add_settings_field(
			'localform_webhook_secret',
			__( 'Webhook Secret Key', 'localform' ),
			[ self::class, 'render_webhook_secret_field' ],
			'localform-settings',
			'localform_webhook_section'
		);

		add_settings_field(
			'localform_webhook_redirect_key',
			__( 'Redirect URL key', 'localform' ),
			[ self::class, 'render_webhook_redirect_key_field' ],
			'localform-settings',
			'localform_webhook_section'
		);

		add_settings_field(
			'localform_webhook_redirect_header',
			__( 'Redirect URL header', 'localform' ),
			[ self::class, 'render_webhook_redirect_header_field' ],
			'localform-settings',
			'localform_webhook_section'
		);

		add_settings_section( 'localform_appearance_section', __( 'Form Appearance', 'localform' ), '__return_empty_string', 'localform-settings' );

		add_settings_field(
			'localform_default_colors',
			__( 'Default Form Colors', 'localform' ),
			[ self::class, 'render_default_colors_field' ],
			'localform-settings',
			'localform_appearance_section'
		);

		add_settings_section( 'localform_footer_section', __( 'Form Footer', 'localform' ), '__return_empty_string', 'localform-settings' );

		add_settings_field(
			'localform_footer_enabled',
			__( 'Enable Footer', 'localform' ),
			[ self::class, 'render_footer_enabled_field' ],
			'localform-settings',
			'localform_footer_section'
		);

		add_settings_field(
			'localform_footer_text',
			__( 'Footer Content', 'localform' ),
			[ self::class, 'render_footer_text_field' ],
			'localform-settings',
			'localform_footer_section'
		);

		add_settings_section( 'localform_security_section', __( 'Security', 'localform' ), '__return_empty_string', 'localform-settings' );

		add_settings_field(
			'localform_enable_honeypot',
			__( 'Honeypot Field', 'localform' ),
			[ self::class, 'render_enable_honeypot_field' ],
			'localform-settings',
			'localform_security_section'
		);

		add_settings_field(
			'localform_enable_bot_token',
			__( 'Bot Detection', 'localform' ),
			[ self::class, 'render_enable_bot_token_field' ],
			'localform-settings',
			'localform_security_section'
		);

		add_settings_field(
			'localform_rate_limit',
			__( 'Rate Limiting', 'localform' ),
			[ self::class, 'render_rate_limit_field' ],
			'localform-settings',
			'localform_security_section'
		);

		add_settings_field(
			'localform_duplicate_check',
			__( 'Duplicate Submissions', 'localform' ),
			[ self::class, 'render_duplicate_check_field' ],
			'localform-settings',
			'localform_security_section'
		);
	}

	public static function render_webhook_url_field(): void {
		$settings = self::get_settings();
		?>
		<input type="url" id="localform_default_webhook_url" name="localform_settings[default_webhook_url]" value="<?php echo esc_attr( $settings['default_webhook_url'] ?? '' ); ?>" class="regular-text">
		<p class="description"><?php esc_html_e( 'Used as fallback when a form does not define its own webhook URL.', 'localform' ); ?></p>
		<?php
	}

	public static function render_webhook_secret_field(): void {
		$settings = self::get_settings();
		?>
		<input type="text" id="localform_webhook_secret" name="localform_settings[webhook_secret]" value="<?php echo esc_attr( $settings['webhook_secret'] ?? '' ); ?>" class="regular-text">
		<p class="description"><?php esc_html_e( 'Used to sign outgoing webhooks with HMAC-SHA256.', 'localform' ); ?></p>
		<?php
	}

	public static function render_webhook_redirect_key_field(): void {
		$settings = self::get_settings();
		?>
		<input type="text" id="localform_webhook_redirect_key" name="localform_settings[webhook_redirect_key]" value="<?php echo esc_attr( $settings['webhook_redirect_key'] ?? 'redirect_url' ); ?>" class="regular-text">
		<p class="description"><?php esc_html_e( 'The key in the webhook\'s JSON response body that contains the redirect URL. Default: redirect_url', 'localform' ); ?></p>
		<?php
	}

	public static function render_webhook_redirect_header_field(): void {
		$settings = self::get_settings();
		?>
		<input type="text" id="localform_webhook_redirect_header" name="localform_settings[webhook_redirect_header]" value="<?php echo esc_attr( $settings['webhook_redirect_header'] ?? 'X-LocalForm-Redirect' ); ?>" class="regular-text">
		<p class="description"><?php esc_html_e( 'The HTTP response header name the webhook can set to trigger a redirect. Default: X-LocalForm-Redirect', 'localform' ); ?></p>
		<?php
	}

	public static function render_default_colors_field(): void {
		$colors = self::get_default_colors();
		$labels = [
			'primary_color'    => __( 'Primary', 'localform' ),
			'background_color' => __( 'Background', 'localform' ),
			'card_color'       => __( 'Card', 'localform' ),
			'text_color'       => __( 'Text', 'localform' ),
		];
		?>
		<div style="display: flex; gap: 24px; flex-wrap: wrap;">
			<?php foreach ( $labels as $key => $label ) : ?>
				<label for="localform_default_<?php echo esc_attr( $key ); ?>" style="display: flex; align-items: center; gap: 8px;">
					<input type="color" id="localform_default_<?php echo esc_attr( $key ); ?>" name="localform_settings[default_colors][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $colors[ $key ] ); ?>">
					<?php echo esc_html( $label ); ?>
				</label>
			<?php endforeach; ?>
		</div>
		<p class="description"><?php esc_html_e( 'Used as the starting colors for new forms and as fallback for forms without their own style settings.', 'localform' ); ?></p>
		<?php
	}

	public static function render_enable_honeypot_field(): void {
		$settings = self::get_settings();
		?>
		<label for="localform_enable_honeypot">
			<input type="checkbox" id="localform_enable_honeypot" name="localform_settings[enable_honeypot]" value="1" <?php checked( ! empty( $settings['enable_honeypot'] ) ); ?>>
			<?php esc_html_e( 'Add an invisible honeypot field to frontend forms', 'localform' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Blocks most automated spam without affecting real users.', 'localform' ); ?></p>
		<?php
	}

	public static function render_enable_bot_token_field(): void {
		$settings = self::get_settings();
		?>
		<label for="localform_enable_bot_token">
			<input type="checkbox" id="localform_enable_bot_token" name="localform_settings[enable_bot_token]" value="1" <?php checked( ! empty( $settings['enable_bot_token'] ) ); ?>>
			<?php esc_html_e( 'Require a browser check before accepting a submission', 'localform' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Rejects submissions that did not load the form in a browser, or that were sent within a few seconds of it loading. Invisible to visitors.', 'localform' ); ?></p>
		<?php
	}

	public static function render_rate_limit_field(): void {
		$settings = self::get_settings();
		?>
		<label for="localform_rate_limit_enabled">
			<input type="checkbox" id="localform_rate_limit_enabled" name="localform_settings[rate_limit_enabled]" value="1" <?php checked( ! empty( $settings['rate_limit_enabled'] ) ); ?>>
			<?php esc_html_e( 'Limit submissions per IP address', 'localform' ); ?>
		</label>
		<p>
			<label for="localform_rate_limit_max_attempts"><?php esc_html_e( 'Max submissions', 'localform' ); ?></label>
			<input type="number" id="localform_rate_limit_max_attempts" name="localform_settings[rate_limit_max_attempts]" value="<?php echo esc_attr( (string) (int) ( $settings['rate_limit_max_attempts'] ?? 10 ) ); ?>" min="1" step="1" class="small-text">
			<label for="localform_rate_limit_window"><?php esc_html_e( 'per', 'localform' ); ?></label>
			<input type="number" id="localform_rate_limit_window" name="localform_settings[rate_limit_window]" value="<?php echo esc_attr( (string) (int) ( $settings['rate_limit_window'] ?? 3600 ) ); ?>" min="60" step="60" class="small-text">
			<?php esc_html_e( 'seconds', 'localform' ); ?>
		</p>
		<?php
	}

	public static function render_footer_enabled_field(): void {
		$settings = self::get_settings();
		$enabled  = ! isset( $settings['footer_enabled'] ) || ! empty( $settings['footer_enabled'] );
		?>
		<label for="localform_footer_enabled">
			<input type="checkbox" id="localform_footer_enabled" name="localform_settings[footer_enabled]" value="1" <?php checked( $enabled ); ?>>
			<?php esc_html_e( 'Show footer on all forms by default', 'localform' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Can be overridden per form via the Design panel.', 'localform' ); ?></p>
		<?php
	}

	public static function render_footer_text_field(): void {
		$settings = self::get_settings();
		?>
		<textarea id="localform_footer_text" name="localform_settings[footer_text]" data-richtext="1" rows="3" class="large-text"><?php echo esc_textarea( $settings['footer_text'] ?? '' ); ?></textarea>
		<p class="description"><?php esc_html_e( 'Shown at the bottom of every form. HTML is allowed, e.g. links to your privacy policy.', 'localform' ); ?></p>
		<?php
	}

	public static function render_duplicate_check_field(): void {
		$settings = self::get_settings();
		?>
		<label for="localform_duplicate_check_enabled">
			<input type="checkbox" id="localform_duplicate_check_enabled" name="localform_settings[duplicate_check_enabled]" value="1" <?php checked( ! empty( $settings['duplicate_check_enabled'] ) ); ?>>
			<?php esc_html_e( 'Block repeated identical submissions', 'localform' ); ?>
		</label>
		<p>
			<label for="localform_duplicate_check_window"><?php esc_html_e( 'Remember submissions for', 'localform' ); ?></label>
			<input type="number" id="localform_duplicate_check_window" name="localform_settings[duplicate_check_window]" value="<?php echo esc_attr( (string) (int) ( $settings['duplicate_check_window'] ?? 300 ) ); ?>" min="30" step="30" class="small-text">
			<?php esc_html_e( 'seconds', 'localform' ); ?>
		</p>
		<?php
	}

	public static function sanitize( array $input ): array {
		$section  = isset( $input['_section'] ) ? sanitize_key( $input['_section'] ) : '';
		$existing = (array) get_option( 'localform_settings', [] );

		if ( $section === 'webhooks' ) {
			$existing['default_webhook_url']    = isset( $input['default_webhook_url'] ) ? esc_url_raw( $input['default_webhook_url'] ) : '';
			$existing['webhook_secret']         = sanitize_text_field( $input['webhook_secret'] ?? '' );
			$existing['webhook_redirect_key']   = ! empty( $input['webhook_redirect_key'] ) ? sanitize_key( $input['webhook_redirect_key'] ) : 'redirect_url';
			$existing['webhook_redirect_header'] = ! empty( $input['webhook_redirect_header'] ) ? sanitize_text_field( $input['webhook_redirect_header'] ) : 'X-LocalForm-Redirect';
			return $existing;
		}

		if ( $section === 'appearance' ) {
			$existing['default_colors'] = [];
			foreach ( self::default_colors() as $key => $fallback ) {
				$existing['default_colors'][ $key ] = sanitize_hex_color( $input['default_colors'][ $key ] ?? '' ) ?: $fallback;
			}
			$existing['footer_enabled'] = ! empty( $input['footer_enabled'] ) ? 1 : 0;
			$existing['footer_text']    = wp_kses_post( $input['footer_text'] ?? '' );
			return $existing;
		}

		if ( $section === 'security' ) {
			$existing['enable_honeypot']         = ! empty( $input['enable_honeypot'] ) ? 1 : 0;
			$existing['enable_bot_token']        = ! empty( $input['enable_bot_token'] ) ? 1 : 0;
			$existing['rate_limit_enabled']      = ! empty( $input['rate_limit_enabled'] ) ? 1 : 0;
			$existing['rate_limit_max_attempts'] = isset( $input['rate_limit_max_attempts'] ) ? max( 1, (int) $input['rate_limit_max_attempts'] ) : 10;
			$existing['rate_limit_window']       = isset( $input['rate_limit_window'] ) ? max( 60, (int) $input['rate_limit_window'] ) : 3600;
			$existing['duplicate_check_enabled'] = ! empty( $input['duplicate_check_enabled'] ) ? 1 : 0;
			$existing['duplicate_check_window']  = isset( $input['duplicate_check_window'] ) ? max( 30, (int) $input['duplicate_check_window'] ) : 300;
			return $existing;
		}

		if ( $section === 'general' ) {
			$existing['submit_label']            = sanitize_text_field( $input['submit_label'] ?? '' );
			$existing['default_success_message'] = wp_kses_post( $input['default_success_message'] ?? '' );
			$existing['currency']                = sanitize_text_field( $input['currency'] ?? '' );
			// Paired with a hidden "0" field, so an absent key means the caller
			// never submitted the toggle - leave the stored value alone.
			if ( isset( $input['default_light_mode'] ) ) {
				$existing['default_light_mode'] = ! empty( $input['default_light_mode'] ) ? 1 : 0;
			}
			if ( isset( $input['review_requests_enabled'] ) ) {
				$existing['review_requests_enabled'] = ! empty( $input['review_requests_enabled'] ) ? 1 : 0;
			}
			$existing['role_caps'] = self::sanitize_role_caps( $input['role_caps'] ?? [] );
			return $existing;
		}

		if ( $section === 'email' ) {
			// The toggle is paired with a hidden "0" field, so an absent key means
			// the caller never submitted it (an older backup, say) - leave the
			// stored value alone rather than switching every email off.
			if ( isset( $input['emails_enabled'] ) ) {
				$existing['emails_enabled'] = ! empty( $input['emails_enabled'] ) ? 1 : 0;
			}
			$existing['email_from_name']    = sanitize_text_field( $input['email_from_name'] ?? '' );
			$from = $input['email_from_address'] ?? '';
			$existing['email_from_address'] = ( '' !== $from && is_email( $from ) ) ? sanitize_email( $from ) : '';
			$reply = $input['email_reply_to'] ?? '';
			$existing['email_reply_to']     = ( '' !== $reply && is_email( $reply ) ) ? sanitize_email( $reply ) : '';
			return $existing;
		}

		if ( $section === 'data' ) {
			$existing['submission_retention_days']  = max( 0, (int) ( $input['submission_retention_days'] ?? 0 ) );
			$existing['webhook_log_retention_days'] = max( 1, (int) ( $input['webhook_log_retention_days'] ?? 30 ) );
			$existing['email_log_retention_days']   = max( 1, (int) ( $input['email_log_retention_days'] ?? 30 ) );
			$existing['keep_data_on_uninstall']     = ! empty( $input['keep_data_on_uninstall'] ) ? 1 : 0;
			return $existing;
		}

		// Legacy / full save: process all keys.
		$output = [];

		if ( isset( $input['default_webhook_url'] ) ) {
			$output['default_webhook_url'] = esc_url_raw( $input['default_webhook_url'] );
		}

		if ( isset( $input['webhook_secret'] ) ) {
			$output['webhook_secret'] = sanitize_text_field( $input['webhook_secret'] );
		}

		$output['webhook_redirect_key']    = ! empty( $input['webhook_redirect_key'] ) ? sanitize_key( $input['webhook_redirect_key'] ) : 'redirect_url';
		$output['webhook_redirect_header'] = ! empty( $input['webhook_redirect_header'] ) ? sanitize_text_field( $input['webhook_redirect_header'] ) : 'X-LocalForm-Redirect';

		$output['default_colors'] = [];
		foreach ( self::default_colors() as $key => $fallback ) {
			$output['default_colors'][ $key ] = sanitize_hex_color( $input['default_colors'][ $key ] ?? '' ) ?: $fallback;
		}

		$output['enable_honeypot']         = ! empty( $input['enable_honeypot'] ) ? 1 : 0;
		$output['enable_bot_token']        = ! empty( $input['enable_bot_token'] ) ? 1 : 0;
		$output['rate_limit_enabled']      = ! empty( $input['rate_limit_enabled'] ) ? 1 : 0;
		$output['rate_limit_max_attempts'] = isset( $input['rate_limit_max_attempts'] ) ? max( 1, (int) $input['rate_limit_max_attempts'] ) : 10;
		$output['rate_limit_window']       = isset( $input['rate_limit_window'] ) ? max( 60, (int) $input['rate_limit_window'] ) : 3600;
		$output['duplicate_check_enabled'] = ! empty( $input['duplicate_check_enabled'] ) ? 1 : 0;
		$output['duplicate_check_window']  = isset( $input['duplicate_check_window'] ) ? max( 30, (int) $input['duplicate_check_window'] ) : 300;
		$output['footer_enabled']          = ! empty( $input['footer_enabled'] ) ? 1 : 0;
		$output['footer_text']             = wp_kses_post( $input['footer_text'] ?? '' );

		return $output;
	}

	/**
	 * Overwrite the stored settings with a set restored from a backup.
	 *
	 * sanitize() validates one settings section per call - that is what the
	 * section-per-screen save flow hands it - so a restore walks every section
	 * in turn. Each pass merges its own keys into the option and leaves the
	 * rest alone, which keeps the validation rules in one place instead of
	 * duplicating them here.
	 *
	 * @param array $settings Settings as they appeared in the backup file.
	 */
	/**
	 * Which roles were granted which LocalForm capabilities.
	 *
	 * Both halves are checked against what exists rather than stored as sent:
	 * a role slug that is not a role on this site, and anything that is not
	 * one of LocalForm's own two capabilities, are dropped. An unticked box
	 * posts nothing, so an empty result means "no role but administrator",
	 * which is the state a site starts in.
	 *
	 * @param mixed $input Raw role => capabilities map.
	 * @return array<string, string[]>
	 */
	private static function sanitize_role_caps( $input ): array {
		$roles = Capabilities::assignable_roles();
		$clean = [];

		foreach ( (array) $input as $role => $caps ) {
			$role = sanitize_key( (string) $role );

			if ( ! isset( $roles[ $role ] ) ) {
				continue;
			}

			$caps = array_values(
				array_intersect(
					array_map( 'sanitize_key', array_keys( (array) $caps ) ),
					Capabilities::all()
				)
			);

			if ( $caps ) {
				$clean[ $role ] = $caps;
			}
		}

		return $clean;
	}

	public static function restore( array $settings ): void {
		foreach ( [ 'general', 'email', 'data', 'webhooks', 'appearance', 'security' ] as $section ) {
			$settings['_section'] = $section;
			update_option( 'localform_settings', self::sanitize( $settings ) );
		}
	}

	public static function get_settings(): array {
		$settings = get_option( 'localform_settings', [] );
		return wp_parse_args( $settings, apply_filters( 'localform_default_settings', [] ) );
	}

	private static function default_colors(): array {
		return [
			'primary_color'    => '#6264a7',
			'background_color' => '#f3f2f1',
			'card_color'       => '#ffffff',
			'text_color'       => '#242424',
		];
	}

	public static function get_default_colors(): array {
		$settings = self::get_settings();
		$saved    = isset( $settings['default_colors'] ) ? (array) $settings['default_colors'] : [];
		$colors   = [];
		foreach ( self::default_colors() as $key => $fallback ) {
			$colors[ $key ] = sanitize_hex_color( $saved[ $key ] ?? '' ) ?: $fallback;
		}
		return $colors;
	}

	public static function get_default_webhook_url(): string {
		$settings = self::get_settings();
		return $settings['default_webhook_url'] ?? '';
	}

	public static function get_webhook_secret(): string {
		$settings = self::get_settings();
		return $settings['webhook_secret'] ?? '';
	}

	public static function get_webhook_redirect_key(): string {
		$settings = self::get_settings();
		$key = $settings['webhook_redirect_key'] ?? 'redirect_url';
		return $key !== '' ? $key : 'redirect_url';
	}

	public static function get_webhook_redirect_header(): string {
		$settings = self::get_settings();
		$header = $settings['webhook_redirect_header'] ?? 'X-LocalForm-Redirect';
		return $header !== '' ? $header : 'X-LocalForm-Redirect';
	}

	public static function get_footer_text(): string {
		$settings = self::get_settings();
		return $settings['footer_text'] ?? '';
	}

	public static function is_footer_enabled(): bool {
		$settings = self::get_settings();
		return ! isset( $settings['footer_enabled'] ) || ! empty( $settings['footer_enabled'] );
	}

	public static function get_submit_label(): string {
		$settings = self::get_settings();
		$label    = $settings['submit_label'] ?? '';
		return $label !== '' ? $label : __( 'Register', 'localform' );
	}

	/**
	 * Currency shown in front of every price (event card, listings, emails).
	 */
	public static function get_currency(): string {
		$settings = self::get_settings();
		$currency = trim( (string) ( $settings['currency'] ?? '' ) );

		return '' !== $currency ? $currency : '€';
	}

	public static function get_default_success_message(): string {
		$settings = self::get_settings();
		$msg      = $settings['default_success_message'] ?? '';
		return $msg !== '' ? $msg : __( 'Thank you for your registration.', 'localform' );
	}

	/**
	 * The light-mode state a form falls back to while it has made no choice of
	 * its own: on means the builder hides the webhook URL, the redirect URL and
	 * the custom fields. Off - the full settings - keeps the historical layout.
	 */
	public static function default_light_mode(): bool {
		$settings = self::get_settings();
		return ! empty( $settings['default_light_mode'] );
	}

	/**
	 * Whether LocalForm may ask this site's administrators for a review.
	 *
	 * Off means the notice on the Forms and Responses screens never appears and
	 * the "Rate LocalForm" link leaves the Plugins row. Defaults to true, and
	 * nothing else about the plugin changes either way - see
	 * `LocalForm\Review_Request`.
	 */
	public static function review_requests_enabled(): bool {
		$settings = self::get_settings();
		return ! isset( $settings['review_requests_enabled'] ) || ! empty( $settings['review_requests_enabled'] );
	}

	/**
	 * Whether LocalForm sends notification emails at all.
	 *
	 * Off means no admin notification and no registrant confirmation is sent for
	 * any form, and the builder stops offering the per-form panel. Defaults to
	 * true so sites that never touch the setting keep sending.
	 */
	public static function emails_enabled(): bool {
		$settings = self::get_settings();
		return ! isset( $settings['emails_enabled'] ) || ! empty( $settings['emails_enabled'] );
	}

	public static function get_email_from_name(): string {
		$settings = self::get_settings();
		return $settings['email_from_name'] ?? '';
	}

	public static function get_email_from_address(): string {
		$settings = self::get_settings();
		return $settings['email_from_address'] ?? '';
	}

	public static function get_email_reply_to(): string {
		$settings = self::get_settings();
		return $settings['email_reply_to'] ?? '';
	}

	public static function get_submission_retention_days(): int {
		$settings = self::get_settings();
		return max( 0, (int) ( $settings['submission_retention_days'] ?? 0 ) );
	}

	public static function get_webhook_log_retention_days(): int {
		$settings = self::get_settings();
		return max( 1, (int) ( $settings['webhook_log_retention_days'] ?? 30 ) );
	}

	public static function get_email_log_retention_days(): int {
		$settings = self::get_settings();
		return max( 1, (int) ( $settings['email_log_retention_days'] ?? 30 ) );
	}

	/**
	 * Whether forms, submissions and webhook logs survive deletion of the plugin.
	 * Defaults to false so the historical uninstall behaviour is unchanged.
	 */
	public static function keep_data_on_uninstall(): bool {
		$settings = self::get_settings();
		return ! empty( $settings['keep_data_on_uninstall'] );
	}
}
