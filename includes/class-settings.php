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

		add_settings_field(
			'localform_default_style',
			__( 'Default Form Style', 'localform' ),
			[ self::class, 'render_default_style_field' ],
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
		<p class="description"><?php esc_html_e( 'Used as fallback when a form does not define its own webhook URL. A single form can step out of it with "Do not use the default webhook" in its General panel.', 'localform' ); ?></p>
		<?php
	}

	public static function render_webhook_secret_field(): void {
		$settings = self::get_settings();
		?>
		<input type="password" id="localform_webhook_secret" name="localform_settings[webhook_secret]" value="<?php echo esc_attr( Security::mask_secret( (string) ( $settings['webhook_secret'] ?? '' ) ) ); ?>" class="regular-text" autocomplete="new-password" spellcheck="false">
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

	/**
	 * The rest of the look a new form starts from: typography and shape.
	 *
	 * The colors above have their own field because they are pickers; these
	 * are all the same shape of control, so they are one row of selects built
	 * from the registries that own them. A choice added to Fonts or Styles
	 * appears here without this method changing.
	 */
	public static function render_default_style_field(): void {
		$style = self::get_default_style();

		$choices = [
			'font_family'  => [
				'label'   => __( 'Font', 'localform' ),
				'options' => wp_list_pluck( Fonts::all(), 'label' ),
			],
			'font_size'    => [
				'label'   => __( 'Size', 'localform' ),
				'options' => [
					'sm' => __( 'Small', 'localform' ),
					'md' => __( 'Medium', 'localform' ),
					'lg' => __( 'Large', 'localform' ),
				],
			],
			'corner_style' => [
				'label'   => __( 'Corners', 'localform' ),
				'options' => wp_list_pluck( Styles::corner_styles(), 'label' ),
			],
			'shadow'       => [
				'label'   => __( 'Shadow', 'localform' ),
				'options' => wp_list_pluck( Styles::shadows(), 'label' ),
			],
			'width'        => [
				'label'   => __( 'Width', 'localform' ),
				'options' => wp_list_pluck( Styles::widths(), 'label' ),
			],
			'layout'       => [
				'label'   => __( 'Layout', 'localform' ),
				'options' => wp_list_pluck( Styles::layouts(), 'label' ),
			],
		];
		?>
		<div style="display: flex; gap: 24px; flex-wrap: wrap;">
			<?php foreach ( $choices as $setting => $choice ) : ?>
				<label for="localform_default_<?php echo esc_attr( $setting ); ?>" style="display: flex; align-items: center; gap: 8px;">
					<?php echo esc_html( $choice['label'] ); ?>
					<select id="localform_default_<?php echo esc_attr( $setting ); ?>" name="localform_settings[default_style][<?php echo esc_attr( $setting ); ?>]">
						<?php foreach ( $choice['options'] as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $style[ $setting ], $slug ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			<?php endforeach; ?>
		</div>
		<p class="description"><?php esc_html_e( 'What a form looks like before it chooses for itself. A form\'s own Design tab overrides every one of these.', 'localform' ); ?></p>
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
		<p class="description"><?php esc_html_e( 'Can be overridden per form on the form\'s Design tab.', 'localform' ); ?></p>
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
			// Absent means the payload never mentioned it - an older backup,
			// a restore, an add-on saving one field - and is not the same as
			// an empty string, which means somebody cleared the box.
			if ( isset( $input['webhook_secret'] ) ) {
				$existing['webhook_secret'] = sanitize_text_field( Security::unmask_secret( $input['webhook_secret'], (string) ( $existing['webhook_secret'] ?? '' ) ) );
			}
			$existing['webhook_redirect_key']   = ! empty( $input['webhook_redirect_key'] ) ? sanitize_key( $input['webhook_redirect_key'] ) : 'redirect_url';
			$existing['webhook_redirect_header'] = ! empty( $input['webhook_redirect_header'] ) ? sanitize_text_field( $input['webhook_redirect_header'] ) : 'X-LocalForm-Redirect';
			return $existing;
		}

		if ( $section === 'appearance' ) {
			$existing['default_colors'] = [];
			foreach ( self::default_colors() as $key => $fallback ) {
				$existing['default_colors'][ $key ] = sanitize_hex_color( $input['default_colors'][ $key ] ?? '' ) ?: $fallback;
			}
			// Each choice is validated against the registry that owns it, so
			// nothing this screen stores can be a value the renderers do not
			// already know. An unrecognised one falls back to the plugin's own
			// answer rather than being kept and dropped again at render time.
			$existing['default_style'] = [];
			foreach ( self::default_style_vocabulary() as $setting => $allowed ) {
				$choice                                = $input['default_style'][ $setting ] ?? '';
				$existing['default_style'][ $setting ] = in_array( $choice, $allowed, true )
					? $choice
					: self::shipped_default_style()[ $setting ];
			}

			$existing['footer_enabled'] = ! empty( $input['footer_enabled'] ) ? 1 : 0;
			$existing['footer_text']    = wp_kses_post( $input['footer_text'] ?? '' );
			return $existing;
		}

		if ( $section === 'security' ) {
			$existing['enable_honeypot']         = ! empty( $input['enable_honeypot'] ) ? 1 : 0;
			$existing['enable_bot_token']        = ! empty( $input['enable_bot_token'] ) ? 1 : 0;
			$existing['min_fill_seconds']        = isset( $input['min_fill_seconds'] ) ? max( 0, min( 600, (int) $input['min_fill_seconds'] ) ) : 3;
			$existing['rate_limit_enabled']      = ! empty( $input['rate_limit_enabled'] ) ? 1 : 0;
			$existing['rate_limit_max_attempts'] = isset( $input['rate_limit_max_attempts'] ) ? max( 1, (int) $input['rate_limit_max_attempts'] ) : 10;
			$existing['rate_limit_window']       = isset( $input['rate_limit_window'] ) ? max( 60, (int) $input['rate_limit_window'] ) : 3600;
			$existing['duplicate_check_enabled'] = ! empty( $input['duplicate_check_enabled'] ) ? 1 : 0;
			$existing['duplicate_check_window']  = isset( $input['duplicate_check_window'] ) ? max( 30, (int) $input['duplicate_check_window'] ) : 300;
			$existing                            = array_merge( $existing, self::sanitize_spam_settings( $input ) );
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
			if ( isset( $input['credit_enabled'] ) ) {
				$existing['credit_enabled'] = ! empty( $input['credit_enabled'] ) ? 1 : 0;
			}
			// Same trick, one level down: the checkbox list posts a `_submitted`
			// marker so that clearing every box is stored as every feature off,
			// not mistaken for a page that never showed the list.
			if ( isset( $input['builder_features']['_submitted'] ) ) {
				$existing['builder_features'] = Builder_Features::sanitize( $input['builder_features'] );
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
			// Only switchable when a key is actually configured: storing a 1
			// that Encryption::is_enabled() then ignores would show a ticked
			// box on a site encrypting nothing.
			$existing['encrypt_submissions'] = ( ! empty( $input['encrypt_submissions'] ) && Encryption::is_available() ) ? 1 : 0;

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
			$output['webhook_secret'] = sanitize_text_field( Security::unmask_secret( $input['webhook_secret'], (string) ( $existing['webhook_secret'] ?? '' ) ) );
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
		$output['min_fill_seconds']        = isset( $input['min_fill_seconds'] ) ? max( 0, min( 600, (int) $input['min_fill_seconds'] ) ) : 3;
		$output                            = array_merge( $output, self::sanitize_spam_settings( $input ) );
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
	 * The content-filter, challenge and log settings from the Security screen.
	 *
	 * Split out because sanitize() validates them in two places - a normal
	 * per-section save and the legacy whole-option save a restore goes
	 * through - and one copy of these rules is easier to trust than two.
	 *
	 * The blocklists are stored as the multi-line text they are entered as,
	 * with the lines themselves cleaned up; Spam_Filter::lines() is what turns
	 * one into a list. The challenge keys are the site owner's own credentials
	 * for a third-party service, so they are stored as given rather than run
	 * through a formatter that might mangle them.
	 *
	 * @param array $input Raw settings input.
	 * @return array Sanitized keys, to merge over the stored settings.
	 */
	private static function sanitize_spam_settings( array $input ): array {
		// The stored values, for the credential fields: they arrive masked when
		// the person saving never touched them - see Security::unmask_secret().
		$existing = (array) get_option( 'localform_settings', [] );

		$clean = [
			'content_filter_enabled' => ! empty( $input['content_filter_enabled'] ) ? 1 : 0,
			'max_links'              => isset( $input['max_links'] ) ? max( 0, (int) $input['max_links'] ) : 5,
			'blocked_words'          => self::sanitize_lines( $input['blocked_words'] ?? '' ),
			'blocked_email_domains'  => self::sanitize_lines( $input['blocked_email_domains'] ?? '' ),
			'blocked_ips'            => self::sanitize_lines( $input['blocked_ips'] ?? '' ),
			'captcha_provider'       => in_array( $input['captcha_provider'] ?? '', array_keys( Captcha::providers() ), true ) ? $input['captcha_provider'] : '',
			'captcha_site_key'       => sanitize_text_field( $input['captcha_site_key'] ?? '' ),
			'captcha_mode'           => in_array( $input['captcha_mode'] ?? '', [ 'off', 'escalate', 'always' ], true ) ? $input['captcha_mode'] : 'off',
			'captcha_escalate_after' => isset( $input['captcha_escalate_after'] ) ? max( 1, (int) $input['captcha_escalate_after'] ) : 2,
			'spam_log_enabled'       => ! empty( $input['spam_log_enabled'] ) ? 1 : 0,
			'spam_log_retention_days' => isset( $input['spam_log_retention_days'] ) ? max( 1, (int) $input['spam_log_retention_days'] ) : 30,
		];

		// Set only when the payload actually carries it. Absent means the
		// caller never mentioned the key - a restored backup, which no longer
		// ships credentials at all, or an add-on saving one field - and
		// clearing it there would switch off a working challenge while leaving
		// the provider selected, which fails every submission rather than
		// none. An empty string still clears it, because that is somebody
		// emptying the box on the settings screen.
		if ( isset( $input['captcha_secret_key'] ) ) {
			$clean['captcha_secret_key'] = sanitize_text_field(
				Security::unmask_secret( $input['captcha_secret_key'], (string) ( $existing['captcha_secret_key'] ?? '' ) )
			);
		}

		return $clean;
	}

	/**
	 * Clean a multi-line blocklist: one trimmed, plain-text entry per line,
	 * with the blanks dropped.
	 *
	 * @param mixed $value Raw textarea value.
	 */
	private static function sanitize_lines( $value ): string {
		$lines = Spam_Filter::lines( is_string( $value ) ? $value : '' );

		return implode( "\n", array_map( 'sanitize_text_field', $lines ) );
	}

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

	/**
	 * The palette the plugin ships with, before any site or form has an
	 * opinion about it.
	 *
	 * These four are also written into `:root` in public.css, alongside a
	 * border, two quieter text shades and a hover primary that were picked by
	 * hand to sit with them. Frontend::form_css() reads this to tell whether a
	 * form is still on that palette - if it is, those hand-picked companions
	 * are already right and it leaves them alone rather than computing its own.
	 * Keep the two in step: changing a value here without changing public.css
	 * would make every form derive a replacement for a companion that no
	 * longer matches it.
	 */
	public static function default_colors(): array {
		return [
			'primary_color'    => '#6264a7',
			'background_color' => '#f3f2f1',
			'card_color'       => '#ffffff',
			'text_color'       => '#242424',
		];
	}

	/**
	 * The look a form starts from before it chooses anything: the site's own
	 * defaults where it has set them, the plugin's where it has not.
	 *
	 * Everything on the Design tab that is a named choice rather than a color
	 * - the two typography settings, and the four in Styles. Colors have their
	 * own pair of methods above because they are hex values with a different
	 * sanitizer; this is the same idea for the rest.
	 *
	 * @return array<string, string>
	 */
	public static function get_default_style(): array {
		$settings = self::get_settings();
		$saved    = isset( $settings['default_style'] ) ? (array) $settings['default_style'] : [];

		$style = [];
		foreach ( self::default_style_vocabulary() as $setting => $allowed ) {
			$choice           = $saved[ $setting ] ?? '';
			$style[ $setting ] = in_array( $choice, $allowed, true )
				? (string) $choice
				: self::shipped_default_style()[ $setting ];
		}

		return $style;
	}

	/**
	 * What each of those settings accepts, read from the registries that own
	 * them rather than listed again here - so a font or a corner style added
	 * later becomes settable site-wide without this file changing.
	 *
	 * @return array<string, string[]>
	 */
	private static function default_style_vocabulary(): array {
		$vocabulary = [
			'font_family' => Fonts::allowed_slugs(),
			'font_size'   => [ 'sm', 'md', 'lg' ],
		];

		foreach ( array_keys( Styles::registries() ) as $setting ) {
			$vocabulary[ $setting ] = Styles::allowed( $setting );
		}

		return $vocabulary;
	}

	/**
	 * The plugin's own answer for each, which is what a site gets before it
	 * touches this screen.
	 *
	 * @return array<string, string>
	 */
	private static function shipped_default_style(): array {
		return array_merge(
			[
				'font_family' => 'system',
				'font_size'   => 'md',
			],
			Styles::DEFAULTS
		);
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

	/**
	 * The same currency as an ISO 4217 code, for the places a machine reads
	 * rather than a person - the structured data on a form page, say.
	 *
	 * The setting itself is whatever symbol a site wants printed in front of
	 * its prices, which is the right thing to ask for and the wrong thing to
	 * hand a search engine. A symbol that names one currency is translated; an
	 * ambiguous one ("kr" is three countries) returns nothing rather than a
	 * guess, and the price is left unpublished instead of published wrong.
	 *
	 * @return string An ISO 4217 code, or '' when the symbol does not name one.
	 */
	public static function get_currency_code(): string {
		$currency = trim( self::get_currency() );

		if ( preg_match( '/^[A-Za-z]{3}$/', $currency ) ) {
			$code = strtoupper( $currency );
		} else {
			$known = [
				'€'  => 'EUR',
				'$'  => 'USD',
				'£'  => 'GBP',
				'¥'  => 'JPY',
				'₹'  => 'INR',
				'R$' => 'BRL',
				'zł' => 'PLN',
				'Kč' => 'CZK',
				'₺'  => 'TRY',
				'₽'  => 'RUB',
				'₩'  => 'KRW',
			];

			$code = $known[ $currency ] ?? '';
		}

		/**
		 * Filters the ISO 4217 code the site's currency symbol stands for.
		 *
		 * For a symbol several countries share, or one this list does not
		 * know: return the three-letter code and the price is published with
		 * it. An empty string leaves the price unpublished.
		 *
		 * @since 2.7.0
		 *
		 * @param string $code     ISO 4217 code, or '' when unknown.
		 * @param string $currency The currency symbol as the site set it.
		 */
		return (string) apply_filters( 'localform_currency_code', $code, $currency );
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
	/**
	 * Whether this site has asked to credit the plugin under its forms.
	 *
	 * Off unless somebody said otherwise, which is the opposite way round
	 * from `review_requests_enabled()` below: that one asks the site's own
	 * administrator something on the site's own screens, and this one puts a
	 * link on pages the public reads. A missing setting is a site that has
	 * never been asked, and a site that has never been asked has not agreed.
	 */
	public static function credit_enabled(): bool {
		$settings = self::get_settings();

		return ! empty( $settings['credit_enabled'] );
	}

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
