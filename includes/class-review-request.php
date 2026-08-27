<?php
/**
 * The one place the free plugin asks for something back.
 *
 * A review prompt is a dashboard interruption, which is the thing
 * WordPress.org guideline 11 exists to limit, so this file lives under the
 * same self-imposed rules as `class-promotion.php`:
 *
 * - **It gates nothing and rewards nothing.** No feature waits on a review,
 *   and nothing is offered in exchange for one - incentivised reviews are
 *   against the directory's review rules as well as dishonest.
 * - **It has one surface**: a notice on LocalForm's own list screens, plus a
 *   permanent, silent "Rate LocalForm" link on the plugin's row in Plugins.
 *   Never a site-wide notice, never a screen belonging to WordPress or to
 *   another plugin.
 * - **It waits until the plugin has done real work** - a site that has
 *   collected submissions has something to review. A fresh install does not.
 * - **Saying no sticks.** "Not now" is remembered for three months, "don't ask
 *   again" for good, and leaving a review stops it permanently as well. All
 *   three are per user, because the person reading the notice is the one being
 *   asked.
 * - **It makes no outbound request.** The link is an ordinary link to the
 *   plugin's page on WordPress.org: nothing is fetched, and whether anyone
 *   reviewed is never checked or reported.
 *
 * The site can switch the whole thing off under Settings -> General, or with
 * the `localform_show_review_request` filter.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Review_Request {

	/**
	 * The plugin's review form in the WordPress.org directory. The `#new-post`
	 * fragment lands the reader on the box rather than on other people's
	 * reviews.
	 */
	public const REVIEW_URL = 'https://wordpress.org/support/plugin/localform/reviews/#new-post';

	/** Per-user flag: this user is done being asked. */
	public const DISMISSED_META = 'localform_review_notice_dismissed';

	/** Per-user timestamp: do not ask again before this. */
	public const SNOOZED_META = 'localform_review_notice_snoozed_until';

	/** How long "Not now" lasts. Long enough to be an answer, not a delay. */
	private const SNOOZE_SECONDS = 90 * DAY_IN_SECONDS;

	/**
	 * How many stored submissions count as "this plugin has earned the right
	 * to ask". Someone who has collected this many answers has an opinion
	 * worth writing down; someone who installed it yesterday does not.
	 */
	private const SUBMISSIONS_BEFORE_NOTICE = 25;

	/** The only screens the notice ever appears on. */
	private const NOTICE_SCREENS = [
		'toplevel_page_localform',
		'localform_page_localform-submissions',
	];

	public static function init(): void {
		// Registered unconditionally and decided inside each callback, so a
		// theme or add-on filtering `localform_show_review_request` after
		// plugins_loaded is still obeyed.
		add_action( 'admin_notices', [ self::class, 'maybe_render_notice' ] );
		add_action( 'admin_post_localform_review_notice', [ self::class, 'handle_response' ] );
		add_filter( 'plugin_row_meta', [ self::class, 'plugin_row_meta' ], 10, 2 );
	}

	/**
	 * Whether this install asks for reviews at all.
	 */
	public static function is_enabled(): bool {
		/**
		 * Filters whether the free plugin ever asks for a review.
		 *
		 * Defaults to the Settings -> General toggle, which is on. Return false
		 * and both the notice and the "Rate LocalForm" link disappear: for an
		 * agency handing a site to a client, or anyone who would rather their
		 * admin stayed quiet. Nothing else changes - every feature of this
		 * plugin works the same either way.
		 *
		 * @since 2.3.0
		 *
		 * @param bool $show Whether to ask for a review.
		 */
		return (bool) apply_filters( 'localform_show_review_request', Settings::review_requests_enabled() );
	}

	/**
	 * Whether the notice is due for the current user.
	 *
	 * Deliberately narrow: the right screen, an administrator, a site that has
	 * collected real answers, and a user who has neither said no nor said
	 * later.
	 */
	public static function notice_is_due(): bool {
		if ( ! self::is_enabled() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! in_array( $screen->id, self::NOTICE_SCREENS, true ) ) {
			return false;
		}

		$user_id = get_current_user_id();

		if ( get_user_meta( $user_id, self::DISMISSED_META, true ) ) {
			return false;
		}

		if ( (int) get_user_meta( $user_id, self::SNOOZED_META, true ) > time() ) {
			return false;
		}

		return Submission::count_all() >= self::SUBMISSIONS_BEFORE_NOTICE;
	}

	/**
	 * One notice on the plugin's own list screens, with two ways out that both
	 * stick.
	 *
	 * Not `is-dismissible`: core's x hides a notice for the page view only, and
	 * an x that brings it back tomorrow is worse than no x. Each link below
	 * posts its answer and it is remembered.
	 */
	public static function maybe_render_notice(): void {
		if ( ! self::notice_is_due() ) {
			return;
		}
		?>
		<div class="notice notice-info localform-review-notice">
			<p>
				<?php esc_html_e( 'You have been collecting responses with LocalForm for a while now. If it has been useful, would you write a short review? It is the one thing that helps other people find the plugin - and it is free to give.', 'localform' ); ?>
			</p>
			<p class="localform-review-notice-actions">
				<a href="<?php echo esc_url( self::response_url( 'review' ) ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Write a review on WordPress.org', 'localform' ); ?>
				</a>
				<a class="localform-review-notice-secondary" href="<?php echo esc_url( self::response_url( 'later' ) ); ?>">
					<?php esc_html_e( 'Not now', 'localform' ); ?>
				</a>
				<a class="localform-review-notice-secondary" href="<?php echo esc_url( self::response_url( 'never' ) ); ?>">
					<?php esc_html_e( 'Don\'t ask again', 'localform' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * The nonced URL behind one of the notice's three answers.
	 *
	 * @param string $choice One of `review`, `later`, `never`.
	 */
	private static function response_url( string $choice ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=localform_review_notice&choice=' . $choice ),
			'localform_review_notice'
		);
	}

	/**
	 * Records the user's answer and sends them where it points.
	 */
	public static function handle_response(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'localform' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( 'localform_review_notice' );

		$choice  = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
		$user_id = get_current_user_id();

		if ( 'later' === $choice ) {
			update_user_meta( $user_id, self::SNOOZED_META, time() + self::SNOOZE_SECONDS );
			wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=localform' ) );
			exit;
		}

		// Both remaining answers end the asking: someone who has gone to write
		// a review should not be asked to write another one.
		update_user_meta( $user_id, self::DISMISSED_META, 1 );

		if ( 'review' === $choice ) {
			// Deliberately not wp_safe_redirect(): the destination is this
			// file's own constant, not anything a request can influence, and
			// wordpress.org is not on the allowed-hosts list.
			wp_redirect( self::REVIEW_URL ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=localform' ) );
		exit;
	}

	/**
	 * Adds "Rate LocalForm" to the plugin's own row on the Plugins screen.
	 *
	 * The quiet half of this feature: always there for anyone who wants to
	 * leave a review, never asking. It ignores the dismissals for that reason -
	 * a link in a list nobody is forced to read is not a prompt.
	 *
	 * @param array<int|string, string> $links Existing row meta links.
	 * @param string                    $file  Plugin file the row belongs to.
	 * @return array<int|string, string>
	 */
	public static function plugin_row_meta( array $links, string $file ): array {
		if ( plugin_basename( LOCALFORM_PLUGIN_FILE ) !== $file || ! self::is_enabled() ) {
			return $links;
		}

		$links[] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( self::REVIEW_URL ),
			esc_html__( 'Rate LocalForm', 'localform' )
		);

		return $links;
	}
}
