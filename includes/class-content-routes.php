<?php
/**
 * The REST routes that change the text of existing content or an image's alt text, and add a draft post.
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
 * Content routes, and nothing but content. What they can do, in full: change words, alt texts, title attributes and
 * link addresses inside a published post, page or product; put back what such a change replaced; save an image's alt
 * text; add a draft post (never a published one). They do no administration: neither these routes nor any other of the plugin change a user, a
 * role, a capability, a setting, a plugin, a theme, a menu, a widget or a file, nor the status, author, date or
 * address of existing content.
 *
 * Routes for LaminarFlow's signed requests (Signature): no WordPress user is signed in, so WordPress's KSES filters
 * every text saved. /content/{type} reads and saves the content and the title of a published post, page or product
 * without a password, and a product's short description, through Markup_Guard and KSES; /content/{type}/restore puts
 * back what such a save replaced. /media/{id} saves the alt text of an image. /articles adds a draft post under the author
 * the administrator chose. Each permission callback checks the caller, then the object against the plugin's own rules:
 * its type, its status, no password, not one of the site's own pages.
 */
final class Content_Routes {

	/**
	 * The post types of /content.
	 */
	const TYPES = array( 'post', 'page', 'product' );

	/**
	 * The fields of a post these routes write, and the columns that hold them.
	 */
	const FIELDS = array(
		'content' => 'post_content',
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
	);

	/**
	 * The post meta of the request that made an article.
	 */
	const ARTICLE_META = '_laminarflow_article';

	/**
	 * The start of the options that keep two requests from adding the same article at once; ARTICLE_LOCKS ends their names.
	 */
	const ARTICLE_LOCK = 'laminarflow_article_';

	/**
	 * The first characters of the hash of a request's id, one option each.
	 */
	const ARTICLE_LOCKS = '0123456789abcdef';

	/**
	 * The blocks a new post may hold.
	 */
	const ARTICLE_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/quote', 'core/image', 'core/table', 'core/separator' );

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public static function register() {
		$namespace = Rest_Controller::ROUTE_NAMESPACE;
		$types     = implode( '|', self::TYPES );
		$target    = array(
			'type' => array(
				'type'              => 'string',
				'enum'              => self::TYPES,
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
		$hash      = array(
			'type'              => 'string',
			'pattern'           => '^[a-f0-9]{64}$',
			'required'          => true,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_key',
		);
		$markup    = array(
			'type'              => 'string',
			'validate_callback' => array( self::class, 'valid_markup' ),
			'sanitize_callback' => array( self::class, 'as_markup' ),
		);
		register_rest_route(
			$namespace,
			'/content/(?P<type>' . $types . ')',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_content' ),
					'permission_callback' => array( self::class, 'can_read' ),
					'args'                => $target,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'save_content' ),
					'permission_callback' => array( self::class, 'can_save' ),
					'args'                => $target + array(
						'content' => $markup,
						'title'   => $markup,
						'excerpt' => $markup,
						'expect'  => $hash,
					),
				),
			)
		);
		register_rest_route(
			$namespace,
			'/content/(?P<type>' . $types . ')/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'restore_content' ),
				'permission_callback' => array( self::class, 'can_restore' ),
				'args'                => $target + array(
					'kept'   => array(
						'type'              => 'string',
						'pattern'           => '^[a-z0-9]{20}$',
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'expect' => $hash,
				),
			)
		);
		register_rest_route(
			$namespace,
			'/media/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'save_alt' ),
				'permission_callback' => array( self::class, 'can_save_alt' ),
				'args'                => array(
					'id'     => $target['id'],
					'alt'    => array(
						'type'              => 'string',
						'required'          => true,
						'maxLength'         => Fixes::MAX_ALT_LENGTH,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'expect' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		$ids = array(
			'type'              => 'array',
			'items'             => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( self::class, 'as_ids' ),
		);
		register_rest_route(
			$namespace,
			'/articles',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'create_article' ),
				'permission_callback' => array( self::class, 'can_create_article' ),
				'args'                => array(
					'request'        => array(
						'type'              => 'string',
						'pattern'           => '^[a-z0-9]{20}$',
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'title'          => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'content'        => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => 'rest_validate_request_arg',
						// KSES filters it in make_article(), once the caller is known.
						'sanitize_callback' => array( self::class, 'as_markup' ),
					),
					'excerpt'        => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => 'rest_validate_request_arg',
						// KSES filters it in make_article(), once the caller is known.
						'sanitize_callback' => array( self::class, 'as_markup' ),
					),
					'slug'           => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( self::class, 'as_slug' ),
					),
					'categories'     => $ids,
					'tags'           => $ids,
					'featured_media' => array(
						'type'              => 'integer',
						'minimum'           => 1,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	// -------------------------------------------------------------------------------------------- permissions

	/**
	 * Who may read a content: the bound caller (Rest_Controller::bound()), for a published post, page or product without
	 * a password, not made with a page builder.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_read( WP_REST_Request $request ) {
		$bound = Rest_Controller::bound( $request );
		if ( true !== $bound ) {
			return $bound;
		}
		$post = self::target( $request );

		return is_wp_error( $post ) ? $post : true;
	}

	/**
	 * Whether the content of a post may be changed: as for reading it, once the administrator confirmed the account in the
	 * plugin, unless it is one of the site's own pages (Fixes::is_own_page()) or it has a date to come.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	private static function can_change( WP_REST_Request $request ) {
		$bound = Rest_Controller::may_write( $request );
		if ( true !== $bound ) {
			return $bound;
		}
		$post = self::target( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( Fixes::is_own_page( $post ) ) {
			return Rest_Controller::own_page();
		}
		if ( Fixes::is_to_come( $post ) ) {
			return new WP_Error(
				'laminarflow_scheduled',
				__( 'This has a date to come: WordPress would change its status as it saves it, so nothing was changed.', 'laminarflow' ),
				array( 'status' => 422 )
			);
		}

		return true;
	}

	/**
	 * Who may save a content: whoever can_change() lets, with at least one field to change, while the hash of the stored fields
	 * is "expect".
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_save( WP_REST_Request $request ) {
		$allowed = self::can_change( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$post    = self::target( $request );
		$changes = self::changes( $request, $post );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}

		return hash_equals( self::hash( $post ), (string) $request->get_param( 'expect' ) ) ? true : self::changed();
	}

	/**
	 * Who may restore a state: whoever can_change() lets, for a state kept for that post, while the hash of the stored
	 * fields is the one that save left and "expect".
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_restore( WP_REST_Request $request ) {
		$allowed = self::can_change( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$post  = self::target( $request );
		$entry = Kept::row( $post->ID, (string) $request->get_param( 'kept' ) );
		if ( null === $entry ) {
			return new WP_Error(
				'laminarflow_not_found',
				__( 'The plugin keeps no such earlier state of this content, so nothing was changed.', 'laminarflow' ),
				array( 'status' => 404 )
			);
		}

		return 'service' === $entry['by'] && Kept::unchanged( $post, $entry ) && hash_equals( self::hash( $post ), (string) $request->get_param( 'expect' ) ) ? true : self::changed();
	}

	/**
	 * Who may change an image's alt text: the bound caller, for an image of the media library that any visitor may read
	 * (Read_Routes::media_is_public()), on a site whose languages do not share the library, while the stored alt text
	 * reads as "expect".
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_save_alt( WP_REST_Request $request ) {
		$bound = Rest_Controller::may_write( $request );
		if ( true !== $bound ) {
			return $bound;
		}
		$post = get_post( self::media_id( $request ) );
		if ( ! $post instanceof WP_Post || ! Read_Routes::media_is_public( $post ) || ! wp_attachment_is_image( $post->ID ) ) {
			return self::not_found();
		}

		if ( Checkup::has_languages() ) {
			return new WP_Error(
				'laminarflow_shared_photo',
				__( 'The languages of this site share the media library, so nothing was changed.', 'laminarflow' ),
				array( 'status' => 422 )
			);
		}

		return self::alt_is( $post->ID, (string) $request->get_param( 'expect' ) ) ? true : self::changed();
	}

	/**
	 * Who may add a post: the bound caller, while the administrator's chosen author may publish posts
	 * (Connection::author()), when each category and tag exists and the picture is an image of the media library that
	 * any visitor may read. The route takes no status and no date: the post is always a draft (make_article()).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function can_create_article( WP_REST_Request $request ) {
		$bound = Rest_Controller::may_write( $request );
		if ( true !== $bound ) {
			return $bound;
		}
		$author = Connection::author();
		if ( $author < 1 ) {
			return new WP_Error(
				'laminarflow_no_author',
				__( 'Choose the author of the articles on the LaminarFlow page in WordPress. Nothing was saved.', 'laminarflow' ),
				array( 'status' => 409 )
			);
		}
		foreach ( array(
			'categories' => 'category',
			'tags'       => 'post_tag',
		) as $param => $taxonomy ) {
			foreach ( (array) $request->get_param( $param ) as $term ) {
				if ( ! term_exists( (int) $term, $taxonomy ) ) {
					return self::invalid();
				}
			}
		}
		$media = absint( $request->get_param( 'featured_media' ) );
		if ( $media > 0 ) {
			$picture = get_post( $media );
			if ( ! $picture instanceof WP_Post || ! Read_Routes::media_is_public( $picture ) || ! wp_attachment_is_image( $media ) ) {
				return self::invalid();
			}
		}

		return true;
	}

	// ------------------------------------------------------------------------------------------------ content

	/**
	 * GET /content/{type} with "id": the content, with the hash of the fields these routes write.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function get_content( WP_REST_Request $request ) {
		$post = self::target( $request );

		return is_wp_error( $post ) ? $post : rest_ensure_response( self::shape( $post ) );
	}

	/**
	 * POST /content/{type} with {"id", "expect", "content"?, "title"?, "excerpt"?}: saves those fields when
	 * Markup_Guard and KSES let them through. Answers the content as stored, the fields before and the id of the state
	 * kept.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function save_content( WP_REST_Request $request ) {
		$post    = self::target( $request );
		$changes = is_wp_error( $post ) ? $post : self::changes( $request, $post );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}
		foreach ( $changes as $field => $value ) {
			$guard = Markup_Guard::check( (string) $post->{ self::FIELDS[ $field ] }, $value );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
		}
		// The words of the page: its content, and a product's short description; counted from before LaminarFlow's first
		// change that is still kept.
		$now   = array( 'content' => (string) $post->post_content ) + ( 'product' === $post->post_type ? array( 'excerpt' => (string) $post->post_excerpt ) : array() );
		$first = array();
		foreach ( $now as $field => $text ) {
			$oldest          = Kept::oldest( $post->ID, $field );
			$first[ $field ] = null !== $oldest ? $oldest : $text;
		}
		$after = array_merge( $now, array_intersect_key( $changes, $now ) );
		// A third of the words at most since the oldest copy kept, and never more than a third of the page as it is now.
		foreach ( array( $first, $now ) as $had ) {
			$guard = Markup_Guard::keeps_words( $had, $after );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
		}

		return self::write( $post, $changes, (string) $request->get_param( 'expect' ) );
	}

	/**
	 * POST /content/{type}/restore with {"id", "kept", "expect"}: puts back the fields a save of these routes wrote
	 * over.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function restore_content( WP_REST_Request $request ) {
		$post = self::target( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$kept  = (string) $request->get_param( 'kept' );
		$entry = Kept::row( $post->ID, $kept );
		if ( null === $entry ) {
			return self::not_found();
		}
		$written = self::write( $post, array_intersect_key( $entry['fields'], self::FIELDS ), (string) $request->get_param( 'expect' ) );
		if ( ! is_wp_error( $written ) ) {
			Kept::forget( $kept );
		}

		return $written;
	}

	/**
	 * The fields a request asks to change; a short description only for a product.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param WP_Post         $post    The post.
	 * @return array<string, string>|WP_Error
	 */
	private static function changes( WP_REST_Request $request, WP_Post $post ) {
		$changes = array();
		foreach ( array_keys( self::FIELDS ) as $field ) {
			$value = $request->get_param( $field );
			if ( null === $value ) {
				continue;
			}
			if ( ! is_string( $value ) || ( 'excerpt' === $field && 'product' !== $post->post_type ) ) {
				return self::invalid();
			}
			$changes[ $field ] = $value;
		}

		return $changes ? $changes : self::invalid();
	}

	/**
	 * Saves fields of a post, after a revision when the type has revisions, and keeps the fields before. Refused while
	 * someone edits the post, when the fields changed, or when KSES would take anything out of the stored or the new
	 * text.
	 *
	 * @param WP_Post               $post    The post.
	 * @param array<string, string> $changes The fields to write.
	 * @param string                $expect  The hash of the fields as LaminarFlow read them.
	 * @return \WP_REST_Response|WP_Error
	 */
	private static function write( WP_Post $post, array $changes, $expect ) {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		if ( wp_check_post_lock( $post->ID ) ) {
			return new WP_Error(
				'laminarflow_locked',
				__( 'Someone is editing this content in WordPress right now, so nothing was changed. Try again once they are done.', 'laminarflow' ),
				array( 'status' => 409 )
			);
		}
		foreach ( self::FIELDS as $field => $column ) {
			if ( ! self::kses_keeps( $field, (string) $post->$column ) ) {
				return self::admin_code();
			}
			if ( isset( $changes[ $field ] ) ) {
				if ( ! Exact_Save::kses_exact( $field, (string) $post->$column ) ) {
					return self::admin_code();
				}
				if ( ! Exact_Save::kses_exact( $field, $changes[ $field ] ) ) {
					return self::kses_refused();
				}
			}
		}
		clean_post_cache( $post->ID );
		$post = get_post( $post->ID );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! hash_equals( self::hash( $post ), $expect ) ) {
			return self::changed();
		}
		$before = array();
		$update = array();
		$asked  = array();
		foreach ( $changes as $field => $value ) {
			$before[ $field ]                 = (string) $post->{ self::FIELDS[ $field ] };
			$update[ self::FIELDS[ $field ] ] = $value;
			$asked[ self::FIELDS[ $field ] ]  = wp_unslash( sanitize_post_field( self::FIELDS[ $field ], wp_slash( $value ), $post->ID, 'db' ) );
		}
		$said = Exact_Save::refusal( $post, $update );
		if ( '' !== $said ) {
			return self::not_run( $said );
		}
		if ( wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $post->ID );
		}
		$kept = Kept::add( $post, $before, $changes, 'service' );
		if ( '' === $kept ) {
			return self::not_kept();
		}
		// Exact_Save::run() saves the post only as it was hashed above, under a lock.
		$saved = Exact_Save::run( $post, $update );
		if ( is_string( $saved ) && '' !== $saved ) {
			Kept::forget( $kept );

			return self::not_run( $saved );
		}
		$said   = Fixes::stored_otherwise( $post->ID, $post, $asked );
		$was    = $post;
		$post   = get_post( $was->ID );
		$stored = array();
		foreach ( array_keys( $changes ) as $field ) {
			$stored[ $field ] = $post instanceof WP_Post ? (string) $post->{ self::FIELDS[ $field ] } : '';
		}
		if ( '' !== $said ) {
			if ( '' === Fixes::stored_otherwise( $was->ID, $was, array() ) ) {
				Kept::forget( $kept );

				return self::not_saved( is_wp_error( $saved ) ? $saved->get_error_message() : __( 'WordPress did not save this content.', 'laminarflow' ) );
			}
			Kept::saved( $kept, $was->ID, $stored );

			return new WP_Error(
				'laminarflow_not_saved',
				$post instanceof WP_Post
					/* translators: %s: sentences such as "Its status is now “pending”." */
					? sprintf( __( 'WordPress saved this otherwise than it was sent. %s What was there before is kept under Changed here.', 'laminarflow' ), $said )
					: $said,
				array(
					'status' => 500,
					'kept'   => $kept,
					'stored' => $post instanceof WP_Post ? array(
						'status'  => (string) $post->post_status,
						'title'   => (string) $post->post_title,
						'content' => (string) $post->post_content,
					) : null,
				)
			);
		}
		Kept::saved( $kept, $post->ID, $stored );
		Page_Caches::purge( $post->ID );

		return rest_ensure_response(
			self::shape( $post ) + array(
				'before' => $before,
				'kept'   => $kept,
			)
		);
	}

	/**
	 * The post a request names: published, of the type in the address, without a password, not made with a page
	 * builder.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_Post|WP_Error
	 */
	private static function target( WP_REST_Request $request ) {
		$params = $request->get_url_params();
		$type   = isset( $params['type'] ) && is_string( $params['type'] ) && in_array( $params['type'], self::TYPES, true ) ? $params['type'] : '';
		$id     = absint( $request->get_param( 'id' ) );
		$post   = '' !== $type && $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post || $type !== $post->post_type || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return self::not_found();
		}
		if ( '' !== Fixes::builder_of( $post->ID ) ) {
			return new WP_Error(
				'laminarflow_builder',
				__( 'This is made with a page builder, which keeps its text in its own data, so nothing was changed.', 'laminarflow' ),
				array( 'status' => 422 )
			);
		}

		return $post;
	}

	/**
	 * A post as these routes answer it.
	 *
	 * @param WP_Post $post The post.
	 * @return array
	 */
	private static function shape( WP_Post $post ) {
		$shape = array(
			'id'           => (int) $post->ID,
			'type'         => $post->post_type,
			'slug'         => (string) $post->post_name,
			'status'       => (string) $post->post_status,
			'link'         => (string) get_permalink( $post ),
			'modified_gmt' => mysql2date( 'Y-m-d\TH:i:s', $post->post_modified_gmt, false ),
			'title'        => array( 'raw' => (string) $post->post_title ),
			'content'      => array( 'raw' => (string) $post->post_content ),
			'hash'         => self::hash( $post ),
		);
		if ( 'product' === $post->post_type ) {
			$shape['excerpt'] = array( 'raw' => (string) $post->post_excerpt );
		}

		return $shape;
	}

	/**
	 * The hash of the fields these routes write: the content and the title, and a product's short description.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function hash( WP_Post $post ) {
		$fields = array( (string) $post->post_content, (string) $post->post_title );
		if ( 'product' === $post->post_type ) {
			$fields[] = (string) $post->post_excerpt;
		}

		return hash( 'sha256', implode( "\0", $fields ) );
	}

	// ------------------------------------------------------------------------------------------ the media library

	/**
	 * POST /media/{id} with {"alt", "expect"}: saves the alt text of an image of the media library.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function save_alt( WP_REST_Request $request ) {
		$id = self::media_id( $request );
		wp_cache_delete( $id, 'post_meta' );
		if ( ! self::alt_is( $id, (string) $request->get_param( 'expect' ) ) ) {
			return self::changed();
		}
		$before = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		$alt    = sanitize_text_field( (string) $request->get_param( 'alt' ) );
		$kept   = Kept::add_text( 'alt', $id, $before, $alt );
		if ( '' === $kept ) {
			return self::not_kept();
		}
		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		$stored = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		if ( $stored !== $alt ) {
			if ( $stored === $before ) {
				Kept::forget( $kept );

				return self::not_saved( __( 'WordPress did not save this alt text.', 'laminarflow' ) );
			}
			Kept::saved_text( $kept, $stored );

			return self::not_saved( __( 'WordPress stored another alt text than the one sent. What was there before is kept under Changed here.', 'laminarflow' ) );
		}

		return rest_ensure_response(
			array(
				'id'       => $id,
				'alt_text' => $stored,
				'before'   => $before,
				'kept'     => $kept,
			)
		);
	}

	/**
	 * The image the address names.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return int
	 */
	private static function media_id( WP_REST_Request $request ) {
		$params = $request->get_url_params();

		return isset( $params['id'] ) && is_scalar( $params['id'] ) ? absint( $params['id'] ) : 0;
	}

	/**
	 * Whether an image's alt text reads as given.
	 *
	 * @param int    $id     The image.
	 * @param string $expect The alt text.
	 * @return bool
	 */
	private static function alt_is( $id, $expect ) {
		return trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) === trim( $expect );
	}

	// ------------------------------------------------------------------------------------------------ articles

	/**
	 * POST /articles: adds a draft post (new content, nothing existing is touched) under the author kept with the
	 * connection, a user an administrator chose on the plugin's page among those who may publish posts. Always a draft:
	 * the route takes no status and no date, so LaminarFlow cannot publish or schedule anything; an administrator
	 * publishes the draft in WordPress. Its content is filtered by KSES; a shortcode, a block outside ARTICLE_BLOCKS,
	 * another comment or an address WordPress would embed is refused.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public static function create_article( WP_REST_Request $request ) {
		$lock = self::ARTICLE_LOCK . substr( hash( 'sha256', (string) $request->get_param( 'request' ) ), 0, 1 );
		if ( ! Kept::take( $lock, MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'laminarflow_busy', __( 'An article is being added already. Try again in a minute.', 'laminarflow' ), array( 'status' => 409 ) );
		}
		try {
			return self::make_article( $request );
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * Adds the post of a request, or answers the one it made before.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return \WP_REST_Response|WP_Error
	 */
	private static function make_article( WP_REST_Request $request ) {
		$again = self::article_of( (string) $request->get_param( 'request' ) );
		if ( $again > 0 ) {
			return self::article_again( $again );
		}
		$author  = Connection::author();
		$article = array(
			'post_type'     => 'post',
			'page_template' => null,
			// Always a draft: LaminarFlow cannot publish. An administrator publishes it in WordPress.
			'post_status'   => 'draft',
			'meta_input'    => array( self::ARTICLE_META => (string) $request->get_param( 'request' ) ),
			'post_author'   => $author,
			'post_title'    => (string) $request->get_param( 'title' ),
			'post_content'  => wp_kses_post( (string) $request->get_param( 'content' ) ),
			'post_excerpt'  => wp_kses_post( (string) $request->get_param( 'excerpt' ) ),
			'post_category' => array_map( 'absint', (array) $request->get_param( 'categories' ) ),
			'tags_input'    => array_map( 'absint', (array) $request->get_param( 'tags' ) ),
		);
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			if ( ! self::plain_article_text( $article[ $field ] ) ) {
				return new WP_Error(
					'laminarflow_markup',
					__( 'This article holds a shortcode, a block or an embed the plugin does not take, so nothing was saved.', 'laminarflow' ),
					array( 'status' => 422 )
				);
			}
		}
		$slug = $request->get_param( 'slug' );
		if ( is_string( $slug ) && '' !== $slug ) {
			$article['post_name'] = $slug;
		}
		$id = wp_insert_post( wp_slash( $article ), true );
		if ( is_wp_error( $id ) || ! $id ) {
			return self::not_saved( is_wp_error( $id ) ? $id->get_error_message() : __( 'WordPress did not save this article.', 'laminarflow' ) );
		}
		$media = absint( $request->get_param( 'featured_media' ) );
		if ( $media > 0 ) {
			set_post_thumbnail( $id, $media );
		}

		return self::article_answer( (int) $id );
	}

	/**
	 * The answer for a new article.
	 *
	 * @param int $id The post.
	 * @return \WP_REST_Response
	 */
	private static function article_answer( $id ) {
		$post     = get_post( $id );
		$response = rest_ensure_response(
			array(
				'id'      => (int) $id,
				'link'    => (string) get_permalink( $id ),
				'author'  => $post instanceof WP_Post ? (string) get_the_author_meta( 'display_name', (int) $post->post_author ) : '',
				'status'  => $post instanceof WP_Post ? (string) $post->post_status : '',
				'title'   => array( 'raw' => $post instanceof WP_Post ? (string) $post->post_title : '' ),
				'content' => array( 'raw' => $post instanceof WP_Post ? (string) $post->post_content : '' ),
				'again'   => false,
			)
		);
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * The answer for an article the same request made before: its status and address, unless it is private, in the
	 * trash or behind a password since.
	 *
	 * @param int $id The post.
	 * @return \WP_REST_Response|WP_Error
	 */
	private static function article_again( $id ) {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || '' !== (string) $post->post_password || ! in_array( $post->post_status, array( 'publish', 'future', 'draft', 'pending' ), true ) ) {
			return new WP_Error( 'laminarflow_article_gone', __( 'This article was added before, and is not LaminarFlow’s to read now.', 'laminarflow' ), array( 'status' => 409 ) );
		}

		return rest_ensure_response(
			array(
				'id'     => (int) $id,
				'link'   => (string) get_permalink( $id ),
				'status' => (string) $post->post_status,
				'again'  => true,
			)
		);
	}

	/**
	 * The post a request of /articles made, or 0.
	 *
	 * @param string $request The request's id.
	 * @return int
	 */
	private static function article_of( $request ) {
		$found = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once per new article.
					array(
						'key'   => self::ARTICLE_META,
						'value' => $request,
					),
				),
			)
		);

		return $found ? (int) $found[0] : 0;
	}

	/**
	 * Whether a text of a new post holds no shortcode, no block outside ARTICLE_BLOCKS, no other comment and no address
	 * WordPress would embed.
	 *
	 * @param string $text The text.
	 * @return bool
	 */
	private static function plain_article_text( $text ) {
		foreach ( array( $text, html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) as $read ) {
			if ( preg_match( '#\[[\[/]?[A-Za-z0-9_\-\x80-\xff][^\]]*\]#', (string) preg_replace( Fixes::BLOCK_DELIMITER, '', $read ) ) || Markup_Guard::embeds( $read ) ) {
				return false;
			}
		}
		$allowed = 0;
		foreach ( Fixes::pieces( $text ) as $piece ) {
			if ( null === $piece['block'] && preg_match( Fixes::BLOCK_DELIMITER, $piece['html'], $delimiter ) ) {
				$namespace = isset( $delimiter['namespace'] ) && '' !== $delimiter['namespace'] ? $delimiter['namespace'] : 'core/';
				if ( ! in_array( $namespace . $delimiter['name'], self::ARTICLE_BLOCKS, true ) ) {
					return false;
				}
				++$allowed;
			}
		}

		return substr_count( $text, '<!--' ) === $allowed;
	}

	// ------------------------------------------------------------------------------------------------- helpers

	/**
	 * The sanitizing of an address's last part.
	 *
	 * @param mixed $value The value sent.
	 * @return string
	 */
	public static function as_slug( $value ) {
		return sanitize_title( is_string( $value ) ? $value : '' );
	}

	/**
	 * The sanitizing of a markup argument: a string without invalid UTF-8. Its markup is checked by valid_markup(),
	 * Markup_Guard and KSES.
	 *
	 * @param mixed $value The value sent.
	 * @return string
	 */
	public static function as_markup( $value ) {
		return wp_check_invalid_utf8( is_string( $value ) ? $value : '', true );
	}

	/**
	 * The validation of a markup argument: a string KSES leaves as it is. One for a post whose own text KSES would change
	 * is left to the route, which refuses it. Only a signed request is looked at.
	 *
	 * @param mixed           $value   The value sent.
	 * @param WP_REST_Request $request The request.
	 * @param string          $param   The argument's name.
	 * @return true|WP_Error
	 */
	public static function valid_markup( $value, $request, $param ) {
		if ( true !== Rest_Controller::bound( $request ) ) {
			// Not LaminarFlow's request: no work is done for it here, and the permission callback refuses it next.
			return true;
		}
		$valid = rest_validate_request_arg( $value, $request, $param );
		$field = 'title' === $param ? 'title' : 'content';
		if ( true !== $valid || ! Markup_Guard::available() || Exact_Save::kses_exact( $field, (string) $value ) ) {
			return $valid;
		}
		$post = self::target( $request );

		return $post instanceof WP_Post && ! Exact_Save::kses_exact( $field, (string) $post->{ self::FIELDS[ $param ] } ) ? true : self::kses_refused();
	}

	/**
	 * The sanitizing of a list of ids: positive whole numbers, each once.
	 *
	 * @param mixed $value The value sent.
	 * @return int[]
	 */
	public static function as_ids( $value ) {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
	}

	/**
	 * What WordPress's KSES filter makes of a text: wp_kses_data() for a title, wp_kses_post() for a content or a short
	 * description.
	 *
	 * @param string $field content, title or excerpt.
	 * @param string $text  The text.
	 * @return string
	 */
	public static function kses( $field, $text ) {
		$text = (string) $text;

		return 'title' === $field ? wp_kses_data( $text ) : wp_kses_post( $text );
	}

	/**
	 * Whether KSES takes nothing out of a text: the same text, or the same tokens written KSES's way (" />" for "/>",
	 * the attributes of a tag in another order).
	 * When Markup_Guard is not available, only the same text.
	 *
	 * @param string $field content, title or excerpt.
	 * @param string $text  The text.
	 * @return bool
	 */
	public static function kses_keeps( $field, $text ) {
		$text = (string) $text;
		$kept = self::kses( $field, $text );
		if ( $kept === $text ) {
			return true;
		}
		if ( ! Markup_Guard::available() ) {
			return false;
		}
		$read = self::tokens( $text );

		return null !== $read && self::tokens( $kept ) === $read;
	}

	/**
	 * What some markup holds, token by token: each tag with its attributes (a style's properties trimmed), each text
	 * and comment. Null when the markup is incomplete.
	 *
	 * @param string $html Markup.
	 * @return array|null
	 */
	private static function tokens( $html ) {
		$read   = array();
		$tokens = new \WP_HTML_Tag_Processor( $html );
		while ( $tokens->next_token() ) {
			$type = $tokens->get_token_type();
			if ( '#tag' !== $type ) {
				$read[] = array( $type, (string) $tokens->get_modifiable_text() );
				continue;
			}
			$token = array( $tokens->is_tag_closer() ? '/' : '', strtolower( (string) $tokens->get_tag() ) );
			if ( ! $tokens->is_tag_closer() ) {
				$names = (array) $tokens->get_attribute_names_with_prefix( '' );
				// By name: WordPress 7.2's KSES writes the attributes of a tag in alphabetical order.
				sort( $names, SORT_STRING );
				foreach ( $names as $name ) {
					$value = $tokens->get_attribute( $name );
					$value = true === $value ? '' : (string) $value;
					if ( 'style' === $name ) {
						$value = implode( ';', array_filter( array_map( 'trim', explode( ';', $value ) ), 'strlen' ) );
					}
					$token[] = $name . '=' . $value;
				}
				$token[] = (string) $tokens->get_modifiable_text();
			}
			$read[] = $token;
		}

		return $tokens->paused_at_incomplete_token() ? null : $read;
	}

	/**
	 * 422 laminarflow_admin_code: KSES, or another filter of the site, would change the stored text.
	 *
	 * @return WP_Error
	 */
	private static function admin_code() {
		return new WP_Error(
			'laminarflow_admin_code',
			__( 'WordPress’s KSES filter would change something this page holds now (most often code only an administrator may save, or a character it writes otherwise, such as &), so LaminarFlow changes nothing here: change it in WordPress.', 'laminarflow' ),
			array( 'status' => 422 )
		);
	}

	/**
	 * 422 laminarflow_kses: KSES would change the new text.
	 *
	 * @return WP_Error
	 */
	private static function kses_refused() {
		return new WP_Error(
			'laminarflow_kses',
			__( 'WordPress would change this text as it saves it for LaminarFlow, so nothing was changed.', 'laminarflow' ),
			array( 'status' => 422 )
		);
	}

	/**
	 * 500 laminarflow_not_saved, when what is there could not be kept first.
	 *
	 * @return WP_Error
	 */
	public static function not_kept() {
		return self::not_saved( __( 'What is there now could not be kept first, so nothing was changed.', 'laminarflow' ) );
	}

	/**
	 * The error for a save that was not run.
	 *
	 * @param string $said What Exact_Save says.
	 * @return WP_Error
	 */
	private static function not_run( $said ) {
		if ( 'altered' === $said ) {
			return self::admin_code();
		}
		if ( 'changed' === $said ) {
			return self::changed();
		}

		return new WP_Error( 'laminarflow_' . $said, Exact_Save::words( $said ), array( 'status' => 'busy' === $said ? 409 : 422 ) );
	}

	/**
	 * 500 laminarflow_not_saved: WordPress did not save it, or not as sent.
	 *
	 * @param string $message The reason.
	 * @return WP_Error
	 */
	private static function not_saved( $message ) {
		return new WP_Error( 'laminarflow_not_saved', $message, array( 'status' => 500 ) );
	}

	/**
	 * 404 laminarflow_not_found: no such content, image or state.
	 *
	 * @return WP_Error
	 */
	private static function not_found() {
		return new WP_Error(
			'laminarflow_not_found',
			__( 'There is no such published content on this site.', 'laminarflow' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * 409 laminarflow_changed: what is stored is not as "expect" says.
	 *
	 * @return WP_Error
	 */
	private static function changed() {
		return new WP_Error(
			'laminarflow_changed',
			__( 'This changed since LaminarFlow read it, so nothing was changed.', 'laminarflow' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * 400 rest_invalid_param: a missing or wrong argument.
	 *
	 * @return WP_Error
	 */
	private static function invalid() {
		return new WP_Error(
			'rest_invalid_param',
			__( 'Send what to change, each of its shape, in the JSON body.', 'laminarflow' ),
			array( 'status' => 400 )
		);
	}
}
