<?php
/**
 * New responses since this user last looked.
 *
 * Nothing in the plugin used to bring anyone back into wp-admin: a form is
 * published once and then answered by other people, so the only way to learn
 * that twelve replies arrived was to go and look. The count in the menu is
 * that missing signal, and it is the same one WordPress puts on Comments.
 *
 * Read markers are per user rather than per site, because "have I seen these"
 * is a fact about a person; and they are stored as submission ids rather than
 * timestamps, so nothing depends on the database clock and the site clock
 * agreeing. A user with no marker at all is given the current newest id as a
 * baseline the first time it is asked for, so installing this on a site with
 * ten years of responses reports zero new ones rather than all of them.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Unread {

	/** Per-user meta: ['baseline' => int, 'forms' => [form_id => int]]. */
	public const SEEN_META = 'localform_responses_seen';

	/** @var array<int, int>|null Per-request memo of the current user's counts. */
	private static $counts = null;

	public static function init(): void {
		// Before Admin::register_menus() at 10, so opening a form's responses
		// clears its share of the badge on that same page load rather than the
		// next one - the menu title is built when the menu is registered.
		add_action( 'admin_menu', [ self::class, 'maybe_mark_seen' ], 9 );
		add_action( 'localform_form_deleted', [ self::class, 'forget' ] );
	}

	/**
	 * Clear the marker for the form whose responses are being viewed.
	 *
	 * Reading a screen is not a state change worth a nonce - the only thing
	 * recorded is that this user has now seen these responses, and the worst a
	 * forged link can do is hide a badge from the person who followed it.
	 */
	public static function maybe_mark_seen(): void {
		if ( ! is_admin() || ! current_user_can( Capabilities::VIEW_RESPONSES ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen routing; see above.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'localform-submissions' !== $page ) {
			return;
		}

		// The screen falls back to the newest form when the URL names none.
		if ( ! $form_id ) {
			$forms   = Form::all( [ 'limit' => 1 ] );
			$form_id = $forms ? (int) $forms[0]->id : 0;
		}

		if ( $form_id ) {
			self::mark_seen( $form_id );
		}
	}

	/**
	 * Record that the current user has seen every response this form holds.
	 */
	public static function mark_seen( int $form_id ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! $form_id ) {
			return;
		}

		$seen = self::seen( $user_id );

		// A form with no responses yet marks the whole site's newest id rather
		// than 0: the next response to this form is still newer than that, so
		// nothing is hidden, and the counting query keeps a floor to scan down
		// to instead of walking the table from row one.
		$max = Submission::max_id( $form_id ) ?: Submission::max_id();

		if ( (int) ( $seen['forms'][ $form_id ] ?? 0 ) === $max ) {
			return;
		}

		$seen['forms'][ $form_id ] = $max;

		update_user_meta( $user_id, self::SEEN_META, $seen );
		self::$counts = null;
	}

	/**
	 * Drop a deleted form's marker, so the map cannot grow forever.
	 */
	public static function forget( int $form_id ): void {
		global $wpdb;

		$user_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one meta key, no core API for "every user with this meta".
			$wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", self::SEEN_META )
		);

		foreach ( (array) $user_ids as $user_id ) {
			$seen = self::seen( (int) $user_id );
			if ( ! isset( $seen['forms'][ $form_id ] ) ) {
				continue;
			}
			unset( $seen['forms'][ $form_id ] );
			update_user_meta( (int) $user_id, self::SEEN_META, $seen );
		}

		self::$counts = null;
	}

	/**
	 * How many responses have arrived per form since the current user last
	 * looked at that form.
	 *
	 * @return array<int, int> Form id => count, only for forms with new responses.
	 */
	public static function counts(): array {
		if ( is_array( self::$counts ) ) {
			return self::$counts;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return [];
		}

		$seen          = self::seen( $user_id );
		self::$counts  = Submission::count_new_by_form( (array) $seen['forms'], (int) $seen['baseline'] );

		return self::$counts;
	}

	public static function count_for_form( int $form_id ): int {
		return (int) ( self::counts()[ $form_id ] ?? 0 );
	}

	public static function total(): int {
		return (int) array_sum( self::counts() );
	}

	/**
	 * This user's read markers, creating the baseline on first read.
	 *
	 * @return array{baseline: int, forms: array<int, int>}
	 */
	private static function seen( int $user_id ): array {
		$seen = get_user_meta( $user_id, self::SEEN_META, true );

		if ( ! is_array( $seen ) || ! isset( $seen['baseline'] ) ) {
			$seen = [
				'baseline' => Submission::max_id(),
				'forms'    => [],
			];
			update_user_meta( $user_id, self::SEEN_META, $seen );
		}

		$forms = [];
		foreach ( (array) ( $seen['forms'] ?? [] ) as $form_id => $submission_id ) {
			$forms[ (int) $form_id ] = (int) $submission_id;
		}

		return [
			'baseline' => (int) $seen['baseline'],
			'forms'    => $forms,
		];
	}

	/**
	 * The count as WordPress draws it next to Comments in the admin menu.
	 */
	public static function menu_bubble( string $label, int $count ): string {
		if ( $count < 1 ) {
			return $label;
		}

		return sprintf(
			'%s <span class="awaiting-mod"><span class="localform-new-count">%s</span></span>',
			$label,
			esc_html( number_format_i18n( $count ) )
		);
	}
}
