<?php
/**
 * Who may work with LocalForm.
 *
 * Until 2.6.0 every screen, handler, REST route and ability asked for
 * `manage_options`, which meant the only person allowed to read a form's
 * registrations was a site administrator. That is the wrong shape for the
 * sites this plugin is actually used on: the person who reads the
 * registrations is a coordinator, a secretary, a teacher - and making them an
 * administrator so they can open a spreadsheet hands them the whole site.
 *
 * So there are two capabilities:
 *
 * - `localform_view_responses` - read, filter, export and print responses.
 * - `localform_manage_forms`   - everything else: build and delete forms,
 *                                change settings, back up and restore.
 *
 * Managing implies viewing, so the matrix has two useful states rather than
 * four: someone who reads responses, and someone who runs the plugin. And
 * anyone who can `manage_options` keeps both, whatever the roles say, so no
 * site loses access on upgrade and a custom administrator-equivalent role
 * nobody told us about keeps working.
 *
 * Capabilities are written onto the roles themselves rather than computed, so
 * a role editor (Members, User Role Editor) shows them and can grant them the
 * same way it grants anything else. The Access card under Settings is the
 * short path for sites without one.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Capabilities {

	/** Build, edit and delete forms; change settings; back up and restore. */
	public const MANAGE = 'localform_manage_forms';

	/** Read, filter, export and print responses. */
	public const VIEW_RESPONSES = 'localform_view_responses';

	/**
	 * Bumped when what install() writes changes, so an existing site picks the
	 * change up. Not the plugin version: this has nothing to say about most
	 * releases, and re-running the role writes on every one of them would be
	 * work for its own sake.
	 */
	private const ROLE_VERSION = '1';

	/** Option recording which ROLE_VERSION this site's roles were written for. */
	private const ROLE_VERSION_OPTION = 'localform_role_version';

	public static function init(): void {
		add_filter( 'user_has_cap', [ self::class, 'grant_implied' ], 10, 4 );
		// Roles are stored outside the settings option, so they are brought
		// back in step whenever it is saved - including by a restored backup.
		// Both hooks, because update_option() hands off to add_option() when
		// the option does not exist yet: on a site that has never saved its
		// settings, the very first save of the Access card fires only
		// `add_option_localform_settings`, and listening for the update alone
		// would leave those roles unwritten until the second save.
		add_action( 'update_option_localform_settings', [ self::class, 'sync_roles' ] );
		add_action( 'add_option_localform_settings', [ self::class, 'sync_roles' ] );
		add_action( 'admin_init', [ self::class, 'maybe_install' ] );
	}

	/**
	 * Write the capabilities onto the roles once, on a site that had them
	 * before they existed.
	 *
	 * The activation hook does not fire on an update, and the table installer
	 * only runs when the plugin's version changes - so neither is a promise
	 * that this ran. Everyone keeps working either way, because
	 * `manage_options` implies both capabilities, but a role editor should
	 * show them without waiting for the next release.
	 */
	public static function maybe_install(): void {
		if ( self::ROLE_VERSION === get_option( self::ROLE_VERSION_OPTION ) ) {
			return;
		}

		self::install();
		update_option( self::ROLE_VERSION_OPTION, self::ROLE_VERSION );
	}

	/**
	 * @return string[] Both capabilities, most privileged first.
	 */
	public static function all(): array {
		return [ self::MANAGE, self::VIEW_RESPONSES ];
	}

	/**
	 * Human-readable labels, for the Access card and anything else listing them.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return [
			self::MANAGE         => __( 'Manage forms', 'localform' ),
			self::VIEW_RESPONSES => __( 'View responses', 'localform' ),
		];
	}

	/**
	 * The two implications, applied to every capability check.
	 * Filter: user_has_cap.
	 *
	 * `manage_options` granting both is what makes this change invisible on an
	 * existing site: nobody has the new capabilities the moment the plugin
	 * updates, and without this every administrator would be locked out of
	 * their own forms until the role was rewritten.
	 *
	 * @param array<string, bool> $allcaps Capabilities the user has.
	 * @param string[]            $caps    Capabilities being checked.
	 * @param array               $args    [ requested cap, user id, ...object id ].
	 * @param \WP_User            $user    The user being tested.
	 * @return array<string, bool>
	 */
	public static function grant_implied( $allcaps, $caps, $args, $user ) {
		$allcaps = (array) $allcaps;

		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ self::MANAGE ]         = true;
			$allcaps[ self::VIEW_RESPONSES ] = true;
		} elseif ( ! empty( $allcaps[ self::MANAGE ] ) ) {
			$allcaps[ self::VIEW_RESPONSES ] = true;
		}

		return $allcaps;
	}

	/**
	 * Give the administrator role both capabilities, and bring every other
	 * role in line with the Access settings.
	 *
	 * Idempotent, and reached on upgrade as well as on activation.
	 */
	public static function install(): void {
		$administrator = get_role( 'administrator' );

		if ( $administrator ) {
			foreach ( self::all() as $cap ) {
				if ( ! $administrator->has_cap( $cap ) ) {
					$administrator->add_cap( $cap );
				}
			}
		}

		self::sync_roles();
	}

	/**
	 * The roles the Access card offers, which is every editable role except
	 * administrator - an administrator has both capabilities by definition and
	 * offering to take them away would only be a way of locking yourself out.
	 *
	 * @return array<string, string> Role slug => display name.
	 */
	public static function assignable_roles(): array {
		$roles = [];

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( 'administrator' === $slug ) {
				continue;
			}
			$roles[ $slug ] = translate_user_role( $name );
		}

		return $roles;
	}

	/**
	 * The stored Access settings: which roles were granted what.
	 *
	 * @return array<string, string[]> Role slug => capabilities.
	 */
	public static function role_settings(): array {
		$stored = Settings::get_settings()['role_caps'] ?? [];
		$clean  = [];

		foreach ( (array) $stored as $role => $caps ) {
			$caps = array_values( array_intersect( (array) $caps, self::all() ) );
			if ( $caps ) {
				$clean[ (string) $role ] = $caps;
			}
		}

		return $clean;
	}

	/**
	 * Write the Access settings onto the roles.
	 *
	 * Only ever touches LocalForm's own two capabilities: a role that has had
	 * them granted elsewhere - by a role editor, or by another plugin - loses
	 * them here only because this screen says it should not have them, which
	 * is the same thing the role editor would do.
	 */
	public static function sync_roles(): void {
		$granted = self::role_settings();

		foreach ( array_keys( self::assignable_roles() ) as $slug ) {
			$role = get_role( $slug );
			if ( ! $role ) {
				continue;
			}

			$wanted = $granted[ $slug ] ?? [];

			foreach ( self::all() as $cap ) {
				$has = $role->has_cap( $cap );

				if ( in_array( $cap, $wanted, true ) ) {
					if ( ! $has ) {
						$role->add_cap( $cap );
					}
				} elseif ( $has ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/**
	 * Take both capabilities off every role. For uninstall, and for
	 * deactivation - a deactivated plugin should not leave capabilities
	 * behind that nothing answers for.
	 */
	public static function remove_all(): void {
		foreach ( array_keys( wp_roles()->get_names() ) as $slug ) {
			$role = get_role( $slug );
			if ( ! $role ) {
				continue;
			}

			foreach ( self::all() as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/** Shorthand for the checks that read better as a question. */
	public static function can_manage(): bool {
		return current_user_can( self::MANAGE );
	}

	public static function can_view_responses(): bool {
		return current_user_can( self::VIEW_RESPONSES );
	}
}
