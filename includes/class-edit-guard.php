<?php
/**
 * Checks that a content, as it would be saved, is changed by one fix and nothing else.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Compares a content before and after a fix, as WordPress would save it, and answers whether the difference is exactly
 * that fix. It does not call Fixes, which makes the changes.
 */
final class Edit_Guard {

	/**
	 * Whether $after is $before with only links to these addresses taken out: the opening and the closing tag of each
	 * are gone, every other byte is the same, and something is left. A button's link, or one with another link or a
	 * comment in it, is refused.
	 *
	 * @param string   $before  The content as it is.
	 * @param string   $after   The content as it would be saved.
	 * @param string[] $written The addresses of the link, as written in it.
	 * @return bool
	 */
	public static function unlinked( $before, $after, array $written ) {
		$before = (string) $before;
		$after  = (string) $after;
		if ( '' === trim( $after ) ) {
			return false;
		}

		$length  = strlen( $before );
		$i       = 0;  // Offset in $before.
		$at      = 0;  // Offset in $after.
		$words   = -1; // Offset in $before of the words of a link taken out, -1 outside one.
		$removed = 0;
		while ( $i < $length ) {
			$next = strpos( $before, '<', $i );
			$same = ( false === $next ? $length : $next ) - $i;
			if ( $same > 0 ) {
				if ( substr( $before, $i, $same ) !== substr( $after, $at, $same ) ) {
					return false;
				}
				$i  += $same;
				$at += $same;
				continue;
			}
			// A link's tag that $after does not have here was taken out.
			if ( preg_match( '#\G(?:<a\b[^>]*>|</a\s*>)#i', $before, $tag, 0, $i ) && substr( $after, $at, strlen( $tag[0] ) ) !== $tag[0] ) {
				if ( '/' !== $tag[0][1] ) {
					if ( $words >= 0 || ! self::links_to( $tag[0], $written ) ) {
						return false;
					}
					$words = $i + strlen( $tag[0] );
				} else {
					if ( $words < 0 || preg_match( '#<a\b|</a\s*>|<!--#i', substr( $before, $words, $i - $words ) ) ) {
						return false;
					}
					$words = -1;
					++$removed;
				}
				$i += strlen( $tag[0] );
				continue;
			}
			if ( ! isset( $after[ $at ] ) || '<' !== $after[ $at ] ) {
				return false;
			}
			++$i;
			++$at;
		}

		return strlen( $after ) === $at && $words < 0 && $removed > 0;
	}

	/**
	 * Whether $after differs from $before only in addresses of links, and in quoted texts in comments (the settings of
	 * blocks), that are one of these addresses or the new one.
	 *
	 * @param string   $before  The content as it is.
	 * @param string   $after   The content as it would be saved.
	 * @param string[] $written The addresses of the link, as written in it.
	 * @param string   $address The new address.
	 * @return bool
	 */
	public static function readdressed( $before, $after, array $written, $address ) {
		$alike = array_merge( array_map( 'strval', $written ), array( (string) $address ) );

		return (string) $before !== (string) $after && self::addresses_alike( (string) $before, $alike ) === self::addresses_alike( (string) $after, $alike );
	}

	/**
	 * The content with each link's address, and each quoted text in a comment, that is one of these replaced by one
	 * mark.
	 *
	 * @param string   $content The content.
	 * @param string[] $alike   The addresses.
	 * @return string
	 */
	private static function addresses_alike( $content, array $alike ) {
		$parts = preg_split( '#(<!--.*?-->)#s', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $content;
		}
		foreach ( $parts as $index => $part ) {
			if ( 1 === $index % 2 ) {
				// An odd part is a comment, which may hold a block's settings.
				$parts[ $index ] = (string) preg_replace_callback(
					'#"(?:[^"\\\\]|\\\\.)*"#',
					static function ( $text ) use ( $alike ) {
						return in_array( json_decode( $text[0] ), $alike, true ) ? '"#"' : $text[0];
					},
					$part
				);
				continue;
			}
			$parts[ $index ] = (string) preg_replace_callback(
				'#<a\b[^>]*>#i',
				static function ( $tag ) use ( $alike ) {
					return (string) preg_replace_callback(
						'#(\s)href\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))#i',
						static function ( $href ) use ( $alike ) {
							$value = html_entity_decode( implode( '', array_slice( $href, 2 ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

							return in_array( $value, $alike, true ) ? $href[1] . 'href="#"' : $href[0];
						},
						$tag[0],
						1
					);
				},
				$part
			);
		}

		return implode( '', $parts );
	}

	/**
	 * Whether a link's opening tag leads to one of these addresses and is not a button's.
	 *
	 * @param string   $tag     The opening tag.
	 * @param string[] $written The addresses.
	 * @return bool
	 */
	private static function links_to( $tag, array $written ) {
		if ( ! self::leads_to( $tag, $written ) ) {
			return false;
		}
		$tags = new \WP_HTML_Tag_Processor( $tag );

		return $tags->next_tag( 'a' ) && ! Checkup::is_button( $tags );
	}

	/**
	 * Whether a link's opening tag is whole, with no quoted value left open, and leads to one of these addresses.
	 *
	 * @param string   $tag     The opening tag.
	 * @param string[] $written The addresses.
	 * @return bool
	 */
	private static function leads_to( $tag, array $written ) {
		if ( ! preg_match( '#^<a(?:\s+[^\s"\'>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*\s*/?>$#i', $tag ) ) {
			return false;
		}
		$tags = new \WP_HTML_Tag_Processor( $tag );

		return $tags->next_tag( 'a' ) && in_array( $tags->get_attribute( 'href' ), $written, true );
	}

	/**
	 * Whether $after is $before with only the alt text of one photo's images changed, from none to the text typed, in
	 * their img tags and in the settings of Cover blocks.
	 *
	 * @param string $before The content as it is.
	 * @param string $after  The content as it would be saved.
	 * @param string $key    The photo's key (Checkup::image_key()).
	 * @param string $text   The alt text typed.
	 * @return bool
	 */
	public static function alt_typed( $before, $after, $key, $text ) {
		// A Cover block keeps the alt text in its comment too: cover_alts() compares those and puts them back.
		$covers = self::cover_alts( (string) $before, (string) $after, $text );
		if ( null === $covers ) {
			return false;
		}
		list( $after, $commented ) = $covers;
		$was                       = new \WP_HTML_Tag_Processor( (string) $before );
		$is                        = new \WP_HTML_Tag_Processor( (string) $after );
		$run                       = array( 'srcs' => array() );
		$typed                     = 0;
		while ( $was->next_tag( 'img' ) ) {
			if ( ! $is->next_tag( 'img' ) ) {
				return false;
			}
			$old = $was->get_attribute( 'alt' );
			$new = $is->get_attribute( 'alt' );
			if ( $old !== $new ) {
				if ( ( is_string( $old ) && '' !== trim( $old ) ) || ! is_string( $new ) || self::decoded( $new ) !== self::decoded( $text ) ) {
					return false;
				}
				list( $photo ) = Checkup::image_key( $was, Checkup::image_src( $was ), $run );
				if ( (string) $key !== $photo ) {
					return false;
				}
				++$typed;
			}
			$was->set_attribute( 'alt', '' );
			$is->set_attribute( 'alt', '' );
		}

		return ! $is->next_tag( 'img' ) && $typed > 0 && $commented <= $typed && $was->get_updated_html() === $is->get_updated_html();
	}

	/**
	 * Compares the comments of Cover blocks: each that differs must have only "alt" changed, from none to the text
	 * typed. Null for any other difference.
	 *
	 * @param string $before The content as it is.
	 * @param string $after  The content as it would be saved.
	 * @param string $text   The alt text typed.
	 * @return array{0: string, 1: int}|null $after with the comments of $before and how many differed, or null.
	 */
	private static function cover_alts( $before, $after, $text ) {
		$pattern = '/<!--\s+wp:(?:core\/)?cover\s+(\{.*?\})\s+-->/s';
		preg_match_all( $pattern, $before, $was, PREG_SET_ORDER );
		preg_match_all( $pattern, $after, $is, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( count( $was ) !== count( $is ) ) {
			return null;
		}
		$changed = 0;
		$shift   = 0;
		foreach ( $is as $index => $comment ) {
			if ( $comment[0][0] === $was[ $index ][0] ) {
				continue;
			}
			$old = json_decode( $was[ $index ][1], true );
			$new = json_decode( $comment[1][0], true );
			if ( ! is_array( $old ) || ! is_array( $new ) || ( isset( $old['alt'] ) && '' !== trim( (string) $old['alt'] ) ) || ! isset( $new['alt'] ) || self::decoded( (string) $new['alt'] ) !== self::decoded( $text ) ) {
				return null;
			}
			unset( $old['alt'], $new['alt'] );
			if ( $old !== $new ) {
				return null;
			}
			$after  = substr( $after, 0, $comment[0][1] + $shift ) . $was[ $index ][0] . substr( $after, $comment[0][1] + $shift + strlen( $comment[0][0] ) );
			$shift += strlen( $was[ $index ][0] ) - strlen( $comment[0][0] );
			++$changed;
		}

		return array( $after, $changed );
	}

	/**
	 * The value of an attribute with its HTML character references decoded.
	 *
	 * @param string $value An attribute's value.
	 * @return string
	 */
	private static function decoded( $value ) {
		return html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
