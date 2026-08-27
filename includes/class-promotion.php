<?php
/**
 * The one place in the free plugin that mentions the paid add-on.
 *
 * This file exists under tight, self-imposed rules, because the two
 * WordPress.org guidelines it sits closest to - 5 (no trialware) and 11
 * (don't hijack the dashboard) - are the ones a promotion is most likely to
 * break:
 *
 * - **It gates nothing.** No feature in the free plugin is limited, disabled,
 *   or dressed up to look limited by anything here. Nothing in this file
 *   renders inside a feature's own UI, so there are no locked placeholders and
 *   no "upgrade to unlock" controls to run into while working.
 * - **It has surfaces of its own**: one submenu page under LocalForm, one
 *   notice on LocalForm's own Forms list, one link on the plugin's row in
 *   Plugins. Never a site-wide admin notice, never a dashboard widget, never a
 *   screen belonging to WordPress or to another plugin.
 * - **The notice waits until the plugin has actually been used**, shows on one
 *   screen, and once dismissed is gone for that user permanently.
 * - **It disappears when Pro is installed**, and a site that wants none of it
 *   can switch the lot off with the `localform_show_promotions` filter.
 * - **It makes no outbound request.** The links are ordinary links to the
 *   author's site: nothing is fetched and no visit is reported.
 * - **The launch discount expires on its own.** A coupon code compiled into a
 *   plugin outlives the offer behind it: someone still running this version
 *   next year would otherwise be reading an advert for a code that stopped
 *   working months ago. `COUPON_ENDS` is the whole safeguard - past that date
 *   every surface below drops back to its evergreen copy by itself, with no
 *   update to ship and nothing to switch off. No price is quoted anywhere
 *   here, for the same reason: a number that can go stale does not belong in
 *   a file that ships to other people's sites.
 *
 * Checking whether Pro is present is not a revival of the `localform_is_pro()`
 * gate removed in 1.4.0. That one decided whether a *feature* ran; this one
 * decides whether an *advert* is shown, and the answer is only ever used to
 * hide it.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Promotion {

	/**
	 * Where the add-on is sold. The author's own site, not a checkout: the
	 * point of a link is that the reader gets to read before deciding.
	 */
	public const STORE_URL = 'https://localform.dev/#pricing';

	/** What Pro actually does, in the public documentation. */
	public const DOCS_URL = 'https://docs.localform.dev/pro/licensing';

	/** The launch discount's code, as typed at checkout. */
	public const COUPON_CODE = 'earlyaccess70off';

	/** What it takes off, as a whole percentage. */
	public const COUPON_PERCENT = 70;

	/**
	 * The last day the discount runs, as `Y-m-d`, read as UTC.
	 *
	 * The offer is bounded by a date rather than by a number of buyers on
	 * purpose: this file cannot know how many codes have been redeemed, so
	 * "the first hundred" would be a claim it has no way to keep. A date it
	 * can keep.
	 */
	public const COUPON_ENDS = '2026-10-31';

	/** Per-user flag: this user has said no. */
	public const DISMISSED_META = 'localform_pro_notice_dismissed';

	/** How many saved forms count as "has actually used this plugin". */
	private const FORMS_BEFORE_NOTICE = 2;

	/** The only screen the notice ever appears on. */
	private const NOTICE_SCREEN = 'toplevel_page_localform';

	public static function init(): void {
		// Registered unconditionally and decided inside each callback, so a
		// theme or add-on filtering `localform_show_promotions` after
		// plugins_loaded is still obeyed.
		add_action( 'admin_menu', [ self::class, 'register_menu' ], 20 );
		add_action( 'admin_notices', [ self::class, 'maybe_render_notice' ] );
		add_action( 'admin_post_localform_dismiss_pro_notice', [ self::class, 'dismiss_notice' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( LOCALFORM_PLUGIN_FILE ), [ self::class, 'plugin_action_links' ] );
	}

	/**
	 * Whether the paid add-on is already installed and running.
	 *
	 * The constant is defined at the top of `localform-pro.php`, so it is set
	 * for any active copy of Pro - licensed or not. An unlicensed one is
	 * Freemius' conversation to have, not this plugin's.
	 */
	public static function is_pro_active(): bool {
		return defined( 'LOCALFORM_PRO_VERSION' );
	}

	/**
	 * Whether this install should be told about Pro at all.
	 *
	 * @return bool
	 */
	public static function should_promote(): bool {
		/**
		 * Filters whether the free plugin mentions the paid add-on anywhere.
		 *
		 * Defaults to true on a plain free install, and to false as soon as Pro
		 * is active - there is nothing left to sell that reader. Return false
		 * and the Pro page, the Forms-list notice and the link on the Plugins
		 * row all disappear: for an agency handing a site to a client, or
		 * anyone who would rather not see it. Nothing else changes - every
		 * feature of this plugin is available either way.
		 *
		 * @since 2.2.0
		 *
		 * @param bool $show Whether to show promotional surfaces.
		 */
		return (bool) apply_filters( 'localform_show_promotions', ! self::is_pro_active() );
	}

	/**
	 * The moment the discount stops being advertised.
	 *
	 * End of the closing day in UTC, so the code is offered for the whole of
	 * `COUPON_ENDS` wherever the reader happens to be rather than expiring at
	 * an hour that depends on the site's timezone.
	 */
	public static function coupon_deadline(): int {
		return (int) strtotime( self::COUPON_ENDS . ' 23:59:59 UTC' );
	}

	/**
	 * Whether the launch discount is still worth mentioning.
	 *
	 * Anything that switches the promotion off switches the discount off with
	 * it - there is no way to end up advertising a price to someone who has
	 * already bought, or to a site that asked for none of this.
	 *
	 * @param int|null $now Point in time to judge against. Defaults to now;
	 *                      tests pass their own so the expiry can be checked
	 *                      without waiting for it.
	 */
	public static function coupon_is_live( ?int $now = null ): bool {
		if ( ! self::should_promote() ) {
			return false;
		}

		return ( $now ?? time() ) <= self::coupon_deadline();
	}

	/**
	 * The closing date, written the way this site writes dates.
	 *
	 * Formatted from midday rather than from the deadline itself: `date_i18n`
	 * shifts a timestamp by the site's offset, and a moment on the stroke of
	 * midnight prints as the following day for half the world.
	 */
	private static function coupon_ends_label(): string {
		return date_i18n( get_option( 'date_format' ), (int) strtotime( self::COUPON_ENDS . ' 12:00:00 UTC' ) );
	}

	/**
	 * Adds the Pro page to the LocalForm menu, last.
	 */
	public static function register_menu(): void {
		if ( ! self::should_promote() ) {
			return;
		}

		add_submenu_page(
			'localform',
			__( 'LocalForm Pro', 'localform' ),
			__( 'Pro', 'localform' ),
			'manage_options',
			'localform-pro',
			[ self::class, 'render_page' ]
		);
	}

	/**
	 * What the add-on adds, as label => one-line description.
	 *
	 * Kept factual and in step with what Pro ships. A promise here that Pro
	 * does not keep is a false claim, which is a guideline problem as well as
	 * a support one.
	 *
	 * @return array<string, string>
	 */
	private static function features(): array {
		return [
			__( 'Payments', 'localform' )                => __( 'Charge for a registration and take the money at submit, through Mollie.', 'localform' ),
			__( 'Conditional fields', 'localform' )      => __( 'Show a question only when an earlier answer calls for it.', 'localform' ),
			__( 'Build with AI', 'localform' )           => __( 'Describe a form in your own words in the admin and have it built for you, using your own AI provider. Needs WordPress 7.0.', 'localform' ),
			__( 'Multiple event dates', 'localform' )    => __( 'One form for an event that runs on several dates, and a question asking who comes when.', 'localform' ),
			__( 'Multiple event prices', 'localform' )   => __( 'Labelled rates next to the standard price - adults, students, members.', 'localform' ),
			__( 'File upload', 'localform' )             => __( 'A question that accepts a document or an image.', 'localform' ),
			__( 'Yes / No field', 'localform' )          => __( 'A single switch, for the one-question opt-ins a checkbox covers awkwardly.', 'localform' ),
			__( 'Field templates', 'localform' )         => __( 'Define a question once and insert it into any form.', 'localform' ),
			__( 'Prefill from URL', 'localform' )        => __( 'Share a link that arrives with answers already filled in.', 'localform' ),
			__( 'Global webhook fields', 'localform' )   => __( 'Key-value pairs merged into every form\'s webhook payload.', 'localform' ),
			__( 'Elementor widgets', 'localform' )       => __( 'Form and event-listing widgets for Elementor.', 'localform' ),
		];
	}

	/**
	 * Pictures of the two Pro features a sentence describes badly.
	 *
	 * Bundled with the plugin, never fetched from localform.dev. An `<img>`
	 * pointing at our own server would report every administrator who opened
	 * this page - their address, their browser, the time they did it - which
	 * is the tracking guideline 7 covers and the opposite of what this plugin
	 * promises everywhere else. A file in `assets/` shows the reader the same
	 * thing and tells us nothing about them.
	 *
	 * Deliberately short, for two reasons. Every install downloads these,
	 * including the many that never open this page, so a screenshot has to
	 * earn its kilobytes by showing something words cannot. And each one has
	 * to be a picture of a feature Pro actually has: a shot of something the
	 * free plugin already does, or of a screen that no longer looks like
	 * that, is a false claim in the same way a wrong line in `features()`
	 * would be. The AI builder is the obvious next one to add.
	 *
	 * `alt` describes the picture for someone who cannot see it; the caption
	 * names the feature for everyone. They differ on purpose - identical text
	 * in both is read out twice.
	 *
	 * @return array<string, array{caption: string, alt: string, width: int, height: int}>
	 */
	private static function screenshots(): array {
		return [
			'pro-conditional-fields.webp' => [
				'caption' => __( 'Conditional fields', 'localform' ),
				'alt'     => __( 'A question in the builder with "Only show this question when" switched on, above a rule reading: session_track equals Afternoon Session.', 'localform' ),
				'width'   => 760,
				'height'  => 480,
			],
			'pro-field-templates.webp'    => [
				'caption' => __( 'Field templates', 'localform' ),
				'alt'     => __( 'The Field Templates screen, showing a saved "How did you hear about us?" dropdown and its options.', 'localform' ),
				'width'   => 730,
				'height'  => 565,
			],
		];
	}

	/**
	 * The Pro page: a description, some pictures and two links, and nothing
	 * that pretends to be a control you cannot use.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap localform-admin-page localform-pro-page">
			<?php Admin::render_brand_strip(); ?>
			<h1><?php esc_html_e( 'LocalForm Pro', 'localform' ); ?></h1>

			<p class="localform-pro-lead">
				<?php esc_html_e( 'Everything in LocalForm is free, unlimited and stays that way - nothing on your site is waiting behind a purchase. Pro is a separate paid add-on, by the same author, for the jobs below.', 'localform' ); ?>
			</p>

			<?php if ( self::coupon_is_live() ) : ?>
				<div class="localform-settings-card localform-pro-card localform-pro-offer">
					<h3>
						<?php
						printf(
							/* translators: %d: the discount as a whole percentage, e.g. 70. */
							esc_html__( 'Launch offer: %d%% off Pro', 'localform' ),
							(int) self::COUPON_PERCENT
						);
						?>
					</h3>
					<p class="localform-pro-offer-lead">
						<?php
						printf(
							/* translators: 1: the discount as a whole percentage, e.g. 70. 2: the last date the offer runs. */
							esc_html__( '%1$d%% off every Pro plan - and off every renewal, for as long as you keep the subscription. Open until %2$s.', 'localform' ),
							(int) self::COUPON_PERCENT,
							esc_html( self::coupon_ends_label() )
						);
						?>
					</p>
					<p class="localform-pro-offer-code">
						<span><?php esc_html_e( 'Use this code at checkout:', 'localform' ); ?></span>
						<code><?php echo esc_html( self::COUPON_CODE ); ?></code>
					</p>
				</div>
			<?php endif; ?>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'What the add-on adds', 'localform' ); ?></h3>
				<ul class="localform-pro-features">
					<?php foreach ( self::features() as $label => $description ) : ?>
						<li>
							<strong><?php echo esc_html( $label ); ?></strong>
							<span><?php echo esc_html( $description ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>

				<p class="localform-pro-actions">
					<a class="button button-primary" href="<?php echo esc_url( self::STORE_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'See what Pro costs on localform.dev', 'localform' ); ?>
					</a>
					<a class="button" href="<?php echo esc_url( self::DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Read the documentation', 'localform' ); ?>
					</a>
				</p>
			</div>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'What it looks like', 'localform' ); ?></h3>
				<div class="localform-pro-shots">
					<?php foreach ( self::screenshots() as $file => $shot ) : ?>
						<figure>
							<img
								src="<?php echo esc_url( LOCALFORM_PLUGIN_URL . 'assets/admin/images/' . $file ); ?>"
								alt="<?php echo esc_attr( $shot['alt'] ); ?>"
								width="<?php echo esc_attr( (string) $shot['width'] ); ?>"
								height="<?php echo esc_attr( (string) $shot['height'] ); ?>"
								loading="lazy"
								decoding="async"
							>
							<figcaption><?php echo esc_html( $shot['caption'] ); ?></figcaption>
						</figure>
					<?php endforeach; ?>
				</div>
			</div>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'Already bought it?', 'localform' ); ?></h3>
				<p>
					<?php esc_html_e( 'Pro is not in the WordPress plugin directory - it comes to you as a zip file. Install it under Plugins → Add Plugin → Upload Plugin, activate it, and its features appear inside the screens you already use. Keep this plugin active: Pro is an add-on to it, not a replacement.', 'localform' ); ?>
				</p>
			</div>

			<p class="localform-pro-note">
				<?php esc_html_e( 'LocalForm Pro is sold by the author of this plugin. The links above open localform.dev in a new tab; the plugin itself contacts no server of ours, here or anywhere else.', 'localform' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether the Forms-list notice is due for the current user.
	 *
	 * Deliberately narrow: the right screen, an administrator, a site that has
	 * built something with the plugin already, and a user who has not said no.
	 */
	public static function notice_is_due(): bool {
		if ( ! self::should_promote() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || self::NOTICE_SCREEN !== $screen->id ) {
			return false;
		}

		if ( get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) ) {
			return false;
		}

		// Not on day one. Someone still finding their way around the builder is
		// being sold to before they know whether they want the free version.
		return Form::count() >= self::FORMS_BEFORE_NOTICE;
	}

	/**
	 * One line on the Forms list, with a way out that sticks.
	 *
	 * Not `is-dismissible`: core's × hides a notice for the page view only,
	 * and an × that brings the notice back tomorrow is worse than no ×. The
	 * link below posts the dismissal and it is remembered for good.
	 */
	public static function maybe_render_notice(): void {
		if ( ! self::notice_is_due() ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=localform_dismiss_pro_notice' ),
			'localform_dismiss_pro_notice'
		);
		?>
		<div class="notice notice-info localform-pro-notice">
			<p>
				<?php esc_html_e( 'Need conditional questions, file uploads, or a form built for you by AI? LocalForm Pro is a paid add-on that adds them. Everything you have now stays free.', 'localform' ); ?>
				<?php if ( self::coupon_is_live() ) : ?>
					<strong>
						<?php
						printf(
							/* translators: 1: the discount as a whole percentage, e.g. 70. 2: the last date the offer runs. */
							esc_html__( 'It is %1$d%% off until %2$s.', 'localform' ),
							(int) self::COUPON_PERCENT,
							esc_html( self::coupon_ends_label() )
						);
						?>
					</strong>
				<?php endif; ?>
			</p>
			<p class="localform-pro-notice-actions">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-pro' ) ); ?>"><?php esc_html_e( 'See what Pro adds', 'localform' ); ?></a>
				<a class="localform-pro-notice-dismiss" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Don\'t show this again', 'localform' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Remembers that this user does not want to be told about Pro again.
	 */
	public static function dismiss_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'localform' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( 'localform_dismiss_pro_notice' );

		update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=localform' ) );
		exit;
	}

	/**
	 * Adds "Get Pro" to the plugin's own row on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Existing action links.
	 * @return array<int|string, string>
	 */
	public static function plugin_action_links( array $links ): array {
		if ( ! self::should_promote() ) {
			return $links;
		}

		$links[] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=localform-pro' ) ),
			esc_html__( 'Get Pro', 'localform' )
		);

		return $links;
	}
}
