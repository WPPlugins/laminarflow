<?php
/**
 * Reads the widgets, footer parts, synced patterns and menus of the site, and makes the fixes offered for them.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * The places besides posts that the quick check reads: widgets, the footer template parts of a block theme, synced
 * patterns and menus. The fixes change a footer year, remove a dead link or give it another address, hide a classic
 * menu's item, or remove a link from a block menu. Each asks for the user's capability (may_change()) and reads the
 * place again at the click. HTML is saved only when a comparison finds that the fix alone changed it.
 */
final class Theme_Places {

	/**
	 * The option that holds the classic menu items hidden by the plugin, by ID.
	 */
	const HIDDEN_OPTION = 'laminarflow_hidden_menu_items';

	/**
	 * The setting that holds the text of each kind of widget read.
	 */
	const WIDGET_FIELDS = array(
		'block'       => 'content',
		'text'        => 'text',
		'custom_html' => 'content',
	);

	/**
	 * The widgets, footer template parts and published synced patterns, each with its kind, id, title and HTML.
	 *
	 * @return array<int, array{kind: string, id: string, title: string, html: string}>
	 */
	public static function html_places() {
		$places = array();
		$all    = Widgets::all();
		foreach ( $all['widgets'] as $widget ) {
			$place = self::widget_place( $widget );
			if ( null !== $place ) {
				$places[] = $place;
			}
		}
		foreach ( self::footer_parts() as $part ) {
			$places[] = self::part_place( $part );
		}
		foreach ( self::patterns() as $pattern ) {
			$places[] = self::pattern_place( $pattern );
		}

		return $places;
	}

	/**
	 * A place as it is stored, or null when there is none.
	 *
	 * @param string $kind widget, part or pattern.
	 * @param string $id   Its id.
	 * @return array{kind: string, id: string, title: string, html: string}|null
	 */
	public static function find( $kind, $id ) {
		if ( 'widget' === $kind ) {
			$widget = Widgets::find( (string) $id );
			return null !== $widget ? self::widget_place( $widget ) : null;
		}
		if ( 'part' === $kind ) {
			foreach ( self::footer_parts() as $part ) {
				if ( (string) $part->id === (string) $id ) {
					return self::part_place( $part );
				}
			}
			return null;
		}
		if ( 'pattern' === $kind ) {
			$post = get_post( absint( $id ) );
			return $post instanceof \WP_Post && 'wp_block' === $post->post_type && 'publish' === $post->post_status ? self::pattern_place( $post ) : null;
		}

		return null;
	}

	/**
	 * A widget as a place, or null for a kind that is not read or a widget without text.
	 *
	 * @param array $widget A widget, as Widgets::all() gives it.
	 * @return array{kind: string, id: string, title: string, html: string}|null
	 */
	private static function widget_place( array $widget ) {
		$kind = isset( $widget['id_base'] ) ? (string) $widget['id_base'] : '';
		if ( ! isset( self::WIDGET_FIELDS[ $kind ] ) ) {
			return null;
		}
		$field = self::WIDGET_FIELDS[ $kind ];
		$html  = isset( $widget['instance'][ $field ] ) && is_string( $widget['instance'][ $field ] ) ? $widget['instance'][ $field ] : '';
		if ( '' === trim( $html ) ) {
			return null;
		}
		$title = isset( $widget['instance']['title'] ) && is_string( $widget['instance']['title'] ) ? trim( wp_strip_all_tags( $widget['instance']['title'] ) ) : '';

		return array(
			'kind'  => 'widget',
			'id'    => (string) $widget['id'],
			'title' => sprintf(
				/* translators: 1: a widget's title, or "A widget", 2: the name of the sidebar it is in. */
				__( '%1$s, in %2$s', 'laminarflow' ),
				'' !== $title ? $title : __( 'A widget', 'laminarflow' ),
				'' !== (string) $widget['sidebar_name'] ? (string) $widget['sidebar_name'] : __( 'a sidebar', 'laminarflow' )
			),
			'html'  => $html,
		);
	}

	/**
	 * A footer template part as a place.
	 *
	 * @param \WP_Block_Template $part The part.
	 * @return array{kind: string, id: string, title: string, html: string}
	 */
	private static function part_place( $part ) {
		return array(
			'kind'  => 'part',
			'id'    => (string) $part->id,
			'title' => sprintf(
				/* translators: %s: the name of a template part, such as Footer. */
				__( 'The footer of your theme (%s)', 'laminarflow' ),
				'' !== (string) $part->title ? wp_strip_all_tags( (string) $part->title ) : (string) $part->slug
			),
			'html'  => (string) $part->content,
		);
	}

	/**
	 * A synced pattern as a place.
	 *
	 * @param \WP_Post $post The pattern.
	 * @return array{kind: string, id: string, title: string, html: string}
	 */
	private static function pattern_place( \WP_Post $post ) {
		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );

		return array(
			'kind'  => 'pattern',
			'id'    => (string) $post->ID,
			'title' => sprintf(
				/* translators: %s: the name of a synced pattern. */
				__( 'The synced pattern %s', 'laminarflow' ),
				'' !== $title ? $title : '#' . $post->ID
			),
			'html'  => (string) $post->post_content,
		);
	}

	/**
	 * The footer template parts of the active block theme, or none on a classic theme.
	 *
	 * @return \WP_Block_Template[]
	 */
	private static function footer_parts() {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() || ! function_exists( 'get_block_templates' ) ) {
			return array();
		}
		$parts = get_block_templates( array( 'area' => 'footer' ), 'wp_template_part' );

		return is_array( $parts ) ? array_values( array_filter( $parts, 'is_object' ) ) : array();
	}

	/**
	 * The published synced patterns: the wp_block posts that are not marked unsynced.
	 *
	 * @return \WP_Post[]
	 */
	private static function patterns() {
		$found = array();
		foreach ( self::every_published( 'wp_block' ) as $post ) {
			if ( 'unsynced' !== get_post_meta( $post->ID, 'wp_pattern_sync_status', true ) ) {
				$found[] = $post;
			}
		}

		return $found;
	}

	/**
	 * The published posts of a type in the order of their IDs, read 100 at a time.
	 *
	 * @param string $type The post type.
	 * @return \WP_Post[]
	 */
	private static function every_published( $type ) {
		$found = array();
		for ( $page = 1; ; $page++ ) {
			$posts = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => 100,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			$found = array_merge( $found, $posts );
			if ( count( $posts ) < 100 ) {
				break;
			}
		}

		return $found;
	}

	/**
	 * The custom links of the classic menus, and the navigation links of the published block menus.
	 *
	 * @return array<int, array{kind: string, id: string, title: string, url: string, menu: int}>
	 */
	public static function menu_links() {
		$links = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'publish' ) );
			foreach ( is_array( $items ) ? $items : array() as $item ) {
				if ( 'custom' !== $item->type || ! is_string( $item->url ) || '' === $item->url ) {
					continue;
				}
				$links[] = array(
					'kind'  => 'menu_item',
					'id'    => (string) $item->ID,
					'title' => sprintf(
						/* translators: 1: a menu item's words, 2: the menu's name. */
						__( '“%1$s” in the menu %2$s', 'laminarflow' ),
						wp_strip_all_tags( (string) $item->title ),
						wp_strip_all_tags( (string) $menu->name )
					),
					'url'   => (string) $item->url,
					'menu'  => (int) $menu->term_id,
				);
			}
		}
		foreach ( self::navigations() as $navigation ) {
			$title = trim( wp_strip_all_tags( (string) $navigation->post_title ) );
			foreach ( self::navigation_urls( parse_blocks( (string) $navigation->post_content ) ) as $url ) {
				$links[] = array(
					'kind'  => 'navigation',
					'id'    => (string) $navigation->ID,
					'title' => sprintf(
						/* translators: %s: the name of a block menu. */
						__( 'The menu %s', 'laminarflow' ),
						'' !== $title ? $title : '#' . $navigation->ID
					),
					'url'   => $url,
					'menu'  => (int) $navigation->ID,
				);
			}
		}

		return $links;
	}

	/**
	 * The published block menus (wp_navigation).
	 *
	 * @return \WP_Post[]
	 */
	private static function navigations() {
		return post_type_exists( 'wp_navigation' ) ? self::every_published( 'wp_navigation' ) : array();
	}

	/**
	 * The addresses of the core/navigation-link blocks among parsed blocks, at any depth, each once.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function navigation_urls( array $blocks ) {
		$urls = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'core/navigation-link' === $block['blockName'] && isset( $block['attrs']['url'] ) && is_string( $block['attrs']['url'] ) && '' !== $block['attrs']['url'] ) {
				$urls[] = $block['attrs']['url'];
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$urls = array_merge( $urls, self::navigation_urls( $block['innerBlocks'] ) );
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * The admin page where WordPress lets a place be changed.
	 *
	 * @param string $kind widget, part, pattern, menu_item or navigation.
	 * @param string $id   Its id.
	 * @param int    $menu The id of a classic menu (for menu_item).
	 * @return string Its address, or an empty string when this user may not change the place.
	 */
	public static function edit_url( $kind, $id, $menu = 0 ) {
		switch ( $kind ) {
			case 'widget':
				return current_user_can( 'edit_theme_options' ) ? admin_url( 'widgets.php' ) : '';
			case 'part':
				return current_user_can( 'edit_theme_options' ) ? admin_url( 'site-editor.php?postType=wp_template_part' ) : '';
			case 'pattern':
				return current_user_can( 'edit_post', absint( $id ) ) ? (string) get_edit_post_link( absint( $id ), 'raw' ) : '';
			case 'navigation':
				return current_user_can( 'edit_theme_options' ) ? admin_url( 'site-editor.php?postType=wp_navigation' ) : '';
			case 'menu_item':
				return current_user_can( 'edit_theme_options' ) ? admin_url( 'nav-menus.php?action=edit&menu=' . absint( $menu ) ) : '';
		}

		return '';
	}

	/**
	 * Whether this user may change a place: edit_post for a synced pattern, edit_theme_options for the others, both for
	 * a block menu.
	 *
	 * @param string $kind widget, part, pattern, menu_item or navigation.
	 * @param string $id   Its id.
	 * @return bool
	 */
	public static function may_change( $kind, $id ) {
		if ( 'pattern' === $kind ) {
			return current_user_can( 'edit_post', absint( $id ) );
		}
		if ( 'navigation' === $kind ) {
			return current_user_can( 'edit_theme_options' ) && current_user_can( 'edit_post', absint( $id ) );
		}

		return in_array( $kind, array( 'widget', 'part', 'menu_item' ), true ) && current_user_can( 'edit_theme_options' );
	}

	// ------------------------------------------------------------------------------------------------- the footer year

	/**
	 * The places with a copyright notice that names the site and a year before the expected one, each with that year.
	 *
	 * @param string $name     The site's name.
	 * @param int    $expected The year a notice should say.
	 * @return array<int, array{kind: string, id: string, title: string, year: int}>
	 */
	public static function copyright_places( $name, $expected ) {
		$found = array();
		foreach ( self::html_places() as $place ) {
			$year = self::old_year( $place['html'], $name, $expected );
			if ( null !== $year ) {
				$found[] = array(
					'kind'  => $place['kind'],
					'id'    => $place['id'],
					'title' => $place['title'],
					'year'  => $year,
				);
			}
		}

		return $found;
	}

	/**
	 * The earliest year, before the expected one, of the copyright notices in some HTML that name the site, or null.
	 *
	 * @param string $html     The HTML.
	 * @param string $name     The site's name.
	 * @param int    $expected The year a notice should say.
	 * @return int|null
	 */
	private static function old_year( $html, $name, $expected ) {
		if ( '' === trim( (string) $name ) ) {
			return null;
		}
		$notices = Text_Signals::copyright_notices( Text_Signals::visible_text( (string) $html ) );
		$probe   = $notices;
		$probe[] = array( 'owner' => '' );
		$year    = null;
		foreach ( Text_Signals::own_notices( $probe, $name ) as $index ) {
			if ( isset( $notices[ $index ] ) ) {
				$found = (int) Text_Signals::notice_year( $notices[ $index ] );
				if ( $found > 0 && $found < $expected ) {
					$year = null === $year ? $found : min( $year, $found );
				}
			}
		}

		return $year;
	}

	/**
	 * Whether a copyright notice in some HTML that names another owner than the site has a year.
	 *
	 * @param string $html The HTML.
	 * @param string $name The site's name.
	 * @param int    $year The year.
	 * @return bool
	 */
	private static function others_have( $html, $name, $year ) {
		$notices = Text_Signals::copyright_notices( Text_Signals::visible_text( (string) $html ) );
		$probe   = $notices;
		$probe[] = array( 'owner' => '' );
		$own     = Text_Signals::own_notices( $probe, $name );
		foreach ( $notices as $index => $notice ) {
			if ( ! in_array( $index, $own, true ) && ! empty( $notice['owner'] ) && (int) Text_Signals::notice_year( $notice ) === (int) $year ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The byte offsets of a year in some HTML after a copyright mark (the sign, its character references, "(c)" or
	 * "copyright"), with no tag between them and within 80 bytes of the mark.
	 *
	 * @param string $html The HTML.
	 * @param int    $year The year.
	 * @return int[]
	 */
	public static function year_offsets( $html, $year ) {
		$html    = (string) $html;
		$offsets = array();
		if ( ! preg_match_all( '/©|&copy;|&#0*169;|&#x0*a9;|\(c\)|\bcopyright\b/iu', $html, $marks, PREG_OFFSET_CAPTURE ) ) {
			return $offsets;
		}
		foreach ( $marks[0] as $mark ) {
			$start = (int) $mark[1];
			// A mark inside a tag is not text.
			$before = substr( $html, 0, $start );
			if ( strrpos( $before, '<' ) !== false && strrpos( $before, '<' ) > (int) strrpos( $before, '>' ) ) {
				continue;
			}
			$from = $start + strlen( $mark[0] );
			$run  = substr( $html, $from, 80 );
			$stop = strpos( $run, '<' );
			$run  = false === $stop ? $run : substr( $run, 0, $stop );
			if ( preg_match_all( '/(?<!\d)' . (int) $year . '(?!\d)/', $run, $years, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $years[0] as $found ) {
					$offsets[] = $from + (int) $found[1];
				}
			}
		}

		return array_values( array_unique( $offsets ) );
	}

	/**
	 * Whether $after is $before with only the years at these offsets changed from $was to $now.
	 *
	 * @param string $before  The content as it is.
	 * @param string $after   The content as it would be saved.
	 * @param int[]  $offsets The byte offsets of the years.
	 * @param int    $was     The year before.
	 * @param int    $now     The year after.
	 * @return bool
	 */
	public static function year_changed( $before, $after, array $offsets, $was, $now ) {
		$before = (string) $before;
		$after  = (string) $after;
		if ( ! $offsets || strlen( $before ) !== strlen( $after ) || 4 !== strlen( (string) (int) $was ) || 4 !== strlen( (string) (int) $now ) ) {
			return false;
		}
		$expected = $before;
		foreach ( $offsets as $offset ) {
			if ( substr( $before, $offset, 4 ) !== (string) (int) $was ) {
				return false;
			}
			$expected = substr_replace( $expected, (string) (int) $now, $offset, 4 );
		}

		return $expected === $after;
	}

	/**
	 * Changes a year behind in the copyright notices of a place to this year.
	 *
	 * @param string $kind widget, part or pattern.
	 * @param string $id   Its id.
	 * @param int    $old  The year the check-up read there.
	 * @return array{ok: bool, message: string}
	 */
	public static function fix_year( $kind, $id, $old ) {
		if ( ! self::may_change( $kind, $id ) ) {
			return self::outcome( false, __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
		}
		$place = self::find( $kind, $id );
		if ( null === $place ) {
			return self::outcome( false, __( 'This is no longer where the check-up found it: check again.', 'laminarflow' ) );
		}
		$new     = (int) gmdate( 'Y' );
		$offsets = self::year_offsets( $place['html'], (int) $old );
		if ( ! $offsets || (int) $old >= $new ) {
			return self::outcome( false, __( 'This footer no longer reads as the check-up read it, so nothing was changed. Check again.', 'laminarflow' ) );
		}
		if ( self::others_have( $place['html'], get_bloginfo( 'name' ), (int) $old ) ) {
			return self::outcome( false, __( 'Another notice there has the same year, so nothing was changed. Change it in WordPress.', 'laminarflow' ) );
		}
		$after = $place['html'];
		foreach ( $offsets as $offset ) {
			$after = substr_replace( $after, (string) $new, $offset, 4 );
		}
		$proven = static function ( $before, $saved ) use ( $offsets, $old, $new ) {
			return self::year_changed( $before, $saved, $offsets, $old, $new );
		};
		$saved  = self::save( $kind, $id, $place['html'], $after, $proven );
		if ( true !== $saved ) {
			return self::outcome( false, $saved );
		}

		return self::outcome(
			true,
			sprintf(
				/* translators: 1: a year, 2: a year. */
				__( 'The year changed from %1$s to %2$s.', 'laminarflow' ),
				(string) (int) $old,
				(string) $new
			)
		);
	}

	// ------------------------------------------------------------------------------------------------- dead links

	/**
	 * Removes the links to a dead address from a place, outside the blocks that need them, and keeps their words.
	 *
	 * @param array $item The item of the check-up (place, written).
	 * @return array{ok: bool, message: string}
	 */
	public static function unlink( array $item ) {
		$kind = (string) $item['place']['kind'];
		$id   = (string) $item['place']['id'];
		if ( ! self::may_change( $kind, $id ) ) {
			return self::outcome( false, __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
		}
		$place = self::find( $kind, $id );
		if ( null === $place ) {
			return self::outcome( false, __( 'This is no longer where the check-up found it: check again.', 'laminarflow' ) );
		}
		$written = (array) $item['written'];
		$after   = '';
		$count   = 0;
		foreach ( Fixes::pieces( $place['html'] ) as $piece ) {
			if ( null === $piece['block'] || ! in_array( $piece['block'], Fixes::EDITABLE_BLOCKS, true ) ) {
				$after .= $piece['html'];
				continue;
			}
			list( $html, $removed ) = Fixes::unlink_in_content( $piece['html'], $written );
			$after                 .= $html;
			$count                 += $removed;
		}
		if ( 0 === $count ) {
			return self::outcome( false, __( 'This link is no longer there as the check-up read it, or it is a button’s: give it another address.', 'laminarflow' ) );
		}
		$proven = static function ( $before, $saved ) use ( $written ) {
			return Edit_Guard::unlinked( $before, $saved, $written ) && ( ! Markup_Guard::available() || true === Markup_Guard::check( $before, $saved ) );
		};
		$saved  = self::save( $kind, $id, $place['html'], $after, $proven );
		if ( true !== $saved ) {
			return self::outcome( false, $saved );
		}

		return self::outcome( true, __( 'Link removed, its words kept.', 'laminarflow' ) );
	}

	/**
	 * Gives the links to a dead address in a place another address.
	 *
	 * @param array  $item    The item of the check-up (place, written).
	 * @param string $address The new address.
	 * @return array{ok: bool, message: string}
	 */
	public static function readdress( array $item, $address ) {
		$kind = (string) $item['place']['kind'];
		$id   = (string) $item['place']['id'];
		if ( ! self::may_change( $kind, $id ) ) {
			return self::outcome( false, __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
		}
		$place = self::find( $kind, $id );
		if ( null === $place ) {
			return self::outcome( false, __( 'This is no longer where the check-up found it: check again.', 'laminarflow' ) );
		}
		$written = (array) $item['written'];
		$after   = Fixes::readdress_in( $place['html'], $written, $address );
		if ( $after === $place['html'] ) {
			return self::outcome( false, __( 'This link is no longer there as the check-up read it: check again.', 'laminarflow' ) );
		}
		$saved = self::save(
			$kind,
			$id,
			$place['html'],
			$after,
			static function ( $before, $saved ) use ( $written, $address ) {
				return Edit_Guard::readdressed( $before, $saved, $written, $address );
			}
		);

		return true === $saved ? self::outcome( true, __( 'Address changed.', 'laminarflow' ) ) : self::outcome( false, $saved );
	}

	/**
	 * Hides the item of a classic menu that leads to a dead address: it becomes a draft, which the menu does not show.
	 *
	 * @param array $item The item of the check-up (place, written).
	 * @return array{ok: bool, message: string}
	 */
	public static function hide_menu_item( array $item ) {
		$id = absint( $item['place']['id'] );
		if ( ! self::may_change( 'menu_item', (string) $id ) ) {
			return self::outcome( false, __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
		}
		$post = get_post( $id );
		$url  = $post instanceof \WP_Post && 'nav_menu_item' === $post->post_type ? (string) get_post_meta( $id, '_menu_item_url', true ) : '';
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || 'custom' !== get_post_meta( $id, '_menu_item_type', true ) || ! in_array( $url, (array) $item['written'], true ) ) {
			return self::outcome( false, __( 'This menu item changed since the check-up, so nothing was changed. Check again.', 'laminarflow' ) );
		}
		if ( self::has_items_under( $id ) ) {
			return self::outcome( false, self::items_under_words() );
		}
		$hidden        = self::hidden();
		$hidden[ $id ] = array(
			'at'    => time(),
			'url'   => $url,
			'title' => (string) $item['place']['title'],
			'menu'  => isset( $item['place']['menu'] ) ? absint( $item['place']['menu'] ) : 0,
		);
		update_option( self::HIDDEN_OPTION, $hidden, false );
		$run  = Exact_Save::run( $post, array( 'post_status' => 'draft' ) );
		$said = is_string( $run ) ? Exact_Save::words( $run ) : '';
		if ( '' === $said ) {
			$said = Fixes::outcome_of_save( $id, $post, array( 'post_status' => 'draft' ) );
		}
		if ( 'draft' !== get_post_status( $id ) ) {
			unset( $hidden[ $id ] );
			update_option( self::HIDDEN_OPTION, $hidden, false );
		}
		if ( '' !== $said ) {
			return self::outcome( false, $said );
		}

		return self::outcome( true, __( 'The item is hidden from the menu. Show it again below whenever you want.', 'laminarflow' ) );
	}

	/**
	 * Whether a classic menu's item has others under it: WordPress shows those at the top of the menu while it is hidden.
	 *
	 * @param int $id The item.
	 * @return bool
	 */
	public static function has_items_under( $id ) {
		return array() !== get_posts(
			array(
				'post_type'   => 'nav_menu_item',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one menu's items.
				'meta_key'    => '_menu_item_menu_item_parent',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The same.
				'meta_value'  => (string) absint( $id ),
			)
		);
	}

	/**
	 * Why an item with others under it is not hidden.
	 *
	 * @return string
	 */
	public static function items_under_words() {
		return __( 'This menu item has others under it, and hiding it would move them, so nothing was changed. Change it in Appearance, Menus.', 'laminarflow' );
	}

	/**
	 * Publishes again the item of a classic menu that the plugin hid.
	 *
	 * @param int $id The ID of the item.
	 * @return array{ok: bool, message: string}
	 */
	public static function show_menu_item( $id ) {
		$id     = absint( $id );
		$hidden = self::hidden();
		if ( ! isset( $hidden[ $id ] ) || ! current_user_can( 'edit_theme_options' ) ) {
			return self::outcome( false, __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
		}
		$post = get_post( $id );
		if ( $post instanceof \WP_Post && 'nav_menu_item' === $post->post_type && 'draft' === $post->post_status ) {
			$run  = Exact_Save::run( $post, array( 'post_status' => 'publish' ) );
			$said = is_string( $run ) ? Exact_Save::words( $run ) : '';
			if ( '' === $said ) {
				$said = Fixes::outcome_of_save( $id, $post, array( 'post_status' => 'publish' ) );
			}
			if ( '' !== $said ) {
				return self::outcome( false, $said );
			}
		}
		unset( $hidden[ $id ] );
		update_option( self::HIDDEN_OPTION, $hidden, false );

		return self::outcome( true, __( 'The item shows in the menu again.', 'laminarflow' ) );
	}

	/**
	 * The classic menu items hidden by the plugin that are drafts, by ID, each with its time, address, title and menu.
	 *
	 * @return array<int, array{at: int, url: string, title: string, menu: int}>
	 */
	public static function hidden() {
		$hidden = get_option( self::HIDDEN_OPTION );
		$kept   = array();
		foreach ( is_array( $hidden ) ? $hidden : array() as $id => $item ) {
			if ( is_array( $item ) && 'draft' === get_post_status( (int) $id ) ) {
				$kept[ (int) $id ] = array(
					'at'    => isset( $item['at'] ) ? (int) $item['at'] : 0,
					'url'   => isset( $item['url'] ) ? (string) $item['url'] : '',
					'title' => isset( $item['title'] ) ? (string) $item['title'] : '',
					'menu'  => isset( $item['menu'] ) ? (int) $item['menu'] : 0,
				);
			}
		}

		return $kept;
	}

	/**
	 * Removes the links to a dead address from a block menu: its navigation link blocks without inner blocks. The menu
	 * is kept as it was first (Kept).
	 *
	 * @param array $item The item of the check-up (place, written).
	 * @return array{ok: bool, message: string}
	 */
	public static function remove_navigation_link( array $item ) {
		$id = absint( $item['place']['id'] );
		if ( ! self::may_change( 'navigation', (string) $id ) ) {
			return self::outcome( false, __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'wp_navigation' !== $post->post_type || 'publish' !== $post->post_status ) {
			return self::outcome( false, __( 'This menu changed since the check-up, so nothing was changed. Check again.', 'laminarflow' ) );
		}
		$written = (array) $item['written'];
		$before  = (string) $post->post_content;
		$removed = array();
		if ( preg_match_all( Fixes::BLOCK_DELIMITER, $before, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $match ) {
				$void      = isset( $match['void'] ) && -1 !== $match['void'][1];
				$namespace = isset( $match['namespace'] ) && -1 !== $match['namespace'][1] ? $match['namespace'][0] : 'core/';
				if ( ! $void || 'core/' !== $namespace || 'navigation-link' !== $match['name'][0] || ! isset( $match['attrs'] ) || -1 === $match['attrs'][1] ) {
					continue;
				}
				$attrs = json_decode( $match['attrs'][0], true );
				if ( is_array( $attrs ) && isset( $attrs['url'] ) && in_array( $attrs['url'], $written, true ) ) {
					$removed[] = array( (int) $match[0][1], strlen( $match[0][0] ) );
				}
			}
		}
		if ( ! $removed ) {
			return self::outcome( false, __( 'This link is no longer in the menu as the check-up read it, or it has a submenu: change it in Appearance, Editor, Navigation.', 'laminarflow' ) );
		}
		$after = $before;
		foreach ( array_reverse( $removed ) as $cut ) {
			$after = substr_replace( $after, '', $cut[0], $cut[1] );
		}
		$proven = static function ( $was, $saved ) use ( $removed, $written ) {
			$expected = $was;
			foreach ( array_reverse( $removed ) as $cut ) {
				$expected = substr_replace( $expected, '', $cut[0], $cut[1] );
			}
			return $expected === $saved && ! array_intersect( $written, self::navigation_urls( parse_blocks( $saved ) ) );
		};
		$saved  = self::save_post( $post, $after, $proven );
		if ( true !== $saved ) {
			return self::outcome( false, $saved );
		}

		return self::outcome( true, __( 'The link is removed from the menu. Reload this page to put it back, under Changed here.', 'laminarflow' ) );
	}

	// ------------------------------------------------------------------------------------------------- saving

	/**
	 * Saves the HTML of a place as a fix changed it, when the comparison accepts it.
	 *
	 * @param string   $kind   widget, part or pattern.
	 * @param string   $id     Its id.
	 * @param string   $before Its HTML as read.
	 * @param string   $after  Its HTML as changed.
	 * @param callable $proven Given the HTML as it is and as it would be saved, whether it is only the fix.
	 * @return true|string True, or why nothing was saved.
	 */
	private static function save( $kind, $id, $before, $after, callable $proven ) {
		if ( 'widget' === $kind ) {
			return self::save_widget( $id, $before, $after, $proven );
		}
		if ( 'pattern' === $kind ) {
			$post = get_post( absint( $id ) );
			return $post instanceof \WP_Post ? self::save_post( $post, $after, $proven ) : __( 'This is no longer where the check-up found it: check again.', 'laminarflow' );
		}
		if ( 'part' === $kind ) {
			return self::save_part( $id, $before, $after, $proven );
		}

		return __( 'This fix does not exist.', 'laminarflow' );
	}

	/**
	 * Saves the text of a widget when the comparison accepts it, filtered with wp_kses_post() for a user without
	 * unfiltered_html. A copy of the text before is kept (Kept).
	 *
	 * @param string   $id     The id of the widget.
	 * @param string   $before Its text as read.
	 * @param string   $after  Its text as changed.
	 * @param callable $proven Given the HTML as it is and as it would be saved, whether it is only the fix.
	 * @return true|string True, or why nothing was saved.
	 */
	private static function save_widget( $id, $before, $after, callable $proven ) {
		$parsed = Widgets::parse( $id );
		if ( null === $parsed || ! isset( self::WIDGET_FIELDS[ $parsed['kind'] ] ) ) {
			return __( 'This is no longer where the check-up found it: check again.', 'laminarflow' );
		}
		$saved = current_user_can( 'unfiltered_html' ) ? $after : wp_kses_post( $after );
		// Compared with the text before as KSES writes it for this user, when only its tags are written otherwise.
		$as_is = current_user_can( 'unfiltered_html' ) || ! Exact_Save::same_but_tags( $before, wp_kses_post( $before ) ) ? $before : wp_kses_post( $before );
		if ( ! $proven( $as_is, $saved ) ) {
			return __( 'Saving it would change more than this fix, so nothing was changed. Change it in Appearance, Widgets.', 'laminarflow' );
		}
		$field  = self::WIDGET_FIELDS[ $parsed['kind'] ];
		$widget = self::find( 'widget', $id );
		$kept   = Kept::add_widget( $id, $field, null !== $widget ? (string) $widget['title'] : (string) $id, $before, $saved );
		if ( '' === $kept ) {
			return self::not_kept();
		}
		$written = Widgets::save_field( $id, $field, $before, $saved );
		if ( is_wp_error( $written ) ) {
			Kept::forget( $kept );

			return $written->get_error_message();
		}

		return true;
	}

	/**
	 * Saves the HTML of a footer template part in its post, or in a new post of the part when only a file of the theme
	 * holds it. The file is not changed.
	 *
	 * @param string   $id     The id of the part (theme//slug).
	 * @param string   $before Its HTML as read.
	 * @param string   $after  Its HTML as changed.
	 * @param callable $proven Given the HTML as it is and as it would be saved, whether it is only the fix.
	 * @return true|string True, or why nothing was saved.
	 */
	private static function save_part( $id, $before, $after, callable $proven ) {
		$part = null;
		foreach ( self::footer_parts() as $candidate ) {
			if ( (string) $candidate->id === (string) $id ) {
				$part = $candidate;
			}
		}
		if ( null === $part || (string) $part->content !== (string) $before ) {
			return __( 'This footer changed since the check-up, so nothing was changed. Check again.', 'laminarflow' );
		}
		if ( ! empty( $part->wp_id ) ) {
			$post = get_post( (int) $part->wp_id );
			return $post instanceof \WP_Post ? self::save_post( $post, $after, $proven ) : __( 'This footer changed since the check-up, so nothing was changed. Check again.', 'laminarflow' );
		}
		$saved = wp_unslash( sanitize_post_field( 'post_content', wp_slash( $after ), 0, 'db' ) );
		if ( ! $proven( $before, $saved ) ) {
			return __( 'Saving it would change more than this fix, so nothing was changed. Change it in Appearance, Editor.', 'laminarflow' );
		}
		$asked = array(
			'post_status'  => 'publish',
			'post_title'   => (string) $part->title,
			'post_excerpt' => (string) $part->description,
			'post_content' => $after,
		);
		$new   = wp_insert_post(
			wp_slash(
				$asked + array(
					'post_type'     => 'wp_template_part',
					'post_name'     => (string) $part->slug,
					'page_template' => null,
				)
			),
			true
		);
		if ( is_wp_error( $new ) || ! $new ) {
			return __( 'WordPress did not save this change.', 'laminarflow' );
		}
		wp_set_post_terms( (int) $new, array( (string) $part->theme ), 'wp_theme' );
		wp_set_post_terms( (int) $new, array( (string) $part->area ), 'wp_template_part_area' );
		$made = get_post( (int) $new );
		if ( ! $made instanceof \WP_Post ) {
			return __( 'WordPress did not save this change.', 'laminarflow' );
		}
		Kept::add( $made, array( 'content' => $before ), array( 'content' => (string) $made->post_content ), 'fix' );
		foreach ( $asked as $column => $value ) {
			$asked[ $column ] = wp_unslash( sanitize_post_field( $column, wp_slash( $value ), 0, 'db' ) );
		}
		$said = Fixes::stored_otherwise( (int) $new, $made, $asked );
		if ( '' !== $said ) {
			return Fixes::saved_otherwise( $said );
		}

		return true;
	}

	/**
	 * Saves the content of a post when nobody else has it open in the editor and the comparison accepts what WordPress
	 * would store. The post is kept as it was first (Kept).
	 *
	 * @param \WP_Post $post   The post.
	 * @param string   $after  Its content as changed.
	 * @param callable $proven Given the HTML as it is and as it would be saved, whether it is only the fix.
	 * @return true|string True, or why nothing was saved.
	 */
	private static function save_post( \WP_Post $post, $after, callable $proven ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return __( 'Sorry, you are not allowed to change this.', 'laminarflow' );
		}
		if ( '' !== Fixes::editor_of( $post->ID ) ) {
			return __( 'Someone is editing it in WordPress right now, so nothing was changed. Try again once they are done.', 'laminarflow' );
		}
		$saved = wp_unslash( sanitize_post_field( 'post_content', wp_slash( $after ), $post->ID, 'db' ) );
		if ( ! $proven( Exact_Save::as_stored( 'content', (string) $post->post_content ), (string) $saved ) ) {
			return __( 'Saving it would change more than this fix, so nothing was changed. Change it in WordPress’s editor.', 'laminarflow' );
		}
		$said = Exact_Save::refusal( $post, array( 'post_content' => $after ) );
		if ( '' !== $said ) {
			return Exact_Save::words( $said );
		}
		if ( wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $post->ID );
		}
		$kept = Kept::add( $post, array( 'content' => (string) $post->post_content ), array( 'content' => (string) $saved ), 'fix' );
		if ( '' === $kept ) {
			return self::not_kept();
		}
		$run = Exact_Save::run( $post, array( 'post_content' => $after ) );
		if ( is_string( $run ) && '' !== $run ) {
			Kept::forget( $kept );

			return Exact_Save::words( $run );
		}
		$said = Fixes::outcome_of_save( $post->ID, $post, array( 'post_content' => (string) $saved ) );
		if ( '' === Fixes::stored_otherwise( $post->ID, $post, array() ) ) {
			Kept::forget( $kept );

			return $said;
		}
		Kept::saved( $kept, $post->ID, array( 'content' => (string) get_post_field( 'post_content', $post->ID, 'raw' ) ) );
		if ( '' !== $said ) {
			return $said;
		}

		return true;
	}

	/**
	 * Why a fix was not made when what it replaces could not be kept.
	 *
	 * @return string
	 */
	private static function not_kept() {
		return __( 'What is there now could not be kept first, so nothing was changed.', 'laminarflow' );
	}

	/**
	 * The answer of a fix.
	 *
	 * @param bool   $ok      Whether it was made.
	 * @param string $message The words for the user.
	 * @return array{ok: bool, message: string}
	 */
	private static function outcome( $ok, $message ) {
		return array(
			'ok'      => (bool) $ok,
			'message' => (string) $message,
		);
	}
}
