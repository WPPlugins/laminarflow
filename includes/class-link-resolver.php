<?php
/**
 * Tells from WordPress's own data whether a link of the site leads somewhere.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Tells what WordPress would show for a link of the site, from its posts, terms, users and rewrite rules, the files on
 * the disk and the Redirection plugin's table. No link is requested, so a redirect set anywhere else is not seen. A
 * link to another site is not judged, but unreachable() tells the addresses no visitor can reach.
 */
final class Link_Resolver {

	/**
	 * The link leads somewhere, or is not judged.
	 */
	const OK = '';

	/**
	 * The link leads to a page that does not exist.
	 */
	const MISSING = 'missing';

	/**
	 * The link leads to a page that is not published (a draft, pending, scheduled).
	 */
	const DRAFT = 'draft';

	/**
	 * The link leads to a private page.
	 */
	const PRIVATE_PAGE = 'private';

	/**
	 * The link leads to a page in the trash.
	 */
	const TRASH = 'trash';

	/**
	 * The link leads to a file that is not on the disk.
	 */
	const FILE = 'file';

	/**
	 * The link leads to an address no visitor can reach (the visitor's own computer, a private network).
	 */
	const UNREACHABLE = 'unreachable';

	/**
	 * Whether an address of another host than the site's is localhost, a name under .localhost, or a loopback,
	 * link-local or private IP address.
	 *
	 * @param string $url The address as written.
	 * @return bool
	 */
	public static function unreachable( $url ) {
		$absolute = self::absolute( $url );
		if ( '' === $absolute || self::host_of( $absolute ) === self::host_of( home_url( '/' ) ) ) {
			return false;
		}
		$host = trim( strtolower( (string) wp_parse_url( $absolute, PHP_URL_HOST ) ), '[]' );
		if ( '' === $host ) {
			return false;
		}
		if ( 'localhost' === $host || '.localhost' === substr( $host, -10 ) ) {
			return true;
		}
		if ( false === filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$host = (string) preg_replace( '/^::ffff:/', '', $host );
		if ( in_array( $host, array( '::1', '::', '0.0.0.0' ), true ) || 0 === strpos( $host, '127.' ) || 0 === strpos( $host, '169.254.' ) || preg_match( '/^fe[89ab][0-9a-f]:/', $host ) ) {
			return true;
		}

		return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE );
	}

	/**
	 * The paths WordPress answers without a post: a link to one is OK.
	 */
	const SYSTEM_PATHS = '#^(wp-admin|wp-login\.php|wp-json|wp-cron\.php|xmlrpc\.php|wp-signup\.php|wp-activate\.php|wp-comments-post\.php|wp-sitemap|sitemap|robots\.txt|feed|comments/feed|favicon\.ico)(/|\.|$|\?)#i';

	/**
	 * Whether an address has the host (without "www.") and the port of the home page.
	 *
	 * @param string $url An address, absolute or starting with one slash.
	 * @return bool
	 */
	public static function is_own( $url ) {
		$absolute = self::absolute( $url );

		return '' !== $absolute && self::host_of( $absolute ) === self::host_of( home_url( '/' ) );
	}

	/**
	 * The most redirects of the Redirection plugin followed from one link.
	 */
	const MAX_HOPS = 3;

	/**
	 * Why a link of the site leads nowhere (a constant of this class), or OK.
	 *
	 * @param string $url The address as written in the page.
	 * @return string
	 */
	public static function resolve( $url ) {
		return self::resolve_from( $url, 0 );
	}

	/**
	 * The verdict of resolve_here(); when it is not OK, the verdict on where the Redirection plugin sends the visitor,
	 * if it does.
	 *
	 * @param string $url  The address as written.
	 * @param int    $hops Redirects followed to get here.
	 * @return string
	 */
	private static function resolve_from( $url, $hops ) {
		$reason = self::resolve_here( $url );
		if ( self::OK === $reason || $hops >= self::MAX_HOPS ) {
			return $reason;
		}
		$sent = self::redirected( self::absolute( $url ), $hops );

		return null === $sent ? $reason : $sent;
	}

	/**
	 * What WordPress itself shows for a link of the site: why it leads nowhere, or OK.
	 *
	 * @param string $url The address as written.
	 * @return string
	 */
	private static function resolve_here( $url ) {
		$absolute = self::absolute( $url );
		if ( '' === $absolute || self::host_of( $absolute ) !== self::host_of( home_url( '/' ) ) ) {
			return self::OK;
		}

		$path      = (string) wp_parse_url( $absolute, PHP_URL_PATH );
		$query     = (string) wp_parse_url( $absolute, PHP_URL_QUERY );
		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home_path = '' === $home_path ? '/' : trailingslashit( $home_path );
		if ( 0 !== strpos( trailingslashit( $path ), $home_path ) && 0 !== strpos( $path, $home_path ) ) {
			// Outside WordPress's own folder: another application on the same host.
			return self::OK;
		}
		if ( self::other_site( $absolute ) ) {
			return self::OK;
		}
		$request = trim( rawurldecode( (string) substr( $path, strlen( $home_path ) ) ), '/' );

		// "index.php" is the home page, and "index.php/a-page/" that page, unless the permalinks start with index.php.
		if ( 'index.php' === strtolower( $request ) ) {
			$request = '';
		} elseif ( 0 === stripos( $request, 'index.php/' ) && ! ( $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite && $GLOBALS['wp_rewrite']->using_index_permalinks() ) ) {
			$request = trim( substr( $request, strlen( 'index.php/' ) ), '/' );
		}

		if ( '' !== $request && preg_match( self::SYSTEM_PATHS, $request ) ) {
			return self::OK;
		}

		// The web server serves a file or a folder on the disk without asking WordPress.
		if ( '' !== $request && self::on_disk( $request ) ) {
			return self::OK;
		}

		$vars = array();
		if ( '' !== $query ) {
			parse_str( $query, $vars );
		}

		// A file, unless a rewrite rule that names no post answers it (an XML sitemap).
		if ( preg_match( '/\.([a-z0-9]{1,5})$/i', $request, $extension ) && ! in_array( strtolower( $extension[1] ), array( 'php', 'html', 'htm' ), true ) ) {
			if ( self::file_exists_for( $absolute ) || self::served_elsewhere( $absolute ) ) {
				return self::OK;
			}
			$matched = self::match_rule( $request );

			return is_array( $matched ) && ! self::names_a_post( $matched ) ? self::OK : self::FILE;
		}

		if ( '' === $request ) {
			// The home page, or a plain address such as ?p=12 or ?cat=3.
			return self::check_rewrite_vars( $vars );
		}

		$post_id = url_to_postid( $absolute );
		if ( $post_id > 0 ) {
			return self::post_status_reason( $post_id );
		}

		return self::resolve_by_rewrite( $request, $vars );
	}

	/**
	 * The verdict on where the Redirection plugin sends a visitor of an address, read from its table: MISSING for an
	 * error it answers, OK for a redirect that depends on the visitor, null when no redirect takes the address.
	 *
	 * @param string $absolute The absolute address.
	 * @param int    $hops     Redirects followed to get here.
	 * @return string|null
	 */
	private static function redirected( $absolute, $hops ) {
		global $wpdb;

		if ( '' === $absolute || ! defined( 'REDIRECTION_FILE' ) ) {
			return null;
		}
		// The path in the form of the table's match_url: no last slash, encoded but for a few characters, lower case.
		$path  = (string) wp_parse_url( $absolute, PHP_URL_PATH );
		$query = (string) wp_parse_url( $absolute, PHP_URL_QUERY );
		$plain = urldecode( '' === $path ? '/' : $path );
		$match = '/' === $plain ? $plain : (string) preg_replace( '@/$@', '', $plain );
		$match = rawurlencode( $match );
		foreach ( array( '/', ':', '[', ']', '@', '~', ',', '(', ')', ';' ) as $char ) {
			$match = str_replace( rawurlencode( $char ), $char, $match );
		}
		$match = function_exists( 'mb_strtolower' ) ? mb_strtolower( $match, 'UTF-8' ) : strtolower( $match );
		$match = '' === $match ? '/' : $match;

		$suppressed = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a live read.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT url, match_data, match_type, action_type, action_data, regex FROM {$wpdb->prefix}redirection_items WHERE match_url IN (%s, 'regex') AND status = 'enabled' ORDER BY regex, position, id", $match ) );
		$wpdb->suppress_errors( $suppressed );
		if ( ! is_array( $rows ) || ! $rows ) {
			return null;
		}

		$options  = get_option( 'redirection_options' );
		$defaults = is_array( $options ) ? $options : array();
		$asked    = $plain . ( '' !== $query ? '?' . $query : '' );
		foreach ( $rows as $row ) {
			$data   = json_decode( (string) $row->match_data, true );
			$source = is_array( $data ) && isset( $data['source'] ) && is_array( $data['source'] ) ? $data['source'] : array();
			$flag   = isset( $source['flag_query'] ) ? $source['flag_query'] : ( isset( $defaults['flag_query'] ) ? $defaults['flag_query'] : 'exact' );
			$target = is_string( $row->action_data ) ? $row->action_data : '';

			if ( (int) $row->regex ) {
				$pattern = '@' . str_replace( '@', '\\@', (string) $row->url ) . '@i';
				if ( ! self::compiles( $pattern ) || 1 !== preg_match( $pattern, $asked ) ) {
					continue;
				}
				$target = (string) preg_replace( $pattern, $target, $asked );
			} elseif ( ! in_array( $flag, array( 'ignore', 'pass' ), true ) ) {
				// The redirect takes the address only with the same query.
				parse_str( $query, $wanted );
				parse_str( (string) wp_parse_url( (string) $row->url, PHP_URL_QUERY ), $written );
				ksort( $wanted );
				ksort( $written );
				if ( $wanted !== $written ) {
					continue;
				}
			}

			if ( 'url' !== $row->match_type ) {
				// The redirect depends on the visitor (signed in, the browser, the language).
				return self::OK;
			}
			switch ( $row->action_type ) {
				case 'nothing':
					continue 2;
				case 'error':
					return self::MISSING;
				case 'url':
				case 'pass':
					$next = self::absolute( $target );
					if ( '' === $next || ! self::is_own( $next ) ) {
						return self::OK;
					}

					return self::resolve_from( $next, $hops + 1 );
			}

			return self::OK;
		}

		return null;
	}

	/**
	 * An address made absolute against the home page, or an empty string for what is not a web address (an anchor,
	 * mailto:, tel:, a relative path).
	 *
	 * @param string $url The address as written.
	 * @return string
	 */
	public static function absolute( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url || '#' === $url[0] ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $url;
		}
		if ( '/' === $url[0] ) {
			$scheme = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
			$host   = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
			$port   = wp_parse_url( home_url( '/' ), PHP_URL_PORT );

			return $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . $url;
		}
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * Whether an address of this host belongs to another site of a network of sites in folders, as get_site_by_path()
	 * tells.
	 *
	 * @param string $absolute The absolute address.
	 * @return bool
	 */
	private static function other_site( $absolute ) {
		if ( ! is_multisite() || is_subdomain_install() ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $absolute, PHP_URL_HOST ) );
		$port = wp_parse_url( $absolute, PHP_URL_PORT );
		$path = (string) wp_parse_url( $absolute, PHP_URL_PATH );
		$site = get_site_by_path( $host . ( $port ? ':' . $port : '' ), '' === $path ? '/' : $path );

		return $site instanceof \WP_Site && get_current_blog_id() !== (int) $site->blog_id;
	}

	/**
	 * The host of an address with its port, in lower case, without "www.".
	 *
	 * @param string $url An absolute address.
	 * @return string
	 */
	private static function host_of( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$port = wp_parse_url( $url, PHP_URL_PORT );

		return preg_replace( '/^www\./', '', $host ) . ( $port ? ':' . $port : '' );
	}

	/**
	 * Why a visitor cannot see a post, or OK when it is published and its type has pages.
	 *
	 * @param int $post_id The post's ID.
	 * @return string
	 */
	private static function post_status_reason( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return self::MISSING;
		}
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			// A pattern, a menu or a template has no page.
			return self::MISSING;
		}
		$status = $post->post_status;
		if ( 'inherit' === $status ) {
			// An attachment has the status of its post, or is published when it has none.
			$status = $post->post_parent ? get_post_status( $post->post_parent ) : 'publish';
		}

		if ( 'publish' === $status ) {
			return self::OK;
		}
		if ( 'private' === $status ) {
			return self::PRIVATE_PAGE;
		}
		if ( 'trash' === $status ) {
			return self::TRASH;
		}

		return is_string( $status ) && '' !== $status ? self::DRAFT : self::MISSING;
	}

	/**
	 * The verdict on the query variables of a plain address: a post's (p, page_id, attachment_id), a category's, an
	 * author's, else an archive's.
	 *
	 * @param array $vars The query variables.
	 * @return string
	 */
	private static function check_query_vars( array $vars ) {
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
			if ( isset( $vars[ $key ] ) && is_scalar( $vars[ $key ] ) && absint( $vars[ $key ] ) > 0 ) {
				return self::post_status_reason( absint( $vars[ $key ] ) );
			}
		}
		if ( isset( $vars['cat'] ) && is_scalar( $vars['cat'] ) && absint( $vars['cat'] ) > 0 ) {
			return term_exists( absint( $vars['cat'] ), 'category' ) ? self::OK : self::MISSING;
		}
		if ( isset( $vars['author'] ) && is_scalar( $vars['author'] ) && absint( $vars['author'] ) > 0 ) {
			return get_userdata( absint( $vars['author'] ) ) ? self::OK : self::MISSING;
		}

		return self::check_archive_vars( $vars );
	}

	/**
	 * The verdict on a path by the rewrite rule that matches it; MISSING when none does.
	 *
	 * @param string $request The path below the home page, without slashes around it.
	 * @param array  $vars    The query variables of the address.
	 * @return string
	 */
	private static function resolve_by_rewrite( $request, array $vars ) {
		$parsed = self::match_rule( $request );

		return is_array( $parsed ) ? self::check_rewrite_vars( array_merge( $vars, $parsed ) ) : self::MISSING;
	}

	/**
	 * The query variables of the first rewrite rule that matches a path, chosen as WP::parse_request() chooses it: with
	 * verbose page rules, a page rule counts only when its page exists. Null without a match.
	 *
	 * @param string $request The path below the home page, without slashes around it.
	 * @return array|null
	 */
	private static function match_rule( $request ) {
		global $wp_rewrite;

		$rules = $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite->wp_rewrite_rules() : array();
		if ( ! is_array( $rules ) || ! $rules ) {
			return null;
		}

		foreach ( $rules as $match => $query ) {
			if ( ! preg_match( "#^$match#", $request, $matches ) ) {
				continue;
			}
			if ( $wp_rewrite->use_verbose_page_rules && preg_match( '/pagename=\$matches\[([0-9]+)\]/', $query, $varmatch ) ) {
				$page = isset( $matches[ $varmatch[1] ] ) ? get_page_by_path( $matches[ $varmatch[1] ] ) : null;
				if ( ! $page ) {
					continue;
				}
				$status = get_post_status_object( $page->post_status );
				if ( ! $status || ( ! $status->public && ! $status->protected && ! $status->private && $status->exclude_from_search ) ) {
					continue;
				}
			}
			$query  = preg_replace( '!^.+\?!', '', $query );
			$query  = addslashes( \WP_MatchesMapRegex::apply( $query, $matches ) );
			$parsed = array();
			parse_str( $query, $parsed );

			return $parsed;
		}

		return null;
	}

	/**
	 * Whether some query variables name a post, a page or an attachment.
	 *
	 * @param array $vars The query variables.
	 * @return bool
	 */
	private static function names_a_post( array $vars ) {
		$keys = array( 'pagename', 'name', 'attachment', 'p', 'page_id', 'attachment_id' );
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( $type->query_var ) {
				$keys[] = $type->query_var;
			}
		}

		return (bool) array_intersect( $keys, array_keys( $vars ) );
	}

	/**
	 * The verdict on the query variables of a rewrite rule or of a plain address.
	 *
	 * @param array $vars The query variables.
	 * @return string
	 */
	private static function check_rewrite_vars( array $vars ) {
		$vars = array_map(
			static function ( $value ) {
				return is_scalar( $value ) ? stripslashes( (string) $value ) : '';
			},
			$vars
		);

		if ( isset( $vars['error'] ) && '404' === $vars['error'] ) {
			return self::MISSING;
		}

		// A post type's own variable (product=a-loaf) names a post of that type, as in WP::parse_request().
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( $type->query_var && isset( $vars[ $type->query_var ] ) && '' !== $vars[ $type->query_var ] && empty( $vars['name'] ) ) {
				$vars['post_type'] = $type->name;
				$vars['name']      = $vars[ $type->query_var ];
				break;
			}
		}

		$post_type = isset( $vars['post_type'] ) && '' !== $vars['post_type'] ? $vars['post_type'] : '';
		if ( isset( $vars['pagename'] ) && '' !== $vars['pagename'] ) {
			$reason = self::page_by_path( $vars['pagename'], $post_type ? $post_type : 'page' );
			if ( self::MISSING !== $reason ) {
				return $reason;
			}
			// As in WP_Query::get_posts(), the last part of the path is then taken for a post's name.
			$vars['name'] = sanitize_title_for_query( wp_basename( $vars['pagename'] ) );

			return self::sent_on( $vars, $post_type ? $post_type : 'page' );
		}
		if ( isset( $vars['attachment'] ) && '' !== $vars['attachment'] ) {
			$reason = self::page_by_path( $vars['attachment'], 'attachment' );
			if ( self::MISSING !== $reason ) {
				return $reason;
			}
			// As in WP_Query::get_posts(), the attachment's name is then taken for a post's name.
			$vars['name'] = sanitize_title_for_query( wp_basename( $vars['attachment'] ) );

			return self::sent_on( $vars, 'attachment' );
		}
		if ( isset( $vars['name'] ) && '' !== $vars['name'] ) {
			$reason = self::page_by_path( $vars['name'], $post_type ? $post_type : 'post' );

			return self::MISSING === $reason ? self::sent_on( $vars, $post_type ? $post_type : 'post' ) : $reason;
		}

		return self::check_query_vars( $vars );
	}

	/**
	 * The verdict on the address of a post that is not found: that of the post that had this slug before, OK when the
	 * guess of redirect_guess_404_permalink() has the same slug, else TRASH or MISSING.
	 *
	 * @param array  $vars The query variables (name, and year, monthnum and day for a dated address).
	 * @param string $type The post type.
	 * @return string
	 */
	private static function sent_on( array $vars, $type ) {
		global $wpdb;

		$name = (string) $vars['name'];
		$date = array();
		foreach ( array( 'year', 'monthnum', 'day' ) as $key ) {
			if ( ! empty( $vars[ $key ] ) ) {
				$date[ $key ] = (int) $vars[ $key ];
			}
		}

		if ( post_type_exists( $type ) && ! is_post_type_hierarchical( $type ) ) {
			$old = get_posts(
				array_merge(
					array(
						'post_type'   => $type,
						'post_status' => 'any',
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WordPress keeps old slugs in this meta.
						'meta_key'    => '_wp_old_slug',
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The same.
						'meta_value'  => $name,
						'numberposts' => 1,
						'fields'      => 'ids',
					),
					$date
				)
			);
			if ( $old ) {
				return self::post_status_reason( (int) $old[0] );
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		if ( false !== apply_filters( 'do_redirect_guess_404_permalink', true ) ) {
			$types    = array_filter( get_post_types( array( 'exclude_from_search' => false ) ), 'is_post_type_viewable' );
			$statuses = array_filter( get_post_stati(), 'is_post_status_viewable' );
			if ( ! empty( $vars['post_type'] ) ) {
				$types = in_array( $type, $types, true ) ? array( $type ) : array();
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The same.
			$strict   = apply_filters( 'strict_redirect_guess_404_permalink', false );
			$types    = array_values( $types );
			$statuses = array_values( $statuses );
			$year     = isset( $date['year'] ) ? $date['year'] : 0;
			$month    = isset( $date['monthnum'] ) ? $date['monthnum'] : 0;
			$day      = isset( $date['day'] ) ? $date['day'] : 0;
			if ( $types && $statuses ) {
				// The query of redirect_guess_404_permalink(), which reads the current request only.
				// A part of the date left at 0 matches any date.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a live read.
				$guess = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT post_name FROM {$wpdb->posts} WHERE post_name LIKE %s AND ( %d = 0 OR YEAR(post_date) = %d ) AND ( %d = 0 OR MONTH(post_date) = %d ) AND ( %d = 0 OR DAYOFMONTH(post_date) = %d ) AND post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') LIMIT 1',
						array_merge( array( $wpdb->esc_like( $name ) . ( $strict ? '' : '%' ), $year, $year, $month, $month, $day, $day ), $types, $statuses )
					)
				);
				// A slug that only starts with the missing one is another page.
				if ( null !== $guess && '' !== (string) $guess && ! self::lengthened( $name, (string) $guess ) ) {
					return self::OK;
				}
			}
		}

		$slugs   = explode( '/', trim( $name, '/' ) );
		$trashed = get_posts(
			array(
				'name'        => sanitize_title( (string) end( $slugs ) ) . '__trashed',
				'post_type'   => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status' => 'trash',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);

		return $trashed ? self::TRASH : self::MISSING;
	}

	/**
	 * Whether the last part of an address starts with the last part of another one and goes on ("a-page-2" for
	 * "a-page").
	 *
	 * @param string $dead The missing address, or its last part.
	 * @param string $live The other address, or its slug.
	 * @return bool
	 */
	public static function lengthened( $dead, $live ) {
		$last = static function ( $url ) {
			$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );

			$name = rawurldecode( basename( rtrim( $path, '/' ) ) );

			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
		};
		$from = $last( $dead );
		$to   = $last( $live );

		return '' !== $from && $to !== $from && 0 === strpos( $to, $from );
	}

	/**
	 * The verdict on a category's, a tag's, a term's, an author's or a post type's archive. OK for anything else (a
	 * date, a feed, a search).
	 *
	 * @param array $vars The query variables.
	 * @return string
	 */
	private static function check_archive_vars( array $vars ) {
		if ( isset( $vars['category_name'] ) && is_string( $vars['category_name'] ) && '' !== $vars['category_name'] ) {
			return get_category_by_path( $vars['category_name'], false ) ? self::OK : self::MISSING;
		}
		if ( isset( $vars['tag'] ) && is_string( $vars['tag'] ) && '' !== $vars['tag'] ) {
			return term_exists( sanitize_title( $vars['tag'] ), 'post_tag' ) ? self::OK : self::MISSING;
		}
		if ( isset( $vars['author_name'] ) && is_string( $vars['author_name'] ) && '' !== $vars['author_name'] ) {
			return get_user_by( 'slug', sanitize_title( $vars['author_name'] ) ) ? self::OK : self::MISSING;
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$key = $taxonomy->query_var;
			if ( $key && isset( $vars[ $key ] ) && is_string( $vars[ $key ] ) && '' !== $vars[ $key ] ) {
				$slugs = explode( '/', $vars[ $key ] );

				return term_exists( sanitize_title( (string) end( $slugs ) ), $taxonomy->name ) ? self::OK : self::MISSING;
			}
		}
		if ( isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) && '' !== $vars['post_type'] ) {
			$type = get_post_type_object( $vars['post_type'] );

			return $type && $type->has_archive ? self::OK : self::MISSING;
		}

		return self::OK;
	}

	/**
	 * The verdict on the post of a type found by its path or slug; when there is none, TRASH if the trash has one with
	 * that slug, else MISSING.
	 *
	 * @param string $path The path or slug.
	 * @param string $type The post type.
	 * @return string
	 */
	private static function page_by_path( $path, $type ) {
		if ( ! post_type_exists( $type ) ) {
			return self::MISSING;
		}
		$path = trim( (string) $path, '/' );
		$post = get_page_by_path( $path, OBJECT, $type );
		if ( $post instanceof \WP_Post ) {
			return self::post_status_reason( $post->ID );
		}

		// WordPress adds "__trashed" to the slug of a post it puts in the trash.
		$slugs   = explode( '/', $path );
		$trashed = get_posts(
			array(
				'name'        => sanitize_title( (string) end( $slugs ) ) . '__trashed',
				'post_type'   => $type,
				'post_status' => 'trash',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);

		return $trashed ? self::TRASH : self::MISSING;
	}

	/**
	 * Whether the file an address names is on the disk, in the uploads, in wp-content or in WordPress's own folder.
	 * True for an address outside them, or with "..".
	 *
	 * @param string $url The absolute address.
	 * @return bool
	 */
	private static function file_exists_for( $url ) {
		$uploads = wp_get_upload_dir();
		$places  = array(
			array( isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '', isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '' ),
			array( content_url(), WP_CONTENT_DIR ),
			array( site_url(), ABSPATH ),
		);
		$wanted  = self::without_scheme( strtok( $url, '?#' ) );

		foreach ( $places as $place ) {
			list( $base_url, $base_dir ) = $place;
			if ( '' === $base_url || '' === $base_dir ) {
				continue;
			}
			$base = trailingslashit( self::without_scheme( $base_url ) );
			if ( 0 !== strpos( $wanted, $base ) ) {
				continue;
			}
			$relative = rawurldecode( substr( $wanted, strlen( $base ) ) );
			if ( false !== strpos( $relative, '..' ) || false !== strpos( $relative, "\0" ) ) {
				return true;
			}

			return file_exists( trailingslashit( $base_dir ) . $relative );
		}

		return true;
	}

	/**
	 * Whether an address is that of a media library item WordPress serves from another host, as with an offload plugin.
	 *
	 * @param string $url The absolute address.
	 * @return bool
	 */
	private static function served_elsewhere( $url ) {
		$id     = self::attachment_id( $url );
		$served = $id ? (string) wp_get_attachment_url( $id ) : '';

		return '' !== $served && ! self::is_own( $served );
	}

	/**
	 * The ID of the media library item an address shows, by its file, a size of it or its "-scaled" file, or 0.
	 *
	 * @param string $url The absolute address.
	 * @return int
	 */
	public static function attachment_id( $url ) {
		$url = (string) strtok( (string) $url, '?#' );
		if ( '' === $url ) {
			return 0;
		}
		$id = (int) attachment_url_to_postid( $url );
		if ( ! $id ) {
			$original = (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $url );
			if ( $original !== $url ) {
				$id = (int) attachment_url_to_postid( $original );
				if ( ! $id ) {
					$id = (int) attachment_url_to_postid( (string) preg_replace( '/(?=\.[a-z0-9]+$)/i', '-scaled', $original, 1 ) );
				}
			}
		}

		return $id;
	}

	/**
	 * Whether a path below the home page is a file or a folder on the disk, in the folder of the home page: WordPress's
	 * own, or the one above it. False for a path with "..".
	 *
	 * @param string $request The path below the home page, decoded, without slashes around it.
	 * @return bool
	 */
	private static function on_disk( $request ) {
		if ( false !== strpos( $request, '..' ) || false !== strpos( $request, "\0" ) ) {
			return false;
		}
		$root = ABSPATH;
		$home = strtolower( untrailingslashit( set_url_scheme( (string) get_option( 'home' ), 'http' ) ) );
		$site = strtolower( untrailingslashit( set_url_scheme( (string) get_option( 'siteurl' ), 'http' ) ) );
		if ( '' !== $home && $home !== $site && 0 === strpos( $site, $home . '/' ) ) {
			// WordPress in a folder of its own, the home page in the folder above it.
			$below = trailingslashit( substr( $site, strlen( $home ) + 1 ) );
			$root  = str_replace( '\\', '/', ABSPATH );
			if ( strlen( $root ) > strlen( $below ) && strtolower( substr( $root, -strlen( $below ) ) ) === $below ) {
				$root = substr( $root, 0, -strlen( $below ) );
			}
		}

		return file_exists( trailingslashit( $root ) . $request );
	}

	/**
	 * An address without its scheme and "www.", its host in lower case, to compare two addresses.
	 *
	 * @param string $url The address.
	 * @return string
	 */
	private static function without_scheme( $url ) {
		$url = (string) preg_replace( '#^https?://#i', '', (string) $url );
		$url = (string) preg_replace( '#^www\.#i', '', $url );
		$cut = strpos( $url, '/' );

		return false === $cut ? strtolower( $url ) : strtolower( substr( $url, 0, $cut ) ) . substr( $url, $cut );
	}

	/**
	 * Whether PHP can compile a regular expression, tried on an empty text. The warning of one that does not compile is
	 * caught.
	 *
	 * @param string $pattern The pattern, with its delimiters.
	 * @return bool
	 */
	private static function compiles( $pattern ) {
		$failed = false;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored after the one preg_match().
		set_error_handler(
			static function () use ( &$failed ) {
				$failed = true;

				return true;
			}
		);
		$result = preg_match( $pattern, '' );
		restore_error_handler();

		return ! $failed && false !== $result;
	}
}
