<?php
/**
 * The path from activating the plugin to a form that is collecting answers.
 *
 * Two moments, and nothing else: the plugin's row on the Plugins screen, and a
 * single redirect the first time the plugin is activated. Both are pointers to
 * a screen this plugin already has. Neither gates a feature, neither shows
 * twice, and neither touches a screen belonging to WordPress or to another
 * plugin beyond this plugin's own row.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Onboarding {

	/**
	 * Set by the activation hook, read once on the next admin request.
	 *
	 * A transient rather than an option, and it stores the id of whoever did
	 * the activating. An option would sit there until something consumed it,
	 * and could move a screen out from under a different administrator days
	 * later; this expires by itself and only ever fires for the person who
	 * pressed Activate.
	 */
	private const REDIRECT_KEY = 'localform_activation_redirect';

	/** How long the pending redirect stays valid, in seconds. */
	private const REDIRECT_TTL = 60;

	public static function init(): void {
		add_action( 'admin_init', [ self::class, 'maybe_redirect' ] );
		add_filter(
			'plugin_action_links_' . plugin_basename( LOCALFORM_PLUGIN_FILE ),
			[ self::class, 'plugin_action_links' ]
		);
	}

	/**
	 * Records that the next admin screen this user loads should be LocalForm's.
	 *
	 * Called from the activation hook. A user id of 0 - WP-CLI, or any other
	 * activation with nobody sitting in front of it - records nothing, and the
	 * redirect below never runs.
	 */
	public static function schedule_redirect(): void {
		$user_id = get_current_user_id();

		if ( $user_id ) {
			set_transient( self::REDIRECT_KEY, $user_id, self::REDIRECT_TTL );
		}
	}

	/**
	 * Sends the administrator who just activated the plugin to the Forms
	 * screen, once.
	 */
	public static function maybe_redirect(): void {
		$user_id = (int) get_transient( self::REDIRECT_KEY );

		if ( ! $user_id ) {
			return;
		}

		if ( $user_id !== get_current_user_id() ) {
			return;
		}

		// Deleted before any of the bail-outs below: a redirect that is not
		// taken now is not owed later. Leaving the flag set would mean the
		// next screen this user asked for got replaced by this one instead.
		delete_transient( self::REDIRECT_KEY );

		// Activating several plugins at once, or across a network, is not
		// someone sitting down to build a form - it is someone part-way
		// through setting up a site, and taking them somewhere they did not
		// ask to go would interrupt exactly that.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading WordPress's own activation arguments, no state change.
		if ( isset( $_GET['activate-multi'] ) || is_network_admin() || wp_doing_ajax() ) {
			return;
		}

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=localform' ) );
		exit;
	}

	/**
	 * "Create a form" on the plugin's own row on the Plugins screen.
	 *
	 * First in the list rather than last: the row is read left to right, and
	 * building a form comes before the add-on that extends one.
	 *
	 * @param array<int|string, string> $links The row's existing links.
	 * @return array<int|string, string>
	 */
	public static function plugin_action_links( array $links ): array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return $links;
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'admin.php?page=localform' ) ),
				esc_html__( 'Create a form', 'localform' )
			)
		);

		return $links;
	}

	/**
	 * Whether the form that was just saved is the only one on the site.
	 *
	 * Read after a save, so the form in hand is already counted: one form means
	 * this was the site's first.
	 */
	public static function is_first_form(): bool {
		return 1 === Form::count();
	}
}
