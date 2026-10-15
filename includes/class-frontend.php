<?php
namespace LocalForm;

class Frontend {

	public static function init(): void {
		// Before a byte of the response is written, so nocache_headers() can
		// still do something on a form's own page. An embedded form only gets
		// the DONOTCACHEPAGE constant, set at render time.
		add_action( 'template_redirect', [ self::class, 'maybe_prevent_caching' ] );
		add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_filter( 'the_content', [ self::class, 'render_form_in_page' ], 20 );
		add_filter( 'show_admin_bar', [ self::class, 'hide_admin_bar' ] );
	}

	public static function enqueue_assets(): void {
		$form = Page::get_form_by_query();
		if ( ! $form ) {
			return;
		}

		self::enqueue_form_assets( $form );
	}

	/**
	 * Mark a restricted form's own page as uncacheable, early enough for the
	 * headers to matter. See prevent_caching().
	 */
	public static function maybe_prevent_caching(): void {
		$form = Page::get_form_by_query();
		if ( $form && Form::is_restricted( $form ) ) {
			self::prevent_caching();
		}
	}

	/**
	 * Enqueue the public form assets. Safe to call during rendering (e.g.
	 * from the shortcode or block callback, which run after
	 * `wp_enqueue_scripts`) - late-enqueued styles and scripts are printed
	 * in the footer.
	 *
	 * @param object|null $form Form whose per-form CSS variables should be
	 *                          attached to the stylesheet, if known.
	 */
	public static function enqueue_form_assets( ?object $form = null ): void {
		if ( wp_script_is( 'localform-public', 'enqueued' ) ) {
			// Base assets are already in place; a second form on the same page
			// still needs its own scoped CSS variables.
			if ( $form ) {
				self::enqueue_form_style( $form );
				Captcha::enqueue( (int) $form->id );
			}
			return;
		}

		wp_enqueue_style(
			'localform-public',
			LOCALFORM_PLUGIN_URL . 'assets/public/public.css',
			[],
			LOCALFORM_VERSION
		);

		wp_enqueue_script(
			'localform-public',
			LOCALFORM_PLUGIN_URL . 'assets/public/public.js',
			[],
			LOCALFORM_VERSION,
			true
		);

		wp_localize_script(
			'localform-public',
			'localform_public',
			[
				'ajax_url'      => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'localform_submit' ),
				'status_action' => 'localform_submission_status',
				'status_nonce'  => wp_create_nonce( 'localform_status' ),
				'token_action'  => 'localform_token',
				'token_field'   => Security::TOKEN_FIELD,
				'token_enabled' => Security::is_bot_token_enabled(),
				'poll_interval' => 1500,
				'poll_attempts' => 30,
				'submitting'    => __( 'Submitting...', 'localform' ),
				'processing'    => __( 'Processing your registration...', 'localform' ),
				// The label to put back on a button that has been saying
				// "Submitting...". Only a fallback: each button carries its
				// own data-label, which is what a second form on the same
				// page - rendered after these assets were enqueued - needs.
				'submit'        => Form::submit_label( $form ),
				'error'         => __( 'Something went wrong. Please try again.', 'localform' ),
			]
		);

		// After the stylesheet is enqueued: wp_add_inline_style() only attaches
		// to a handle that is already registered.
		if ( $form ) {
			self::enqueue_form_style( $form );
			Captcha::enqueue( (int) $form->id );
		}
	}

	public static function render_form_in_page( string $content ): string {
		$form = Page::get_form_by_query();
		if ( ! $form ) {
			return $content;
		}

		return self::render_form( $form );
	}

	/**
	 * Build the CSS custom properties that carry a form's color scheme,
	 * background image and font choice.
	 *
	 * @param object $form     Form record.
	 * @param string $selector CSS selector the properties are scoped to.
	 * @param bool   $derive   Whether to emit the properties beyond the four
	 *                         colors - the rest of the palette worked out from
	 *                         them (derived_colors()) and the form's shape
	 *                         (shape_properties()). True for anything showing
	 *                         the form itself. The builder canvas passes
	 *                         false: every one of those properties is also
	 *                         what the builder's own controls inside the
	 *                         canvas are drawn with, so a form with a dark
	 *                         card or square corners would take the field-card
	 *                         borders, the drag handles and the placeholder
	 *                         text with it. The Design tab's preview is a real
	 *                         front-end render, so that is where the whole of
	 *                         a form's look is seen while building.
	 * @return string A CSS rule, already escaped for use in a stylesheet.
	 */
	public static function form_css( object $form, string $selector, bool $derive = true ): string {
		$style_settings = (array) ( $form->style_settings ?? [] );
		$defaults       = Settings::get_default_colors();

		$primary = sanitize_hex_color( $style_settings['primary_color'] ?? '' ) ?: $defaults['primary_color'];
		$surface = sanitize_hex_color( $style_settings['card_color'] ?? '' ) ?: $defaults['card_color'];
		$text    = sanitize_hex_color( $style_settings['text_color'] ?? '' ) ?: $defaults['text_color'];

		$declarations = [
			'--lf-primary: ' . $primary,
			'--lf-bg: ' . ( sanitize_hex_color( $style_settings['background_color'] ?? '' ) ?: $defaults['background_color'] ),
			'--lf-surface: ' . $surface,
			'--lf-text: ' . $text,
			'--lf-font: ' . Fonts::stack( self::typography( $style_settings, 'font_family' ) ),
		];

		if ( $derive ) {
			$beyond = self::derived_colors( $primary, $surface, $text ) + self::shape_properties( $style_settings );

			foreach ( $beyond as $property => $value ) {
				$declarations[] = $property . ': ' . $value;
			}
		}

		if ( ! empty( $style_settings['background_image'] ) ) {
			$image = esc_url_raw( $style_settings['background_image'] );
			if ( $image ) {
				// Strip the quote and paren characters that could otherwise
				// break out of the url() token.
				$declarations[] = "background-image: url('" . str_replace( [ "'", '"', '(', ')' ], '', $image ) . "')";
				$declarations[] = 'background-size: cover';
				$declarations[] = 'background-position: center';
			}
		}

		return $selector . ' { ' . implode( '; ', $declarations ) . '; }';
	}

	/**
	 * The rest of the palette, worked out from the colors a form actually
	 * picked.
	 *
	 * public.css declares a border, two quieter shades of the text and a
	 * darker primary for a hover state. Those are fixed values tuned for the
	 * palette the plugin ships with, and on any other palette they are simply
	 * wrong: on a dark card the border and the helper text are the same
	 * near-white they always were, and a button hovers to the stock purple
	 * whatever color it started as. Deriving them from the form's own colors
	 * is what makes the four pickers do what they appear to promise.
	 *
	 * Nothing is derived while a color is still the one the plugin ships with.
	 * The value in the stylesheet was chosen by hand to sit with exactly that
	 * color - warm-tinted rather than the neutral a blend produces - so a site
	 * that has never touched its colors gets the CSS it has always had, to the
	 * byte, and this changes nothing about how its forms look.
	 *
	 * @param string $primary Effective primary color.
	 * @param string $surface Effective card color.
	 * @param string $text    Effective text color.
	 * @return array<string, string> Custom property name => value, possibly empty.
	 */
	private static function derived_colors( string $primary, string $surface, string $text ): array {
		$shipped = Settings::default_colors();
		$derived = [];

		// The hover state of a primary button, and the ring a focused control
		// draws - both follow the primary and nothing else. Without this the
		// ring is a tint of the color the plugin ships with, which on a form
		// that is any other color reads as a stray highlight rather than as
		// the thing keyboard focus is currently on.
		if ( ! self::same_color( $primary, $shipped['primary_color'] ) ) {
			$derived['--lf-primary-dark']      = Colors::shade( $primary );
			$derived['--lf-focus-ring']        = Colors::rgba( $primary, 0.2 );
			$derived['--lf-focus-ring-strong'] = Colors::rgba( $primary, 0.4 );
		}

		// The neutrals are a ramp between the text and the card it sits on, so
		// they move when either end does. The proportions are the ones the
		// shipped values already stand at between #242424 and #ffffff, which
		// is why a default palette derives back to (near enough) itself and
		// why the ramp stays readable on a dark card.
		if ( self::same_color( $surface, $shipped['card_color'] ) && self::same_color( $text, $shipped['text_color'] ) ) {
			return $derived;
		}

		$derived['--lf-border']         = Colors::mix( $text, $surface, 0.13 );
		$derived['--lf-text-secondary'] = Colors::mix( $text, $surface, 0.73 );
		$derived['--lf-muted']          = Colors::mix( $text, $surface, 0.43 );

		return $derived;
	}

	/**
	 * The custom properties carrying a form's corner style, shadow and width.
	 *
	 * Each is skipped while it is still on the default, on the same terms as
	 * the derived colors above and for the same reason: the value in `:root`
	 * is already that default, so writing it out again would be a rule that
	 * says nothing. A form that has chosen nothing here gets no declarations
	 * at all.
	 *
	 * Layout is not here - it is a class on the wrapper rather than a value,
	 * because "no card" is a handful of properties turned off together rather
	 * than one of them changed.
	 *
	 * @param array $style_settings A form's stored style settings.
	 * @return array<string, string> Custom property name => value, possibly empty.
	 */
	private static function shape_properties( array $style_settings ): array {
		$properties = [];

		$corner = Styles::value( $style_settings, 'corner_style' );
		if ( $corner !== Styles::DEFAULTS['corner_style'] ) {
			$corners                          = Styles::corner_styles();
			$properties['--lf-radius']         = $corners[ $corner ]['card'];
			$properties['--lf-radius-control'] = $corners[ $corner ]['control'];
		}

		$shadow = Styles::value( $style_settings, 'shadow' );
		if ( $shadow !== Styles::DEFAULTS['shadow'] ) {
			$shadows                 = Styles::shadows();
			$properties['--lf-shadow'] = $shadows[ $shadow ]['value'];
		}

		$width = Styles::value( $style_settings, 'width' );
		if ( $width !== Styles::DEFAULTS['width'] ) {
			$widths                  = Styles::widths();
			$properties['--lf-width'] = $widths[ $width ]['value'];
		}

		return $properties;
	}

	/**
	 * A form's font family or size, falling back to the site's default.
	 *
	 * The same three layers Styles::value() applies to the shape settings -
	 * the form, then Settings > Appearance, then the plugin's own answer -
	 * for the two typography settings, which live in Fonts rather than in the
	 * Styles registries and so are not covered by it.
	 *
	 * Public because the builder resolves the same two: its canvas has to
	 * enqueue the face it is about to ask for, and its Design tab has to show
	 * a new form the site's answer rather than the plugin's.
	 *
	 * @param array  $style_settings A form's stored style settings.
	 * @param string $setting        'font_family' or 'font_size'.
	 */
	public static function typography( array $style_settings, string $setting ): string {
		$allowed = 'font_family' === $setting ? Fonts::allowed_slugs() : [ 'sm', 'md', 'lg' ];
		$choice  = $style_settings[ $setting ] ?? '';

		if ( in_array( $choice, $allowed, true ) ) {
			return (string) $choice;
		}

		return (string) Settings::get_default_style()[ $setting ];
	}

	/**
	 * Whether two hex colors are the same color, rather than the same string.
	 * A stored `#FFF` and a shipped `#ffffff` are one color written twice.
	 */
	private static function same_color( string $a, string $b ): bool {
		return Colors::normalize( $a ) === Colors::normalize( $b );
	}

	/**
	 * Attach a form's color scheme and font to the public stylesheet.
	 *
	 * Runs at enqueue time rather than during rendering, so the rule reaches
	 * wp_head() with the stylesheet it belongs to instead of being printed as
	 * a loose <style> tag mid-document.
	 */
	public static function enqueue_form_style( object $form ): void {
		static $done = [];

		if ( isset( $done[ $form->id ] ) ) {
			return;
		}
		$done[ $form->id ] = true;

		$style_settings = (array) ( $form->style_settings ?? [] );
		Fonts::enqueue( self::typography( $style_settings, 'font_family' ) );

		wp_add_inline_style(
			'localform-public',
			self::form_css( $form, '#localform-' . (int) $form->id )
		);
	}

	/**
	 * A form's complete rendered HTML.
	 *
	 * Every path that puts a form on a page comes through here - the fullscreen
	 * page template, the theme template via `the_content`, the shortcode and
	 * the block - which is why the filter below is on this method rather than
	 * on any one of them. An add-on that needs to show something *instead of*
	 * the form for this particular request (a payment confirmation, say) has
	 * one place to do it, and cannot be defeated by the visitor's page using a
	 * different template than the one it was tested against.
	 *
	 * @param object $form The form record.
	 * @return string Rendered HTML, safe to echo.
	 */
	public static function render_form( object $form ): string {
		$html = self::build_form_html( $form );

		/**
		 * Filters a form's rendered HTML, whichever path rendered it.
		 *
		 * Return different markup to replace the form entirely for this
		 * request. Whatever is returned is echoed as-is, so it must already be
		 * escaped - the default value is.
		 *
		 * @since 2.4.0
		 *
		 * @param string $html Rendered form markup.
		 * @param object $form The form record.
		 */
		return (string) apply_filters( 'localform_form_html', $html, $form );
	}

	/**
	 * Where to send someone back to after they sign in.
	 *
	 * The page being viewed, which is not always the form's own page - a form
	 * embedded with the shortcode or the block should return the visitor to
	 * the page they were reading. Query arguments are deliberately dropped
	 * rather than reflected back into a redirect target, and the form's own
	 * page is the fallback for a request WordPress has not resolved.
	 *
	 * @param object $form The form record.
	 */
	private static function current_url( object $form ): string {
		global $wp;

		if ( isset( $wp->request ) && '' !== (string) $wp->request ) {
			return home_url( user_trailingslashit( (string) $wp->request ) );
		}

		return Page::form_url( $form ) ?: home_url( '/' );
	}

	/**
	 * Keep a login-gated form off page caches.
	 *
	 * A full-page cache that stored the signed-out version would serve the
	 * login prompt to people who are signed in - and, worse, one that stored
	 * the signed-in version would hand the form to anonymous visitors. The
	 * submit endpoint checks Form::is_accepting() again either way, so a stale
	 * page cannot produce an accepted submission; this is about not showing
	 * people the wrong page.
	 */
	private static function prevent_caching(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name page caches actually read; a prefixed one would define nothing anybody looks for.
			define( 'DONOTCACHEPAGE', true );
		}

		// Only worth attempting before the response has started; a form
		// rendered from a shortcode is already mid-page by now, and the
		// constant above is what page caches read at shutdown anyway.
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	private static function build_form_html( object $form ): string {
		$style_settings = (array) ( $form->style_settings ?? [] );
		$theme_class    = ! empty( $form->use_theme_style ) ? 'localform-use-theme' : '';

		if ( Form::is_restricted( $form ) ) {
			self::prevent_caching();
		}

		// Covers the direct-render paths (page template, shortcode, block) that
		// reach this method without going through enqueue_assets() first.
		self::enqueue_form_assets( $form );

		$font_size     = self::typography( $style_settings, 'font_size' );
		$size_class    = $font_size !== 'md' ? ' localform-font-' . $font_size : '';

		// Layout is a class rather than a custom property: "no card" is a
		// handful of properties turned off together, not one of them changed.
		$layout        = Styles::value( $style_settings, 'layout' );
		$layout_class  = $layout !== Styles::DEFAULTS['layout'] ? ' localform-layout-' . $layout : '';

		// Whatever the form was given for a theme's own stylesheet to hang
		// off. Already reduced to space-separated HTML classes on save.
		$custom_class  = ! empty( $style_settings['css_class'] ) ? ' ' . $style_settings['css_class'] : '';

		ob_start();
		?>
		<div class="localform-wrapper <?php echo esc_attr( $theme_class . $size_class . $layout_class . $custom_class ); ?>" id="localform-<?php echo esc_attr( $form->id ); ?>">
			<?php
			$_logo  = ! empty( $style_settings['show_logo'] ) ? self::logo_html( $style_settings ) : '';
			$_cover = self::cover_html( $style_settings );
			?>
			<?php if ( '' !== $_logo ) : ?>
				<div class="localform-logo">
					<?php echo $_logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by logo_html(), which escapes its own parts. ?>
				</div>
			<?php endif; ?>
			<?php
			$_event_meta = ( $form->show_event_card ?? 1 ) ? self::event_meta_items( $form ) : [];

			$accepting  = Form::is_accepting( $form );
			$_reason    = $accepting['reason'] ?? null;
			$_no_access = in_array( $_reason, [ 'login_required', 'role_required' ], true );
			// Only somebody who is actually signed out is offered the sign-in
			// link. For the wrong role - or for an add-on raising
			// login_required at somebody already signed in - it would only send
			// them round a loop they are at the end of. What the form is about
			// stays hidden from them either way: they may not see it.
			$_show_login_button = $_no_access && ! is_user_logged_in();
			// The cover is content too - a picture of the venue, the line-up,
			// the room - so a form somebody may not see keeps it back along
			// with the description and the event facts, and shows its title
			// and the gate alone.
			$_notice_cover = $_no_access ? '' : $_cover;
			if ( empty( $accepting['open'] ) ) :
				?>
				<div class="localform-closed-notice<?php echo $_no_access ? ' localform-login-notice' : ''; ?><?php echo '' !== $_notice_cover ? ' localform-has-cover' : ''; ?>" role="status">
					<?php
					/*
					 * The cover comes with the form wherever the form goes -
					 * a page saying registration has closed is still this
					 * form's page, and losing its banner would read as the
					 * wrong page rather than a closed one.
					 */
					echo $_notice_cover; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by cover_html(), which escapes the URL.
					?>
					<?php if ( empty( $form->use_theme_style ) && ! empty( $form->title ) ) : ?>
						<h1 class="localform-form-title"><?php echo esc_html( $form->title ); ?></h1>
					<?php endif; ?>
					<?php
					/*
					 * A form nobody may see yet gets its title and nothing
					 * else. The description and the event card are content -
					 * dates, locations, what the form is for - and a login gate
					 * that still published all of it to anonymous visitors
					 * would be a gate on the submit button, not on the form.
					 */
					if ( ! $_no_access ) :
						?>
						<?php if ( empty( $form->use_theme_style ) && ! empty( $form->description ) ) : ?>
							<div class="localform-form-description"><?php echo wp_kses_post( wpautop( $form->description ) ); ?></div>
						<?php endif; ?>
						<?php self::render_event_meta( $_event_meta ); ?>
					<?php endif; ?>
					<div class="localform-closed-message"><?php echo wp_kses_post( wpautop( Form::closed_message( $form, $accepting['reason'] ) ) ); ?></div>
					<?php if ( $_show_login_button ) : ?>
						<p class="localform-login-action">
							<a class="localform-button" href="<?php echo esc_url( wp_login_url( self::current_url( $form ) ) ); ?>">
								<?php esc_html_e( 'Sign in', 'localform' ); ?>
							</a>
						</p>
					<?php endif; ?>
				</div>
				<?php
				$_footer_text = Settings::get_footer_text();
				if ( $_footer_text && ( ! array_key_exists( 'show_footer', $style_settings ) || ! empty( $style_settings['show_footer'] ) ) ) :
				?>
				<footer class="localform-footer"><?php echo wp_kses_post( $_footer_text ); ?></footer>
				<?php endif; ?>
				<?php echo wp_kses_post( Promotion::credit_html() ); ?>
			</div>
			<?php
				return ob_get_clean();
			endif;
			?>

			<?php
			/*
			 * Being quietly let through is worse than being kept out: someone
			 * who manages forms would otherwise look at a members-only form,
			 * see it working, and have no way to tell that everybody else is
			 * being turned away. Said plainly, and only to them - it is inside
			 * the access_bypassed() branch, so no visitor ever sees it.
			 */
			if ( Form::access_bypassed( $form ) ) :
				?>
				<div class="localform-preview-notice" role="status">
					<?php
					if ( 'members' === Form::access_mode( $form ) ) {
						esc_html_e( 'Only signed-in visitors can fill this form in. You can see it because you manage forms.', 'localform' );
					} else {
						$_role_names = Form::access_role_names( $form );
						printf(
							/* translators: %s: comma-separated list of role names, e.g. "Editor, Subscriber". */
							esc_html__( 'Only these roles can fill this form in: %s. You can see it because you manage forms.', 'localform' ),
							esc_html( $_role_names ? implode( ', ', $_role_names ) : __( 'none yet', 'localform' ) )
						);
					}
					?>
				</div>
			<?php endif; ?>

			<?php
			/**
			 * Fires above a form that is being rendered for filling in.
			 *
			 * Inside the form's own wrapper, so anything echoed here is
			 * styled by the form's colors and typography, and above the
			 * title - the place for a notice about this form, addressed to
			 * the person about to fill it in.
			 *
			 * Only on the open path: a form nobody may submit right now has
			 * already returned above, with its closed message. Echo escaped
			 * markup; nothing here is filtered.
			 *
			 * @since 2.7.0
			 *
			 * @param object $form The form record.
			 */
			do_action( 'localform_before_form', $form );
			?>

			<form class="localform-form<?php echo '' !== $_cover ? ' localform-has-cover' : ''; ?>" method="post" action="" novalidate data-form-id="<?php echo esc_attr( $form->id ); ?>" data-bot-token="<?php echo Security::is_bot_token_enabled( (int) $form->id ) ? '1' : '0'; ?>">
				<?php echo $_cover; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by cover_html(), which escapes the URL. ?>
				<?php if ( empty( $form->use_theme_style ) && ( ! empty( $form->title ) || ! empty( $form->description ) ) ) : ?>
					<header class="localform-form-header">
						<?php if ( ! empty( $form->title ) ) : ?>
							<h1 class="localform-form-title"><?php echo esc_html( $form->title ); ?></h1>
						<?php endif; ?>
						<?php if ( ! empty( $form->description ) ) : ?>
							<div class="localform-form-description"><?php echo wp_kses_post( wpautop( $form->description ) ); ?></div>
						<?php endif; ?>
					</header>
				<?php endif; ?>
				<div class="localform-form-inner">
					<?php wp_nonce_field( 'localform_submit', 'localform_nonce' ); ?>
					<?php echo Security::render_honeypot( (int) $form->id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php self::render_event_meta( $_event_meta ); ?>
					<?php
					$_steps      = self::group_steps( $form->fields );
					$_step_count = count( $_steps );
					$_is_multi   = $_step_count > 1;
					?>
					<?php if ( $_is_multi ) : ?>
						<div class="localform-progress" aria-hidden="true">
							<div class="localform-progress-bar"></div>
						</div>
						<p class="localform-step-counter" aria-live="polite">
							<?php
							printf(
								/* translators: 1: current step number (wrapped in span), 2: total number of steps */
								wp_kses( __( 'Step <span class="localform-step-current">1</span> of <span class="localform-step-total">%s</span>', 'localform' ), [ 'span' => [ 'class' => [] ] ] ),
								(int) $_step_count
							);
							?>
						</p>
						<?php foreach ( $_steps as $_step_idx => $_step ) :
							$_step_num   = $_step_idx + 1;
							$_step_first = 0 === $_step_idx;
							$_step_last  = $_step_idx === $_step_count - 1;
						?>
							<div class="localform-step<?php echo $_step_first ? ' is-active' : ''; ?>" data-step="<?php echo esc_attr( (string) $_step_num ); ?>"<?php echo $_step_first ? '' : ' hidden'; ?>>
								<?php if ( null !== $_step['section'] ) : ?>
									<div class="localform-step-header">
										<?php if ( ! empty( $_step['section']['label'] ) ) : ?>
											<h2 class="localform-section-title"><?php echo esc_html( $_step['section']['label'] ); ?></h2>
										<?php endif; ?>
										<?php if ( ! empty( $_step['section']['content'] ) ) : ?>
											<div class="localform-section-description"><?php echo wp_kses_post( wpautop( $_step['section']['content'] ) ); ?></div>
										<?php endif; ?>
									</div>
								<?php endif; ?>
								<div class="localform-fields">
									<?php foreach ( $_step['fields'] as $_step_field ) : ?>
										<?php self::render_field( $_step_field, $form ); ?>
									<?php endforeach; ?>
								</div>
								<div class="localform-step-nav">
									<?php if ( ! $_step_first ) : ?>
										<button type="button" class="localform-btn-back"><?php esc_html_e( 'Back', 'localform' ); ?></button>
									<?php endif; ?>
									<?php if ( ! $_step_last ) : ?>
										<button type="button" class="localform-btn-next"><?php esc_html_e( 'Next', 'localform' ); ?></button>
									<?php else : ?>
										<button type="submit" class="localform-submit" data-label="<?php echo esc_attr( Form::submit_label( $form ) ); ?>"><?php echo esc_html( Form::submit_label( $form ) ); ?></button>
									<?php endif; ?>
								</div>
							</div>
						<?php endforeach; ?>
					<?php else : ?>
						<div class="localform-fields">
							<?php foreach ( $form->fields as $field ) : ?>
								<?php self::render_field( $field, $form ); ?>
							<?php endforeach; ?>
						</div>
						<div class="localform-actions">
							<button type="submit" class="localform-submit" data-label="<?php echo esc_attr( Form::submit_label( $form ) ); ?>">
								<?php echo esc_html( Form::submit_label( $form ) ); ?>
							</button>
						</div>
					<?php endif; ?>
					<?php
					/*
					 * Where a challenge goes when the form asks for one. Filled
					 * in here on a form that challenges every submission, and
					 * left empty otherwise for public.js to fill in if a
					 * submission comes back needing one.
					 */
					?>
					<div class="localform-captcha-slot"><?php echo Captcha::render( (int) $form->id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_attr()'d parts in Captcha::render(). ?></div>
					<div class="localform-messages" role="status" aria-live="polite" tabindex="-1"></div>
				</div>
			</form>
			<?php
			$_footer_text = Settings::get_footer_text();
			if ( $_footer_text && ( ! array_key_exists( 'show_footer', $style_settings ) || ! empty( $style_settings['show_footer'] ) ) ) :
			?>
			<footer class="localform-footer"><?php echo wp_kses_post( $_footer_text ); ?></footer>
			<?php endif; ?>
			<?php echo wp_kses_post( Promotion::credit_html() ); ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * The logo above the form.
	 *
	 * A form can carry a logo of its own, which is the point: a registration
	 * page for one festival, one club night or one client is not always the
	 * site it happens to be hosted on. Nothing chosen means the site's own
	 * logo, so a site that has set one keeps it on every form without ever
	 * opening this setting.
	 *
	 * Returns '' when there is no logo to show at all - that is what tells the
	 * caller to leave out the wrapper rather than print an empty band above
	 * the form.
	 *
	 * @param array $style_settings The form's style settings.
	 */
	public static function logo_html( array $style_settings ): string {
		$logo = esc_url_raw( (string) ( $style_settings['logo_image'] ?? '' ) );

		if ( '' !== $logo ) {
			// Named after the site rather than left blank: it stands in for
			// the site logo, which core also gives the site name.
			return sprintf(
				'<img src="%1$s" alt="%2$s">',
				esc_url( $logo ),
				esc_attr( get_bloginfo( 'name' ) )
			);
		}

		return has_custom_logo() ? get_custom_logo() : '';
	}

	/**
	 * The same logo as a bare URL, for the builder canvas - which draws a
	 * plain `<img>` rather than core's linked, srcset-carrying markup, and
	 * has to be able to swap the picture the moment one is chosen.
	 *
	 * '' when this form has no logo of its own and the site has none either.
	 *
	 * @param array $style_settings The form's style settings.
	 */
	public static function logo_url( array $style_settings ): string {
		$logo = esc_url_raw( (string) ( $style_settings['logo_image'] ?? '' ) );

		if ( '' !== $logo ) {
			return $logo;
		}

		$attachment = (int) get_theme_mod( 'custom_logo' );
		$source     = $attachment ? wp_get_attachment_image_src( $attachment, 'full' ) : false;

		return $source ? (string) $source[0] : '';
	}

	/**
	 * The cover photo across the top of the form card, or '' for a form
	 * without one.
	 *
	 * Decorative, so its alt text is empty: whatever the picture says, the
	 * form says again in its title and its questions, and a screen reader
	 * announcing the file name of a banner only delays the first question.
	 *
	 * @param array $style_settings The form's style settings.
	 */
	private static function cover_html( array $style_settings ): string {
		$cover = esc_url_raw( (string) ( $style_settings['cover_image'] ?? '' ) );

		if ( '' === $cover ) {
			return '';
		}

		return '<div class="localform-cover"><img src="' . esc_url( $cover ) . '" alt=""></div>';
	}

	/**
	 * The event facts, as the band under the form title shows them: one entry
	 * per fact, keyed so an add-on can extend a single one instead of appending
	 * a row of its own.
	 *
	 * Values are HTML fragments - core escapes everything it puts in one, and so
	 * must a filter callback (the fragments are run through `wp_kses()` on
	 * output, which strips markup but not text).
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, string>
	 */
	private static function event_meta_items( object $form ): array {
		$items = [];

		$when = Form::event_when_parts( $form );

		if ( '' !== $when['date'] ) {
			$items['date'] = '<strong>' . esc_html( $when['date'] ) . '</strong>';

			if ( '' !== $when['rest'] ) {
				$items['date'] .= ' ' . esc_html( $when['rest'] );
			}
		}

		if ( ! empty( $form->event_location ) ) {
			$items['location'] = '<strong>' . esc_html( $form->event_location ) . '</strong>';
		}

		if ( ! empty( $form->event_organizer ) ) {
			$items['organizer'] = esc_html( $form->event_organizer );
		}

		if ( isset( $form->payment_price ) && $form->payment_price !== '' ) {
			$items['price'] = self::event_meta_price( '', Form::format_price( (float) $form->payment_price ) );
		}

		if ( Form::shows_places_left( $form ) ) {
			$left = (int) Form::places_left( $form );

			$items['places'] = esc_html(
				sprintf(
					/* translators: %d: how many registrations the form can still take. */
					_n( '%d place left', '%d places left', $left, 'localform' ),
					$left
				)
			);
		}

		/**
		 * Filters the event facts shown above the form's first question.
		 *
		 * Keys carry meaning: extend `date`, `price` or `places` to say more
		 * about a fact core already prints (e.g. an add-on's extra dates or
		 * per-audience rates), or add a key of your own for a new one. Order
		 * is the array's order. Return an empty value for a key to drop that
		 * fact.
		 *
		 * @since 1.8.0
		 *
		 * @param array<string, string> $items Escaped HTML fragments, keyed by fact.
		 * @param object                $form  The form record.
		 */
		$items = (array) apply_filters( 'localform_event_meta_items', $items, $form );

		return array_filter( array_map( 'strval', $items ) );
	}

	/**
	 * One amount in the event facts band, optionally labelled with who it is
	 * for. Public so an add-on's rates read exactly like core's own price.
	 *
	 * @since 1.8.0
	 *
	 * @param string $label   Who the rate is for, '' for core's unlabelled price.
	 * @param string $amount  Formatted amount.
	 * @param string $details What the amount covers, printed after it. Optional.
	 */
	public static function event_meta_price( string $label, string $amount, string $details = '' ): string {
		return '<span class="localform-event-meta-price">'
			. ( '' !== $label ? esc_html( $label ) . ' ' : '' )
			. '<strong>' . esc_html( $amount ) . '</strong>'
			. ( '' !== $details ? ' - ' . esc_html( $details ) : '' )
			. '</span>';
	}

	/**
	 * Print the event facts band. Sits inside the form card, between the title
	 * and the first question, so the eye moves title → facts → question.
	 *
	 * @param array<string, string> $items Fragments from event_meta_items().
	 */
	private static function render_event_meta( array $items ): void {
		if ( empty( $items ) ) {
			return;
		}

		$allowed = [
			'strong' => [],
			'span'   => [ 'class' => [] ],
		];

		echo '<div class="localform-event-meta">';
		foreach ( $items as $item ) {
			// Each fragment is escaped by whoever built it; wp_kses keeps a
			// filtered one to the band's own inline markup.
			echo '<span class="localform-event-meta-item">' . wp_kses( $item, $allowed ) . '</span>';
		}
		echo '</div>';
	}

	/**
	 * The choices a dropdown, checkbox or radio field offers, as the front end
	 * draws them.
	 *
	 * A field's own options are a plain list of strings that are at once the
	 * words shown and the value stored. This turns them into the shape a
	 * renderer actually needs - a value, a label, and whether the choice can
	 * still be picked - so an add-on can say "that one has gone" without
	 * taking over the whole field's markup, and without changing the value a
	 * submission stores under it.
	 *
	 * @param array       $field Sanitized field definition.
	 * @param object|null $form  The form being rendered, when the caller knows it.
	 * @return array<int, array{value: string, label: string, disabled: bool}>
	 */
	private static function field_choices( array $field, ?object $form = null ): array {
		$options = array_map( 'strval', (array) ( $field['options'] ?? [] ) );
		$choices = [];

		foreach ( $options as $option ) {
			$choices[] = [
				'value'    => $option,
				'label'    => $option,
				'disabled' => false,
			];
		}

		/**
		 * Filters the choices a dropdown, checkbox or radio field offers.
		 *
		 * Each choice is ['value' => string, 'label' => string, 'disabled' =>
		 * bool]: the value is what a submission stores, the label is what the
		 * visitor reads, and a disabled choice is drawn but cannot be picked.
		 * Relabel, reorder, drop or disable them - used by add-ons for a
		 * choice that has run out, like an event date with no places left.
		 *
		 * A callback can only ever narrow what is offered: a returned value
		 * that is not one of the field's own options is dropped, because
		 * validation would refuse it the moment somebody picked it. Disabling
		 * is a hint to the browser and nothing more - whatever a choice looks
		 * like here, the server has to check it again on submit.
		 *
		 * @since 2.7.0
		 *
		 * @param array       $choices ['value' => string, 'label' => string, 'disabled' => bool] per choice.
		 * @param array       $field   Sanitized field definition.
		 * @param object|null $form    The form being rendered, or null when the caller did not say.
		 */
		$filtered = (array) apply_filters( 'localform_field_choices', $choices, $field, $form );

		$clean = [];
		foreach ( $filtered as $choice ) {
			if ( ! is_array( $choice ) || ! isset( $choice['value'] ) ) {
				continue;
			}

			$value = (string) $choice['value'];

			if ( ! in_array( $value, $options, true ) ) {
				continue;
			}

			$clean[] = [
				'value'    => $value,
				'label'    => isset( $choice['label'] ) ? (string) $choice['label'] : $value,
				'disabled' => ! empty( $choice['disabled'] ),
			];
		}

		return $clean;
	}

	public static function render_field( array $field, ?object $form = null ): void {
		/**
		 * Short-circuits rendering of a single form field.
		 *
		 * Return the full field HTML (a non-null string) to replace the
		 * built-in markup - used by add-ons to render their own field types.
		 * The returned markup is passed through wp_kses() with
		 * Security::allowed_field_html() before output, so stick to the form
		 * controls/attributes core's own fields use (input, select, option,
		 * textarea, label, span, div). Return null (default) to keep core
		 * rendering; unknown types fall back to a plain text input.
		 *
		 * @since 0.6.0
		 *
		 * @param string|null $html  Field HTML, or null to use core rendering.
		 * @param array       $field Sanitized field definition.
		 * @param object|null $form  The form being rendered, or null when the
		 *                           caller did not say. Since 2.7.0.
		 */
		$html = apply_filters( 'localform_render_field', null, $field, $form );
		if ( null !== $html ) {
			echo wp_kses( $html, Security::allowed_field_html() );
			return;
		}

		if ( 'text_block' === $field['type'] ) {
			self::render_text_block( $field );
			return;
		}

		if ( 'image_block' === $field['type'] ) {
			self::render_image_block( $field );
			return;
		}

		if ( 'section' === $field['type'] ) {
			self::render_section( $field );
			return;
		}

		// A grid question with nothing to answer - no statements, or a choice
		// grid whose columns were all deleted - draws nothing from its own
		// renderer, and what was left behind was a heading with a blank under
		// it: a question that looks broken rather than one that is not
		// finished. It is left off the form entirely, and the builder says so
		// on the card rather than leaving it to be found out here. A constant
		// sum has no columns by design, so only its statements are checked.
		if ( Matrix::is_matrix( (string) $field['type'] ) ) {
			$has_columns = Matrix::ALLOCATION === $field['type'] || Matrix::columns( $field );

			if ( ! Matrix::rows( $field ) || ! $has_columns ) {
				return;
			}
		}

		$id          = 'localform-field-' . esc_attr( $field['name'] );
		$error_id    = $id . '-error';
		$label_id    = $id . '-label';
		$name        = 'localform[' . esc_attr( $field['name'] ) . ']';
		$label       = esc_html( $field['label'] );
		$placeholder = ! empty( $field['placeholder'] ) ? esc_attr( $field['placeholder'] ) : '';
		$required    = ! empty( $field['required'] ) ? 'required' : '';
		$aria_req    = ! empty( $field['required'] ) ? 'aria-required="true"' : '';
		// Every control points at its own error span, which renders empty and
		// is filled in by public.js. Wiring the association up front, rather
		// than when an error arrives, means it is already in the accessibility
		// tree - a describedby added mid-flight is not reliably picked up.
		$described  = sprintf( 'aria-describedby="%s"', $error_id );
		// The same cap the server enforces, so somebody typing a long answer
		// runs out of room rather than being told off after submitting.
		$max_length = in_array( $field['type'], [ 'text', 'textarea', 'email', 'phone' ], true )
			? Security::field_max_length( $field )
			: 0;
		$length_attr = $max_length > 0 ? sprintf( 'maxlength="%d"', $max_length ) : '';
		$attrs      = sprintf( 'id="%s" name="%s" placeholder="%s" %s %s %s %s', $id, $name, $placeholder, $required, $aria_req, $described, $length_attr );
		$value      = self::get_initial_value( $field );
		$value_attr = ( is_string( $value ) && '' !== $value ) ? sprintf( 'value="%s"', esc_attr( $value ) ) : '';

		// Field types whose control is a set of inputs rather than one. Their
		// visible label cannot use `for`: there is no single element to point
		// at, and the id these used to aim at belongs to nothing at all, so
		// the label named nothing. They render it as a span and the group
		// carries the name through aria-labelledby instead.
		$is_group = in_array( $field['type'], [ 'checkbox', 'radio', 'rating', 'date_range', 'likert', 'grid', 'checkbox_grid', 'ranking', 'allocation' ], true );

		printf(
			'<div class="localform-field localform-field--%s" data-field-name="%s"%s>',
			esc_attr( $field['type'] ),
			esc_attr( $field['name'] ),
			! empty( $field['required'] ) ? ' data-required="true"' : ''
		);

		$required_mark = ! empty( $field['required'] ) ? ' <span class="required" aria-hidden="true">*</span>' : '';

		// A consent tick box is labelled by the statement wrapping it, so the
		// field's own label must not also claim it - two labels on one control
		// concatenate into a doubled accessible name.
		if ( $is_group || 'consent' === $field['type'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $label_id and $label are esc_attr()/esc_html()'d above.
			printf( '<span class="localform-field-label" id="%s">%s%s</span>', $label_id, $label, $required_mark );
		} else {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $id and $label are esc_attr()/esc_html()'d above.
			printf( '<label for="%s">%s%s</label>', $id, $label, $required_mark );
		}

		echo '<div class="localform-input-wrapper">';

		// `rating`, `date_range` and `likert` already wrap their inputs in an
		// element of their own, and get the group semantics added to it below
		// rather than a second nested wrapper.
		if ( 'checkbox' === $field['type'] || 'radio' === $field['type'] ) {
			printf(
				'<div class="localform-options" role="%s" aria-labelledby="%s" aria-describedby="%s"%s>',
				'radio' === $field['type'] ? 'radiogroup' : 'group',
				esc_attr( $label_id ),
				esc_attr( $error_id ),
				// aria-required is supported on radiogroup but not on a plain
				// group; a required checkbox set says so through its label mark.
				( 'radio' === $field['type'] && ! empty( $field['required'] ) ) ? ' aria-required="true"' : ''
			);
		}

		switch ( $field['type'] ) {
			case 'textarea':
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs is built from esc_attr()'d parts above.
				printf( '<textarea class="localform-input" %s rows="5">%s</textarea>', $attrs, esc_textarea( is_string( $value ) ? $value : '' ) );
				break;

			case 'dropdown':
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs is built from esc_attr()'d parts above.
				printf( '<select class="localform-input" %s>', $attrs );
				printf( '<option value="">%s</option>', esc_html__( 'Select an option', 'localform' ) );
				foreach ( self::field_choices( $field, $form ) as $choice ) {
					printf(
						'<option value="%s"%s%s>%s</option>',
						esc_attr( $choice['value'] ),
						( is_string( $value ) && $choice['value'] === $value ) ? ' selected' : '',
						$choice['disabled'] ? ' disabled' : '',
						esc_html( $choice['label'] )
					);
				}
				echo '</select>';
				break;

			case 'checkbox':
				$selected_options = is_array( $value ) ? $value : [];
				$index            = 0;
				foreach ( self::field_choices( $field, $form ) as $choice ) {
					$option_id = $id . '-' . $index;
					printf(
						'<label class="localform-checkbox-label%s"><input type="checkbox" name="%s[]" value="%s" id="%s"%s%s> %s</label>',
						$choice['disabled'] ? ' localform-choice-unavailable' : '',
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $name is esc_attr()'d above.
						$name,
						esc_attr( $choice['value'] ),
						esc_attr( $option_id ),
						in_array( $choice['value'], $selected_options, true ) ? ' checked' : '',
						$choice['disabled'] ? ' disabled' : '',
						esc_html( $choice['label'] )
					);
					++$index;
				}
				break;

			case 'consent':
				// One tick box whose wording is the consent statement itself,
				// so what the visitor agreed to is recorded in the form, not
				// only in the site's privacy policy.
				$statement = '' !== trim( (string) ( $field['content'] ?? '' ) )
					? $field['content']
					: __( 'I agree.', 'localform' );
				printf(
					'<label class="localform-checkbox-label localform-consent-label"><input type="checkbox" name="%s" value="yes" id="%s" aria-describedby="%s" %s%s> <span class="localform-consent-text">%s</span></label>',
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $name and $id are esc_attr()'d above.
					$name,
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see above.
					$id,
					esc_attr( $error_id ),
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $required is a hardcoded 'required' string or empty.
					$required,
					( is_string( $value ) && 'yes' === $value ) ? ' checked' : '',
					wp_kses_post( $statement )
				);
				break;

			case 'radio':
				$index = 0;
				foreach ( self::field_choices( $field, $form ) as $choice ) {
					$option_id = $id . '-' . $index;
					printf(
						'<label class="localform-checkbox-label localform-radio-label%s"><input type="radio" name="%s" value="%s" id="%s" %s%s%s> %s</label>',
						$choice['disabled'] ? ' localform-choice-unavailable' : '',
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $name is esc_attr()'d above.
						$name,
						esc_attr( $choice['value'] ),
						esc_attr( $option_id ),
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $required is a hardcoded 'required' string or empty.
						$required,
						( is_string( $value ) && $choice['value'] === $value ) ? ' checked' : '',
						$choice['disabled'] ? ' disabled' : '',
						esc_html( $choice['label'] )
					);
					++$index;
				}
				break;

			case 'date':
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs and $value_attr are built from esc_attr()'d parts above.
				printf( '<input type="date" class="localform-input" %s %s>', $attrs, $value_attr );
				break;

			case 'number':
				$range_attrs = '';
				if ( isset( $field['min_value'] ) ) {
					$range_attrs .= sprintf( ' min="%s"', esc_attr( (string) $field['min_value'] ) );
				}
				if ( isset( $field['max_value'] ) ) {
					$range_attrs .= sprintf( ' max="%s"', esc_attr( (string) $field['max_value'] ) );
				}
				// Without a step the browser would only accept whole numbers, so
				// an unstepped question says "any" rather than leaving it out.
				$range_attrs .= sprintf( ' step="%s"', isset( $field['number_step'] ) ? esc_attr( (string) $field['number_step'] ) : 'any' );
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs, $range_attrs and $value_attr are built from esc_attr()'d parts above.
				printf( '<input type="number" class="localform-input" %s%s %s>', $attrs, $range_attrs, $value_attr );
				break;

			case 'email':
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs and $value_attr are built from esc_attr()'d parts above.
				printf( '<input type="email" class="localform-input" %s %s>', $attrs, $value_attr );
				break;

			case 'phone':
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs and $value_attr are built from esc_attr()'d parts above.
				printf( '<input type="tel" class="localform-input" %s %s>', $attrs, $value_attr );
				break;

			case 'rating':
				$rating_min   = isset( $field['rating_min'] ) ? (int) $field['rating_min'] : 1;
				$rating_max   = isset( $field['rating_max'] ) ? (int) $field['rating_max'] : 5;
				$rating_style = $field['rating_style'] ?? 'numbers';
				printf(
					'<div class="localform-rating localform-rating--%s" role="radiogroup" aria-labelledby="%s" aria-describedby="%s"%s>',
					esc_attr( $rating_style ),
					esc_attr( $label_id ),
					esc_attr( $error_id ),
					! empty( $field['required'] ) ? ' aria-required="true"' : ''
				);
				for ( $i = $rating_min; $i <= $rating_max; $i++ ) {
					$option_id = $id . '-' . $i;
					$glyph     = 'stars' === $rating_style ? str_repeat( '★', $i - $rating_min + 1 ) : (string) $i;
					printf(
						'<label class="localform-checkbox-label localform-rating-option"><input type="radio" name="%s" value="%s" id="%s" %s%s><span class="localform-rating-value">%s</span></label>',
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $name is esc_attr()'d above.
						$name,
						esc_attr( (string) $i ),
						esc_attr( $option_id ),
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $required is a hardcoded 'required' string or empty.
						$required,
						( is_string( $value ) && (string) $i === $value ) ? ' checked' : '',
						esc_html( $glyph )
					);
				}
				echo '</div>';

				// An NPS scale is meaningless without its ends written out:
				// "nought to ten" says nothing about which end is the good one.
				if ( 'nps' === $rating_style ) {
					printf(
						'<div class="localform-rating-ends" aria-hidden="true"><span>%s</span><span>%s</span></div>',
						esc_html__( 'Not at all likely', 'localform' ),
						esc_html__( 'Extremely likely', 'localform' )
					);
				}
				break;

			case 'likert':
			case 'grid':
			case 'checkbox_grid':
			case 'ranking':
				self::render_matrix( $field, $id, $label_id, $error_id, $name, $value );
				break;

			case 'allocation':
				self::render_allocation( $field, $id, $label_id, $error_id, $name, $value );
				break;

			case 'slider':
				$slider_min  = isset( $field['min_value'] ) ? (float) $field['min_value'] : 0.0;
				$slider_max  = isset( $field['max_value'] ) ? (float) $field['max_value'] : 100.0;
				$slider_step = ! empty( $field['slider_step'] ) ? (float) $field['slider_step'] : 1.0;
				$start       = ( is_scalar( $value ) && '' !== (string) $value )
					? (float) $value
					: $slider_min + ( ( $slider_max - $slider_min ) / 2 );

				echo '<div class="localform-slider">';
				printf(
					'<input type="range" class="localform-slider-input" %s min="%s" max="%s" step="%s" value="%s">',
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs is built from esc_attr()'d parts above.
					$attrs,
					esc_attr( (string) $slider_min ),
					esc_attr( (string) $slider_max ),
					esc_attr( (string) $slider_step ),
					esc_attr( (string) $start )
				);
				// The value a range input is on is otherwise invisible. The
				// output is aria-hidden because the input already announces
				// its own value; a screen reader would read the number twice.
				printf(
					'<output class="localform-slider-value" for="%s" aria-hidden="true">%s</output>',
					esc_attr( $id ),
					esc_html( (string) ( 0 + $start ) )
				);
				echo '</div>';

				$slider_ends = [ (string) ( $field['slider_min_label'] ?? '' ), (string) ( $field['slider_max_label'] ?? '' ) ];
				if ( '' !== trim( $slider_ends[0] ) || '' !== trim( $slider_ends[1] ) ) {
					printf(
						'<div class="localform-rating-ends" aria-hidden="true"><span>%s</span><span>%s</span></div>',
						esc_html( $slider_ends[0] ),
						esc_html( $slider_ends[1] )
					);
				}
				break;

			case 'date_range':
				$range_value = is_array( $value ) ? $value : [];
				// The two inputs need names of their own: "Arrival" alone tells
				// a screen-reader user nothing about which end of the range
				// they are in, and the visible "to" separator is not attached
				// to either control.
				printf(
					'<div class="localform-date-range" role="group" aria-labelledby="%7$s" aria-describedby="%8$s"><input type="date" class="localform-input" id="%1$s-start" name="%2$s[start]" value="%5$s" aria-label="%9$s"%3$s><span class="localform-date-range-sep">%4$s</span><input type="date" class="localform-input" id="%1$s-end" name="%2$s[end]" value="%6$s" aria-label="%10$s"%3$s></div>',
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $id is esc_attr()'d above.
					$id,
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $name is esc_attr()'d above.
					$name,
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $required is a hardcoded 'required' string or empty.
					! empty( $field['date_range_both_required'] ) ? ' ' . $required : '',
					esc_html__( 'to', 'localform' ),
					esc_attr( (string) ( $range_value['start'] ?? '' ) ),
					esc_attr( (string) ( $range_value['end'] ?? '' ) ),
					esc_attr( $label_id ),
					esc_attr( $error_id ),
					/* translators: %s: the field's label. */
					esc_attr( sprintf( __( '%s: start date', 'localform' ), $field['label'] ) ),
					/* translators: %s: the field's label. */
					esc_attr( sprintf( __( '%s: end date', 'localform' ), $field['label'] ) )
				);
				break;

			case 'text':
			default:
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs and $value_attr are built from esc_attr()'d parts above.
				printf( '<input type="text" class="localform-input" %s %s>', $attrs, $value_attr );
				break;
		}

		if ( 'checkbox' === $field['type'] || 'radio' === $field['type'] ) {
			echo '</div>';
		}

		printf( '<span class="localform-field-error" role="alert" id="%s"></span>', esc_attr( $error_id ) );
		echo '</div></div>';
	}

	/**
	 * Resolves the value a field should be pre-populated with on render.
	 * Core never prefills (always ''); an add-on can hook the filter below
	 * to fill fields from e.g. a URL query parameter.
	 *
	 * @return string|array Empty string / a string for single-value fields,
	 *                       an array of selected options for checkboxes, or
	 *                       ['start' => ..., 'end' => ...] for date ranges.
	 */
	private static function get_initial_value( array $field ) {
		/**
		 * Filters the initial value used to prefill a field when the form
		 * renders.
		 *
		 * @since 1.1.0
		 *
		 * @param string|array $value Initial value. Empty string by default.
		 * @param array        $field Sanitized field definition.
		 */
		return apply_filters( 'localform_field_initial_value', '', $field );
	}

	/**
	 * A matrix question: the answers across the top, the statements down the
	 * side.
	 *
	 * Drawn as a real table, because that is what it is, and because the table
	 * is what makes it readable to a screen reader: every control takes its name
	 * from its own row header *and* its own column header
	 * (`aria-labelledby="<statement> <answer>"`), so it is announced as "The
	 * staff were helpful, Agree" rather than as an unlabelled option in a row
	 * of five. Grouping roles are deliberately not used - a `role` on a `<tr>`
	 * or `<td>` takes that element out of the table structure, which is the
	 * one thing holding the grid together.
	 *
	 * On a narrow screen the header row is hidden and each cell shows its own
	 * answer label instead (`aria-hidden`, since the accessible name still
	 * comes from the header the CSS hid - a node referenced by
	 * `aria-labelledby` is still read even when it is display:none).
	 *
	 * @param array  $field    Sanitized field definition.
	 * @param string $id       The field's base element id, already escaped.
	 * @param string $label_id Id of the element holding the question's wording.
	 * @param string $error_id Id of the field's error message element.
	 * @param string $name     The field's input name, already escaped.
	 * @param mixed  $value    Initial value: answers keyed by statement id.
	 */
	private static function render_matrix( array $field, string $id, string $label_id, string $error_id, string $name, $value ): void {
		$rows    = Matrix::rows( $field );
		$columns = Matrix::columns( $field );

		if ( ! $rows || ! $columns ) {
			return;
		}

		$type     = (string) $field['type'];
		$multiple = Matrix::is_multiple( $type );
		$answers  = is_array( $value ) ? $value : [];

		// Required is only expressed in the browser when every statement has
		// to be answered. "Any one of them" has no HTML expression, so the
		// server settles that one - the same split a date range makes. Nor can
		// a tick box say "one of these", so a checkbox grid leaves it to the
		// server too, exactly as a required checkbox question does.
		$required = ! $multiple && ! empty( $field['required'] ) && Matrix::requires_every_row( $field );

		// Column ids are positional rather than derived from the answer, so a
		// choice whose wording contains anything awkward still gets a usable
		// id to be named by. Built into a list of their own rather than added
		// to what Matrix::columns() returns, which is a fixed shape.
		$headers = [];

		foreach ( $columns as $index => $column ) {
			$headers[] = [
				'value' => $column['value'],
				'label' => $column['label'],
				'id'    => $id . '-col-' . ( $index + 1 ),
			];
		}

		printf(
			'<table class="localform-matrix localform-matrix--%s" aria-labelledby="%s" aria-describedby="%s">',
			esc_attr( $type ),
			esc_attr( $label_id ),
			esc_attr( $error_id )
		);

		echo '<thead><tr><td class="localform-matrix-corner"></td>';
		foreach ( $headers as $column ) {
			printf(
				'<th scope="col" id="%s" class="localform-matrix-head">%s</th>',
				esc_attr( $column['id'] ),
				esc_html( $column['label'] )
			);
		}
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$row_id  = $id . '-row-' . $row['id'];
			$answer  = $answers[ $row['id'] ] ?? '';
			$current = array_map( 'strval', array_filter( is_array( $answer ) ? $answer : [ $answer ], 'is_scalar' ) );

			printf(
				'<tr><th scope="row" id="%s" class="localform-matrix-statement">%s</th>',
				esc_attr( $row_id ),
				esc_html( $row['label'] )
			);

			foreach ( $headers as $column ) {
				printf(
					'<td class="localform-matrix-cell"><label class="localform-matrix-option"><input type="%s" name="%s[%s]%s" value="%s" aria-labelledby="%s %s"%s%s><span class="localform-matrix-answer" aria-hidden="true">%s</span></label></td>',
					$multiple ? 'checkbox' : 'radio',
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $name is esc_attr()'d by the caller.
					$name,
					esc_attr( $row['id'] ),
					$multiple ? '[]' : '',
					esc_attr( $column['value'] ),
					esc_attr( $row_id ),
					esc_attr( $column['id'] ),
					$required ? ' required aria-required="true"' : '',
					in_array( (string) $column['value'], $current, true ) ? ' checked' : '',
					esc_html( $column['label'] )
				);
			}

			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * A constant-sum question: a number beside each statement, adding up to a
	 * total printed underneath.
	 *
	 * A table again, for the same reason a grid is one - each input is named
	 * by the statement in its own row header, so it is announced as "Marketing,
	 * points" rather than as one of five unlabelled boxes. The running total is
	 * a live region, so somebody who cannot see it move is still told where
	 * they are; the server checks the sum regardless.
	 *
	 * @param array  $field    Sanitized field definition.
	 * @param string $id       The field's base element id, already escaped.
	 * @param string $label_id Id of the element holding the question's wording.
	 * @param string $error_id Id of the field's error message element.
	 * @param string $name     The field's input name, already escaped.
	 * @param mixed  $value    Initial value: amounts keyed by statement id.
	 */
	private static function render_allocation( array $field, string $id, string $label_id, string $error_id, string $name, $value ): void {
		$rows = Matrix::rows( $field );

		if ( ! $rows ) {
			return;
		}

		$total   = Matrix::total( $field );
		$unit    = trim( (string) ( $field['allocation_unit'] ?? '' ) );
		$answers = is_array( $value ) ? $value : [];

		printf(
			'<table class="localform-matrix localform-allocation" data-total="%s" aria-labelledby="%s" aria-describedby="%s">',
			esc_attr( (string) $total ),
			esc_attr( $label_id ),
			esc_attr( $error_id )
		);

		echo '<tbody>';

		foreach ( $rows as $row ) {
			$row_id = $id . '-row-' . $row['id'];
			$answer = isset( $answers[ $row['id'] ] ) && is_scalar( $answers[ $row['id'] ] )
				? (string) $answers[ $row['id'] ]
				: '';

			printf(
				'<tr><th scope="row" id="%1$s" class="localform-matrix-statement">%2$s</th>'
					. '<td class="localform-allocation-cell">'
					. '<input type="number" class="localform-input localform-allocation-input" name="%3$s[%4$s]" id="%1$s-input" value="%5$s" min="0" max="%6$s" step="any" aria-labelledby="%1$s">'
					// The unit is always printed, empty or not: a span with
					// nothing in it renders as nothing, and every argument
					// being a plain escaped value beats a conditional that
					// carries markup of its own.
					. '<span class="localform-allocation-unit">%7$s</span></td></tr>',
				esc_attr( $row_id ),
				esc_html( $row['label'] ),
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $name is esc_attr()'d by the caller.
				$name,
				esc_attr( $row['id'] ),
				esc_attr( $answer ),
				esc_attr( (string) $total ),
				esc_html( $unit )
			);
		}

		echo '</tbody></table>';

		// The running total, with the changing number in a span of its own so
		// the script can update it without rewriting the sentence around it -
		// which would put the translation back together in the wrong order in
		// any language that does not read like English.
		printf(
			'<p class="localform-allocation-total" role="status">%s</p>',
			wp_kses(
				sprintf(
					/* translators: 1: how much has been allocated so far, 2: the total to reach. */
					__( '%1$s of %2$s allocated', 'localform' ),
					'<span class="localform-allocation-sum">0</span>',
					esc_html( (string) $total )
				),
				[ 'span' => [ 'class' => true ] ]
			)
		);
	}

	private static function render_text_block( array $field ): void {
		printf( '<div class="localform-field localform-field--text_block" data-field-name="%s">', esc_attr( $field['name'] ) );

		if ( ! empty( $field['label'] ) ) {
			printf( '<h3 class="localform-text-block-heading">%s</h3>', esc_html( $field['label'] ) );
		}

		if ( ! empty( $field['content'] ) ) {
			// Content is sanitized with wp_kses_post() at save time; re-applied
			// here as a defense-in-depth guard at the render sink.
			printf( '<div class="localform-text-block-content">%s</div>', wp_kses_post( wpautop( $field['content'] ) ) );
		}

		echo '</div>';
	}

	private static function group_steps( array $fields ): array {
		$steps           = [];
		$current_section = null;
		$current_fields  = [];

		foreach ( $fields as $field ) {
			if ( 'section' === $field['type'] ) {
				if ( null !== $current_section || ! empty( $current_fields ) ) {
					$steps[] = [
						'section' => $current_section,
						'fields'  => $current_fields,
					];
				}
				$current_section = $field;
				$current_fields  = [];
			} else {
				$current_fields[] = $field;
			}
		}

		$steps[] = [
			'section' => $current_section,
			'fields'  => $current_fields,
		];

		return $steps;
	}

	private static function render_section( array $field ): void {
		echo '<div class="localform-section">';

		if ( ! empty( $field['label'] ) ) {
			printf( '<h2 class="localform-section-title">%s</h2>', esc_html( $field['label'] ) );
		}

		if ( ! empty( $field['content'] ) ) {
			printf( '<div class="localform-section-description">%s</div>', wp_kses_post( wpautop( $field['content'] ) ) );
		}

		echo '</div>';
	}

	private static function render_image_block( array $field ): void {
		$image_ids = array_values( array_filter( array_map( 'absint', (array) ( $field['images'] ?? [] ) ) ) );
		if ( empty( $image_ids ) ) {
			return;
		}

		$is_gallery = count( $image_ids ) > 1;

		printf(
			'<div class="localform-field localform-field--image_block %s" data-field-name="%s">',
			$is_gallery ? 'localform-image-block--gallery' : 'localform-image-block--single',
			esc_attr( $field['name'] )
		);

		if ( ! empty( $field['label'] ) ) {
			printf( '<h3 class="localform-text-block-heading">%s</h3>', esc_html( $field['label'] ) );
		}

		echo '<div class="localform-image-block-grid">';
		foreach ( $image_ids as $image_id ) {
			$image = wp_get_attachment_image(
				$image_id,
				'large',
				false,
				[
					'class'   => 'localform-image-block-img',
					'loading' => 'lazy',
				]
			);
			if ( $image ) {
				echo $image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image() output is already escaped by core.
			}
		}
		echo '</div></div>';
	}

	public static function hide_admin_bar( bool $show ): bool {
		$form = Page::get_form_by_query();
		if ( $form && empty( $form->use_theme_style ) ) {
			return false;
		}
		return $show;
	}
}
