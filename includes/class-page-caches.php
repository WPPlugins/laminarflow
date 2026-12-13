<?php
/**
 * Asks page cache plugins to drop the cached page of a post.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Drops a post's cached page in the page cache plugins present, each through its own hook or function. Writing a post
 * meta is not a save of the post: a cache that listens only to saves keeps the old page.
 */
final class Page_Caches {

	/**
	 * Asks each page cache plugin present to drop the post's page. An error one of them throws is ignored.
	 *
	 * @param int $post_id The post's ID.
	 * @return void
	 */
	public static function purge( $post_id ) {
		foreach ( self::purgers() as $purger ) {
			try {
				$purger( $post_id );
			} catch ( \Throwable $exception ) {
				continue;
			}
		}
	}

	/**
	 * One callable per page cache plugin present, given the post's ID.
	 *
	 * @return callable[]
	 */
	private static function purgers() {
		$purgers = array();

		// LiteSpeed Cache.
		if ( has_action( 'litespeed_purge_post' ) ) {
			$purgers[] = static function ( $post_id ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
				do_action( 'litespeed_purge_post', $post_id );
			};
		}

		// W3 Total Cache.
		if ( function_exists( 'w3tc_flush_post' ) ) {
			$purgers[] = static function ( $post_id ) {
				\w3tc_flush_post( $post_id );
			};
		}

		// WP Fastest Cache.
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
			$purgers[] = static function ( $post_id ) {
				\wpfc_clear_post_cache_by_id( $post_id );
			};
		}

		// WP-Optimize.
		if ( class_exists( 'WPO_Page_Cache' ) && method_exists( 'WPO_Page_Cache', 'delete_single_post_cache' ) ) {
			$purgers[] = static function ( $post_id ) {
				\WPO_Page_Cache::delete_single_post_cache( $post_id );
			};
		}

		// Speed Optimizer (SiteGround), by the post's address.
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$purgers[] = static function ( $post_id ) {
				$url = get_permalink( $post_id );
				if ( $url ) {
					\sg_cachepress_purge_cache( $url );
				}
			};
		}

		// Cache Enabler.
		if ( has_action( 'cache_enabler_clear_page_cache_by_post' ) ) {
			$purgers[] = static function ( $post_id ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Cache Enabler's own hook.
				do_action( 'cache_enabler_clear_page_cache_by_post', $post_id );
			};
		}

		// Breeze.
		if ( defined( 'BREEZE_VERSION' ) && has_action( 'purge_post_cache' ) ) {
			$purgers[] = static function ( $post_id ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze's own hook.
				do_action( 'purge_post_cache', $post_id );
			};

			// A static front page is also dropped by its address.
			if ( function_exists( 'breeze_varnish_purge_cache' ) ) {
				$purgers[] = static function ( $post_id ) {
					$url = get_permalink( $post_id );
					if ( $url && trailingslashit( $url ) === trailingslashit( home_url() ) ) {
						\breeze_varnish_purge_cache( $url );
					}
				};
			}
		}

		// Hummingbird. Without an ID, its hook clears the whole cache.
		if ( has_action( 'wphb_clear_page_cache' ) ) {
			$purgers[] = static function ( $post_id ) {
				$post_id = (int) $post_id;
				if ( $post_id > 0 ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hummingbird's own hook.
					do_action( 'wphb_clear_page_cache', $post_id );
				}
			};
		}

		return $purgers;
	}
}
