<?php
/**
 * The signature of LaminarFlow's requests to the plugin's routes.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Checks that a request to the plugin's routes was signed by LaminarFlow with the key of this site's connection.
 *
 * No WordPress user is involved: a signed request is never signed in, and is refused when it is. The key (64
 * hexadecimal characters, made by LaminarFlow and given once to the plugin when the site is connected) works for
 * nothing else in WordPress. Each request carries its time, a number used once and the signature of its method, its
 * route and query, that time, that number and its body.
 */
final class Signature {

	/**
	 * Seconds a request's time may differ from the site's.
	 */
	const WINDOW = 300;

	/**
	 * Seconds the number of a request is remembered, so that the same request is not taken twice.
	 */
	const KEEP = 600;

	/**
	 * The option of the numbers of the requests taken in the last KEEP seconds, each with its time.
	 */
	const NONCES_OPTION = 'laminarflow_nonces';

	/**
	 * The query parameters a web server is known to add to every address by itself, which LaminarFlow never sent and so
	 * never signed: an old nginx rule for WordPress adds "q". None of them is read by WordPress.
	 */
	const SERVER_ADDED = array( 'q' );

	/**
	 * The option that keeps two requests from changing NONCES_OPTION at once.
	 */
	const LOCK_OPTION = 'laminarflow_nonces_lock';

	/**
	 * The verdict of each request of this PHP run: a request is checked once. The storage holds the request's object
	 * itself, so that no other object can take its place.
	 *
	 * @var \SplObjectStorage|null
	 */
	private static $checked = null;

	/**
	 * What is signed of a route and its query: the route, then "?" and the parameters sorted by name, each encoded.
	 * Null when a parameter is not a scalar.
	 *
	 * @param string $route The REST route, such as /laminarflow/v1/posts.
	 * @param array  $query The query parameters.
	 * @return string|null
	 */
	public static function target( $route, array $query ) {
		unset( $query['rest_route'] );
		ksort( $query, SORT_STRING );
		$pairs = array();
		foreach ( $query as $name => $value ) {
			if ( ! is_scalar( $value ) ) {
				return null;
			}
			$pairs[] = rawurlencode( (string) $name ) . '=' . rawurlencode( (string) $value );
		}

		return '/' . ltrim( (string) $route, '/' ) . ( $pairs ? '?' . implode( '&', $pairs ) : '' );
	}

	/**
	 * The signature LaminarFlow gives a request: HMAC-SHA256, with the key's 32 bytes, of the method, the target, the
	 * time, the number and the SHA-256 of the body, one per line. An empty string for a key of another shape.
	 *
	 * @param string $secret The key, 64 hexadecimal characters.
	 * @param string $method The method.
	 * @param string $target What target() gives.
	 * @param string $time   The time sent, in seconds.
	 * @param string $nonce  The number sent.
	 * @param string $body   The body as sent.
	 * @return string
	 */
	public static function of( $secret, $method, $target, $time, $nonce, $body ) {
		if ( ! is_string( $secret ) || 1 !== preg_match( '/^[0-9a-f]{64}\z/', $secret ) ) {
			return '';
		}

		return hash_hmac( 'sha256', strtoupper( (string) $method ) . "\n" . $target . "\n" . $time . "\n" . $nonce . "\n" . hash( 'sha256', (string) $body ), (string) hex2bin( $secret ) );
	}

	/**
	 * Whether what a request carries is a signature of it made with the key, at a time within WINDOW seconds of now.
	 * The number used once is not looked at here (accepts()).
	 *
	 * @param string      $secret    The key.
	 * @param string      $method    The method.
	 * @param string|null $target    What target() gives.
	 * @param mixed       $time      The time sent.
	 * @param mixed       $nonce     The number sent.
	 * @param mixed       $signature The signature sent.
	 * @param string      $body      The body as sent.
	 * @param int         $now       The site's time.
	 * @return bool
	 */
	public static function valid( $secret, $method, $target, $time, $nonce, $signature, $body, $now ) {
		if ( ! is_string( $target ) || ! is_string( $time ) || ! is_string( $nonce ) || ! is_string( $signature )
			|| 1 !== preg_match( '/^[0-9]{1,12}\z/', $time ) || 1 !== preg_match( '/^[0-9a-f]{32}\z/', $nonce ) || 1 !== preg_match( '/^[0-9a-f]{64}\z/', $signature ) ) {
			return false;
		}
		if ( abs( (int) $now - (int) $time ) > self::WINDOW ) {
			return false;
		}
		$expected = self::of( $secret, $method, $target, $time, $nonce, $body );

		return '' !== $expected && hash_equals( $expected, $signature );
	}

	/**
	 * Whether a request to the plugin's routes is LaminarFlow's: the site has a connection for this address with a
	 * key, nobody is signed in, the signature is valid() and its number was not seen in the last KEEP seconds.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool
	 */
	public static function accepts( $request ) {
		if ( ! $request instanceof \WP_REST_Request ) {
			return false;
		}
		if ( null === self::$checked ) {
			self::$checked = new \SplObjectStorage();
		}
		if ( ! self::$checked->contains( $request ) ) {
			self::$checked->attach( $request, self::check( $request ) );
		}

		return true === self::$checked[ $request ];
	}

	/**
	 * The check of accepts(). A request with a body is taken only as JSON, with no form field and no file: the signature
	 * covers the body's bytes, so WordPress must read them the one way LaminarFlow wrote them. The signature is first
	 * compared over the whole query, as LaminarFlow sends it. When that fails, once more without a parameter a web server
	 * added by itself (own_query()): a request accepted that way loses that parameter, for its route and for anything else
	 * that reads the address, before its route runs.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return bool
	 */
	private static function check( \WP_REST_Request $request ) {
		$secret = Connection::secret();
		if ( '' === $secret || is_multisite() || 0 !== get_current_user_id() ) {
			return false;
		}
		if ( ( '' !== (string) $request->get_body() && ! $request->is_json_content_type() ) || $request->get_body_params() || $request->get_file_params() ) {
			return false;
		}
		$nonce = $request->get_header( 'x_laminarflow_nonce' );
		$query = (array) $request->get_query_params();
		foreach ( array( $query, self::own_query( $request, $query ) ) as $signed ) {
			if ( null === $signed ) {
				continue;
			}
			$valid = self::valid(
				$secret,
				(string) $request->get_method(),
				self::target( (string) $request->get_route(), $signed ),
				$request->get_header( 'x_laminarflow_time' ),
				$nonce,
				$request->get_header( 'x_laminarflow_signature' ),
				(string) $request->get_body(),
				time()
			);
			if ( $valid ) {
				if ( ! self::first_use( (string) $nonce, time() ) ) {
					return false;
				}
				if ( $signed !== $query ) {
					$request->set_query_params( $signed );
					foreach ( array_keys( array_diff_key( $query, $signed ) ) as $added ) {
						unset( $_GET[ $added ], $_REQUEST[ $added ] );
					}
				}

				return true;
			}
		}

		return false;
	}

	/**
	 * A request's query without the parameter a web server added to the address by itself, or null: nothing was added,
	 * or something that is not one of SERVER_ADDED. Any other parameter that the route does not declare and that is not
	 * WordPress's own (a name that starts with "_": _fields, _method...) is never left out: unsigned, it refuses the
	 * request. So a parameter that WordPress or another plugin acts on (lang, p, s...) cannot ride on a signed request.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @param array            $query   Its query parameters.
	 * @return array|null
	 */
	private static function own_query( \WP_REST_Request $request, array $query ) {
		$attributes = $request->get_attributes();
		$declared   = isset( $attributes['args'] ) && is_array( $attributes['args'] ) ? $attributes['args'] : array();
		$own        = array();
		foreach ( $query as $name => $value ) {
			if ( isset( $declared[ $name ] ) || 'rest_route' === $name || 0 === strpos( (string) $name, '_' ) ) {
				$own[ $name ] = $value;
			} elseif ( ! in_array( (string) $name, self::SERVER_ADDED, true ) ) {
				return null;
			}
		}

		return count( $own ) === count( $query ) ? null : $own;
	}

	/**
	 * Takes from the list the numbers older than KEEP seconds; the list goes when none is left. Run by the daily task.
	 *
	 * @return void
	 */
	public static function prune() {
		$seen = get_option( self::NONCES_OPTION );
		if ( ! is_array( $seen ) ) {
			return;
		}
		$left = array();
		foreach ( $seen as $one => $at ) {
			if ( time() - (int) $at <= self::KEEP ) {
				$left[ $one ] = $at;
			}
		}
		if ( ! $left ) {
			delete_option( self::NONCES_OPTION );
		} elseif ( count( $left ) !== count( $seen ) ) {
			update_option( self::NONCES_OPTION, $left, false );
		}
	}

	/**
	 * Records the number of a request, and says whether it is its first use in the last KEEP seconds. One request at a
	 * time changes the list; older numbers leave it.
	 *
	 * @param string $nonce The number.
	 * @param int    $now   The site's time.
	 * @return bool
	 */
	private static function first_use( $nonce, $now ) {
		if ( ! Kept::wait( self::LOCK_OPTION, 5 ) ) {
			return false;
		}
		wp_cache_delete( self::NONCES_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$seen = get_option( self::NONCES_OPTION );
		$seen = is_array( $seen ) ? $seen : array();
		foreach ( $seen as $one => $at ) {
			if ( $now - (int) $at > self::KEEP ) {
				unset( $seen[ $one ] );
			}
		}
		$first = ! isset( $seen[ $nonce ] );
		if ( $first ) {
			$seen[ $nonce ] = $now;
			update_option( self::NONCES_OPTION, $seen, false );
		}
		delete_option( self::LOCK_OPTION );

		return $first;
	}
}
