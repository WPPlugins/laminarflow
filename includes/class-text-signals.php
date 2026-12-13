<?php
/**
 * Reads a page's text: its copyright notices, its visible words, its description.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the text and the HTML of a page: the copyright notices in it and their years, the words a visitor reads, and
 * whether it has a meta description.
 */
final class Text_Signals {
	/**
	 * The year of the last copyright notice in the second half of a text, taken among the site's own notices when there
	 * are some (own_notices()). Null when that half has no notice.
	 *
	 * @param string $text The text of the whole page.
	 * @param string $name The site's name, or an empty string.
	 * @return int|null
	 */
	public static function copyright_year( $text, $name = '' ) {
		$text    = (string) $text;
		$notices = array();
		foreach ( self::copyright_notices( $text ) as $notice ) {
			if ( $notice['at'] >= strlen( $text ) / 2 ) {
				$notices[] = $notice;
			}
		}
		if ( ! $notices ) {
			return null;
		}
		$own   = '' !== trim( (string) $name ) ? self::own_notices( $notices, (string) $name ) : array();
		$years = array();
		foreach ( $own ? $own : array_keys( $notices ) as $index ) {
			$years[] = self::notice_year( $notices[ $index ] );
		}

		return (int) end( $years );
	}

	/**
	 * The latest year of a copyright notice ("© 2019-2023" gives 2023).
	 *
	 * @param array $notice A notice of copyright_notices().
	 * @return int
	 */
	public static function notice_year( array $notice ) {
		$years = array();
		foreach ( $notice['years'] as $year ) {
			$years[] = (int) $year[0];
		}

		return (int) max( $years );
	}

	/**
	 * The copyright notices of a text: a mark ("©", "(c)" or "copyright"), the first year in the 40 characters after
	 * it, and the years joined to it by a dash, a slash or a short word. Each comes with byte offsets and the words
	 * around it on its line ("owner").
	 *
	 * @param string $text A text.
	 * @return array<int, array{at: int, years: array, end: int, owner: string}>
	 */
	public static function copyright_notices( $text ) {
		$text = (string) $text;
		if ( ! preg_match_all( '/©|(?<![\w(])\(c\)|(?<![\p{L}\p{N}])copyright(?![\p{L}\p{N}])/iu', $text, $marks, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$marks   = $marks[0];
		$year    = '(?<![\p{L}\p{N}])((?:19|20)\d{2})(?!\p{N})';
		$notices = array();
		foreach ( $marks as $number => $mark ) {
			$at   = $mark[1];
			$next = isset( $marks[ $number + 1 ] ) ? $marks[ $number + 1 ][1] : strlen( $text );
			if ( ! preg_match( '/\G[^\n\d]{0,40}?' . $year . '/u', $text, $first, PREG_OFFSET_CAPTURE, $at + strlen( $mark[0] ) ) || $first[1][1] >= $next ) {
				continue;
			}
			$years = array( array( $first[1][0], $first[1][1] ) );
			$end   = $first[1][1] + 4;
			while ( preg_match( '/\G(?:\p{L}{1,2})?(?:\s*[\-\x{2010}-\x{2015}~\x{FF5E}\x{301C}\/]\s*|\s+\p{L}{1,6}\s+)' . $year . '/u', $text, $more, PREG_OFFSET_CAPTURE, $end ) && $more[1][1] < $next ) {
				$years[] = array( $more[1][0], $more[1][1] );
				$end     = $more[1][1] + 4;
			}
			$notices[] = array(
				'at'    => $at,
				'years' => $years,
				'end'   => $end,
				'next'  => $next,
			);
		}
		// The owner: the words between the separators around the notice, short of the notices before and after it.
		$separator = '/[\n|·•。！？]|[.!?](?=\s|$)/u';
		foreach ( $notices as $index => $notice ) {
			$from = $index > 0 ? $notices[ $index - 1 ]['end'] : 0;
			if ( preg_match_all( $separator, substr( $text, $from, $notice['at'] - $from ), $before, PREG_OFFSET_CAPTURE ) ) {
				$last  = end( $before[0] );
				$from += $last[1] + strlen( $last[0] );
			}
			$to = $notice['next'];
			if ( preg_match( $separator, $text, $after, PREG_OFFSET_CAPTURE, $notice['end'] ) && $after[0][1] < $to ) {
				$to = $after[0][1];
			}
			$notices[ $index ]['owner'] = substr( $text, $from, $to - $from );
			unset( $notices[ $index ]['next'] );
		}

		return $notices;
	}

	/**
	 * The notices that name the site, by its whole name or by one of its words of four characters or more; else the
	 * only notice; none when there are several.
	 *
	 * @param array  $notices Notices of copyright_notices().
	 * @param string $name    The site's name.
	 * @return int[] Their indexes.
	 */
	public static function own_notices( array $notices, $name ) {
		$name  = self::plain_name( $name );
		$words = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', $name ) as $word ) {
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $word ) : strlen( $word ) ) >= 4 ) {
				$words[] = $word;
			}
		}
		$own = array();
		foreach ( $notices as $index => $notice ) {
			$owner = self::plain_name( isset( $notice['owner'] ) ? (string) $notice['owner'] : '' );
			if ( '' !== $name && false !== strpos( $owner, $name ) ) {
				$own[] = $index;
				continue;
			}
			foreach ( $words as $word ) {
				if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . '(?![\p{L}\p{N}])/u', $owner ) ) {
					$own[] = $index;
					continue 2;
				}
			}
		}

		return $own ? $own : ( 1 === count( $notices ) ? array( 0 ) : array() );
	}

	/**
	 * Words in lower case with their entities decoded, their apostrophes and spaces made plain and their soft hyphens
	 * removed, to compare names.
	 *
	 * @param string $words The words.
	 * @return string
	 */
	private static function plain_name( $words ) {
		$words = html_entity_decode( (string) $words, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$words = str_replace( array( "\u{2019}", "\u{2018}", "\u{02BC}", "\u{00AD}", "\u{00A0}" ), array( "'", "'", "'", '', ' ' ), $words );
		$words = function_exists( 'mb_strtolower' ) ? mb_strtolower( $words, 'UTF-8' ) : strtolower( $words );

		return trim( (string) preg_replace( '/\s+/u', ' ', $words ) );
	}

	/**
	 * Whether some HTML has a meta tag named "description" with a content.
	 *
	 * @param string $html The page's HTML.
	 * @return bool
	 */
	public static function has_description( $html ) {
		$tags = new \WP_HTML_Tag_Processor( (string) $html );
		while ( $tags->next_tag( 'meta' ) ) {
			if ( 'description' === strtolower( trim( (string) $tags->get_attribute( 'name' ) ) ) && '' !== trim( (string) $tags->get_attribute( 'content' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The text of some HTML, one line per block, without comments, scripts, styles, the head and select options.
	 *
	 * @param string $html Some HTML.
	 * @return string
	 */
	public static function visible_text( $html ) {
		$html = (string) preg_replace( '/<!--.*?-->/s', ' ', (string) $html );
		$html = (string) preg_replace( '#<(script|style|noscript|template|svg|iframe|head|select|option)\b[^>]*>.*?</\1\s*>#is', ' ', $html );
		$html = (string) preg_replace( '#<(/?)(address|article|aside|blockquote|br|dd|details|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|td|th|tr|ul)\b[^>]*>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/[ \t\x{a0}]+/u', ' ', $text );

		return trim( (string) preg_replace( '/\s*\n\s*/u', "\n", $text ) );
	}

	/**
	 * A text on one line, cut to a length with an ellipsis.
	 *
	 * @param string $text   The text.
	 * @param int    $length The most characters kept.
	 * @return string
	 */
	public static function cut( $text, $length ) {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );

		return mb_strlen( $text ) > $length ? rtrim( mb_substr( $text, 0, $length - 1 ) ) . '…' : $text;
	}
}
