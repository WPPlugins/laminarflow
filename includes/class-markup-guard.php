<?php
/**
 * The check of new markup against the markup stored.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the stored and the new markup token by token with WordPress's HTML Tag Processor (WordPress 6.5) and asks that
 * both are the same, but for: the text between tags, when neither text holds a bracket; the address of a link, an alt text
 * and a title attribute; an alt text added to a picture; a link taken out, what it holds kept; and a whole paragraph, list
 * item or heading of words taken out. All of it in Fixes::EDITABLE_BLOCKS only, outside every run of runs(). Text is left;
 * keeps_words() counts how much.
 */
final class Markup_Guard {

	/**
	 * The schemes a new address may have; a relative address has none.
	 */
	const SCHEMES = array( 'http', 'https', 'mailto', 'tel' );

	/**
	 * The elements a removed paragraph, list item or heading may hold besides text.
	 */
	const INLINE = array( 'A', 'STRONG', 'EM', 'B', 'I', 'U', 'S', 'SPAN', 'SMALL', 'MARK', 'SUB', 'SUP', 'CODE', 'ABBR', 'BR' );

	/**
	 * The elements that may be taken out whole.
	 */
	const TEXT_PARTS = array( 'P', 'LI', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6' );

	/**
	 * The blocks whose delimiters may go with such an element.
	 */
	const TEXT_BLOCKS = array( 'paragraph', 'list-item', 'heading' );

	/**
	 * A bracket in raw markup, or a character reference to one.
	 */
	const BRACKET = '/\[|\]|&(?:#0*9[13]|#x0*5[bd]|lbrack|rbrack|lsqb|rsqb);?/i';

	/**
	 * Whether WordPress's HTML API has every method the check needs (WordPress 6.5 and later).
	 *
	 * @return bool
	 */
	public static function available() {
		foreach ( array( 'next_token', 'get_token_type', 'get_modifiable_text', 'get_comment_type', 'paused_at_incomplete_token', 'get_attribute_names_with_prefix' ) as $method ) {
			if ( ! method_exists( 'WP_HTML_Tag_Processor', $method ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether $after may replace $before: true, or the reason it may not.
	 *
	 * @param string $before The markup stored.
	 * @param string $after  The markup LaminarFlow sends.
	 * @return true|WP_Error
	 */
	public static function check( $before, $after ) {
		if ( ! self::available() ) {
			return new WP_Error(
				'laminarflow_old_wordpress',
				__( 'This WordPress is older than 6.5: the plugin cannot check this change before it saves it, so nothing was changed. Update WordPress, then try again.', 'laminarflow' ),
				array( 'status' => 422 )
			);
		}
		$before = (string) $before;
		$after  = (string) $after;
		if ( $before === $after ) {
			return true;
		}
		$old = self::read( $before );
		$new = self::read( $after );
		if ( null === $old || null === $new ) {
			return self::refuse( __( 'This markup cannot be read safely, so nothing was changed.', 'laminarflow' ) );
		}
		if ( self::brackets( $before ) !== self::brackets( $after ) || self::runs( $before ) !== self::runs( $after ) ) {
			return self::refuse( __( 'This change would add, change or remove a shortcode or a bracket, so nothing was changed.', 'laminarflow' ) );
		}
		if ( self::embeds( $before ) !== self::embeds( $after ) ) {
			return self::refuse( __( 'This change would add or remove an address on a line of its own, which WordPress turns into an embed, so nothing was changed.', 'laminarflow' ) );
		}
		if ( self::fixed( $before ) !== self::fixed( $after ) ) {
			return self::refuse( __( 'This change would touch a block the plugin leaves as it is, so nothing was changed.', 'laminarflow' ) );
		}
		if ( self::words( $old ) > 0 && 0 === self::words( $new ) ) {
			return self::refuse( __( 'This change would leave no text, so nothing was changed.', 'laminarflow' ) );
		}

		return self::same( $old, $new );
	}

	/**
	 * Whether at least two thirds of the words of some texts stay: true, or the refusal.
	 *
	 * @param string[] $before The texts stored.
	 * @param string[] $after  The texts as they would be.
	 * @return true|WP_Error
	 */
	public static function keeps_words( array $before, array $after ) {
		$had  = 0;
		$left = 0;
		foreach ( $before as $text ) {
			$had += self::words( (array) self::read( (string) $text ) );
		}
		foreach ( $after as $text ) {
			$left += self::words( (array) self::read( (string) $text ) );
		}

		return $left * 3 < $had * 2 ? self::refuse( __( 'This change would take out more than a third of the words, so nothing was changed.', 'laminarflow' ) ) : true;
	}

	/**
	 * How many times the walk of both lists starts again where an element that fits another may have been taken out.
	 */
	const TRIES = 200;

	/**
	 * Walks both lists of tokens.
	 *
	 * @param array[] $old  The tokens stored.
	 * @param array[] $sent The tokens sent.
	 * @return true|WP_Error
	 */
	private static function same( array $old, array $sent ) {
		$gone    = array();
		$i       = 0;
		$j       = 0;
		$merged  = false;
		$counts  = array( count( $old ), count( $sent ) );
		$refused = null;
		// Where the element that starts at a token matched could be one taken out: the tokens after it, the rest alike.
		$others = array();
		$tries  = self::TRIES;
		while ( $i < $counts[0] || $j < $counts[1] ) {
			$was = $i < $counts[0] ? $old[ $i ] : null;
			$now = $j < $counts[1] ? $sent[ $j ] : null;
			if ( null !== $was && isset( $gone[ $i ] ) ) {
				// The closing tag of a link taken out: the text around it is one text now.
				++$i;
				$merged = true;
				continue;
			}
			if ( null !== $was && null !== $now && self::matches( $was, $now ) ) {
				$end = 'text' !== $was['type'] ? self::removable( $old, $i ) : 0;
				if ( $end > 0 ) {
					$others[] = array( $end, $j, $gone );
				}
				$merged = 'text' === $was['type'];
				++$i;
				++$j;
				continue;
			}
			if ( null !== $was && 'text' === $was['type'] && ( '' === trim( $was['text'] ) || ( ! $was['locked'] && ( $merged || null === $now || 'text' !== $now['type'] ) ) ) ) {
				// Space between elements, a text that goes, or the rest of a text a removed link was in.
				++$i;
				continue;
			}
			if ( null !== $now && 'text' === $now['type'] && '' === trim( $now['text'] ) ) {
				++$j;
				continue;
			}
			$end = null !== $was ? self::removable( $old, $i ) : 0;
			if ( $end > 0 ) {
				$i = $end;
				continue;
			}
			if ( null !== $was && 'tag' === $was['type'] && 'A' === $was['tag'] && ! $was['closes'] && ! $was['locked'] && ! self::is_button( $was ) && ! self::is_place( $was ) ) {
				$closer = self::closer( $old, $i );
				if ( $closer > 0 && self::holds( $sent, self::text( array_slice( $old, $i, $closer - $i ) ) ) ) {
					$gone[ $closer ] = true;
					++$i;
					continue;
				}
			}

			if ( null === $refused ) {
				$refused = self::refuse(
					sprintf(
						/* translators: %s: an HTML element's name, such as img, or "a comment". */
						__( 'This change would do more than change text, an address, an alt text or a title, or take out a link or a paragraph, list item or heading of text (%s), so nothing was changed.', 'laminarflow' ),
						self::name_of( null !== $was ? $was : $now )
					)
				);
			}
			if ( ! $others || $tries < 1 ) {
				return $refused;
			}
			--$tries;
			list( $i, $j, $gone ) = array_pop( $others );
			$merged               = false;
		}

		return true;
	}

	/**
	 * Whether a token may stand for another.
	 *
	 * @param array $was The token stored.
	 * @param array $now The token sent.
	 * @return bool
	 */
	private static function matches( array $was, array $now ) {
		if ( $was['type'] !== $now['type'] ) {
			return false;
		}
		if ( 'text' === $was['type'] ) {
			if ( $was['text'] === $now['text'] ) {
				return true;
			}

			return ! $was['locked'] && ! self::has_bracket( $was['text'] ) && ! self::has_bracket( $now['text'] ) && ( '' === trim( $now['text'] ) || '' !== trim( $was['text'] ) );
		}
		if ( 'tag' !== $was['type'] ) {
			return $was['text'] === $now['text'] && $was['kind'] === $now['kind'];
		}
		if ( $was['tag'] !== $now['tag'] || $was['closes'] !== $now['closes'] || $was['text'] !== $now['text'] ) {
			return false;
		}
		$names = array_keys( $now['attributes'] );
		if ( 'IMG' === $was['tag'] && ! isset( $was['attributes']['alt'] ) && isset( $now['attributes']['alt'] ) ) {
			$names = array_values( array_diff( $names, array( 'alt' ) ) );
		}
		if ( array_keys( $was['attributes'] ) !== $names ) {
			return false;
		}
		foreach ( $now['attributes'] as $name => $value ) {
			$had = isset( $was['attributes'][ $name ] ) ? $was['attributes'][ $name ] : null;
			if ( $had === $value ) {
				continue;
			}
			if ( $was['locked'] || ! is_string( $value ) || 1 === preg_match( '/[<>\[\]]/', $value ) ) {
				return false;
			}
			$link = 'href' === $name && in_array( $was['tag'], array( 'A', 'AREA' ), true );
			if ( ! ( $link && self::safe_url( $value ) ) && 'title' !== $name && ! ( 'alt' === $name && in_array( $was['tag'], array( 'IMG', 'AREA' ), true ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Where a paragraph, list item or heading of text that starts at a token ends, with the delimiters of its block: the
	 * token after it. 0 when there is none, or one that may not go.
	 *
	 * @param array[] $tokens The tokens.
	 * @param int     $at     Where it starts.
	 * @return int
	 */
	private static function removable( array $tokens, $at ) {
		$block = 'comment' === $tokens[ $at ]['type'] && preg_match( '#^\s*wp:(' . implode( '|', self::TEXT_BLOCKS ) . ')(?:\s|$)#', $tokens[ $at ]['text'], $name ) ? $name[1] : '';
		$i     = $at;
		if ( '' !== $block ) {
			$i = self::past_space( $tokens, $at + 1 );
		}
		if ( ! isset( $tokens[ $i ] ) || 'tag' !== $tokens[ $i ]['type'] || $tokens[ $i ]['closes'] || ! in_array( $tokens[ $i ]['tag'], self::TEXT_PARTS, true ) ) {
			return 0;
		}
		if ( '' === $block && self::in_text_block( $tokens, $i ) ) {
			return 0;
		}
		$tag   = $tokens[ $i ]['tag'];
		$count = count( $tokens );
		for ( $k = $i; $k < $count; $k++ ) {
			$token = $tokens[ $k ];
			if ( $token['locked'] || ( 'text' === $token['type'] && self::has_bracket( $token['text'] ) ) ) {
				return 0;
			}
			if ( 'tag' === $token['type'] && ( self::is_place( $token ) || self::is_button( $token ) ) ) {
				return 0;
			}
			if ( 'tag' === $token['type'] && $token['closes'] && $tag === $token['tag'] ) {
				break;
			}
			if ( $k > $i && 'text' !== $token['type'] && ( 'tag' !== $token['type'] || ! in_array( $token['tag'], self::INLINE, true ) ) ) {
				return 0;
			}
		}
		if ( $k >= $count || 0 === self::words( array_slice( $tokens, $i, $k - $i ) ) ) {
			return 0;
		}
		if ( '' === $block ) {
			return $k + 1;
		}
		$k = self::past_space( $tokens, $k + 1 );

		return isset( $tokens[ $k ] ) && 'comment' === $tokens[ $k ]['type'] && trim( $tokens[ $k ]['text'] ) === '/wp:' . $block ? $k + 1 : 0;
	}

	/**
	 * Whether a tag marks a place that other code may fill or lead to: an id, or a data attribute, but those WordPress's
	 * editors write on a link.
	 *
	 * @param array $token The tag.
	 * @return bool
	 */
	private static function is_place( array $token ) {
		foreach ( array_keys( $token['attributes'] ) as $name ) {
			$written = 'A' === $token['tag'] && ( in_array( $name, array( 'data-type', 'data-id' ), true ) || 0 === strpos( $name, 'data-mce-' ) );
			if ( 'id' === $name || ( 0 === strpos( $name, 'data-' ) && ! $written ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the delimiter of a block of TEXT_BLOCKS stands right before a token.
	 *
	 * @param array[] $tokens The tokens.
	 * @param int     $at     The token.
	 * @return bool
	 */
	private static function in_text_block( array $tokens, $at ) {
		do {
			--$at;
		} while ( $at >= 0 && 'text' === $tokens[ $at ]['type'] && '' === trim( $tokens[ $at ]['text'] ) );

		return $at >= 0 && 'comment' === $tokens[ $at ]['type'] && 1 === preg_match( '#^\s*wp:(?:' . implode( '|', self::TEXT_BLOCKS ) . ')(?:\s|$)#', $tokens[ $at ]['text'] );
	}

	/**
	 * The closing tag of a link that holds a word or a picture, and no other link; 0 otherwise.
	 *
	 * @param array[] $tokens The tokens.
	 * @param int     $at     Its opening tag.
	 * @return int
	 */
	private static function closer( array $tokens, $at ) {
		$count = count( $tokens );
		for ( $k = $at + 1; $k < $count; $k++ ) {
			if ( 'tag' === $tokens[ $k ]['type'] && 'A' === $tokens[ $k ]['tag'] ) {
				$holds = array_slice( $tokens, $at + 1, $k - $at - 1 );

				return $tokens[ $k ]['closes'] && ! $tokens[ $k ]['locked'] && ( self::words( $holds ) > 0 || in_array( 'IMG', array_column( $holds, 'tag' ), true ) ) ? $k : 0;
			}
		}

		return 0;
	}

	/**
	 * Whether a link is a button's.
	 *
	 * @param array $token Its opening tag.
	 * @return bool
	 */
	private static function is_button( array $token ) {
		$class = isset( $token['attributes']['class'] ) && is_string( $token['attributes']['class'] ) ? $token['attributes']['class'] : '';

		return false !== strpos( $class, 'wp-block-button__link' ) || false !== strpos( $class, 'wp-element-button' );
	}

	/**
	 * The text of some tokens, its spaces made one.
	 *
	 * @param array[] $tokens The tokens.
	 * @return string
	 */
	private static function text( array $tokens ) {
		$text = '';
		foreach ( $tokens as $token ) {
			$text .= 'text' === $token['type'] ? $token['text'] : '';
		}

		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}

	/**
	 * Whether the text of some tokens holds a text.
	 *
	 * @param array[] $tokens The tokens.
	 * @param string  $text   The text.
	 * @return bool
	 */
	private static function holds( array $tokens, $text ) {
		return '' === $text || false !== strpos( self::text( $tokens ), $text );
	}

	/**
	 * The first token from one on that is not space.
	 *
	 * @param array[] $tokens The tokens.
	 * @param int     $at     Where to start.
	 * @return int
	 */
	private static function past_space( array $tokens, $at ) {
		while ( isset( $tokens[ $at ] ) && 'text' === $tokens[ $at ]['type'] && '' === trim( $tokens[ $at ]['text'] ) ) {
			++$at;
		}

		return $at;
	}

	/**
	 * The tokens of some markup, or null when it is not complete. "locked": inside brackets that open before the token.
	 *
	 * @param string $markup The markup.
	 * @return array[]|null
	 */
	private static function read( $markup ) {
		$list   = array();
		$open   = false;
		$tokens = new \WP_HTML_Tag_Processor( $markup );
		while ( $tokens->next_token() ) {
			$type = $tokens->get_token_type();
			$text = (string) $tokens->get_modifiable_text();
			if ( '#tag' === $type ) {
				$token = array(
					'type'       => 'tag',
					'tag'        => strtoupper( (string) $tokens->get_tag() ),
					'closes'     => (bool) $tokens->is_tag_closer(),
					'attributes' => array(),
					'text'       => $text,
					'locked'     => $open,
				);
				if ( ! $token['closes'] ) {
					foreach ( (array) $tokens->get_attribute_names_with_prefix( '' ) as $name ) {
						$token['attributes'][ $name ] = $tokens->get_attribute( $name );
						$open                         = self::opens( is_string( $token['attributes'][ $name ] ) ? $token['attributes'][ $name ] : '', $open );
					}
				}
				$list[] = $token;
				continue;
			}
			$list[] = array(
				'type'   => '#text' === $type ? 'text' : 'comment',
				'kind'   => '#comment' === $type ? (string) $tokens->get_comment_type() : $type,
				'text'   => $text,
				'locked' => $open,
			);
			if ( ! preg_match( '#^\s*/?wp:#', $text ) ) {
				$open = self::opens( $text, $open );
			}
		}

		return $tokens->paused_at_incomplete_token() ? null : $list;
	}

	/**
	 * Whether a bracket is open after a text.
	 *
	 * @param string $text The text.
	 * @param bool   $open Whether one is open before it.
	 * @return bool
	 */
	private static function opens( $text, $open ) {
		if ( ! self::has_bracket( $text ) ) {
			return $open;
		}
		$last = strrpos( $text, '[' );
		$end  = strrpos( $text, ']' );

		return false !== $last && ( false === $end || $last > $end );
	}

	/**
	 * Whether a text read by the Tag Processor holds a bracket.
	 *
	 * @param string $text The text.
	 * @return bool
	 */
	private static function has_bracket( $text ) {
		return false !== strpbrk( $text, '[]' );
	}

	/**
	 * Every bracket of some raw markup as it is written, in its order.
	 *
	 * @param string $markup The markup.
	 * @return string[]
	 */
	private static function brackets( $markup ) {
		preg_match_all( self::BRACKET, $markup, $found );

		return $found[0];
	}

	/**
	 * The runs of some raw markup that a change leaves as they are: from each "[" to its "]", or to the "[/name]" that ends
	 * a shortcode of that name.
	 *
	 * @param string $markup The markup.
	 * @return string[]
	 */
	public static function runs( $markup ) {
		$markup = (string) $markup;
		$runs   = array();
		$length = strlen( $markup );
		$at     = 0;
		while ( $at < $length ) {
			$start = strpos( $markup, '[', $at );
			if ( false === $start ) {
				break;
			}
			$end = strpos( $markup, ']', $start );
			$end = false === $end ? $length : $end + 1;
			if ( preg_match( '~\G\[([^\s\[\]/<>&"\'=]+)~', $markup, $name, 0, $start ) ) {
				$end = max( $end, self::end_of( $markup, $name[1], $start ) );
			}
			$runs[] = substr( $markup, $start, $end - $start );
			$at     = $end;
		}

		return $runs;
	}

	/**
	 * Where the shortcode of a name that starts at a place ends with its "[/name]": the one that balances it, else the last.
	 * 0 when there is none.
	 *
	 * @param string $markup The markup.
	 * @param string $name   The shortcode's name.
	 * @param int    $start  Where it starts.
	 * @return int
	 */
	private static function end_of( $markup, $name, $start ) {
		if ( false === strpos( $markup, '[/' . $name . ']', $start ) ) {
			return 0;
		}
		$depth = 0;
		$last  = 0;
		$at    = $start;
		while ( preg_match( '~\[(/?)' . preg_quote( $name, '~' ) . '(?=[\s\]/])[^\]]*\]?~', $markup, $tag, PREG_OFFSET_CAPTURE, $at ) ) {
			$at = $tag[0][1] + strlen( $tag[0][0] );
			if ( '' === $tag[1][0] ) {
				++$depth;
				continue;
			}
			--$depth;
			$last = $at;
			if ( $depth <= 0 ) {
				break;
			}
		}

		return $last;
	}

	/**
	 * The HTML of the blocks that stay as they are, space between tags aside.
	 *
	 * @param string $markup The markup.
	 * @return string
	 */
	private static function fixed( $markup ) {
		$fixed = '';
		foreach ( Fixes::pieces( $markup ) as $piece ) {
			if ( null !== $piece['block'] && ! in_array( $piece['block'], Fixes::EDITABLE_BLOCKS, true ) ) {
				$fixed .= $piece['html'];
			}
		}

		return trim( (string) preg_replace( '/>\s+</', '><', $fixed ) );
	}

	/**
	 * How many words the texts of some tokens hold.
	 *
	 * @param array[] $tokens The tokens.
	 * @return int
	 */
	private static function words( array $tokens ) {
		$text = '';
		foreach ( $tokens as $token ) {
			$text .= 'text' === $token['type'] ? $token['text'] : ( 'tag' === $token['type'] && in_array( $token['tag'], self::INLINE, true ) ? '' : ' ' );
		}

		return (int) preg_match_all( '/[\p{L}\p{N}]+/u', $text );
	}

	/**
	 * The addresses of some raw content that WordPress would turn into an embed: alone on a line, or alone in a paragraph.
	 *
	 * @param string $content The content.
	 * @return array<string, int>
	 */
	public static function embeds( $content ) {
		preg_match_all( '#^\s*(https?://[^\s<>"]+)\s*$#im', $content, $lines );
		preg_match_all( '#<p(?: [^>]*)?>\s*(https?://[^\s<>"]+)\s*</p>#i', $content, $paragraphs );

		return array_count_values( array_merge( $lines[1], $paragraphs[1] ) );
	}

	/**
	 * Whether an address is relative or has a scheme of SCHEMES, as a browser reads it.
	 *
	 * @param string $url The address.
	 * @return bool
	 */
	private static function safe_url( $url ) {
		$plain = (string) preg_replace( '/[\x00-\x20\x7F\x{00A0}\x{00AD}\x{200B}-\x{200F}\x{2028}-\x{202F}\x{FEFF}]+/u', '', $url );
		if ( '' === $plain && '' !== $url ) {
			return false;
		}
		if ( ! preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $plain, $scheme ) ) {
			return false === strpos( strtok( $plain, '/?#' ) === false ? '' : (string) strtok( $plain, '/?#' ), ':' );
		}

		return in_array( strtolower( $scheme[1] ), self::SCHEMES, true );
	}

	/**
	 * A token's name for a refusal's words.
	 *
	 * @param array $token The token.
	 * @return string
	 */
	private static function name_of( array $token ) {
		if ( 'tag' === $token['type'] ) {
			return strtolower( $token['tag'] );
		}

		return 'text' === $token['type'] ? __( 'a text', 'laminarflow' ) : __( 'a comment or a block', 'laminarflow' );
	}

	/**
	 * 422 laminarflow_markup.
	 *
	 * @param string $message Why.
	 * @return WP_Error
	 */
	private static function refuse( $message ) {
		return new WP_Error( 'laminarflow_markup', $message, array( 'status' => 422 ) );
	}
}
