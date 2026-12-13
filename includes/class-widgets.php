<?php
/**
 * Reads the widgets of the sidebars and saves one setting of one widget.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

use WP_Error;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-theme-places.php';

/**
 * Reads the widgets from the options WordPress stores them in, without retrieve_widgets(), which can rewrite the option
 * sidebars_widgets. Only save_field() writes: one setting of one widget, taken back when sidebars_widgets is not the
 * same after the save.
 */
final class Widgets {

	/**
	 * The kinds of widget read, and the settings of each that a fix may change.
	 */
	const FIELDS = array(
		'block'       => array( 'content' ),
		'text'        => array( 'text' ),
		'custom_html' => array( 'content' ),
	);

	/**
	 * The option in which WordPress stores the widgets of each sidebar.
	 */
	const SIDEBARS_OPTION = 'sidebars_widgets';

	/**
	 * The registered sidebars with the ids of their widgets, and the widgets of the kinds in FIELDS with their
	 * settings. Inactive widgets are left out.
	 *
	 * @return array{sidebars: array<int, array{id: string, name: string, widgets: string[]}>, widgets: array<int, array>}
	 */
	public static function all() {
		$stored   = self::stored_sidebars();
		$sidebars = array();
		$widgets  = array();
		foreach ( self::registered() as $sidebar_id => $name ) {
			$ids = array();
			foreach ( isset( $stored[ $sidebar_id ] ) && is_array( $stored[ $sidebar_id ] ) ? $stored[ $sidebar_id ] : array() as $widget_id ) {
				if ( is_string( $widget_id ) ) {
					$ids[] = $widget_id;
				}
			}
			$sidebars[] = array(
				'id'      => $sidebar_id,
				'name'    => $name,
				'widgets' => $ids,
			);
			foreach ( $ids as $widget_id ) {
				$item = isset( $widgets[ $widget_id ] ) ? null : self::item( $widget_id, $sidebar_id, $name );
				if ( null !== $item ) {
					$widgets[ $widget_id ] = $item;
				}
			}
		}

		return array(
			'sidebars' => $sidebars,
			'widgets'  => array_values( $widgets ),
		);
	}

	/**
	 * A widget of a registered sidebar with its settings as stored, or null when there is none of a kind in FIELDS.
	 *
	 * @param string $id The widget's id ("text-2").
	 * @return array|null
	 */
	public static function find( $id ) {
		$placed = self::placed();
		if ( ! isset( $placed[ $id ] ) ) {
			return null;
		}
		$names = self::registered();

		return self::item( $id, $placed[ $id ], isset( $names[ $placed[ $id ] ] ) ? $names[ $placed[ $id ] ] : '' );
	}

	/**
	 * Writes one setting of a widget when its stored value is $now, for a user who may edit the theme's options (the
	 * callers check it too). When sidebars_widgets changes during the save, both are written back as they were and the
	 * answer is an error.
	 *
	 * @param string $id    The widget's id ("text-2").
	 * @param string $field The setting, one of FIELDS.
	 * @param string $now   Its value as the fix read it.
	 * @param string $value Its new value, already filtered for this user.
	 * @return true|WP_Error
	 */
	public static function save_field( $id, $field, $now, $value ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error( 'laminarflow_forbidden', __( 'Changing a widget needs the right to edit the theme’s options, so nothing was changed.', 'laminarflow' ) );
		}
		$parsed = self::parse( $id );
		$widget = null !== $parsed ? self::find( $id ) : null;
		if ( null === $widget || ! isset( self::FIELDS[ $parsed['kind'] ] ) || ! in_array( $field, self::FIELDS[ $parsed['kind'] ], true ) ) {
			return new WP_Error( 'laminarflow_not_found', __( 'This widget is not in a sidebar of your theme any more.', 'laminarflow' ) );
		}
		if ( ! isset( $widget['instance'][ $field ] ) || ! is_string( $widget['instance'][ $field ] ) || $widget['instance'][ $field ] !== (string) $now ) {
			return new WP_Error( 'laminarflow_changed', __( 'This widget changed since the check-up, so nothing was changed. Check again.', 'laminarflow' ) );
		}
		$option   = 'widget_' . $parsed['kind'];
		$was      = get_option( $option, array() );
		$all      = is_array( $was ) ? $was : array();
		$sidebars = self::stored_again();

		$all[ $parsed['number'] ][ $field ] = (string) $value;
		update_option( $option, $all );
		if ( self::stored_again() !== $sidebars ) {
			// A hook on the save can move widgets.
			update_option( $option, $was );
			if ( null !== $sidebars ) {
				update_option( self::SIDEBARS_OPTION, $sidebars );
			}

			return new WP_Error( 'laminarflow_sidebars_changed', __( 'WordPress moved widgets while this one was saved, so the change was taken back.', 'laminarflow' ) );
		}

		return true;
	}

	/**
	 * The kind and number in a widget's id ("text-2"), or null for a kind that is not in FIELDS.
	 *
	 * @param mixed $id The id.
	 * @return array{kind: string, number: int}|null
	 */
	public static function parse( $id ) {
		if ( ! is_string( $id ) || 1 !== preg_match( '/^([a-z_]+)-([1-9][0-9]{0,8})$/', $id, $match ) || ! isset( self::FIELDS[ $match[1] ] ) ) {
			return null;
		}

		return array(
			'kind'   => $match[1],
			'number' => (int) $match[2],
		);
	}

	/**
	 * A widget with its settings as the option widget_{kind} stores them, or null.
	 *
	 * @param string $id           The widget's id.
	 * @param string $sidebar_id   Its sidebar.
	 * @param string $sidebar_name The sidebar's name.
	 * @return array|null
	 */
	private static function item( $id, $sidebar_id, $sidebar_name ) {
		$parsed = self::parse( $id );
		if ( null === $parsed ) {
			return null;
		}
		$all = get_option( 'widget_' . $parsed['kind'], array() );
		if ( ! is_array( $all ) || ! isset( $all[ $parsed['number'] ] ) || ! is_array( $all[ $parsed['number'] ] ) ) {
			return null;
		}

		return array(
			'id'           => $id,
			'id_base'      => $parsed['kind'],
			'sidebar'      => $sidebar_id,
			'sidebar_name' => $sidebar_name,
			'instance'     => $all[ $parsed['number'] ],
		);
	}

	/**
	 * The names of the registered sidebars, by id, without Inactive widgets.
	 *
	 * @return array<string, string>
	 */
	private static function registered() {
		global $wp_registered_sidebars;
		$names = array();
		foreach ( is_array( $wp_registered_sidebars ) ? $wp_registered_sidebars : array() as $sidebar_id => $sidebar ) {
			if ( is_string( $sidebar_id ) && 'wp_inactive_widgets' !== $sidebar_id ) {
				$names[ $sidebar_id ] = is_array( $sidebar ) && isset( $sidebar['name'] ) && is_string( $sidebar['name'] ) ? $sidebar['name'] : '';
			}
		}

		return $names;
	}

	/**
	 * The registered sidebar each widget is in, by the widget's id.
	 *
	 * @return array<string, string>
	 */
	private static function placed() {
		$stored = self::stored_sidebars();
		$placed = array();
		foreach ( array_keys( self::registered() ) as $sidebar_id ) {
			foreach ( isset( $stored[ $sidebar_id ] ) && is_array( $stored[ $sidebar_id ] ) ? $stored[ $sidebar_id ] : array() as $widget_id ) {
				if ( is_string( $widget_id ) && ! isset( $placed[ $widget_id ] ) ) {
					$placed[ $widget_id ] = $sidebar_id;
				}
			}
		}

		return $placed;
	}

	/**
	 * The ids of the widgets of each sidebar, as the option sidebars_widgets stores them.
	 *
	 * @return array
	 */
	private static function stored_sidebars() {
		$stored = get_option( self::SIDEBARS_OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * The option sidebars_widgets read again from the database, as WordPress gives it, or null when there is none.
	 *
	 * @return mixed
	 */
	private static function stored_again() {
		// The cached copy could hide a change made by a hook during the save.
		wp_cache_delete( self::SIDEBARS_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return get_option( self::SIDEBARS_OPTION, null );
	}
}
