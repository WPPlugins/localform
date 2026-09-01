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
				'submit'        => Settings::get_submit_label(),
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
	 * @return string A CSS rule, already escaped for use in a stylesheet.
	 */
	public static function form_css( object $form, string $selector ): string {
		$style_settings = (array) ( $form->style_settings ?? [] );
		$defaults       = Settings::get_default_colors();

		$declarations = [
			'--lf-primary: ' . ( sanitize_hex_color( $style_settings['primary_color'] ?? '' ) ?: $defaults['primary_color'] ),
			'--lf-bg: ' . ( sanitize_hex_color( $style_settings['background_color'] ?? '' ) ?: $defaults['background_color'] ),
			'--lf-surface: ' . ( sanitize_hex_color( $style_settings['card_color'] ?? '' ) ?: $defaults['card_color'] ),
			'--lf-text: ' . ( sanitize_hex_color( $style_settings['text_color'] ?? '' ) ?: $defaults['text_color'] ),
			'--lf-font: ' . Fonts::stack( $style_settings['font_family'] ?? '' ),
		];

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
		Fonts::enqueue( $style_settings['font_family'] ?? '' );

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

		$allowed_sizes = [ 'sm', 'md', 'lg' ];
		$font_size     = in_array( $style_settings['font_size'] ?? '', $allowed_sizes, true ) ? $style_settings['font_size'] : 'md';
		$size_class    = $font_size !== 'md' ? ' localform-font-' . $font_size : '';

		ob_start();
		?>
		<div class="localform-wrapper <?php echo esc_attr( $theme_class . $size_class ); ?>" id="localform-<?php echo esc_attr( $form->id ); ?>">
			<?php if ( ! empty( $style_settings['show_logo'] ) && has_custom_logo() ) : ?>
				<div class="localform-logo">
					<?php echo get_custom_logo(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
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
			if ( empty( $accepting['open'] ) ) :
				?>
				<div class="localform-closed-notice<?php echo $_no_access ? ' localform-login-notice' : ''; ?>" role="status">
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

			<form class="localform-form" method="post" action="" novalidate data-form-id="<?php echo esc_attr( $form->id ); ?>" data-bot-token="<?php echo Security::is_bot_token_enabled( (int) $form->id ) ? '1' : '0'; ?>">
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
										<button type="submit" class="localform-submit"><?php echo esc_html( Settings::get_submit_label() ); ?></button>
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
							<button type="submit" class="localform-submit">
								<?php echo esc_html( Settings::get_submit_label() ); ?>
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
		$is_group = in_array( $field['type'], [ 'checkbox', 'radio', 'rating', 'date_range' ], true );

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

		// `rating` and `date_range` already wrap their inputs in an element of
		// their own, and get the group semantics added to it below rather than
		// a second nested wrapper.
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
