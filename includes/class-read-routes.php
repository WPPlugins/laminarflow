<?php
/**
 * The REST routes LaminarFlow reads the site through.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only routes for LaminarFlow's signed requests (Signature): the site's name and address, its published posts,
 * pages and products without a password, its media library, its categories and tags. Nothing is changed here. Of a
 * post, page or product that is not published, only its ID and its status are given, unless it is an article the
 * plugin added for LaminarFlow.
 */
final class Read_Routes {

	/**
	 * The list routes and the post type of each.
	 */
	const LISTS = array(
		'posts'    => 'post',
		'pages'    => 'page',
		'products' => 'product',
	);

	/**
	 * The files of the media library the routes list: pictures, and the documents a link of a page may lead to.
	 */
	const MEDIA_TYPES = array( 'image', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet', 'application/zip', 'text/plain', 'text/csv', 'audio/mpeg', 'video/mp4' );

	/**
	 * Registers the routes. Each permission callback is Rest_Controller::bound(): a signed request of LaminarFlow.
	 *
	 * @return void
	 */
	public static function register() {
		$namespace = Rest_Controller::ROUTE_NAMESPACE;
		$bound     = array( Rest_Controller::class, 'bound' );
		$whole     = array(
			'type'              => 'integer',
			'minimum'           => 0,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'absint',
		);
		$paging    = array(
			'per_page' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'maximum'           => 100,
				'default'           => 10,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
			'page'     => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'default'           => 1,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
			'order'    => array(
				'type'              => 'string',
				'enum'              => array( 'asc', 'desc' ),
				'default'           => 'desc',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
			),
		);
		$ids       = array(
			'type'              => 'string',
			'pattern'           => '^[0-9]+(,[0-9]+)*$',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		);
		$one       = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'required'          => true,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			$namespace,
			'/site',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'site' ),
				'permission_callback' => $bound,
			)
		);
		$kinds = implode( '|', array_keys( self::LISTS ) );
		register_rest_route(
			$namespace,
			'/(?P<kind>' . $kinds . ')',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'items' ),
				'permission_callback' => $bound,
				'args'                => $paging + array(
					'offset'  => $whole,
					'include' => $ids,
					'orderby' => array(
						'type'              => 'string',
						'enum'              => array( 'date', 'modified', 'menu_order', 'include', 'title', 'id' ),
						'default'           => 'date',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
		register_rest_route(
			$namespace,
			'/(?P<kind>' . $kinds . ')/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'item' ),
				'permission_callback' => $bound,
				'args'                => $one,
			)
		);
		register_rest_route(
			$namespace,
			'/media',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'media' ),
				'permission_callback' => $bound,
				'args'                => $paging + array(
					'include'    => $ids,
					'parent'     => $whole,
					'search'     => array(
						'type'              => 'string',
						'maxLength'         => 200,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'media_type' => array(
						'type'              => 'string',
						'enum'              => array( 'image' ),
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
		// POST /media/{id}, which saves an alt text, is Content_Routes's.
		register_rest_route(
			$namespace,
			'/media/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'media_item' ),
				'permission_callback' => $bound,
				'args'                => $one,
			)
		);
		foreach ( array(
			'categories' => 'category',
			'tags'       => 'post_tag',
		) as $route => $taxonomy ) {
			register_rest_route(
				$namespace,
				'/' . $route,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static function ( WP_REST_Request $request ) use ( $taxonomy ) {
						return self::terms( $request, $taxonomy );
					},
					'permission_callback' => $bound,
					'args'                => $paging + array(
						'orderby'    => array(
							'type'              => 'string',
							'enum'              => array( 'count', 'name', 'id' ),
							'default'           => 'name',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_key',
						),
						'hide_empty' => array(
							'type'              => 'string',
							'enum'              => array( 'true', 'false' ),
							'default'           => 'false',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_key',
						),
					),
				)
			);
		}
	}

	/**
	 * GET /site: the site's name, tagline and addresses, the namespaces of its REST API, and of WooCommerce's product
	 * type whether it exists and the address of its archive.
	 *
	 * @return \WP_REST_Response
	 */
	public static function site() {
		$product = get_post_type_object( 'product' );

		return rest_ensure_response(
			array(
				'name'        => (string) get_option( 'blogname' ),
				'description' => (string) get_option( 'blogdescription' ),
				'url'         => (string) get_option( 'siteurl' ),
				'home'        => (string) home_url(),
				'namespaces'  => array_values( array_map( 'strval', (array) rest_get_server()->get_namespaces() ) ),
				'product'     => $product ? array(
					'rest_base'   => 'product',
					'has_archive' => is_string( $product->has_archive ) ? $product->has_archive : (bool) $product->has_archive,
				) : null,
			)
		);
	}

	/**
	 * The post type of a request's route, or an empty string when the site has no such type.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string
	 */
	private static function type_of( WP_REST_Request $request ) {
		$params = $request->get_url_params();
		$kind   = isset( $params['kind'] ) && is_string( $params['kind'] ) ? $params['kind'] : '';
		$type   = isset( self::LISTS[ $kind ] ) ? self::LISTS[ $kind ] : '';

		return '' !== $type && post_type_exists( $type ) ? $type : '';
	}

	/**
	 * Whether a request asks for the content as visitors get it: no "_fields", or one that names the content.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool
	 */
	private static function wants_rendered( WP_REST_Request $request ) {
		$fields = wp_parse_list( $request->get_param( '_fields' ) );

		return ! $fields || rest_is_field_included( 'content.rendered', $fields );
	}

	/**
	 * GET /posts, /pages, /products: the published ones without a password, a page of them, with the totals in
	 * WordPress's headers.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function items( WP_REST_Request $request ) {
		$type = self::type_of( $request );
		if ( '' === $type ) {
			return self::listed( array(), 0, 1 );
		}
		$per     = max( 1, min( 100, absint( $request->get_param( 'per_page' ) ) ) );
		$page    = max( 1, absint( $request->get_param( 'page' ) ) );
		$orderby = (string) $request->get_param( 'orderby' );
		$orders  = array(
			'include' => 'post__in',
			'id'      => 'ID',
		);
		$args    = array(
			'post_type'           => $type,
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => $per,
			'paged'               => $page,
			'orderby'             => isset( $orders[ $orderby ] ) ? $orders[ $orderby ] : $orderby,
			'order'               => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC',
			'ignore_sticky_posts' => true,
		);
		$include = self::ids( $request->get_param( 'include' ) );
		if ( null !== $request->get_param( 'include' ) ) {
			$args['post__in'] = $include ? $include : array( 0 );
		}
		$offset = $request->get_param( 'offset' );
		if ( null !== $offset ) {
			$args['offset'] = absint( $offset );
		}
		$query = new \WP_Query( $args );
		$total = (int) $query->found_posts;
		if ( $total < 1 && $page > 1 && null === $offset ) {
			// WordPress counts nothing for a page that holds nothing: counted again from the first page, as its own lists do.
			$count = new \WP_Query(
				array_merge(
					$args,
					array(
						'paged'          => 1,
						'posts_per_page' => 1,
						'fields'         => 'ids',
					)
				)
			);
			$total = (int) $count->found_posts;
		}
		$pages    = (int) ceil( $total / $per );
		$rendered = self::wants_rendered( $request );
		if ( null === $offset && $total > 0 && $page > $pages ) {
			return new WP_Error( 'rest_post_invalid_page_number', __( 'The page number requested is larger than the number of pages available.', 'laminarflow' ), array( 'status' => 400 ) );
		}
		$items = array();
		while ( $query->have_posts() ) {
			$query->the_post();
			$post = get_post();
			if ( $post instanceof WP_Post && self::is_public( $post ) && $post->post_type === $type ) {
				$items[] = self::shape( $post, $rendered );
			}
		}
		wp_reset_postdata();

		return self::listed( $items, $total, $pages );
	}

	/**
	 * GET /posts/{id}, /pages/{id}, /products/{id}: the published one without a password, or an article the plugin
	 * added for LaminarFlow whatever its status but private or the trash. Of any other of that type, its ID and status
	 * only.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function item( WP_REST_Request $request ) {
		$type = self::type_of( $request );
		$post = '' !== $type ? get_post( absint( $request->get_url_params()['id'] ) ) : null;
		if ( ! $post instanceof WP_Post || $post->post_type !== $type || ( 'publish' === $post->post_status && '' !== (string) $post->post_password ) ) {
			return self::not_found();
		}
		$own = ! in_array( $post->post_status, array( 'trash', 'private' ), true ) && '' === (string) $post->post_password && '' !== (string) get_post_meta( $post->ID, Content_Routes::ARTICLE_META, true );
		if ( ! self::is_public( $post ) && ! $own ) {
			return rest_ensure_response(
				array(
					'id'     => (int) $post->ID,
					'status' => (string) $post->post_status,
				)
			);
		}
		$query = new \WP_Query(
			array(
				'p'                   => $post->ID,
				'post_type'           => $type,
				'post_status'         => $post->post_status,
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
		$shape = null;
		while ( $query->have_posts() ) {
			$query->the_post();
			$now = get_post();
			if ( $now instanceof WP_Post && (int) $now->ID === (int) $post->ID ) {
				$shape = self::shape( $now, self::wants_rendered( $request ) );
			}
		}
		wp_reset_postdata();

		return null === $shape ? self::not_found() : rest_ensure_response( $shape );
	}

	/**
	 * Whether a post is published without a password.
	 *
	 * @param WP_Post $post The post.
	 * @return bool
	 */
	public static function is_public( WP_Post $post ) {
		return 'publish' === $post->post_status && '' === (string) $post->post_password;
	}

	/**
	 * A post, page or product as these routes give it. Called inside the loop, as the content is filtered for it.
	 *
	 * @param WP_Post $post     The post.
	 * @param bool    $rendered Whether the content as visitors get it is given too.
	 * @return array
	 */
	private static function shape( WP_Post $post, $rendered ) {
		$seo       = Seo_Plugins::active();
		$readable  = $seo['writable'] || ( 'aioseo' === $seo['plugin'] && method_exists( 'AIOSEO\Plugin\Common\Models\Post', 'getPost' ) );
		$described = '';
		if ( null !== $seo['plugin'] && $readable ) {
			$described = '' !== trim( Seo_Plugins::read( $seo['plugin'], $post->ID ) ) ? 'yes' : 'no';
		}
		$shape = array(
			'id'                    => (int) $post->ID,
			'type'                  => (string) $post->post_type,
			'link'                  => (string) get_permalink( $post ),
			'slug'                  => (string) $post->post_name,
			'status'                => (string) $post->post_status,
			'date_gmt'              => mysql2date( 'Y-m-d\TH:i:s', $post->post_date_gmt, false ),
			'modified_gmt'          => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
			'parent'                => (int) $post->post_parent,
			'menu_order'            => (int) $post->menu_order,
			'featured_media'        => (int) get_post_thumbnail_id( $post->ID ),
			'title'                 => array(
				'raw'      => (string) $post->post_title,
				'rendered' => (string) get_the_title( $post->ID ),
			),
			'content'               => array( 'raw' => (string) $post->post_content ),
			'excerpt'               => array(
				'raw'      => (string) $post->post_excerpt,
				/** This filter is documented in wp-includes/post-template.php */
				'rendered' => (string) apply_filters( 'the_excerpt', apply_filters( 'get_the_excerpt', $post->post_excerpt, $post ) ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filters.
			),
			'laminarflow_builder'   => Fixes::builder_of( $post->ID ),
			'laminarflow_described' => $described,
			'hash'                  => Content_Routes::hash( $post ),
		);
		if ( $rendered ) {
			/** This filter is documented in wp-includes/post-template.php */
			$shape['content']['rendered'] = (string) apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		}
		if ( 'post' === $post->post_type ) {
			$shape['categories'] = array_values( array_map( 'intval', (array) wp_get_post_categories( $post->ID ) ) );
		}

		return $shape;
	}

	/**
	 * GET /media: a page of the media library's pictures and documents, as any visitor may read them: those attached to
	 * nothing or to published content without a password. With "parent", those of that published content only.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function media( WP_REST_Request $request ) {
		$per  = max( 1, min( 100, absint( $request->get_param( 'per_page' ) ) ) );
		$page = max( 1, absint( $request->get_param( 'page' ) ) );
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'has_password'   => false,
			'post_mime_type' => 'image' === $request->get_param( 'media_type' ) ? 'image' : self::MEDIA_TYPES,
			'posts_per_page' => $per,
			'paged'          => $page,
			'orderby'        => 'date',
			'order'          => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC',
		);
		if ( null !== $request->get_param( 'include' ) ) {
			$include          = self::ids( $request->get_param( 'include' ) );
			$args['post__in'] = $include ? $include : array( 0 );
			$args['orderby']  = 'post__in';
		}
		if ( null !== $request->get_param( 'parent' ) ) {
			$parent = get_post( absint( $request->get_param( 'parent' ) ) );
			if ( ! $parent instanceof WP_Post || ! in_array( $parent->post_type, Content_Routes::TYPES, true ) || ! self::is_public( $parent ) ) {
				return self::listed( array(), 0, 1 );
			}
			$args['post_parent'] = (int) $parent->ID;
		}
		$search = $request->get_param( 'search' );
		if ( is_string( $search ) && '' !== $search ) {
			$args['s'] = $search;
		}
		// Counted as listed: only the files any visitor may read (media_is_public()), so that the total says nothing of
		// the pictures of a draft. A file whose parent is gone counts as attached to nothing.
		// Only this query, which names itself, is narrowed.
		$public = static function ( $where, $asked ) {
			global $wpdb;

			return ! $asked instanceof \WP_Query || true !== $asked->get( 'laminarflow_public' ) ? $where : $where . " AND ( {$wpdb->posts}.post_parent = 0 OR NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} AS laminarflow_parent WHERE laminarflow_parent.ID = {$wpdb->posts}.post_parent AND ( laminarflow_parent.post_status <> 'publish' OR laminarflow_parent.post_password <> '' ) ) )";
		};
		add_filter( 'posts_where', $public, PHP_INT_MAX, 2 );
		$query = new \WP_Query(
			$args + array(
				'suppress_filters'   => false,
				'laminarflow_public' => true,
			)
		);
		remove_filter( 'posts_where', $public, PHP_INT_MAX );
		$items = array();
		foreach ( (array) $query->posts as $post ) {
			if ( $post instanceof WP_Post && self::media_is_public( $post ) ) {
				$items[] = self::media_shape( $post );
			}
		}

		return self::listed( $items, (int) $query->found_posts, (int) ceil( $query->found_posts / $per ) );
	}

	/**
	 * GET /media/{id}: one picture or document of the media library that any visitor may read.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function media_item( WP_REST_Request $request ) {
		$post = get_post( absint( $request->get_url_params()['id'] ) );

		return $post instanceof WP_Post && self::media_is_public( $post ) ? rest_ensure_response( self::media_shape( $post ) ) : self::not_found();
	}

	/**
	 * Whether a file of the media library is one any visitor may read: a picture or a document of MEDIA_TYPES, attached
	 * to nothing, or to published content without a password.
	 *
	 * @param WP_Post $post The attachment.
	 * @return bool
	 */
	public static function media_is_public( WP_Post $post ) {
		if ( 'attachment' !== $post->post_type || 'inherit' !== $post->post_status || '' !== (string) $post->post_password ) {
			return false;
		}
		$mime = (string) $post->post_mime_type;
		if ( 0 !== strpos( $mime, 'image/' ) && ! in_array( $mime, self::MEDIA_TYPES, true ) ) {
			return false;
		}
		$parent = $post->post_parent > 0 ? get_post( $post->post_parent ) : null;

		return ! $parent instanceof WP_Post || self::is_public( $parent );
	}

	/**
	 * A file of the media library as these routes give it: its address, its texts and its sizes, never what it is
	 * attached to.
	 *
	 * @param WP_Post $post The attachment.
	 * @return array
	 */
	private static function media_shape( WP_Post $post ) {
		$image = 0 === strpos( (string) $post->post_mime_type, 'image/' );
		$meta  = $image ? wp_get_attachment_metadata( $post->ID ) : array();
		$meta  = is_array( $meta ) ? $meta : array();
		$sizes = array();
		foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? array_keys( $meta['sizes'] ) : array() as $size ) {
			$source = wp_get_attachment_image_src( $post->ID, $size );
			if ( is_array( $source ) && ! empty( $source[0] ) ) {
				$sizes[ (string) $size ] = array(
					'source_url' => (string) $source[0],
					'width'      => (int) $source[1],
					'height'     => (int) $source[2],
				);
			}
		}

		return array(
			'id'            => (int) $post->ID,
			'source_url'    => (string) wp_get_attachment_url( $post->ID ),
			'alt_text'      => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'mime_type'     => (string) $post->post_mime_type,
			'media_type'    => $image ? 'image' : 'file',
			'title'         => array( 'rendered' => (string) get_the_title( $post->ID ) ),
			'caption'       => array( 'rendered' => wp_kses_post( (string) $post->post_excerpt ) ),
			'media_details' => array(
				'width'  => isset( $meta['width'] ) ? (int) $meta['width'] : 0,
				'height' => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
				'sizes'  => (object) $sizes,
			),
		);
	}

	/**
	 * GET /categories and /tags: a page of the terms, each with its ID, its name and how many posts it has.
	 *
	 * @param WP_REST_Request $request  The request.
	 * @param string          $taxonomy category or post_tag.
	 * @return \WP_REST_Response
	 */
	private static function terms( WP_REST_Request $request, $taxonomy ) {
		$per   = max( 1, min( 100, absint( $request->get_param( 'per_page' ) ) ) );
		$page  = max( 1, absint( $request->get_param( 'page' ) ) );
		$hide  = 'true' === $request->get_param( 'hide_empty' );
		$found = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => $hide,
				'number'     => $per,
				'offset'     => ( $page - 1 ) * $per,
				'orderby'    => 'id' === $request->get_param( 'orderby' ) ? 'term_id' : (string) $request->get_param( 'orderby' ),
				'order'      => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC',
			)
		);
		$items = array();
		foreach ( is_array( $found ) ? $found : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$items[] = array(
					'id'    => (int) $term->term_id,
					'name'  => (string) $term->name,
					'count' => (int) $term->count,
				);
			}
		}
		$total = wp_count_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => $hide,
			)
		);
		$total = is_numeric( $total ) ? (int) $total : count( $items );

		return self::listed( $items, $total, (int) ceil( $total / $per ) );
	}

	/**
	 * A list's answer, with its totals in WordPress's headers.
	 *
	 * @param array $items The items.
	 * @param int   $total How many there are in all.
	 * @param int   $pages How many pages they make.
	 * @return \WP_REST_Response
	 */
	private static function listed( array $items, $total, $pages ) {
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) (int) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) $pages ) );

		return $response;
	}

	/**
	 * The IDs of a comma-separated list, each once.
	 *
	 * @param mixed $value The list.
	 * @return int[]
	 */
	private static function ids( $value ) {
		return is_string( $value ) ? array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $value ) ) ) ) ) : array();
	}

	/**
	 * 404 laminarflow_not_found.
	 *
	 * @return WP_Error
	 */
	private static function not_found() {
		return new WP_Error( 'laminarflow_not_found', __( 'There is no such published content on this site.', 'laminarflow' ), array( 'status' => 404 ) );
	}
}
