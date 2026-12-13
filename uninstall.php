<?php
/**
 * Removes the plugin's data when the plugin is deleted.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/laminarflow.php';

/**
 * Removes the plugin's data from one site: options, post meta, transients and WP-Cron events, and what a version
 * before 1.5.0 left (its LaminarFlow user, application passwords and role: Legacy). LaminarFlow is told once, with a
 * timeout of 5 seconds.
 *
 * @return void
 */
function uninstall_site() {
	Connection::uninstall( 5 );
	// The quick check's result and a check under way, each with the parts a large one is kept in.
	Checkup::forget( Checkup::RESULT_OPTION );
	Checkup::forget( Checkup::RUN_OPTION );
	foreach ( array( Checkup::LOCK_OPTION, 'laminarflow_shown', 'laminarflow_version', Theme_Places::HIDDEN_OPTION, 'laminarflow_kept_places', Fixes::OFF_OPTION, Connection::SIGNUP_OPTION, Connection::OPTION, Connection::ENDED_OPTION, Connection::RECONNECT_OPTION, Signature::NONCES_OPTION, Signature::LOCK_OPTION ) as $option ) {
		delete_option( $option );
	}
	foreach ( str_split( Content_Routes::ARTICLE_LOCKS ) as $lock ) {
		delete_option( Content_Routes::ARTICLE_LOCK . $lock );
		delete_option( Exact_Save::LOCK . $lock );
	}
	delete_transient( Connection::STATUS_TRANSIENT );
	wp_unschedule_hook( Connection::EXPIRY_HOOK );
	wp_unschedule_hook( Connection::DAILY_HOOK );
	wp_unschedule_hook( UPGRADE_HOOK );
	// Only the marks: the descriptions added in an SEO plugin stay in that plugin's own fields.
	delete_post_meta_by_key( Rest_Controller::ADDED_META );
	Kept::delete_all();
	delete_post_meta_by_key( Content_Routes::ARTICLE_META );
	// Seo_Plugins::OWN_META: the descriptions only the plugin shows.
	delete_post_meta_by_key( '_laminarflow_description' );
}

/**
 * Removes the plugin's data from the site, or from every site of a network, then the plugin's user meta.
 *
 * @return void
 */
function uninstall() {
	if ( is_multisite() ) {
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			uninstall_site();
			restore_current_blog();
		}
	} else {
		uninstall_site();
	}
	delete_metadata( 'user', 0, Admin::FLASH_META, '', true );
	delete_metadata( 'user', 0, Admin::HIDDEN_META, '', true );
}

uninstall();
