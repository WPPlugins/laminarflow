<?php
/**
 * The plugin's REST routes for its status, the reading settings and the descriptions.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and answers the status, reading and description routes under laminarflow/v1, and the route that proves
 * this site's address to LaminarFlow while it is being connected. But for that one, every route takes only a request
 * LaminarFlow signed with the key of this site's connection (bound(), Signature): no WordPress user is involved.
 */
final class Rest_Controller {

	/**
	 * The routes' namespace.
	 */
	const ROUTE_NAMESPACE = 'laminarflow/v1';

	/**
	 * The post meta that holds the hash of a description this route added where there was none.
	 */
	const ADDED_META = '_laminarflow_added_description';

	/**
	 * Registers the routes, those of Read_Routes and Content_Routes included. Each permission callback checks the caller
	 * first (bound(), or holds_request() for /signup).
	 *
	 * @return void
	 */
	public static function register_routes() {
		Read_Routes::register();
		Content_Routes::register();

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/signup',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'signup' ),
				'permission_callback' => array( self::class, 'holds_request' ),
				'args'                => array(
					'request' => array(
						'type'              => 'string',
						'required'          => true,
						'maxLength'         => 64,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'status' ),
				'permission_callback' => array( self::class, 'bound' ),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/reading',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'reading' ),
				'permission_callback' => array( self::class, 'bound' ),
			)
		);

		$target = array(
			'type' => array(
				'type'              => 'string',
				'enum'              => array( 'post', 'page', 'product' ),
				'required'          => true,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
			),
			'id'   => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'required'          => true,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/description/(?P<type>post|page|product)/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_description' ),
					'permission_callback' => array( self::class, 'can_read_description' ),
					'args'                => $target,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'set_description' ),
					'permission_callback' => array( self::class, 'can_write_description' ),
					'args'                => $target + array(
						'description' => array(
							'type'              => 'string',
							'required'          => true,
							'maxLength'         => MAX_DESCRIPTION_LENGTH,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						// Compared with the stored description, never stored.
						'expect'      => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);
	}

	/**
	 * GET /signup with "request": answers 204 and nothing else. holds_request() let it through, so LaminarFlow knows
	 * that the site at this address is the one whose sign-up, or Connect again, it is answering. Nothing is changed.
	 *
	 * @return \WP_REST_Response
	 */
	public static function signup() {
		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * Who may call /signup: whoever names the request LaminarFlow gave this site for its sign-up or its Connect again
	 * under way, once, while that request waits for LaminarFlow's answer (Connection::proves()). 401 otherwise.
	 *
	 * The one route without a signature, because it is called before the site has a key: it proves to LaminarFlow that
	 * the site at this address is the one an administrator is connecting. It exists only for the seconds of that click,
	 * for one random id the site itself received over HTTPS, gives nothing back (204, no body) and changes nothing but
	 * closing that request.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function holds_request( WP_REST_Request $request ) {
		self::no_page_cache();
		$named = $request->get_param( 'request' );

		return is_string( $named ) && Connection::proves( $named ) ? true : self::forbidden();
	}

	/**
	 * GET /status: the plugin's version, whether this WordPress has what Markup_Guard needs, the active SEO plugin and
	 * whether its descriptions can be written, whether the site is connected, what this version supports (the routes,
	 * and on its own page in WordPress the local fix that takes a page off the site), the administrator's choices, the
	 * IDs of the site's own pages and the name of the author of the articles.
	 *
	 * @return \WP_REST_Response
	 */
	public static function status() {
		$seo = Seo_Plugins::active();

		return rest_ensure_response(
			array(
				'version'        => VERSION,
				'signed'         => true,
				'keeps_code'     => Markup_Guard::available(),
				'seo'            => array(
					'plugin'  => $seo['plugin'],
					'version' => $seo['version'],
				),
				'description'    => (bool) $seo['writable'],
				'linked'         => null !== Connection::get(),
				'content'        => true,
				'expect'         => 'fields',
				// This version's own page in WordPress lets who may publish a page take it off the site (a local fix,
				// Fixes): LaminarFlow then links to that page. No route changes a status.
				'local_take_off' => true,
				'writes'         => Connection::confirmed(),
				'own_pages'      => Fixes::own_pages(),
				'author'         => Connection::author() > 0 ? (string) get_the_author_meta( 'display_name', Connection::author() ) : '',
			)
		);
	}

	/**
	 * GET /reading: what the home page shows ("posts" or "page"), and the IDs of the front page and the posts page (0
	 * for none).
	 *
	 * @return \WP_REST_Response
	 */
	public static function reading() {
		$show = (string) get_option( 'show_on_front' );

		return rest_ensure_response(
			array(
				'show_on_front'  => 'page' === $show ? 'page' : 'posts',
				'page_on_front'  => absint( get_option( 'page_on_front' ) ),
				'page_for_posts' => absint( get_option( 'page_for_posts' ) ),
			)
		);
	}

	/**
	 * GET /description/{type}/{id}: the description stored for the post (an empty string when there is none).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function get_description( WP_REST_Request $request ) {
		$seo = Seo_Plugins::active();
		if ( ! $seo['writable'] ) {
			return self::no_seo_plugin( $seo );
		}

		return rest_ensure_response(
			array(
				'description' => Seo_Plugins::read( $seo['plugin'], self::target( $request )['id'] ),
				'plugin'      => $seo['plugin'],
			)
		);
	}

	/**
	 * POST /description/{type}/{id} with {"description", "expect"}: stores the description while the stored one reads
	 * as "expect" (409 otherwise). An empty description removes only one this route added where there was none,
	 * unchanged.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function set_description( WP_REST_Request $request ) {
		$seo = Seo_Plugins::active();
		if ( ! $seo['writable'] ) {
			return self::no_seo_plugin( $seo );
		}

		$description = $request->get_param( 'description' );
		$expect      = $request->get_param( 'expect' );
		if ( ! is_string( $description ) || ! is_string( $expect ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'The description and the one LaminarFlow read (expect) must be strings.', 'laminarflow' ),
				array( 'status' => 400 )
			);
		}

		$description = sanitize_textarea_field( $description );
		if ( mb_strlen( $description ) > MAX_DESCRIPTION_LENGTH ) {
			return new WP_Error(
				'laminarflow_too_long',
				__( 'The description is longer than 320 characters.', 'laminarflow' ),
				array( 'status' => 400 )
			);
		}

		$post_id = self::target( $request )['id'];
		$before  = Seo_Plugins::read( $seo['plugin'], $post_id );
		if ( trim( $expect ) !== trim( $before ) ) {
			return new WP_Error(
				'laminarflow_changed',
				__( 'The description changed since LaminarFlow read it, so nothing was changed.', 'laminarflow' ),
				array( 'status' => 409 )
			);
		}
		$added = self::added_here( $post_id, $before );
		if ( '' === $description ) {
			if ( '' === trim( $before ) ) {
				return rest_ensure_response(
					array(
						'description' => $before,
						'before'      => $before,
						'plugin'      => $seo['plugin'],
					)
				);
			}
			if ( ! $added ) {
				return new WP_Error(
					'laminarflow_not_added',
					__( 'This description was not added by LaminarFlow where there was none, so it was not removed.', 'laminarflow' ),
					array( 'status' => 409 )
				);
			}
		}

		$kept = Kept::add_text( 'description', $post_id, $before, $description );
		if ( '' === $kept ) {
			return Content_Routes::not_kept();
		}
		$written = Seo_Plugins::write( $seo['plugin'], $post_id, $description );
		$stored  = Seo_Plugins::read( $seo['plugin'], $post_id );
		if ( $stored === $before ) {
			Kept::forget( $kept );
		} else {
			Kept::saved_text( $kept, $stored );
		}
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		// Marked only when added where there was none, or over a description marked already: an empty description removes
		// no other.
		if ( '' !== trim( $stored ) && ( '' === trim( $before ) || $added ) ) {
			update_post_meta( $post_id, self::ADDED_META, self::added_hash( $stored ) );
		} else {
			delete_post_meta( $post_id, self::ADDED_META );
		}

		return rest_ensure_response(
			array(
				'description' => $stored,
				'before'      => $before,
				'plugin'      => $seo['plugin'],
				'kept'        => $stored === $before ? '' : $kept,
			)
		);
	}

	/**
	 * Whether a post's description is marked as added by this route, unchanged.
	 *
	 * @param int    $post_id     The post's ID.
	 * @param string $description Its description.
	 * @return bool
	 */
	private static function added_here( $post_id, $description ) {
		$hash = get_post_meta( $post_id, self::ADDED_META, true );

		return '' !== trim( $description ) && is_string( $hash ) && '' !== $hash && hash_equals( $hash, self::added_hash( $description ) );
	}

	/**
	 * The hash that marks a description added by this route.
	 *
	 * @param string $description The description.
	 * @return string
	 */
	private static function added_hash( $description ) {
		return hash( 'sha256', trim( $description ) );
	}

	/**
	 * Checks the caller: a request LaminarFlow signed with the key of this site's connection (Signature::accepts()).
	 * 401 for any other, the same answer whatever was wrong.
	 *
	 * This is the authentication of every route but /signup. No capability is asked with current_user_can() because no
	 * WordPress user stands for LaminarFlow: there is none to have a capability, and a request that is also signed in as
	 * a user is refused. The caller is known by an HMAC-SHA256 over the method, the route, the query, a time, a number
	 * used once and the body; what it may then do is the route's own short list (reads, and content: Content_Routes),
	 * each object checked by the permission callback that calls this one.
	 *
	 * @param WP_REST_Request|null $request The request.
	 * @return true|WP_Error
	 */
	public static function bound( $request = null ) {
		self::no_page_cache();

		return Signature::accepts( $request ) ? true : self::forbidden();
	}

	/**
	 * Checks the caller of a write: bound(), and the administrator confirmed the account in the plugin.
	 *
	 * @param WP_REST_Request|null $request The request.
	 * @return true|WP_Error
	 */
	public static function may_write( $request = null ) {
		$bound = self::bound( $request );
		if ( true !== $bound ) {
			return $bound;
		}

		return Connection::confirmed() ? true : new WP_Error(
			'laminarflow_unconfirmed',
			__( 'Confirm your LaminarFlow account on the LaminarFlow page in WordPress first. Nothing was changed.', 'laminarflow' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The error for one of the site's own pages.
	 *
	 * @return WP_Error
	 */
	public static function own_page() {
		return new WP_Error(
			'laminarflow_own_page',
			__( 'This is one of the site’s own pages (home page, blog, privacy policy, shop pages), so nothing was changed.', 'laminarflow' ),
			array( 'status' => 422 )
		);
	}

	/**
	 * Who may read a description: the caller bound() accepts, for a published post, page or product of the type in the
	 * address, without a password, not made with a page builder and not a shop page.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_read_description( WP_REST_Request $request ) {
		$bound = self::bound( $request );
		if ( true !== $bound ) {
			return $bound;
		}
		$target = self::target( $request );
		$post   = $target['id'] ? get_post( $target['id'] ) : null;
		if ( ! $post instanceof \WP_Post || $post->post_type !== $target['type'] || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return new WP_Error(
				'laminarflow_not_found',
				__( 'There is no published post, page or product of this type with this ID.', 'laminarflow' ),
				array( 'status' => 404 )
			);
		}
		if ( '' !== Fixes::builder_of( $post->ID ) ) {
			return new WP_Error(
				'laminarflow_builder',
				__( 'This is made with a page builder, so nothing was changed.', 'laminarflow' ),
				array( 'status' => 422 )
			);
		}
		if ( Checkup::is_shop_page( $post ) ) {
			return self::own_page();
		}

		return true;
	}

	/**
	 * Who may write a description: as for reading it, when the SEO plugin's description can be written and the stored
	 * one reads as "expect" (409 otherwise).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_write_description( WP_REST_Request $request ) {
		$allowed = self::may_write( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$allowed = self::can_read_description( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$seo = Seo_Plugins::active();
		if ( ! $seo['writable'] ) {
			return self::no_seo_plugin( $seo );
		}
		$expect = $request->get_param( 'expect' );
		if ( ! is_string( $expect ) || trim( $expect ) !== trim( Seo_Plugins::read( $seo['plugin'], self::target( $request )['id'] ) ) ) {
			return new WP_Error(
				'laminarflow_changed',
				__( 'The description changed since LaminarFlow read it, so nothing was changed.', 'laminarflow' ),
				array( 'status' => 409 )
			);
		}

		return true;
	}

	/**
	 * The post the address names. Only the URL parameters are read: in get_param(), a body or query parameter of the
	 * same name comes first.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{type: string, id: int}
	 */
	private static function target( WP_REST_Request $request ) {
		$params = $request->get_url_params();

		return array(
			'type' => isset( $params['type'] ) && is_string( $params['type'] ) ? $params['type'] : '',
			'id'   => isset( $params['id'] ) && is_scalar( $params['id'] ) ? absint( $params['id'] ) : 0,
		);
	}

	/**
	 * Keeps page caches from storing an answer of these routes: WordPress's no-cache headers, and LiteSpeed Cache's own
	 * action. Every answer, accepted or refused alike, also carries this server's time (X-LaminarFlow-Now, what the
	 * Date header of any answer says): a signed request is refused when the two clocks differ by more than
	 * Signature::WINDOW seconds, and LaminarFlow can then tell the owner that the clock is the reason.
	 *
	 * @return void
	 */
	public static function no_page_cache() {
		if ( ! headers_sent() ) {
			nocache_headers();
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				header( 'X-LaminarFlow-Now: ' . time() );
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A hook of LiteSpeed Cache.
		do_action( 'litespeed_control_set_nocache', 'LaminarFlow: an answer for one request' );
	}

	/**
	 * The error for a caller the routes do not take: 401, the same whatever was wrong.
	 *
	 * @return WP_Error
	 */
	public static function forbidden() {
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'laminarflow' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * The error when no description can be written: 409, with the reason Seo_Plugins::active() gives.
	 *
	 * @param array $seo The result of Seo_Plugins::active().
	 * @return WP_Error
	 */
	private static function no_seo_plugin( array $seo ) {
		return new WP_Error(
			'laminarflow_no_seo_plugin',
			$seo['reason'],
			array( 'status' => 409 )
		);
	}
}
