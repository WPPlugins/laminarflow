<?php
/**
 * One-time cleanup: removes what versions before 1.5.0 of this plugin made.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Cleanup only, run once. Versions before 1.5.0 of this plugin made application passwords for LaminarFlow (app_id
 * APP_ID): at first for the administrator who connected the site, from 1.3.0 to 1.4.0 for a WordPress user
 * "LaminarFlow" they made, with a role of its own. This version makes none of them: this class only removes them (that
 * user, that role, and those application passwords of the users those versions recorded), in the first request after
 * the update (run_upgrade()), and again when the plugin is deactivated or deleted. It makes no user, role, capability or
 * application password, gives none, and changes no other user; nothing else of the plugin touches them at all.
 */
final class Legacy {

	/**
	 * The option in which those versions kept their user's ID.
	 */
	const USER_OPTION = 'laminarflow_user';

	/**
	 * The role those versions made.
	 */
	const ROLE = 'laminarflow';

	/**
	 * The name those versions gave that role.
	 */
	const ROLE_NAME = 'LaminarFlow';

	/**
	 * The app_id those versions gave each application password they made.
	 */
	const APP_ID = '7b1d3f5e-2c4a-4e8b-9f61-5a0c2e7d4b19';

	/**
	 * The user of the ID those versions kept, while it has the login they gave it ("laminarflow", "laminarflow-2"...),
	 * or null. Any other user of that ID is not touched.
	 *
	 * @return \WP_User|null
	 */
	private static function kept() {
		$id   = (int) get_option( self::USER_OPTION );
		$user = $id > 0 ? get_userdata( $id ) : false;

		return $user instanceof \WP_User && $user->exists() && 1 === preg_match( '/^laminarflow(?:-[a-z0-9]+)?$/', (string) $user->user_login ) ? $user : null;
	}

	/**
	 * That user while it is still as those versions made it: no email, no role and no capability but theirs, and
	 * nothing authored but revisions (what LaminarFlow's changes left under its name). Null otherwise: with an email,
	 * another role, a capability of its own, or a post, a page or a file under its name, an administrator made it
	 * someone's account or an author of the site, and it is not deleted.
	 *
	 * @return \WP_User|null
	 */
	public static function user() {
		$user = self::kept();
		if ( ! $user || '' !== (string) $user->user_email || array_diff_key( (array) $user->caps, array( self::ROLE => true ) ) ) {
			return null;
		}
		$authored = get_posts(
			array(
				'author'                 => $user->ID,
				'post_type'              => array_diff( get_post_types(), array( 'revision' ) ),
				'post_status'            => array_keys( get_post_stati() ),
				'numberposts'            => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return $authored ? null : $user;
	}

	/**
	 * Removes what those versions made: the application passwords they made for other users (drop_recorded()), their
	 * user with its application passwords, their role, their options and tasks. What the user authored (the revisions of
	 * LaminarFlow's changes) is given to an administrator, so that nothing is deleted with it. On a network the user
	 * leaves this site only. Two cases leave the user in place, without that role and without those versions'
	 * application passwords: nobody to give its content to (it then has no role and no capability at all), or an account
	 * an administrator changed or wrote posts under (user()).
	 *
	 * @return int The ID of a user left in place, or 0.
	 */
	public static function remove() {
		self::drop_recorded();
		$left = 0;
		$kept = self::kept();
		$user = self::user();
		if ( $user ) {
			// Every application password of the plugin's own user; deleting the user deletes them too.
			delete_user_meta( $user->ID, '_application_passwords' );
			$heir = self::heir( (int) $user->ID );
			$gone = false;
			if ( $heir > 0 ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				$gone = true === ( is_multisite() ? remove_user_from_blog( $user->ID, get_current_blog_id(), $heir ) : wp_delete_user( $user->ID, $heir ) );
			}
			if ( ! $gone ) {
				// Read again: another request may have deleted it meanwhile.
				clean_user_cache( $user->ID );
				$still = get_userdata( $user->ID );
				if ( $still instanceof \WP_User && $still->exists() ) {
					$still->remove_all_caps();
					$left = (int) $still->ID;
				}
			}
		} elseif ( $kept ) {
			// Someone's account now: only what those versions gave it goes.
			self::drop_keys( (int) $kept->ID );
			$kept->remove_role( self::ROLE );
			$left = (int) $kept->ID;
		}
		// The role of those versions only: where the plugin kept their user's ID, or a role that still has their name.
		$role = get_role( self::ROLE );
		if ( $role && ( false !== get_option( self::USER_OPTION ) || self::ROLE_NAME === wp_roles()->get_names()[ self::ROLE ] ) ) {
			remove_role( self::ROLE );
		}
		foreach ( array( self::USER_OPTION, 'laminarflow_user_lock', 'laminarflow_new_keys', 'laminarflow_busy', 'laminarflow_move', 'laminarflow_old_keys', 'laminarflow_kept_values' ) as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( 'laminarflow_keys_expiry' );
		wp_clear_scheduled_hook( 'laminarflow_move_key' );
		delete_transient( 'laminarflow_moving' );
		delete_transient( 'laminarflow_link_asked' );

		return $left;
	}

	/**
	 * Deletes the application passwords those versions made for LaminarFlow on a user that is not their own: every one
	 * with their app_id of the user the connection recorded (before 1.3, and in 1.3 until the connection moved to their
	 * own user, the administrator who connected the site: the plugin made that application password and sent it to
	 * LaminarFlow), and each one they recorded apart (a sign-up or a Connect again that did not finish), when it is that
	 * user's and has that app_id. Nothing else of those users is changed, their other application passwords stay, and no
	 * other user is looked at.
	 *
	 * @return void
	 */
	private static function drop_recorded() {
		$connection = get_option( Connection::OPTION );
		if ( is_array( $connection ) && ! empty( $connection['user_id'] ) ) {
			self::drop_keys( (int) $connection['user_id'] );
		}
		$signup   = get_option( Connection::SIGNUP_OPTION );
		$recorded = array( is_array( $signup ) && isset( $signup['key'] ) ? $signup['key'] : null );
		foreach ( array( 'laminarflow_new_keys', 'laminarflow_old_keys' ) as $option ) {
			$list     = get_option( $option );
			$recorded = array_merge( $recorded, is_array( $list ) ? array_values( $list ) : array() );
		}
		foreach ( $recorded as $key ) {
			if ( is_array( $key ) && ! empty( $key['user_id'] ) && ! empty( $key['uuid'] ) && is_string( $key['uuid'] ) ) {
				self::drop_keys( (int) $key['user_id'], $key['uuid'] );
			}
		}
	}

	/**
	 * Deletes, among a user's application passwords, those with the app_id of those versions (with a uuid: the one of
	 * that uuid only, when it has that app_id); the others stay.
	 *
	 * @param int    $user_id The user.
	 * @param string $uuid    The uuid of the one to delete, or an empty string for all of that app_id.
	 * @return void
	 */
	private static function drop_keys( $user_id, $uuid = '' ) {
		$all = $user_id > 0 ? get_user_meta( $user_id, '_application_passwords', true ) : false;
		if ( ! is_array( $all ) ) {
			return;
		}
		$others = array();
		foreach ( $all as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['app_id'] ) || self::APP_ID !== $item['app_id'] || ( '' !== $uuid && ( ! isset( $item['uuid'] ) || $uuid !== $item['uuid'] ) ) ) {
				$others[] = $item;
			}
		}
		if ( count( $others ) === count( $all ) ) {
			return;
		}
		if ( ! $others ) {
			delete_user_meta( $user_id, '_application_passwords' );
		} else {
			update_user_meta( $user_id, '_application_passwords', $others );
		}
	}

	/**
	 * Who gets what that user authored: the author chosen for the articles when an administrator, else the first
	 * administrator, else the first user who may edit others' posts; 0 without one.
	 *
	 * @param int $exclude The user being removed.
	 * @return int
	 */
	private static function heir( $exclude ) {
		$connection = get_option( Connection::OPTION );
		$chosen     = is_array( $connection ) && ! empty( $connection['author_id'] ) ? (int) $connection['author_id'] : 0;
		if ( $chosen > 0 && $chosen !== $exclude && user_can( $chosen, 'manage_options' ) ) {
			return $chosen;
		}
		// Two of each, as one of them may be the user being removed.
		$first = array(
			'orderby' => 'ID',
			'order'   => 'ASC',
			'number'  => 2,
			'fields'  => 'ID',
		);
		foreach ( array( array( 'role' => 'administrator' ), array( 'capability' => 'edit_others_posts' ) ) as $who ) {
			foreach ( get_users( $first + $who ) as $found ) {
				if ( (int) $found !== $exclude ) {
					return (int) $found;
				}
			}
		}

		return 0;
	}
}
