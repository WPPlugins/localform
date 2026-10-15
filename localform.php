<?php
/**
 * Plugin Name: LocalForm - Form Builder for Contact Forms, Surveys & Event Registration
 * Plugin URI: https://localform.dev/
 * Description: Self-hosted form builder for surveys, sign-ups, event registration and quizzes - a Google Forms alternative that keeps every response on your own site, with webhooks to send it anywhere else.
 * Version: 2.11.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: thexerox
 * Author URI: https://localform.dev/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: localform
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LOCALFORM_VERSION', '2.11.0' );
define( 'LOCALFORM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LOCALFORM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LOCALFORM_PLUGIN_FILE', __FILE__ );
define( 'LOCALFORM_TABLE_FORMS', 'localform_forms' );
define( 'LOCALFORM_TABLE_SUBMISSIONS', 'localform_submissions' );
define( 'LOCALFORM_TABLE_WEBHOOK_LOGS', 'localform_webhook_logs' );
define( 'LOCALFORM_TABLE_EMAIL_LOGS', 'localform_email_logs' );
define( 'LOCALFORM_TABLE_SPAM_LOG', 'localform_spam_log' );

/**
 * Fires once LocalForm's own classes are loaded and initialized, before the
 * `plugins_loaded` callback returns. Any add-on should hook this to register
 * its field types, filters, settings and assets against this plugin's
 * extension points. All LocalForm\* classes and the `localform_*` filters below
 * are available at this point.
 *
 * Every feature this plugin ships is unconditionally available: there is no
 * license check, no capability gate beyond WordPress's own `manage_options`,
 * and no code path that depends on another plugin being installed.
 *
 * @since 0.6.0
 */
function localform_loaded(): void {
	do_action( 'localform_loaded' );
}

/**
 * Autoloader.
 */
spl_autoload_register(
	function ( $class ) {
		$prefix = 'LocalForm\\';
		$base_dir = LOCALFORM_PLUGIN_DIR . 'includes/';

		$len = strlen( $prefix );
		if ( strncmp( $prefix, $class, $len ) !== 0 ) {
			return;
		}

		$relative_class = substr( $class, $len );
		$file = $base_dir . 'class-' . str_replace( '\\', '/', strtolower( str_replace( '_', '-', $relative_class ) ) ) . '.php';

		if ( file_exists( $file ) ) {
			require $file;
		}
	}
);

/**
 * Activation hook: create custom tables and register rewrite rules.
 */
register_activation_hook(
	__FILE__,
	function () {
		LocalForm\Database::migrate_legacy_data();
		LocalForm\Database::install();
		LocalForm\Capabilities::install();
		LocalForm\Page::register_rewrite_rules();
		LocalForm\Webhook::schedule_cleanup();
		LocalForm\Email_Log::schedule_cleanup();
		LocalForm\Submission::schedule_cleanup();
		flush_rewrite_rules();
		LocalForm\Onboarding::schedule_redirect();
	}
);

/**
 * Deactivation hook.
 */
register_deactivation_hook(
	__FILE__,
	function () {
		LocalForm\Capabilities::remove_all();
		LocalForm\Webhook::unschedule_cleanup();
		LocalForm\Email_Log::unschedule_cleanup();
		LocalForm\Submission::unschedule_cleanup();
		flush_rewrite_rules();
	}
);

/**
 * Initialize the plugin.
 */
add_action(
	'plugins_loaded',
	function () {
		// No load_plugin_textdomain() call: WordPress 4.6+ loads translations for
		// plugins hosted on WordPress.org automatically, on demand.

		LocalForm\Capabilities::init();
		LocalForm\Database::init();
		LocalForm\Admin::init();
		LocalForm\Frontend::init();
		LocalForm\Structured_Data::init();
		LocalForm\Submission::init();
		LocalForm\Submission_Handler::init();
		LocalForm\Webhook::init();
		LocalForm\Settings::init();
		LocalForm\Security::init();
		LocalForm\Encryption::init();
		LocalForm\Spam_Filter::init();
		LocalForm\Spam_Log::init();
		LocalForm\Captcha::init();
		LocalForm\Page::init();
		LocalForm\Email::init();
		LocalForm\Email_Log::init();
		LocalForm\Unread::init();
		LocalForm\Quiz::init();
		LocalForm\Embed::init();
		LocalForm\Blocks::init();
		LocalForm\Rest_Api::init();
		LocalForm\Abilities::init();
		LocalForm\Privacy::init();
		LocalForm\Site_Report::init();
		LocalForm\Submission_Print::init();
		LocalForm\CLI::init();
		LocalForm\Review_Request::init();
		LocalForm\Import_Page::init();
		LocalForm\Onboarding::init();
		// Last, so its menu item lands at the bottom of LocalForm's own menu.
		LocalForm\Promotion::init();

		localform_loaded();
	}
);
