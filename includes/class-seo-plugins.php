<?php
/**
 * Reads and writes a post's meta description through the active SEO plugin.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the active SEO plugin and reads or writes a post's meta description through it: in post meta for Yoast SEO,
 * Rank Math and SEOPress, in All in One SEO's own table for that plugin. With no SEO plugin, this plugin keeps the
 * description in a post meta and adds it to the head of the page (add_description()), where can_show_own() is true.
 */
final class Seo_Plugins {

	/**
	 * The All in One SEO version from which its Post model saves only the fields it is given.
	 */
	const AIOSEO_PATCH_VERSION = '4.9.8';

	/**
	 * The key of active() for this plugin itself, when no SEO plugin is active.
	 */
	const OWN = 'laminarflow';

	/**
	 * The post meta that holds a description when no SEO plugin is active. uninstall.php deletes it.
	 */
	const OWN_META = '_laminarflow_description';

	/**
	 * The active SEO plugin, its version, whether its description can be read and written here, and why not. The first
	 * of Yoast SEO, Rank Math, SEOPress and All in One SEO is used; with none of them and no plugin of other(), this
	 * plugin itself (OWN).
	 *
	 * @return array{plugin: string|null, version: string|null, writable: bool, reason: string}
	 */
	public static function active() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return self::found(
				'yoast',
				WPSEO_VERSION,
				did_action( 'wpseo_loaded' ) > 0 && class_exists( 'WPSEO_Meta' ),
				__( 'Yoast SEO is installed but not running.', 'laminarflow' )
			);
		}

		if ( defined( 'RANK_MATH_VERSION' ) ) {
			if ( did_action( 'rank_math/loaded' ) < 1 ) {
				return self::found( 'rank_math', RANK_MATH_VERSION, false, __( 'Rank Math is installed but not running.', 'laminarflow' ) );
			}

			// Rank Math prints nothing on the pages until its setup wizard is done.
			return self::found(
				'rank_math',
				RANK_MATH_VERSION,
				! ( method_exists( 'RankMath\Helper', 'is_invalid_registration' ) && \RankMath\Helper::is_invalid_registration() ),
				__( 'Rank Math is not set up yet: finish its setup wizard in WordPress first.', 'laminarflow' )
			);
		}

		if ( defined( 'SEOPRESS_VERSION' ) ) {
			// SEOPress prints no description while its Titles & Metas module is off.
			return self::found(
				'seopress',
				SEOPRESS_VERSION,
				! function_exists( 'seopress_get_toggle_option' ) || '1' === (string) seopress_get_toggle_option( 'titles' ),
				__( 'The Titles & Metas module of SEOPress is off: turn it on in SEOPress first.', 'laminarflow' )
			);
		}

		if ( defined( 'AIOSEO_VERSION' ) ) {
			return self::found(
				'aioseo',
				AIOSEO_VERSION,
				self::aioseo_writable(),
				__( 'This version of All in One SEO is too old: update it to 4.9.8 or later.', 'laminarflow' )
			);
		}

		if ( '' === self::other() ) {
			return self::found( self::OWN, VERSION, self::can_show_own(), __( 'No SEO plugin is active, and this WordPress is older than 6.9: install an SEO plugin (Yoast SEO, Rank Math, SEOPress or All in One SEO), or update WordPress, to give your pages a description.', 'laminarflow' ) );
		}

		return array(
			'plugin'   => null,
			'version'  => null,
			'writable' => false,
			'reason'   => __( 'No supported SEO plugin is active: Yoast SEO, Rank Math, SEOPress or All in One SEO.', 'laminarflow' ),
		);
	}

	/**
	 * The description add_description() adds to the page shown, or an empty string.
	 *
	 * @var string
	 */
	private static $page_description = '';

	/**
	 * Whether WordPress has the template enhancement output buffer and the HTML tag processor add_description() needs.
	 *
	 * @return bool
	 */
	public static function can_show_own() {
		return function_exists( 'wp_start_template_enhancement_output_buffer' ) && class_exists( 'WP_HTML_Tag_Processor' );
	}

	/**
	 * On template_redirect, for a page whose description is kept in OWN_META while no SEO plugin is active: adds
	 * add_description() to the filter of the template enhancement output buffer. Nothing is added for any other page.
	 *
	 * @return void
	 */
	public static function ask_for_head() {
		self::$page_description = '';
		if ( ! self::can_show_own() ) {
			return;
		}
		$found = self::description_id_and_plugin();
		if ( self::OWN !== $found['plugin'] || $found['id'] < 1 ) {
			return;
		}
		$description = trim( self::read_meta( $found['id'], self::OWN_META ) );
		if ( '' === $description ) {
			return;
		}
		self::$page_description = $description;
		add_filter( 'wp_template_enhancement_output_buffer', array( self::class, 'add_description' ) );
	}

	/**
	 * Filters the page in WordPress's template enhancement output buffer: adds the description found by ask_for_head()
	 * to its head, when the head has none (Head_Description).
	 *
	 * @param string $html The page.
	 * @return string
	 */
	public static function add_description( $html ) {
		if ( ! is_string( $html ) || '' === self::$page_description || ! self::can_show_own() ) {
			return $html;
		}
		require_once __DIR__ . '/class-head-description.php';
		$page = new Head_Description( $html );

		return $page->with_description( self::$page_description );
	}

	/**
	 * The published post, page or product shown, or the page that lists the posts, not behind a password (0 for none),
	 * and the key of active() for it.
	 *
	 * @return array{id: int, plugin: string|null}
	 */
	private static function description_id_and_plugin() {
		$id = 0;
		if ( ! is_admin() && ! is_feed() && ! is_404() ) {
			if ( is_singular( array( 'post', 'page', 'product' ) ) ) {
				$id = (int) get_queried_object_id();
			} elseif ( is_home() && ! is_front_page() ) {
				$id = (int) get_option( 'page_for_posts' );
			}
		}
		if ( $id > 0 && ( post_password_required( $id ) || 'publish' !== get_post_status( $id ) ) ) {
			$id = 0;
		}

		return array(
			'id'     => $id,
			'plugin' => $id > 0 ? self::active()['plugin'] : null,
		);
	}

	/**
	 * The name of an active SEO plugin whose descriptions are not read here, or an empty string.
	 *
	 * @return string
	 */
	public static function other() {
		$others = array(
			'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
			'SLIM_SEO_VER'              => 'Slim SEO',
			'SMARTCRAWL_VERSION'        => 'SmartCrawl',
			'SQ_VERSION'                => 'Squirrly SEO',
			'SSP_VERSION'               => 'SEO SIMPLE PACK',
		);
		foreach ( $others as $constant => $name ) {
			if ( defined( $constant ) ) {
				return $name;
			}
		}
		// Jetpack loads this class only while its SEO tools are on.
		if ( class_exists( 'Jetpack_SEO', false ) ) {
			return 'Jetpack';
		}

		return '';
	}

	/**
	 * The name of an active plugin that adds missing alt texts as the page is shown, or an empty string: Rank Math,
	 * when its Image SEO module is on, set to add missing alt texts, and has a format.
	 *
	 * @return string
	 */
	public static function fills_alt() {
		if ( ! defined( 'RANK_MATH_VERSION' ) || did_action( 'rank_math/loaded' ) < 1
			|| ! method_exists( 'RankMath\Helper', 'is_module_active' ) || ! method_exists( 'RankMath\Helper', 'get_settings' ) ) {
			return '';
		}
		$on = \RankMath\Helper::is_module_active( 'image-seo' ) && \RankMath\Helper::get_settings( 'general.add_img_alt' )
			&& '' !== trim( (string) \RankMath\Helper::get_settings( 'general.img_alt_format' ) );

		return $on ? 'Rank Math' : '';
	}

	/**
	 * Whether the current user may change the SEO plugin's fields by that plugin's own rule: a capability for Rank Math
	 * and All in One SEO, blocked roles for SEOPress. True for any other plugin.
	 *
	 * @param string|null $plugin The plugin, as given by active().
	 * @return bool
	 */
	public static function user_may_edit( $plugin ) {
		if ( 'rank_math' === $plugin && method_exists( 'RankMath\Helper', 'has_cap' ) ) {
			return (bool) \RankMath\Helper::has_cap( 'onpage_general' );
		}

		if ( 'seopress' === $plugin ) {
			if ( function_exists( 'seopress_metabox_role_is_blocked' ) ) {
				return ! seopress_metabox_role_is_blocked( 'GLOBAL' );
			}

			return ! self::seopress_role_blocked();
		}

		if ( 'aioseo' === $plugin && function_exists( 'aioseo' ) && isset( aioseo()->access )
			&& method_exists( aioseo()->access, 'hasCapability' ) ) {
			return (bool) aioseo()->access->hasCapability( 'aioseo_page_general_settings' );
		}

		return true;
	}

	/**
	 * The description stored for a post, or an empty string.
	 *
	 * @param string $plugin  The plugin, as given by active().
	 * @param int    $post_id The post's ID.
	 * @return string
	 */
	public static function read( $plugin, $post_id ) {
		switch ( $plugin ) {
			case 'yoast':
				return self::read_meta( $post_id, '_yoast_wpseo_metadesc' );
			case 'rank_math':
				return self::read_meta( $post_id, 'rank_math_description' );
			case 'seopress':
				return self::read_meta( $post_id, '_seopress_titles_desc' );
			case self::OWN:
				return self::read_meta( $post_id, self::OWN_META );
			case 'aioseo':
				$aioseo_post = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
				return is_scalar( $aioseo_post->description ) ? (string) $aioseo_post->description : '';
		}

		return '';
	}

	/**
	 * Stores a post's description (an empty string removes it), then clears the post's object cache and page caches.
	 *
	 * @param string $plugin      The plugin, as given by active().
	 * @param int    $post_id     The post's ID.
	 * @param string $description The description, already sanitised.
	 * @return true|WP_Error
	 */
	public static function write( $plugin, $post_id, $description ) {
		switch ( $plugin ) {
			case 'yoast':
				if ( '' === $description ) {
					\WPSEO_Meta::delete( 'metadesc', $post_id );
				} else {
					\WPSEO_Meta::set_value( 'metadesc', $description, $post_id );
				}
				self::rebuild_yoast_indexable( $post_id );
				break;
			case 'rank_math':
				self::write_meta( $post_id, 'rank_math_description', $description );
				break;
			case 'seopress':
				self::write_meta( $post_id, '_seopress_titles_desc', $description );
				break;
			case self::OWN:
				self::write_meta( $post_id, self::OWN_META, $description );
				break;
			case 'aioseo':
				// The post's other fields stay (AIOSEO_PATCH_VERSION).
				$error = \AIOSEO\Plugin\Common\Models\Post::savePost( $post_id, array( 'description' => $description ) );
				if ( ! empty( $error ) ) {
					return new WP_Error(
						'laminarflow_not_saved',
						__( 'All in One SEO could not save the description.', 'laminarflow' ),
						array( 'status' => 500 )
					);
				}
				break;
			default:
				return new WP_Error(
					'laminarflow_no_seo_plugin',
					__( 'No supported SEO plugin is active: Yoast SEO, Rank Math, SEOPress or All in One SEO.', 'laminarflow' ),
					array( 'status' => 409 )
				);
		}

		clean_post_cache( $post_id );
		Page_Caches::purge( $post_id );

		return true;
	}

	/**
	 * The result of active() for a plugin found.
	 *
	 * @param string $plugin   The plugin's key.
	 * @param mixed  $version  Its version.
	 * @param bool   $writable Whether its description can be read and written here.
	 * @param string $reason   Why not, when it cannot.
	 * @return array{plugin: string, version: string, writable: bool, reason: string}
	 */
	private static function found( $plugin, $version, $writable, $reason ) {
		return array(
			'plugin'   => $plugin,
			'version'  => is_scalar( $version ) ? (string) $version : '',
			'writable' => (bool) $writable,
			'reason'   => $writable ? '' : $reason,
		);
	}

	/**
	 * Whether All in One SEO is of AIOSEO_PATCH_VERSION or later and has the methods used here.
	 *
	 * @return bool
	 */
	private static function aioseo_writable() {
		return version_compare( (string) AIOSEO_VERSION, self::AIOSEO_PATCH_VERSION, '>=' )
			&& function_exists( 'aioseo' )
			&& method_exists( 'AIOSEO\Plugin\Common\Models\Post', 'getPost' )
			&& method_exists( 'AIOSEO\Plugin\Common\Models\Post', 'savePost' );
	}

	/**
	 * Whether SEOPress's setting keeps its fields from one of the current user's roles, for a SEOPress without
	 * seopress_metabox_role_is_blocked(). False for a super admin.
	 *
	 * @return bool
	 */
	private static function seopress_role_blocked() {
		if ( is_super_admin() ) {
			return false;
		}

		$options = get_option( 'seopress_advanced_option_name' );
		$blocked = is_array( $options ) && isset( $options['seopress_advanced_security_metaboxe_role'] )
			? $options['seopress_advanced_security_metaboxe_role'] : array();
		if ( ! is_array( $blocked ) ) {
			return false;
		}

		foreach ( (array) wp_get_current_user()->roles as $role ) {
			if ( isset( $blocked[ $role ] ) && '1' === (string) $blocked[ $role ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A post meta value as a string, or an empty string.
	 *
	 * @param int    $post_id The post's ID.
	 * @param string $key     The meta key.
	 * @return string
	 */
	private static function read_meta( $post_id, $key ) {
		$value = get_post_meta( $post_id, $key, true );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Stores a post meta value, or removes it when empty.
	 *
	 * @param int    $post_id The post's ID.
	 * @param string $key     The meta key.
	 * @param string $value   The value.
	 * @return void
	 */
	private static function write_meta( $post_id, $key, $value ) {
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
			return;
		}

		// update_post_meta() removes one level of slashes.
		update_post_meta( $post_id, $key, wp_slash( $value ) );
	}

	/**
	 * Whether Yoast SEO saves its indexables on this site, as its own helper says; true when it cannot be asked.
	 *
	 * @return bool
	 */
	private static function yoast_saves_indexables() {
		$helper_class = 'Yoast\WP\SEO\Helpers\Indexable_Helper';
		if ( ! class_exists( $helper_class ) ) {
			return true;
		}
		try {
			$helper = YoastSEO()->classes->get( $helper_class );

			return ! method_exists( $helper, 'should_index_indexables' ) || (bool) $helper->should_index_indexables();
		} catch ( \Throwable $exception ) {
			return true;
		}
	}

	/**
	 * Rebuilds Yoast SEO's indexable of the post from the stored meta, so that the page shows the new description.
	 *
	 * @param int $post_id The post's ID.
	 * @return void
	 */
	private static function rebuild_yoast_indexable( $post_id ) {
		$repository_class = 'Yoast\WP\SEO\Repositories\Indexable_Repository';
		$builder_class    = 'Yoast\WP\SEO\Builders\Indexable_Builder';

		if ( ! function_exists( 'YoastSEO' ) || ! class_exists( $repository_class ) || ! class_exists( $builder_class ) ) {
			return;
		}

		try {
			$repository = YoastSEO()->classes->get( $repository_class );
			$builder    = YoastSEO()->classes->get( $builder_class );
			$indexable  = $repository->find_by_id_and_type( $post_id, 'post', false );
			// Where Yoast SEO does not save its indexables (a site that is not production), it is not asked to build one,
			// and its own choice is left as it is: only the description of the indexable it already has for this post
			// is set to the stored one, so that the page shows it.
			if ( ! self::yoast_saves_indexables() ) {
				if ( $indexable ) {
					$stored                 = trim( (string) get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ) );
					$indexable->description = '' === $stored ? null : $stored;
					$indexable->save();
				}

				return;
			}
			$builder->build_for_id_and_type( $post_id, 'post', $indexable );
		} catch ( \Throwable $exception ) {
			// The meta is stored: only the indexable is left as it was.
			return;
		}
	}
}
