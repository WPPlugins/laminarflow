<?php
/**
 * The fixes a user makes on the plugin's page.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * The fixes of what the quick check lists. Each asks for the capability WordPress asks for that change. A post's
 * content is saved with wp_update_post() after it is kept as it was (keep_first()); a description goes through the SEO
 * plugin, or the plugin's own field without one (Seo_Plugins). No fix trashes or deletes a post, a page, a comment or a
 * term.
 */
final class Fixes {

	/**
	 * The longest alt text accepted, in characters.
	 */
	const MAX_ALT_LENGTH = 250;

	/**
	 * The blocks where removing a link or setting an alt text changes the HTML only; '' is content outside any block.
	 */
	const EDITABLE_BLOCKS = array( '', 'core/freeform', 'core/html', 'core/shortcode', 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/quote', 'core/pullquote', 'core/verse', 'core/preformatted', 'core/table', 'core/details', 'core/image', 'core/media-text' );

	/**
	 * The longest address accepted for a link, in bytes.
	 */
	const MAX_ADDRESS_LENGTH = 1000;

	/**
	 * A block's delimiter, as WP_Block_Parser::next_token() reads it.
	 */
	const BLOCK_DELIMITER = '/<!--[ \t\f\r\n]+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)[ \t\f\r\n]+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}[ \t\f\r\n]+\/?-->).)*+)?}[ \t\f\r\n]+)?(?P<void>\/)?-->/s';

	/**
	 * Cuts a content into its pieces of HTML, each with the name of its innermost block ('' outside any block), and the
	 * block delimiters between them (block null). Joined, the pieces give the content back byte for byte.
	 *
	 * @param string $content A post's content.
	 * @return array[] Each array{html: string, block: string|null}.
	 */
	public static function pieces( $content ) {
		$content = (string) $content;
		$pieces  = array();
		$open    = array();
		$offset  = 0;
		$matches = array();
		$found   = false !== strpos( $content, '<!--' ) ? preg_match_all( self::BLOCK_DELIMITER, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) : 0;
		if ( false === $found ) {
			// A limit of PHP's regular expressions was reached: no block has this name, so nothing is changed.
			return array(
				array(
					'html'  => $content,
					'block' => '(unread)',
				),
			);
		}
		if ( $found ) {
			foreach ( $matches as $match ) {
				$start = (int) $match[0][1];
				if ( $start > $offset ) {
					$pieces[] = array(
						'html'  => substr( $content, $offset, $start - $offset ),
						'block' => $open ? (string) end( $open ) : '',
					);
				}
				$pieces[]  = array(
					'html'  => $match[0][0],
					'block' => null,
				);
				$namespace = isset( $match['namespace'] ) && -1 !== $match['namespace'][1] ? $match['namespace'][0] : 'core/';
				if ( isset( $match['closer'] ) && -1 !== $match['closer'][1] ) {
					array_pop( $open );
				} elseif ( ! ( isset( $match['void'] ) && -1 !== $match['void'][1] ) ) {
					$open[] = $namespace . $match['name'][0];
				}
				$offset = $start + strlen( $match[0][0] );
			}
		}
		if ( $offset < strlen( $content ) ) {
			$pieces[] = array(
				'html'  => substr( $content, $offset ),
				'block' => $open ? (string) end( $open ) : '',
			);
		}

		return $pieces;
	}

	/**
	 * Saves the description typed for a listed post that has none, through the SEO plugin the check-up read.
	 *
	 * @param int    $post_id The post.
	 * @param string $text    The description, unslashed.
	 * @return array{ok: bool, message: string}
	 */
	public static function description( $post_id, $text ) {
		$key  = 'p' . (int) $post_id;
		$item = self::item( 'missing_description', $key );
		if ( ! $item ) {
			return self::gone();
		}
		$post = get_post( $post_id );
		if ( $post && ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::refused();
		}
		if ( ! Checkup::listed_post( $post_id ) ) {
			Checkup::resolve_item( 'missing_description', $key );

			return self::unpublished();
		}
		$seo    = Seo_Plugins::active();
		$listed = self::finding_data( 'missing_description', 'plugin' );
		// The page names the SEO plugin the check-up read, so the text goes to that one only.
		if ( $seo['plugin'] !== $listed ) {
			return self::failed( __( 'Your SEO plugin changed since the check-up, so nothing was changed. Check again, then type the description.', 'laminarflow' ) );
		}
		if ( ! $seo['writable'] ) {
			return self::failed( $seo['reason'] );
		}
		if ( ! Seo_Plugins::user_may_edit( $seo['plugin'] ) ) {
			return self::refused();
		}
		// A description written after the check-up is not replaced.
		if ( '' !== trim( Seo_Plugins::read( $seo['plugin'], $post->ID ) ) ) {
			Checkup::resolve_item( 'missing_description', $key );

			return self::failed( __( 'It has a description now: it was written since the check-up, so nothing was changed. To change it, open it in the editor.', 'laminarflow' ) );
		}
		// The next save of an editor open elsewhere writes the SEO plugin's box back; the plugin's own field has no box.
		$editor = Seo_Plugins::OWN === $seo['plugin'] ? '' : self::editor_of( $post->ID );
		if ( '' !== $editor ) {
			return self::failed(
				sprintf(
					/* translators: %s: the name of the user who has the post open. */
					__( '%s has it open in the editor right now, and their next save would put back the description their editor shows, so nothing was changed. Type it once they are done.', 'laminarflow' ),
					$editor
				)
			);
		}

		$text = sanitize_textarea_field( $text );
		if ( '' === trim( $text ) ) {
			return self::failed( __( 'Type a description first.', 'laminarflow' ) );
		}
		if ( mb_strlen( $text ) > MAX_DESCRIPTION_LENGTH ) {
			return self::failed( __( 'The description is longer than 320 characters.', 'laminarflow' ) );
		}

		$written = Seo_Plugins::write( $seo['plugin'], $post->ID, $text );
		if ( is_wp_error( $written ) ) {
			return self::failed( $written->get_error_message() );
		}
		// Something on the site can keep the SEO plugin from storing it.
		if ( '' === trim( Seo_Plugins::read( $seo['plugin'], $post->ID ) ) ) {
			return self::failed( __( 'Your SEO plugin did not keep the description: something on your site stopped it. Type it in the editor, in your SEO plugin’s box.', 'laminarflow' ) );
		}
		Checkup::resolve_item( 'missing_description', $key );

		return self::done( __( 'Description saved.', 'laminarflow' ) );
	}

	/**
	 * A field of the data of a kind of finding in the last check-up, or null.
	 *
	 * @param string $type  The kind.
	 * @param string $field The field.
	 * @return mixed
	 */
	private static function finding_data( $type, $field ) {
		$result = Checkup::result();
		foreach ( $result ? $result['findings'] : array() as $finding ) {
			if ( $finding['type'] === $type ) {
				return isset( $finding['data'][ $field ] ) ? $finding['data'][ $field ] : null;
			}
		}

		return null;
	}

	/**
	 * The name of another user who has a post open in the editor (wp_check_post_lock()), or an empty string.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	public static function editor_of( $post_id ) {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$user = wp_check_post_lock( (int) $post_id );
		$user = $user ? get_userdata( (int) $user ) : false;
		if ( ! $user ) {
			return '';
		}
		$name = trim( wp_strip_all_tags( (string) $user->display_name ) );

		return '' !== $name ? $name : (string) $user->user_login;
	}

	/**
	 * Saves the alt text typed for a listed photo: in the media library when it has none there, and in the content of
	 * the posts that show the photo without one. For a photo listed by language, in those posts only.
	 *
	 * @param string $key  The photo's key in the last check-up.
	 * @param string $text The alt text, unslashed.
	 * @return array{ok: bool, message: string}
	 */
	public static function alt( $key, $text ) {
		$item = self::item( 'images_without_alt', $key );
		if ( ! $item ) {
			return self::gone();
		}
		$item['posts']    = self::published( $item['posts'] );
		$item['featured'] = self::published( $item['featured'] );
		if ( ! $item['posts'] && ! $item['featured'] ) {
			Checkup::resolve_item( 'images_without_alt', $key );

			return self::unpublished( true );
		}
		$attachment = (int) $item['attachment'];
		if ( ! self::still_without_alt( $item ) ) {
			Checkup::resolve_item( 'images_without_alt', $key );

			return $attachment > 0 && ! get_post( $attachment )
				? self::failed( __( 'This photo was deleted from the media library since the check-up, so nothing was changed.', 'laminarflow' ) )
				: self::failed( __( 'This photo has its description now: it was typed since the check-up, so nothing was changed.', 'laminarflow' ) );
		}
		$text = sanitize_text_field( $text );
		if ( '' === $text ) {
			return self::failed( __( 'Type what the photo shows first.', 'laminarflow' ) );
		}
		if ( mb_strlen( $text ) > self::MAX_ALT_LENGTH ) {
			return self::failed( __( 'The description is longer than 250 characters: describe the photo in a sentence.', 'laminarflow' ) );
		}

		$changed = 0;
		$altered = 0;
		$left    = array();
		$notes   = array();
		$library = false;
		$kept    = false;
		// The photo can be deleted from the media library after the check-up; an ID that is no image of it is not one.
		$photo       = $attachment > 0 && wp_attachment_is_image( $attachment ) ? get_post( $attachment ) : null;
		$library_alt = $photo ? trim( (string) get_post_meta( $attachment, '_wp_attachment_image_alt', true ) ) : '';
		$shown       = count( $item['featured'] );
		// A photo listed by language: every language shows the media library's alt text, so only the posts are changed.
		$shared = isset( $item['lang'] );
		// Edit_Guard reads the key without its language in the content.
		$photo_key = $shared ? (string) preg_replace( '/@[^@]*$/', '', $key ) : $key;
		if ( $shared ) {
			if ( $shown ) {
				$left['shared'] = $shown;
			}
		} elseif ( $photo && '' !== $library_alt ) {
			// The media library's own alt text is not replaced, and featured images show it.
			if ( $library_alt === $text ) {
				$library = true;
			} else {
				$kept = true;
			}
		} elseif ( $photo && current_user_can( 'edit_post', $attachment ) ) {
			update_post_meta( $attachment, '_wp_attachment_image_alt', wp_slash( $text ) );
			// Something on the site can keep WordPress from storing it.
			if ( '' !== trim( (string) get_post_meta( $attachment, '_wp_attachment_image_alt', true ) ) ) {
				++$changed;
				$library = true;
			} elseif ( $shown ) {
				// Featured images show the media library's alt text.
				$left['library'] = $shown;
			} else {
				$notes[] = __( 'WordPress did not keep it in the media library: something on your site stopped it.', 'laminarflow' );
			}
		} elseif ( $photo ) {
			if ( $shown ) {
				$left['photo'] = $shown;
			} else {
				$notes[] = __( 'The media library’s description of this photo is left as it was: you may not edit that photo there.', 'laminarflow' );
			}
		}

		foreach ( $item['posts'] as $post_id ) {
			// These page builders show the media library's alt text.
			if ( ( $library || $kept ) && self::is_builder( (int) $post_id ) ) {
				continue;
			}
			$outcome = self::change_content(
				(int) $post_id,
				static function ( $html ) use ( $attachment, $item, $text ) {
					return Fixes::alt_in_content( $html, $attachment, (string) $item['src'], $text );
				},
				static function ( $before, $after ) use ( $photo_key, $text ) {
					return Edit_Guard::alt_typed( $before, $after, $photo_key, $text );
				},
				// A Cover block keeps the alt text in its settings and in its img.
				static function ( $content ) use ( $attachment, $item, $text ) {
					return Fixes::alt_in_covers( $content, $attachment, (string) $item['src'], $text );
				}
			);
			$changed += $outcome['changed'] ? 1 : 0;
			$altered += empty( $outcome['altered'] ) ? 0 : 1;
			if ( '' !== $outcome['left'] ) {
				$left[ $outcome['left'] ] = ( isset( $left[ $outcome['left'] ] ) ? $left[ $outcome['left'] ] : 0 ) + 1;
			}
		}

		if ( 0 === $changed && $left && ! array_diff( array_keys( $left ), array( 'rights', 'photo' ) ) && ! $notes ) {
			return self::refused();
		}
		if ( $kept && $changed > 0 ) {
			$notes[] = __( 'The description the media library has for this photo was kept as it was.', 'laminarflow' );
		}
		$noted = ( $notes ? ' ' . implode( ' ', $notes ) : '' ) . self::altered_note( $altered );
		if ( $left ) {
			$count = array_sum( $left );
			if ( 0 === $changed ) {
				/* translators: %d: how many posts or pages show the photo without a description. */
				$message = _n( 'Nothing was changed: %d post or page shows the photo without a description.', 'Nothing was changed: %d posts or pages show the photo without a description.', $count, 'laminarflow' );
			} else {
				/* translators: %d: how many posts or pages still show the photo without a description. */
				$message = _n( 'Photo description saved. %d post or page still shows the photo without it.', 'Photo description saved. %d posts or pages still show the photo without it.', $count, 'laminarflow' );
			}
			// A featured image shows the media library's alt text, which the post's editor does not change.
			$in_posts = array_diff( array_keys( $left ), array( 'photo', 'library', 'shared' ) );
			$message  = sprintf( $message, $count ) . ( $in_posts ? ' ' . __( 'Type it there, in the editor.', 'laminarflow' ) : '' )
				. self::why_left( $left, __( 'The photo is in a block that keeps its own description, such as a cover.', 'laminarflow' ) ) . $noted;

			return 0 === $changed ? self::failed( $message ) : self::done( $message );
		}
		if ( 0 === $changed ) {
			return self::failed( __( 'Nothing was changed.', 'laminarflow' ) . $noted );
		}
		if ( $notes ) {
			Checkup::resolve_item( 'images_without_alt', $key );

			return self::done( __( 'Photo description saved in the posts.', 'laminarflow' ) . $noted );
		}
		Checkup::resolve_item( 'images_without_alt', $key );

		return self::done( __( 'Photo description saved.', 'laminarflow' ) . $noted );
	}

	/**
	 * The IDs in a list whose posts the check-up reads (Checkup::listed_post()).
	 *
	 * @param array $ids The posts' IDs.
	 * @return int[]
	 */
	private static function published( $ids ) {
		$kept = array();
		foreach ( (array) $ids as $id ) {
			if ( Checkup::listed_post( (int) $id ) ) {
				$kept[] = (int) $id;
			}
		}

		return $kept;
	}

	/**
	 * The answer for an item whose posts the check-up does not read.
	 *
	 * @param bool $several Whether the item can be in several posts (a photo, a link) rather than being one.
	 * @return array{ok: bool, message: string}
	 */
	private static function unpublished( $several = false ) {
		return self::failed(
			$several
				? __( 'The pages and posts where the check-up found this are no longer published: they were deleted, moved to the trash or unpublished since, so nothing was changed.', 'laminarflow' )
				: __( 'This page or post is no longer published: it was deleted, moved to the trash or unpublished since the check-up, so nothing was changed.', 'laminarflow' )
		);
	}

	/**
	 * Removes a dead link from the posts the check-up found it in and keeps its words as plain text, or fixes it in its
	 * place (unlink_place()).
	 *
	 * @param string $key The link's key in the last check-up.
	 * @return array{ok: bool, message: string}
	 */
	public static function unlink( $key ) {
		$item = self::item( 'broken_links', $key );
		if ( ! $item ) {
			return self::gone();
		}
		if ( isset( $item['place']['kind'] ) ) {
			return self::unlink_place( $key, $item );
		}
		if ( empty( $item['plain'] ) ) {
			return self::failed( self::needs_its_link() );
		}
		if ( self::leads_now( $item, $key ) ) {
			return self::led_back();
		}
		$item['posts'] = self::published( $item['posts'] );
		if ( ! $item['posts'] ) {
			Checkup::resolve_item( 'broken_links', $key );

			return self::unpublished( true );
		}
		$now = self::link_now( $item );
		if ( '' === $now ) {
			Checkup::resolve_item( 'broken_links', $key );

			return self::failed( __( 'This link is no longer in those posts: they changed since the check-up, so nothing was removed.', 'laminarflow' ) );
		}
		if ( 'button' === $now ) {
			return self::failed( self::needs_its_link() );
		}

		$changed = 0;
		$altered = 0;
		$left    = array();
		foreach ( $item['posts'] as $post_id ) {
			$outcome  = self::change_content(
				(int) $post_id,
				static function ( $html ) use ( $item ) {
					return Fixes::unlink_in_content( $html, (array) $item['written'] );
				},
				static function ( $before, $after ) use ( $item ) {
					return Edit_Guard::unlinked( $before, $after, (array) $item['written'] ) && ( ! Markup_Guard::available() || true === Markup_Guard::check( $before, $after ) );
				}
			);
			$changed += $outcome['changed'] ? 1 : 0;
			$altered += empty( $outcome['altered'] ) ? 0 : 1;
			$reason   = $outcome['left'];
			// The link is there, written in a way unlink_in_content() leaves as it is.
			if ( '' === $reason && 'plain' === self::link_now(
				array(
					'posts'   => array( (int) $post_id ),
					'written' => (array) $item['written'],
				)
			) ) {
				$reason = 'unread';
			}
			if ( '' !== $reason ) {
				$left[ $reason ] = ( isset( $left[ $reason ] ) ? $left[ $reason ] : 0 ) + 1;
			}
		}

		if ( 0 === $changed && $left && array( 'rights' ) === array_keys( $left ) ) {
			return self::refused();
		}
		if ( $left ) {
			$count = array_sum( $left );
			if ( 0 === $changed ) {
				/* translators: %d: how many posts or pages keep the link. */
				$message = _n( 'Nothing was changed: %d post or page keeps the link.', 'Nothing was changed: %d posts or pages keep the link.', $count, 'laminarflow' );
			} else {
				/* translators: %d: how many posts or pages keep the link. */
				$message = _n( 'Link removed where it could be. %d post or page keeps it.', 'Link removed where it could be. %d posts or pages keep it.', $count, 'laminarflow' );
			}
			$message = sprintf( $message, $count ) . self::why_left( $left, __( 'There it is a button’s, or in a block that needs it, such as a file: give it another address.', 'laminarflow' ) ) . self::altered_note( $altered );

			return 0 === $changed ? self::failed( $message ) : self::done( $message );
		}
		if ( ! empty( $item['button'] ) ) {
			return self::done( __( 'Link removed where it could be. A button, or a block that needs its link such as a file, keeps it: give it another address.', 'laminarflow' ) . self::altered_note( $altered ) );
		}
		Checkup::resolve_item( 'broken_links', $key );

		return self::done( __( 'Link removed, its words kept.', 'laminarflow' ) . self::altered_note( $altered ) );
	}

	/**
	 * Whether a listed link leads somewhere at the click; its item is then taken out of the last check-up.
	 *
	 * @param array  $item The item (written).
	 * @param string $key  Its key.
	 * @return bool
	 */
	private static function leads_now( array $item, $key ) {
		foreach ( (array) $item['written'] as $written ) {
			if ( ! Link_Resolver::unreachable( (string) $written ) && Link_Resolver::OK === Link_Resolver::resolve( (string) $written ) ) {
				Checkup::resolve_item( 'broken_links', $key );

				return true;
			}
		}

		return false;
	}

	/**
	 * The answer for a link that leads somewhere.
	 *
	 * @return array{ok: bool, message: string}
	 */
	private static function led_back() {
		return self::failed( __( 'This link leads somewhere now: it changed since the check-up, so nothing was changed.', 'laminarflow' ) );
	}

	/**
	 * The sentence for a link that is not removed alone: a button's, or one in a block that needs it.
	 *
	 * @return string
	 */
	public static function needs_its_link() {
		return __( 'This link is a button’s, or in a block that needs it, such as a file: give it another address.', 'laminarflow' );
	}

	/**
	 * Gives every link to a dead address in the listed posts or place the address typed, in any block and in the
	 * settings of blocks that hold it. The address typed leads to a page of this site that exists, or to another site,
	 * which is not requested.
	 *
	 * @param string $key     The link's key in the last check-up.
	 * @param string $address The address typed, as a clean URL.
	 * @return array{ok: bool, message: string}
	 */
	public static function address( $key, $address ) {
		$item = self::item( 'broken_links', $key );
		// A space typed after the address comes as %20 in a clean URL.
		$address = (string) preg_replace( '/(?:%20)+$/', '', (string) $address );
		if ( ! $item ) {
			return self::gone();
		}
		if ( ! preg_match( '#^(?:https?://[^/\s]|/(?!/))#i', $address ) || strlen( $address ) > self::MAX_ADDRESS_LENGTH ) {
			return self::failed( __( 'Type the address of a page, such as /contact/ or https://example.com/contact/.', 'laminarflow' ) );
		}
		$written = (array) $item['written'];
		if ( in_array( $address, $written, true ) || Link_Resolver::unreachable( $address ) || ( Link_Resolver::is_own( $address ) && Link_Resolver::OK !== Link_Resolver::resolve( $address ) ) ) {
			return self::failed( __( 'That address leads nowhere either. Type the address of a page visitors can open.', 'laminarflow' ) );
		}
		if ( self::leads_now( $item, $key ) ) {
			return self::led_back();
		}
		if ( isset( $item['place']['kind'] ) ) {
			$outcome = Theme_Places::readdress( $item, $address );
			if ( $outcome['ok'] ) {
				Checkup::resolve_item( 'broken_links', $key );
			}

			return $outcome;
		}
		$posts = self::published( $item['posts'] );
		if ( ! $posts ) {
			Checkup::resolve_item( 'broken_links', $key );

			return self::unpublished( true );
		}
		$changed = 0;
		$altered = 0;
		$left    = array();
		foreach ( $posts as $post_id ) {
			$outcome  = self::change_content(
				(int) $post_id,
				static function ( $html ) {
					return array( $html, 0 );
				},
				static function ( $before, $after ) use ( $written, $address ) {
					return Edit_Guard::readdressed( $before, $after, $written, $address );
				},
				static function ( $content ) use ( $written, $address ) {
					return Fixes::readdress_in( $content, $written, $address );
				}
			);
			$changed += $outcome['changed'] ? 1 : 0;
			$altered += empty( $outcome['altered'] ) ? 0 : 1;
			if ( '' !== $outcome['left'] ) {
				$left[ $outcome['left'] ] = ( isset( $left[ $outcome['left'] ] ) ? $left[ $outcome['left'] ] : 0 ) + 1;
			}
		}
		if ( 0 === $changed && array( 'rights' ) === array_keys( $left ) ) {
			return self::refused();
		}
		if ( $left || 0 === $changed ) {
			$message = 0 === $changed ? __( 'Nothing was changed.', 'laminarflow' ) : __( 'Address changed where it could be.', 'laminarflow' );
			$message = $message . self::why_left( $left, '' ) . self::altered_note( $altered );

			return 0 === $changed ? self::failed( $message ) : self::done( $message );
		}
		Checkup::resolve_item( 'broken_links', $key );

		return self::done( __( 'Address changed.', 'laminarflow' ) . ' ' . self::ways_back( $posts ) . self::altered_note( $altered ) );
	}

	/**
	 * Gives the links to these addresses in some content another address, in its HTML and in the block settings that
	 * are exactly one of them.
	 *
	 * @param string   $content The content.
	 * @param string[] $written The addresses, as written in the links.
	 * @param string   $address The new address.
	 * @return string
	 */
	public static function readdress_in( $content, array $written, $address ) {
		$html = '';
		foreach ( self::pieces( $content ) as $piece ) {
			$part = $piece['html'];
			if ( null === $piece['block'] ) {
				foreach ( $written as $was ) {
					$from = self::as_setting( $was );
					$part = str_replace( array( $from, str_replace( '/', '\\/', $from ) ), self::as_setting( $address ), $part );
				}
			} elseif ( '(unread)' !== $piece['block'] && false !== stripos( $part, '<a' ) ) {
				$tags = new \WP_HTML_Tag_Processor( $part );
				while ( $tags->next_tag( 'a' ) ) {
					if ( in_array( $tags->get_attribute( 'href' ), $written, true ) ) {
						$tags->set_attribute( 'href', $address );
					}
				}
				$part = $tags->get_updated_html();
			}
			$html .= $part;
		}

		return $html;
	}

	/**
	 * A text as WordPress writes it in a block's settings, with its quotes.
	 *
	 * @param string $value The text.
	 * @return string
	 */
	private static function as_setting( $value ) {
		return substr( serialize_block_attributes( array( 'a' => (string) $value ) ), 5, -1 );
	}

	/**
	 * Fixes a dead link of a place: hides a classic menu's item, removes a block menu's link, or removes the link and
	 * keeps its words in a widget, a footer part or a synced pattern.
	 *
	 * @param string $key  The item's key.
	 * @param array  $item The item.
	 * @return array{ok: bool, message: string}
	 */
	private static function unlink_place( $key, array $item ) {
		if ( self::leads_now( $item, $key ) ) {
			return self::led_back();
		}
		$kind = (string) $item['place']['kind'];
		if ( 'menu_item' === $kind ) {
			$outcome = Theme_Places::hide_menu_item( $item );
		} elseif ( 'navigation' === $kind ) {
			$outcome = Theme_Places::remove_navigation_link( $item );
		} else {
			if ( empty( $item['plain'] ) ) {
				return self::failed( self::needs_its_link() );
			}
			$outcome = Theme_Places::unlink( $item );
		}
		if ( $outcome['ok'] ) {
			Checkup::resolve_item( 'broken_links', $key );
		}

		return $outcome;
	}

	/**
	 * Changes a listed footer year to this year in its place.
	 *
	 * @param string $key The place, as kind:id.
	 * @return array{ok: bool, message: string}
	 */
	public static function year( $key ) {
		$parts = explode( ':', (string) $key, 2 );
		$kind  = isset( $parts[0] ) ? $parts[0] : '';
		$id    = isset( $parts[1] ) ? $parts[1] : '';
		$found = null;
		foreach ( (array) self::finding_data( 'copyright', 'places' ) as $place ) {
			if ( is_array( $place ) && (string) $place['kind'] === $kind && (string) $place['id'] === $id ) {
				$found = $place;
			}
		}
		if ( null === $found ) {
			return self::gone();
		}
		$outcome = Theme_Places::fix_year( $kind, $id, (int) $found['year'] );
		if ( $outcome['ok'] ) {
			Checkup::resolve_copyright_place( $kind, $id );
		}

		return $outcome;
	}

	/**
	 * Shows again a classic menu's item that the plugin hid.
	 *
	 * @param string $key The item's ID.
	 * @return array{ok: bool, message: string}
	 */
	public static function show_menu_item( $key ) {
		return Theme_Places::show_menu_item( absint( $key ) );
	}

	/**
	 * The descriptions in the plugin's own field, for the published posts of the kinds the check-up reads that this
	 * user may edit.
	 *
	 * @return array<int, array{id: int, title: string, text: string}>
	 */
	public static function kept_descriptions() {
		$found = array();
		for ( $page = 1; ; $page++ ) {
			$posts = get_posts(
				array(
					'post_type'      => Checkup::content_types(),
					'post_status'    => 'publish',
					'posts_per_page' => 100,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only the posts that have one.
					'meta_key'       => Seo_Plugins::OWN_META,
				)
			);
			foreach ( $posts as $post ) {
				$text = trim( Seo_Plugins::read( Seo_Plugins::OWN, $post->ID ) );
				if ( '' !== $text && current_user_can( 'edit_post', $post->ID ) ) {
					$title   = trim( wp_strip_all_tags( (string) $post->post_title ) );
					$found[] = array(
						'id'    => (int) $post->ID,
						'title' => '' !== $title ? $title : __( '(no title)', 'laminarflow' ),
						'text'  => $text,
					);
				}
			}
			if ( count( $posts ) < 100 ) {
				break;
			}
		}

		return $found;
	}

	/**
	 * Changes a description in the plugin's own field, for a user who may edit the post.
	 *
	 * @param int    $post_id The post.
	 * @param string $text    The description, unslashed.
	 * @return array{ok: bool, message: string}
	 */
	public static function kept_save( $post_id, $text ) {
		$post = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::refused();
		}
		if ( '' === trim( Seo_Plugins::read( Seo_Plugins::OWN, $post->ID ) ) ) {
			return self::failed( __( 'This page has no description kept by the plugin any more: reload the page.', 'laminarflow' ) );
		}
		$text = sanitize_textarea_field( $text );
		if ( '' === trim( $text ) ) {
			return self::failed( __( 'Type a description first, or click Remove.', 'laminarflow' ) );
		}
		if ( mb_strlen( $text ) > MAX_DESCRIPTION_LENGTH ) {
			return self::failed( __( 'The description is longer than 320 characters.', 'laminarflow' ) );
		}
		$written = Seo_Plugins::write( Seo_Plugins::OWN, $post->ID, $text );
		if ( is_wp_error( $written ) ) {
			return self::failed( $written->get_error_message() );
		}
		Page_Caches::purge( $post->ID );

		return self::done( __( 'Description saved.', 'laminarflow' ) );
	}

	/**
	 * Removes a description in the plugin's own field, for a user who may edit the post.
	 *
	 * @param int $post_id The post.
	 * @return array{ok: bool, message: string}
	 */
	public static function kept_remove( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::refused();
		}
		delete_post_meta( $post->ID, Seo_Plugins::OWN_META );
		delete_post_meta( $post->ID, Rest_Controller::ADDED_META );
		clean_post_cache( $post->ID );
		Page_Caches::purge( $post->ID );

		return self::done( __( 'Description removed: the plugin gives this page none.', 'laminarflow' ) );
	}

	/**
	 * The sentences that say why posts were left as they were, one per reason.
	 *
	 * @param array<string, int> $left  How many posts were left, by reason.
	 * @param string             $block The sentence for a block a fix does not change.
	 * @return string
	 */
	private static function why_left( array $left, $block ) {
		$why   = array(
			'rights'   => __( 'You may not edit some of them.', 'laminarflow' ),
			'photo'    => __( 'They show it as their featured image, with the media library’s description, and you may not edit that photo there.', 'laminarflow' ),
			'library'  => __( 'They show it as their featured image, with the media library’s description, and WordPress did not keep it there: something on your site stopped it.', 'laminarflow' ),
			'shared'   => __( 'They show it as their featured image, with the media library’s description, which every language of your site shares: the plugin does not write one language there.', 'laminarflow' ),
			'locked'   => __( 'Someone else has some of them open in the editor right now: their next save would undo the change, so they were left as they were.', 'laminarflow' ),
			'builder'  => __( 'A page builder keeps their text.', 'laminarflow' ),
			'blocks'   => $block,
			'unread'   => __( 'There the link is written in a way the plugin does not change (one left open, for example).', 'laminarflow' ),
			'unsafe'   => __( 'There it could not be changed safely: saving would have changed more than this fix, so the plugin left it as it was.', 'laminarflow' ),
			'failed'   => __( 'WordPress could not save some of them.', 'laminarflow' ),
			'filtered' => __( 'A plugin keeps their text in another form too (Markdown, for example).', 'laminarflow' ),
			'renamed'  => __( 'WordPress would give some of them another address as it saves them.', 'laminarflow' ),
			'busy'     => __( 'Another request was changing some of them: try again in a minute.', 'laminarflow' ),
			'changed'  => __( 'Some of them changed meanwhile.', 'laminarflow' ),
		);
		$words = '';
		foreach ( $why as $reason => $sentence ) {
			if ( ! empty( $left[ $reason ] ) ) {
				$words .= ' ' . $sentence;
			}
		}

		return $words;
	}

	/**
	 * Whether a listed photo has no alt text in the content of one of its posts, or is the featured image of one of
	 * them without alt text in the media library.
	 *
	 * @param array $item The photo (attachment, src, posts, featured).
	 * @return bool
	 */
	private static function still_without_alt( array $item ) {
		$attachment = (int) $item['attachment'];
		if ( $attachment > 0 && '' === trim( (string) get_post_meta( $attachment, '_wp_attachment_image_alt', true ) ) ) {
			foreach ( (array) $item['featured'] as $post_id ) {
				if ( (int) get_post_thumbnail_id( (int) $post_id ) === $attachment || in_array( $attachment, Checkup::gallery( (int) $post_id ), true ) ) {
					return true;
				}
			}
		}
		foreach ( (array) $item['posts'] as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || Checkup::library_alt_shown( $post->ID, $attachment ) ) {
				continue;
			}
			list( , $count ) = self::alt_in_content( (string) $post->post_content, $attachment, (string) $item['src'], 'alt' );
			if ( $count > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where a listed link is in its posts at the click: "plain" when a fix can remove it in one of them, "button" when
	 * it is only in buttons or blocks that need it, '' when it is not there.
	 *
	 * @param array $item The link (written, posts).
	 * @return string
	 */
	private static function link_now( array $item ) {
		$now = '';
		foreach ( (array) $item['posts'] as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || false === stripos( $post->post_content, '<a' ) ) {
				continue;
			}
			foreach ( self::pieces( $post->post_content ) as $piece ) {
				if ( null === $piece['block'] || false === stripos( $piece['html'], '<a' ) ) {
					continue;
				}
				$tags = new \WP_HTML_Tag_Processor( $piece['html'] );
				while ( $tags->next_tag( 'a' ) ) {
					$href = $tags->get_attribute( 'href' );
					if ( ! is_string( $href ) || ! in_array( $href, (array) $item['written'], true ) ) {
						continue;
					}
					if ( in_array( $piece['block'], self::EDITABLE_BLOCKS, true ) && ! Checkup::is_button( $tags ) ) {
						return 'plain';
					}
					$now = 'button';
				}
			}
		}

		return $now;
	}

	/**
	 * Whether this is a WordPress.com site in its "Coming soon" state (wpcom_public_coming_soon).
	 *
	 * @return bool
	 */
	public static function coming_soon() {
		return 1 === (int) get_option( 'wpcom_public_coming_soon' );
	}

	/**
	 * Unticks "Discourage search engines from indexing this site" (Settings, Reading), when it is ticked and the site
	 * is not "Coming soon".
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function search_engines() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::refused();
		}
		// Only the value the check-up lists is changed: a plugin can give this setting others.
		$now = (string) get_option( 'blog_public' );
		if ( '0' !== $now ) {
			Checkup::resolve_item( 'search_engines_off', '', array( 'visibility' => $now ) );

			return self::failed( __( '“Discourage search engines from indexing this site” is no longer ticked: Settings, Reading changed since the check-up, so nothing was changed.', 'laminarflow' ) );
		}
		if ( self::coming_soon() ) {
			return self::failed( __( 'This site is “Coming soon” on WordPress.com: letting search engines in would also launch it, for every visitor, so nothing was changed. Launch it from WordPress.com when it is ready.', 'laminarflow' ) );
		}
		update_option( 'blog_public', '1' );
		// Something on the site can keep the setting at 0 whatever is stored.
		if ( '1' !== (string) get_option( 'blog_public' ) ) {
			return self::failed( __( 'Saved, but something else on this site still keeps search engines away whatever Settings, Reading says: a plugin, or the site’s own configuration (such as DISALLOW_INDEXING on a site set up with Bedrock that is not the live one). Ask whoever set up the site.', 'laminarflow' ) );
		}
		Checkup::resolve_item( 'search_engines_off', '', array( 'visibility' => '1' ) );

		return self::done( __( 'Search engines may visit your site again.', 'laminarflow' ) );
	}

	/**
	 * Sets the alt text of a photo in some HTML where it has none: an img, not marked as decoration, whose class names
	 * the attachment, whose address is the photo's, or whose address is of the same attachment.
	 *
	 * @param string $content    Some HTML.
	 * @param int    $attachment The photo's attachment, or 0.
	 * @param string $src        The photo's address.
	 * @param string $text       The alt text.
	 * @return array{0: string, 1: int} The HTML, and how many photos it changed.
	 */
	public static function alt_in_content( $content, $attachment, $src, $text ) {
		$count = 0;
		$tags  = new \WP_HTML_Tag_Processor( $content );
		while ( $tags->next_tag( 'img' ) ) {
			if ( Checkup::is_decoration( $tags ) ) {
				continue;
			}
			$alt = $tags->get_attribute( 'alt' );
			if ( is_string( $alt ) && '' !== trim( $alt ) ) {
				continue;
			}
			$class = (string) $tags->get_attribute( 'class' );
			$shown = Checkup::image_src( $tags );
			$own   = $attachment > 0 && preg_match( '/\bwp-image-' . $attachment . '\b/', $class );
			$same  = '' !== $src && esc_url_raw( $shown ) === $src;
			if ( ! $own && ! $same && $attachment > 0 && '' !== $shown && ! preg_match( '/\bwp-image-\d+\b/', $class ) && Link_Resolver::is_own( $shown ) ) {
				$own = Link_Resolver::attachment_id( Link_Resolver::absolute( $shown ) ) === $attachment;
			}
			if ( $own || $same ) {
				$tags->set_attribute( 'alt', $text );
				++$count;
			}
		}

		return array( $tags->get_updated_html(), $count );
	}

	/**
	 * Sets the alt text of a photo that is the background of a Cover block where it has none, in the block's settings
	 * and in its img.
	 *
	 * @param string $content    A post's content.
	 * @param int    $attachment The photo's attachment, or 0.
	 * @param string $src        The photo's address.
	 * @param string $text       The alt text.
	 * @return string The content.
	 */
	public static function alt_in_covers( $content, $attachment, $src, $text ) {
		$content = (string) $content;
		if ( false === strpos( $content, 'wp:cover' ) || ! preg_match_all( self::BLOCK_DELIMITER, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $content;
		}
		$out  = '';
		$from = 0;
		foreach ( $matches as $number => $match ) {
			$name = ( isset( $match['namespace'] ) && '' !== $match['namespace'][0] ? $match['namespace'][0] : 'core/' ) . $match['name'][0];
			if ( 'core/cover' !== $name || ( isset( $match['closer'] ) && '' !== $match['closer'][0] ) || ( isset( $match['void'] ) && '' !== $match['void'][0] ) ) {
				continue;
			}
			$json  = isset( $match['attrs'] ) ? trim( (string) $match['attrs'][0] ) : '';
			$attrs = '' !== $json ? json_decode( $json, true ) : null;
			if ( ! is_array( $attrs ) || ( isset( $attrs['alt'] ) && '' !== trim( (string) $attrs['alt'] ) ) || ! isset( $matches[ $number + 1 ] ) ) {
				continue;
			}
			$start = $match[0][1] + strlen( $match[0][0] );
			$piece = substr( $content, $start, $matches[ $number + 1 ][0][1] - $start );
			$tags  = new \WP_HTML_Tag_Processor( $piece );
			$found = false;
			while ( $tags->next_tag( 'img' ) ) {
				if ( ! preg_match( '/\bwp-block-cover__image-background\b/', (string) $tags->get_attribute( 'class' ) ) ) {
					continue;
				}
				$alt   = $tags->get_attribute( 'alt' );
				$class = (string) $tags->get_attribute( 'class' );
				$own   = $attachment > 0 && ( preg_match( '/\bwp-image-' . $attachment . '\b/', $class ) || ( isset( $attrs['id'] ) && (int) $attrs['id'] === $attachment ) );
				$same  = '' !== $src && esc_url_raw( Checkup::image_src( $tags ) ) === $src;
				if ( ( ! is_string( $alt ) || '' === trim( $alt ) ) && ( $own || $same ) ) {
					$tags->set_attribute( 'alt', $text );
					$found = true;
				}
				break;
			}
			if ( ! $found ) {
				continue;
			}
			$value = substr( serialize_block_attributes( array( 'alt' => $text ) ), 1, -1 );
			if ( array_key_exists( 'alt', $attrs ) ) {
				if ( 1 !== substr_count( $json, '"alt":""' ) ) {
					continue;
				}
				$json_after = str_replace( '"alt":""', $value, $json );
			} else {
				$json_after = substr( $json, 0, -1 ) . ( '{}' === preg_replace( '/\s+/', '', $json ) ? '' : ',' ) . $value . '}';
			}
			$check = json_decode( $json_after, true );
			if ( ! is_array( $check ) || ! isset( $check['alt'] ) || $check['alt'] !== $text ) {
				continue;
			}
			$opener = substr( $match[0][0], 0, $match['attrs'][1] - $match[0][1] ) . str_replace( $json, $json_after, (string) $match['attrs'][0] ) . substr( $match[0][0], $match['attrs'][1] - $match[0][1] + strlen( $match['attrs'][0] ) );
			$out   .= substr( $content, $from, $match[0][1] - $from ) . $opener . $tags->get_updated_html();
			$from   = $matches[ $number + 1 ][0][1];
		}

		return $out . substr( $content, $from );
	}

	/**
	 * Replaces each link to these addresses in some HTML by its words. A button's link, a link left open, and a link
	 * whose opening tag has a ">" in a quoted value stay as they are.
	 *
	 * @param string   $content Some HTML.
	 * @param string[] $written The addresses, as written in the links.
	 * @return array{0: string, 1: int} The HTML, and how many links it removed.
	 */
	public static function unlink_in_content( $content, array $written ) {
		$count = 0;
		$html  = preg_replace_callback(
			'#<a\b([^>]*)>((?:[^<]++|<(?!a\b|!--|/a\s*>))*+)</a\s*>#i',
			static function ( $link ) use ( $written, &$count ) {
				if ( self::open_quote( $link[1] ) ) {
					return $link[0];
				}
				$tags = new \WP_HTML_Tag_Processor( '<a' . $link[1] . '>' );
				if ( ! $tags->next_tag( 'a' ) ) {
					return $link[0];
				}
				$href = $tags->get_attribute( 'href' );
				if ( ! is_string( $href ) || ! in_array( $href, $written, true ) || Checkup::is_button( $tags ) ) {
					return $link[0];
				}
				++$count;

				return $link[2];
			},
			(string) $content
		);
		if ( ! is_string( $html ) ) {
			return array( (string) $content, 0 );
		}

		return array( $html, $count );
	}

	/**
	 * Whether the attributes of an opening tag, read up to its first ">", end inside a quoted value.
	 *
	 * @param string $attributes What follows "<a", up to the first ">".
	 * @return bool
	 */
	public static function open_quote( $attributes ) {
		$attributes = (string) $attributes;
		$length     = strlen( $attributes );
		$at         = strpos( $attributes, '=' );
		while ( false !== $at ) {
			$at += 1 + strspn( $attributes, " \t\f\r\n", $at + 1 );
			if ( $at >= $length ) {
				return false;
			}
			if ( '"' === $attributes[ $at ] || "'" === $attributes[ $at ] ) {
				$end = strpos( $attributes, $attributes[ $at ], $at + 1 );
				if ( false === $end ) {
					return true;
				}
				$at = $end;
			}
			$at = strpos( $attributes, '=', $at + 1 );
		}

		return false;
	}

	/**
	 * Makes the first Heading 2 of a listed page its main heading (H1), when the page shows none.
	 *
	 * @param string $key The page's key in the last check-up.
	 * @return array{ok: bool, message: string}
	 */
	public static function heading( $key ) {
		$item = self::item( 'missing_heading', $key );
		if ( ! $item ) {
			return self::gone();
		}
		$post = Checkup::listed_post( (int) $item['id'] );
		if ( ! $post ) {
			Checkup::resolve_item( 'missing_heading', $key );

			return self::unpublished();
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::refused();
		}
		$shown = Checkup::shows_heading( $post );
		if ( null === $shown ) {
			return self::failed( __( 'The page did not answer the plugin, so nothing was changed.', 'laminarflow' ) );
		}
		if ( $shown ) {
			Checkup::resolve_item( 'missing_heading', $key );

			return self::failed( __( 'This page shows a main heading now, so nothing was changed.', 'laminarflow' ) );
		}
		$outcome = self::change_content(
			$post->ID,
			static function ( $html ) {
				return array( $html, 0 );
			},
			static function ( $before, $after ) {
				return $after !== $before && Fixes::heading_in( $before ) === $after;
			},
			array( self::class, 'heading_in' )
		);
		if ( ! $outcome['changed'] ) {
			if ( 'rights' === $outcome['left'] ) {
				return self::refused();
			}

			return self::failed( __( 'Nothing was changed.', 'laminarflow' ) . self::why_left( array( ( '' !== $outcome['left'] ? $outcome['left'] : 'unread' ) => 1 ), '' ) . self::altered_note( empty( $outcome['altered'] ) ? 0 : 1 ) );
		}
		Checkup::resolve_item( 'missing_heading', $key );

		return self::done( __( 'Main heading set.', 'laminarflow' ) . ' ' . self::ways_back( array( $post->ID ) ) . self::altered_note( empty( $outcome['altered'] ) ? 0 : 1 ) );
	}

	/**
	 * Some content with its first Heading 2 as a Heading 1: of a heading block, or of text without blocks. The same content
	 * when it has none.
	 *
	 * @param string $content The content.
	 * @return string
	 */
	public static function heading_in( $content ) {
		$pieces = self::pieces( (string) $content );
		foreach ( $pieces as $index => $piece ) {
			if ( ! in_array( $piece['block'], array( '', 'core/freeform', 'core/heading' ), true ) || ! preg_match( '#<h2(\b[^>]*)>(.*?)</h2\s*>#is', $piece['html'], $found, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			if ( 'core/heading' === $piece['block'] ) {
				$opener = $index > 0 ? $pieces[ $index - 1 ]['html'] : '';
				if ( ! preg_match( self::BLOCK_DELIMITER, $opener, $delimiter ) || $delimiter[0] !== $opener || 'heading' !== $delimiter['name'] ) {
					return (string) $content;
				}
				$attrs = isset( $delimiter['attrs'] ) && '' !== trim( $delimiter['attrs'] ) ? json_decode( trim( $delimiter['attrs'] ), true ) : array();
				if ( ! is_array( $attrs ) || ( isset( $attrs['level'] ) && 2 !== $attrs['level'] ) ) {
					return (string) $content;
				}
				$attrs['level']               = 1;
				$pieces[ $index - 1 ]['html'] = '<!-- wp:heading ' . serialize_block_attributes( $attrs ) . ' -->';
			}
			$pieces[ $index ]['html'] = substr_replace( $piece['html'], '<h1' . $found[1][0] . '>' . $found[2][0] . '</h1>', $found[0][1], strlen( $found[0][0] ) );

			return implode( '', array_column( $pieces, 'html' ) );
		}

		return (string) $content;
	}

	/**
	 * Changes the content of a published post with Exact_Save, when $proven accepts it as WordPress would store
	 * it. The post is kept as it was first (keep_first()).
	 *
	 * @param int           $post_id The post.
	 * @param callable      $change  Given some HTML, gives array( the new HTML, how many things it changed ).
	 * @param callable      $proven  Given the content as it is and as it would be saved, whether that is exactly the fix.
	 * @param callable|null $prepare A change of the whole content made first, or null.
	 * @return array{changed: bool, left: string, altered?: bool} Whether the post changed, why something was left as it was
	 *                                                            (a reason of why_left(), or ''), and whether WordPress
	 *                                                            stored more changes than the fix.
	 */
	private static function change_content( $post_id, callable $change, callable $proven, $prepare = null ) {
		$post = Checkup::listed_post( $post_id );
		if ( ! $post ) {
			return array(
				'changed' => false,
				'left'    => '',
			);
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) || self::content_is_copy( $post->ID ) ) {
			return array(
				'changed' => false,
				'left'    => current_user_can( 'edit_post', $post->ID ) ? 'builder' : 'rights',
			);
		}

		$content = '';
		$kept    = 0;
		// Block settings are changed here: the loop below leaves delimiters as they are.
		$source = is_callable( $prepare ) ? (string) call_user_func( $prepare, (string) $post->post_content ) : (string) $post->post_content;
		foreach ( self::pieces( $source ) as $piece ) {
			if ( null === $piece['block'] ) {
				$content .= $piece['html'];
				continue;
			}
			list( $html, $count ) = $change( $piece['html'] );
			if ( in_array( $piece['block'], self::EDITABLE_BLOCKS, true ) ) {
				$content .= $html;
			} else {
				$content .= $piece['html'];
				$kept    += $count;
			}
		}
		$left = $kept > 0 ? 'blocks' : '';
		if ( $content === $post->post_content ) {
			return array(
				'changed' => false,
				'left'    => $left,
			);
		}
		// The next save of an editor open elsewhere would undo the change.
		if ( '' !== self::editor_of( $post->ID ) ) {
			return array(
				'changed' => false,
				'left'    => 'locked',
			);
		}

		if ( self::is_to_come( $post ) ) {
			return array(
				'changed' => false,
				'left'    => 'unsafe',
			);
		}
		// The content as wp_insert_post() would store it, after its filters for this user.
		$saved = wp_unslash( sanitize_post_field( 'post_content', wp_slash( $content ), $post->ID, 'db' ) );
		// Compared with the stored content as WordPress writes it for this user (its tags written its way, as any save of
		// this user would leave them), so that only the fix differs.
		if ( ! $proven( Exact_Save::as_stored( 'content', (string) $post->post_content ), (string) $saved ) ) {
			return array(
				'changed' => false,
				'left'    => 'unsafe',
			);
		}
		$said = Exact_Save::refusal( $post, array( 'post_content' => $content ) );
		if ( '' !== $said ) {
			return array(
				'changed' => false,
				'left'    => in_array( $said, array( 'filtered', 'renamed' ), true ) ? $said : 'unsafe',
			);
		}
		$kept = self::keep_first( $post, (string) $saved );
		if ( null === $kept ) {
			return array(
				'changed' => false,
				'left'    => 'failed',
			);
		}
		$run = Exact_Save::run( $post, array( 'post_content' => $content ) );
		if ( is_string( $run ) && '' !== $run ) {
			Kept::forget( $kept );

			return array(
				'changed' => false,
				'left'    => 'altered' === $run ? 'unsafe' : $run,
			);
		}
		// What WordPress stored says what happened: it may report an error after it saved the row.
		$said   = self::stored_otherwise( $post->ID, $post, array( 'post_content' => (string) $saved ) );
		$stored = (string) get_post_field( 'post_content', $post->ID, 'raw' );
		if ( '' === self::stored_otherwise( $post->ID, $post, array() ) ) {
			Kept::forget( $kept );

			return array(
				'changed' => false,
				'left'    => 'failed',
			);
		}
		if ( '' !== $said ) {
			self::$said[] = $said;
			if ( '' === $kept ) {
				$kept = Kept::add( $post, array( 'content' => (string) $post->post_content ), array( 'content' => $stored ), 'fix' );
			}
		}
		Kept::saved( $kept, $post->ID, array( 'content' => $stored ) );
		$changed = $stored !== (string) $post->post_content;

		return array(
			'changed' => $changed,
			'left'    => $changed ? $left : 'failed',
			'altered' => '' !== $said,
		);
	}

	/**
	 * What WordPress stored otherwise than a save of the plugin asked, in the fixes of this request.
	 *
	 * @var string[]
	 */
	private static $said = array();

	/**
	 * How a post is stored otherwise than asked after a save: its status, address name, content, title or short
	 * description; an empty string when it is as asked.
	 *
	 * @param int                   $post_id The post.
	 * @param \WP_Post              $before  The post before the save.
	 * @param array<string, string> $asked   The columns asked; the others as before.
	 * @return string
	 */
	public static function stored_otherwise( $post_id, \WP_Post $before, array $asked ) {
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return __( 'WordPress does not have it any more.', 'laminarflow' );
		}
		$said   = array();
		$status = isset( $asked['post_status'] ) ? (string) $asked['post_status'] : (string) $before->post_status;
		if ( $status !== (string) $post->post_status ) {
			/* translators: %s: a post status, such as pending. */
			$said[] = sprintf( __( 'Its status is now “%s”.', 'laminarflow' ), $post->post_status );
		}
		if ( (string) $before->post_name !== (string) $post->post_name && ! isset( $asked['post_status'] ) ) {
			/* translators: %s: the last part of a page's address, such as about-us. */
			$said[] = sprintf( __( 'Its address name is now “%s”.', 'laminarflow' ), $post->post_name );
		}
		foreach ( array(
			'post_content' => __( 'Its content is not the one asked.', 'laminarflow' ),
			'post_title'   => __( 'Its title is not the one asked.', 'laminarflow' ),
			'post_excerpt' => __( 'Its excerpt is not the one asked.', 'laminarflow' ),
		) as $column => $words ) {
			$want = isset( $asked[ $column ] ) ? (string) $asked[ $column ] : (string) $before->$column;
			if ( $want !== (string) $post->$column ) {
				$said[] = $words;
			}
		}

		return implode( ' ', $said );
	}

	/**
	 * Keeps a post as it is before a fix changes it: a revision, or a copy of its content (Kept) when WordPress keeps
	 * fewer than two revisions of it.
	 *
	 * @param \WP_Post $post  The post.
	 * @param string   $after Its content as the fix saves it.
	 * @return string|null The id of the copy, an empty string when a revision keeps it, or null when nothing could.
	 */
	private static function keep_first( \WP_Post $post, $after ) {
		if ( self::has_revisions( $post ) ) {
			wp_save_post_revision( $post->ID );

			return '';
		}

		$kept = Kept::add( $post, array( 'content' => (string) $post->post_content ), array( 'content' => $after ), 'fix' );

		return '' !== $kept ? $kept : null;
	}

	/**
	 * Whether WordPress keeps at least two revisions of a post.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	private static function has_revisions( \WP_Post $post ) {
		$keep = (int) wp_revisions_to_keep( $post );

		return $keep < 0 || $keep >= 2;
	}

	/**
	 * The sentence that says where a post a fix changed can be put back.
	 *
	 * @param \WP_Post $post The post.
	 * @return string
	 */
	private static function way_back( \WP_Post $post ) {
		return self::has_revisions( $post )
			? __( 'Its revisions keep it as it was.', 'laminarflow' )
			: __( 'Reload this page to put it back, under Changed here.', 'laminarflow' );
	}

	/**
	 * The sentence that says where posts a fix changed can be put back.
	 *
	 * @param int[] $ids The posts.
	 * @return string
	 */
	private static function ways_back( array $ids ) {
		$with = 0;
		$all  = 0;
		$last = null;
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post instanceof \WP_Post ) {
				++$all;
				$with += self::has_revisions( $post ) ? 1 : 0;
				$last  = $post;
			}
		}
		if ( null === $last ) {
			return '';
		}

		return 0 === $with || $all === $with ? self::way_back( $last ) : __( 'Revisions keep some as they were; reload this page to put the others back, under Changed here.', 'laminarflow' );
	}

	// ------------------------------------------------------------------------------------------------- taking a page off

	/**
	 * The option that holds the posts and pages taken off the site: the time of each, by ID.
	 */
	const OFF_OPTION = 'laminarflow_taken_off';

	/**
	 * The most pages the choice of a page to take off lists (off_choices()).
	 */
	const OFF_CHOICES = 200;

	/**
	 * Whether this user may take a post or page off the site: published, theirs to edit and publish, and not the home
	 * page, the posts page, the privacy policy or one of WooCommerce's pages.
	 *
	 * @param int        $post_id The post.
	 * @param int[]|null $own     The site's own pages when the caller read them already (own_pages()), or null.
	 * @return bool
	 */
	public static function may_take_off( $post_id, $own = null ) {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || 'publish' !== $post->post_status || ! self::may_publish( $post ) ) {
			return false;
		}

		return ! self::is_own_page( $post, $own );
	}

	/**
	 * The site's own pages by its settings: the home page and the blog when they are pages, the privacy policy, and
	 * WooCommerce's shop, cart, checkout, account and terms pages.
	 *
	 * @return int[]
	 */
	public static function own_pages() {
		$own = array( 'wp_page_for_privacy_policy', 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'woocommerce_terms_page_id' );
		if ( 'page' === get_option( 'show_on_front' ) ) {
			$own[] = 'page_on_front';
			$own[] = 'page_for_posts';
		}

		$ids = array_filter( array_map( 'absint', array_map( 'get_option', $own ) ) );
		foreach ( $ids as $id ) {
			$ids = array_merge( $ids, self::translations( $id ) );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The translations of a page in Polylang or WPML. TranslatePress has one page for every language.
	 *
	 * @param int $id The page.
	 * @return int[]
	 */
	private static function translations( $id ) {
		$ids = function_exists( 'pll_get_post_translations' ) ? array_map( 'absint', (array) pll_get_post_translations( $id ) ) : array();
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hooks.
			foreach ( array_keys( (array) apply_filters( 'wpml_active_languages', array(), 'skip_missing=0' ) ) as $lang ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The same.
				$ids[] = absint( apply_filters( 'wpml_object_id', $id, 'page', false, $lang ) );
			}
		}

		return array_filter( $ids );
	}

	/**
	 * Whether a post is one of the site's own pages.
	 *
	 * @param \WP_Post   $post The post.
	 * @param int[]|null $own  The site's own pages when the caller read them already (own_pages()), or null.
	 * @return bool
	 */
	public static function is_own_page( \WP_Post $post, $own = null ) {
		return in_array( $post->ID, is_array( $own ) ? $own : self::own_pages(), true ) || Checkup::is_shop_page( $post );
	}

	/**
	 * Whether a post has a date to come: WordPress schedules it again as it saves it.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	public static function is_to_come( \WP_Post $post ) {
		// A post without a GMT date: WordPress computes it from the local date as it saves it.
		$gmt = '0000-00-00 00:00:00' === $post->post_date_gmt ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt;

		return strtotime( $gmt . ' UTC' ) > time();
	}

	/**
	 * The published pages this user may take off, by title, OFF_CHOICES at most, and the post or page named. The pages
	 * are read OFF_CHOICES at a time, five times at most, and the site's own pages once: the page that lists them never
	 * reads every page of a large site. With $search, only the pages whose title holds these words.
	 *
	 * @param int    $named  A post or page to include, or 0.
	 * @param string $search Words of a title, or an empty string.
	 * @return array{pages: array<int, string>, more: bool} Their titles, by ID, and whether the site has more pages
	 *                                                      than these: one this user may take off, or pages not read.
	 */
	public static function off_choices( $named, $search = '' ) {
		$list = array();
		$more = false;
		$own  = null;
		$type = get_post_type_object( 'page' );
		// may_publish() asks this of every page: without it, no page is read.
		if ( $type && current_user_can( $type->cap->publish_posts ) ) {
			$own   = self::own_pages();
			$query = array(
				'post_type'              => 'page',
				'post_status'            => 'publish',
				'posts_per_page'         => self::OFF_CHOICES,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			);
			// The words as they are typed, in the title: one piece of text, and a "-" before it excludes nothing.
			$whole = static function () {
				return false;
			};
			if ( '' !== $search ) {
				$query['s']              = $search;
				$query['sentence']       = true;
				$query['search_columns'] = array( 'post_title' );
				add_filter( 'wp_query_search_exclusion_prefix', $whole );
			}
			$read = 0;
			do {
				$pages = get_posts( $query + array( 'offset' => $read ) );
				foreach ( $pages as $page ) {
					if ( ! self::may_take_off( $page->ID, $own ) ) {
						continue;
					}
					// One more than the list holds: said, and found by its title.
					if ( count( $list ) >= self::OFF_CHOICES ) {
						$more = true;
						break;
					}
					$list[ $page->ID ] = self::off_title( $page );
				}
				$read += count( $pages );
				$full  = count( $pages ) >= self::OFF_CHOICES;
				// Pages are left unread after the fifth list.
				if ( $full && ! $more && $read >= 5 * self::OFF_CHOICES ) {
					$more = true;
				}
			} while ( $full && ! $more );
			remove_filter( 'wp_query_search_exclusion_prefix', $whole );
		}
		$post = $named > 0 ? get_post( $named ) : null;
		if ( $post instanceof \WP_Post && ! isset( $list[ $post->ID ] ) && self::may_take_off( $post->ID, $own ) ) {
			$list = array( $post->ID => self::off_title( $post ) ) + $list;
		}

		return array(
			'pages' => $list,
			'more'  => $more,
		);
	}

	/**
	 * The title of a post in the choice of a page to take off, as plain text, or its number.
	 *
	 * @param \WP_Post $post The post.
	 * @return string
	 */
	private static function off_title( \WP_Post $post ) {
		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );

		return '' !== $title ? $title : '#' . $post->ID;
	}

	/**
	 * Whether this user may edit a post and publish posts of its type.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	private static function may_publish( \WP_Post $post ) {
		$type = get_post_type_object( $post->post_type );

		return $type && current_user_can( 'edit_post', $post->ID ) && current_user_can( $type->cap->publish_posts );
	}

	/**
	 * The posts and pages taken off that are drafts and that this user may put back: the time of each, by ID.
	 *
	 * @return array<int, int>
	 */
	public static function taken_off() {
		$list = array();
		foreach ( self::stored_off() as $post_id => $at ) {
			$post = get_post( $post_id );
			if ( $post instanceof \WP_Post && self::may_publish( $post ) ) {
				$list[ $post_id ] = $at;
			}
		}

		return $list;
	}

	/**
	 * The posts and pages taken off that are drafts: the time of each, by ID.
	 *
	 * @return array<int, int>
	 */
	private static function stored_off() {
		$stored = get_option( self::OFF_OPTION );
		$list   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $post_id => $at ) {
			if ( 'draft' === get_post_status( (int) $post_id ) ) {
				$list[ (int) $post_id ] = (int) $at;
			}
		}

		return $list;
	}

	/**
	 * Takes a post or page off the site by making it a draft.
	 *
	 * @param int $post_id The post.
	 * @return array{ok: bool, message: string}
	 */
	public static function take_off( $post_id ) {
		if ( ! self::may_take_off( $post_id ) ) {
			return self::refused();
		}
		if ( '' !== self::editor_of( $post_id ) ) {
			return self::failed( __( 'Someone is editing it in WordPress right now, so nothing was changed. Try again once they are done.', 'laminarflow' ) );
		}
		$off                   = self::stored_off();
		$off[ (int) $post_id ] = time();
		update_option( self::OFF_OPTION, $off, false );
		$said = self::set_status( $post_id, 'draft' );
		if ( 'draft' !== get_post_status( $post_id ) ) {
			unset( $off[ (int) $post_id ] );
			self::save_off( $off );
		}
		if ( '' !== $said ) {
			return self::failed( $said );
		}

		return self::done( __( 'Taken off: it is a draft now. Put it back on this page whenever you want.', 'laminarflow' ) );
	}

	/**
	 * Publishes again a post or page taken off the site.
	 *
	 * @param int $post_id The post.
	 * @return array{ok: bool, message: string}
	 */
	public static function put_on( $post_id ) {
		$off = self::taken_off();
		if ( ! isset( $off[ (int) $post_id ] ) ) {
			return self::refused();
		}
		if ( '' !== self::editor_of( $post_id ) ) {
			return self::failed( __( 'Someone is editing it in WordPress right now, so nothing was changed. Try again once they are done.', 'laminarflow' ) );
		}
		$slug = (string) get_post_field( 'post_name', (int) $post_id, 'raw' );
		$said = self::set_status( $post_id, 'publish' );
		if ( '' !== $said ) {
			return self::failed( $said );
		}

		return self::done(
			(string) get_post_field( 'post_name', (int) $post_id, 'raw' ) === $slug
				? __( 'Put back: it is published again, at its address.', 'laminarflow' )
				: __( 'Put back: it is published again. Another page has its address now, so WordPress gave it a new one.', 'laminarflow' )
		);
	}

	/**
	 * Action transition_post_status: takes a post out of the list of those taken off once it has another status than
	 * draft.
	 *
	 * @param string   $new_status The status it gets.
	 * @param string   $old_status The status it had.
	 * @param \WP_Post $post       The post.
	 * @return void
	 */
	public static function forget_off( $new_status, $old_status, $post ) {
		if ( 'draft' === $new_status || ! $post instanceof \WP_Post ) {
			return;
		}
		$off = get_option( self::OFF_OPTION );
		if ( is_array( $off ) && isset( $off[ $post->ID ] ) ) {
			unset( $off[ $post->ID ] );
			self::save_off( $off );
		}
	}

	/**
	 * Saves the list of the posts and pages taken off, or deletes it when it is empty.
	 *
	 * @param array<int, int> $off The time of each, by ID.
	 * @return void
	 */
	private static function save_off( array $off ) {
		if ( $off ) {
			update_option( self::OFF_OPTION, $off, false );
		} else {
			delete_option( self::OFF_OPTION );
		}
	}

	/**
	 * What to say of a save: an empty string when the post is stored as asked, else that nothing was saved, or how it is
	 * stored.
	 *
	 * @param int                   $post_id The post.
	 * @param \WP_Post              $before  The post before the save.
	 * @param array<string, string> $asked   The columns asked; the others as before.
	 * @return string
	 */
	public static function outcome_of_save( $post_id, \WP_Post $before, array $asked ) {
		$said = self::stored_otherwise( $post_id, $before, $asked );
		if ( '' === $said ) {
			return '';
		}
		if ( '' === self::stored_otherwise( $post_id, $before, array() ) ) {
			return __( 'WordPress did not save this change.', 'laminarflow' );
		}

		return self::saved_otherwise( $said );
	}

	/**
	 * The words for a save WordPress stored otherwise than asked.
	 *
	 * @param string $said What stored_otherwise() gave.
	 * @return string
	 */
	public static function saved_otherwise( $said ) {
		/* translators: %s: sentences such as "Its status is now “pending”." */
		return sprintf( __( 'WordPress saved this otherwise than it was asked. %s Check it in WordPress.', 'laminarflow' ), $said );
	}

	/**
	 * Changes the status of a post, and says how it is stored otherwise.
	 *
	 * @param int    $post_id The post.
	 * @param string $status  draft or publish.
	 * @return string An empty string when only its status changed, else why it was not saved, or how it is stored.
	 */
	private static function set_status( $post_id, $status ) {
		$before = get_post( (int) $post_id );
		$run    = Exact_Save::run( $before, array( 'post_status' => $status ) );
		if ( is_string( $run ) && '' !== $run ) {
			return Exact_Save::words( $run );
		}

		return self::outcome_of_save( (int) $post_id, $before, array( 'post_status' => $status ) );
	}

	/**
	 * What the answer of a fix adds when something on the site changed more than the fix as WordPress saved.
	 *
	 * @param int $altered How many posts.
	 * @return string
	 */
	private static function altered_note( $altered ) {
		if ( $altered < 1 ) {
			return '';
		}
		$said       = implode( ' ', array_unique( self::$said ) );
		self::$said = array();

		/* translators: %s: sentences such as "Its status is now “pending”." */
		return ' ' . sprintf( __( 'Something on your site changed more than this fix as WordPress saved it. %s Check it in WordPress; what was there before is under Changed here (reload this page).', 'laminarflow' ), $said );
	}

	/**
	 * Whether a post's meta says that Elementor, Beaver Builder, Oxygen or Bricks keeps its text.
	 *
	 * @param int $post_id The post.
	 * @return bool
	 */
	public static function is_builder( $post_id ) {
		return 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true )
			|| (bool) get_post_meta( $post_id, '_fl_builder_enabled', true )
			|| '' !== (string) get_post_meta( $post_id, 'ct_builder_shortcodes', true )
			|| 'bricks' === get_post_meta( $post_id, '_bricks_editor_mode', true );
	}

	/**
	 * Whether a post is made with a page builder (builder_of()): change_content() leaves it as it is.
	 *
	 * @param int $post_id The post.
	 * @return bool
	 */
	public static function content_is_copy( $post_id ) {
		return '' !== self::builder_of( $post_id );
	}

	/**
	 * The post meta that marks a post made with a page builder: the builder's name, and the value the meta has (null
	 * for any value but empty).
	 */
	const BUILDER_META = array(
		'_elementor_edit_mode'           => array( 'Elementor', 'builder' ),
		'_et_pb_use_builder'             => array( 'Divi', 'on' ),
		'_fl_builder_enabled'            => array( 'Beaver Builder', null ),
		'ct_builder_shortcodes'          => array( 'Oxygen', null ),
		'_bricks_editor_mode'            => array( 'Bricks', 'bricks' ),
		'brizy_enabled'                  => array( 'Brizy', null ),
		'panels_data'                    => array( 'SiteOrigin Page Builder', null ),
		'_breakdance_data'               => array( 'Breakdance', null ),
		'_themify_builder_settings_json' => array( 'Themify Builder', null ),
		'vcv-pageContent'                => array( 'Visual Composer', null ),
		'dslc_code'                      => array( 'Live Composer', null ),
	);

	/**
	 * The shortcodes and markers of each page builder's layout in the content.
	 */
	const BUILDER_RAW = array(
		'Divi'            => '/\[et_pb_(?:section|row|column|text|fullwidth_\w+)\b/',
		'WPBakery'        => '/\[vc_(?:row|column|column_text)\b/',
		'Avada'           => '/\[fusion_builder_(?:container|row|column)\b/',
		'Enfold'          => '/\[av_(?:section|one_full|one_half|one_third|two_third|one_fourth|three_fourth|textblock|layout_row|heading|image|button)\b/',
		'Cornerstone'     => '/\[cs_(?:section|content|row|column)\b/',
		'Themify Builder' => '/<!--\s*themify_builder_static\s*-->/',
	);

	/**
	 * The classes, ids and attributes of each page builder's layout in the content. A name that ends in "-" is a
	 * prefix.
	 */
	const BUILDER_MARKS = array(
		'Elementor'               => array( 'data-elementor-type' ),
		'Beaver Builder'          => array( 'fl-builder-content' ),
		'Divi'                    => array( 'et_pb_section', 'et-l--post', 'et_builder_inner_content' ),
		'WPBakery'                => array( 'wpb_row', 'vc_row' ),
		'Oxygen'                  => array( 'oxygen-body', 'ct-section' ),
		'Bricks'                  => array( 'brxe-' ),
		'Brizy'                   => array( 'brz-root', 'brz-root__container' ),
		'SiteOrigin Page Builder' => array( 'panel-layout', 'so-panel' ),
		'Thrive Architect'        => array( 'tve_editor', 'thrv_wrapper' ),
		'Avada'                   => array( 'fusion-builder-row', 'fusion-fullwidth' ),
		'Breakdance'              => array( 'breakdance', 'bde-' ),
		'Themify Builder'         => array( 'themify_builder_content' ),
		'Cornerstone'             => array( 'cs-content' ),
		'Visual Composer'         => array( 'vcv-content' ),
		'Live Composer'           => array( 'dslc-modules-section' ),
		'Enfold'                  => array( 'avia-builder-el-' ),
	);

	/**
	 * The name of the page builder a post is made with, by its meta (BUILDER_META) or its content (builder_in()), or an
	 * empty string.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	public static function builder_of( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id < 1 ) {
			return '';
		}
		foreach ( self::BUILDER_META as $key => $builder ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( null === $builder[1] ? ! empty( $value ) : ( is_string( $value ) && $builder[1] === $value ) ) {
				return $builder[0];
			}
		}
		$post = get_post( $post_id );

		return $post ? self::builder_in( (string) $post->post_content ) : '';
	}

	/**
	 * The name of the page builder whose layout some content holds (BUILDER_RAW, BUILDER_MARKS), or an empty string.
	 *
	 * @param string $html The content.
	 * @return string
	 */
	public static function builder_in( $html ) {
		$html = (string) $html;
		if ( '' === $html ) {
			return '';
		}
		foreach ( self::BUILDER_RAW as $name => $pattern ) {
			if ( preg_match( $pattern, $html ) ) {
				return $name;
			}
		}
		if ( false === strpos( $html, '=' ) ) {
			return '';
		}
		foreach ( self::BUILDER_MARKS as $name => $marks ) {
			foreach ( $marks as $mark ) {
				if ( false === stripos( $html, rtrim( $mark, '-' ) ) ) {
					continue;
				}
				if ( 0 === strpos( $mark, 'data-' ) ) {
					if ( preg_match( '/<[^>]+\s' . preg_quote( $mark, '/' ) . '\s*=/i', $html ) ) {
						return $name;
					}
					continue;
				}
				$token = '-' === substr( $mark, -1 ) ? preg_quote( $mark, '/' ) . '[\w-]+' : preg_quote( $mark, '/' );
				if ( preg_match( '/<[^>]+\s(?:class|id)\s*=\s*(["\'])(?:(?!\1).)*?(?<![\w-])' . $token . '(?![\w-])/is', $html ) ) {
					return $name;
				}
			}
		}

		return '';
	}

	/**
	 * The sentence for pages made with a page builder.
	 *
	 * @param int $count How many pages.
	 * @return string
	 */
	public static function builder_line( $count ) {
		return 1 === (int) $count ? __( 'LaminarFlow does not edit this page.', 'laminarflow' ) : __( 'LaminarFlow does not edit these pages.', 'laminarflow' );
	}

	/**
	 * An item of the last check-up, by its kind of finding and its key, or null.
	 *
	 * @param string $type The kind.
	 * @param string $key  The key.
	 * @return array|null
	 */
	private static function item( $type, $key ) {
		$result = Checkup::result();
		if ( ! $result ) {
			return null;
		}
		foreach ( $result['findings'] as $finding ) {
			if ( $finding['type'] !== $type || empty( $finding['data']['items'] ) ) {
				continue;
			}
			foreach ( $finding['data']['items'] as $item ) {
				if ( Checkup::key_of( $type, $item ) === $key ) {
					return $item;
				}
			}
		}

		return null;
	}

	/**
	 * The answer of a fix that was made.
	 *
	 * @param string $message The words for the user.
	 * @return array{ok: bool, message: string}
	 */
	private static function done( $message ) {
		return array(
			'ok'      => true,
			'message' => $message,
		);
	}

	/**
	 * The answer of a fix that was not made.
	 *
	 * @param string $message The words for the user.
	 * @return array{ok: bool, message: string}
	 */
	private static function failed( $message ) {
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	/**
	 * The answer of a fix the user may not make.
	 *
	 * @return array{ok: bool, message: string}
	 */
	private static function refused() {
		return self::failed( __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
	}

	/**
	 * The answer for an item that is not in the last check-up.
	 *
	 * @return array{ok: bool, message: string}
	 */
	private static function gone() {
		return self::failed( __( 'This is no longer in the check-up: check again.', 'laminarflow' ) );
	}
}
