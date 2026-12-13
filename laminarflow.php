<?php
/**
 * Plugin Name:       LaminarFlow: Site Check, Broken Links and Alt Text
 * Plugin URI:        https://www.laminarflow.ai/docs/plugin
 * Description:       A free quick check of your site: dead links, photos and pages without a description, headings, the footer year. Optional: Autopilot.
 * Version:           1.5.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            LaminarFlow
 * Author URI:        https://www.laminarflow.ai
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       laminarflow
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's version.
 */
const VERSION = '1.5.1';

/**
 * The plugin's main file.
 */
const PLUGIN_FILE = __FILE__;

/**
 * The longest description accepted, in characters.
 */
const MAX_DESCRIPTION_LENGTH = 320;

/**
 * The WP-Cron event with which versions up to 1.4.0 planned run_upgrade(). This version plans none (upgrade()): the
 * name is kept to take such an event away.
 */
const UPGRADE_HOOK = 'laminarflow_upgrade';

require_once __DIR__ . '/includes/class-page-caches.php';
require_once __DIR__ . '/includes/class-seo-plugins.php';
require_once __DIR__ . '/includes/class-markup-guard.php';
require_once __DIR__ . '/includes/class-exact-save.php';
require_once __DIR__ . '/includes/class-signature.php';
require_once __DIR__ . '/includes/class-read-routes.php';
require_once __DIR__ . '/includes/class-rest-controller.php';
require_once __DIR__ . '/includes/class-content-routes.php';
require_once __DIR__ . '/includes/class-widgets.php';
require_once __DIR__ . '/includes/class-kept.php';
require_once __DIR__ . '/includes/class-text-signals.php';
require_once __DIR__ . '/includes/class-link-resolver.php';
require_once __DIR__ . '/includes/class-checkup.php';
require_once __DIR__ . '/includes/class-edit-guard.php';
require_once __DIR__ . '/includes/class-fixes.php';
require_once __DIR__ . '/includes/class-service.php';
require_once __DIR__ . '/includes/class-legacy.php';
require_once __DIR__ . '/includes/class-connection.php';
require_once __DIR__ . '/includes/class-view.php';
require_once __DIR__ . '/includes/class-admin.php';

add_action( 'rest_api_init', array( Rest_Controller::class, 'register_routes' ) );
add_action( 'template_redirect', array( Seo_Plugins::class, 'ask_for_head' ) );

// WP-Cron deletes an expired sign-up, and the email of a connection that ended.
add_action( Connection::EXPIRY_HOOK, array( Connection::class, 'expire' ) );
add_action( Connection::DAILY_HOOK, array( Connection::class, 'clean_up' ) );

// The update's one-time work runs in the first request after it, before WordPress serves that request.
add_action( 'init', __NAMESPACE__ . '\upgrade' );
add_action( 'transition_post_status', array( Fixes::class, 'forget_off' ), 10, 3 );
register_activation_hook( __FILE__, array( Connection::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Connection::class, 'deactivate' ) );

if ( is_admin() ) {
	Admin::init();
}

/**
 * Runs run_upgrade() at once when the recorded version is not VERSION: in the first request after an update, whatever
 * it is, so that what a version before 1.5.0 made (Legacy) is gone before WordPress serves anything else. It does not
 * wait for WP-Cron.
 *
 * @return void
 */
function upgrade() {
	if ( VERSION !== (string) get_option( 'laminarflow_version', '' ) ) {
		run_upgrade();
	}
}

/**
 * The one-time work of an update. Removes what versions before 1.5.0 made (their application passwords, their
 * LaminarFlow user and its role: Legacy) and deletes data this version does not read. A connection of such a version
 * stays, without a signing key, until Connect again: nothing of it is accepted or used meanwhile. Records the version
 * last.
 *
 * @return void
 */
function run_upgrade() {
	$was = (string) get_option( 'laminarflow_version', '' );
	if ( VERSION === $was ) {
		return;
	}
	// The event with which versions up to 1.4.0 planned their own update.
	wp_clear_scheduled_hook( UPGRADE_HOOK );
	$left = Legacy::remove();
	if ( '' === $was || version_compare( $was, '1.4.0', '<' ) ) {
		// Before 1.4.0, these have another shape.
		Connection::cancel();
		Connection::mark_address();
		delete_option( 'laminarflow_shown' );
		delete_option( Checkup::RESULT_OPTION );
		delete_option( Checkup::RUN_OPTION );
	}
	if ( '' === $was || version_compare( $was, '1.5.0', '<' ) ) {
		// A sign-up of those versions held an application password (Legacy::remove() deleted it above): the sign-up is
		// dropped, and so is what the connection kept of its user and key.
		Connection::cancel();
		Connection::drop_legacy( $left );
	}
	update_option( 'laminarflow_version', VERSION );
}
