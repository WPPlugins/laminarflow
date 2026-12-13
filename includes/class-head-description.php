<?php
/**
 * Adds a meta description to the head of a page.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Adds one meta description at the start of a page's head, when the head has no meta tag named "description", even an
 * empty one. It works on the page as a string, with WP_HTML_Tag_Processor, and prints nothing.
 */
final class Head_Description {

	/**
	 * The page.
	 *
	 * @var string
	 */
	private $html;

	/**
	 * Keeps the page to read.
	 *
	 * @param string $html The page.
	 */
	public function __construct( $html ) {
		$this->html = (string) $html;
	}

	/**
	 * The page with the description right after the head's opening tag, or the page unchanged when
	 * head_lacks_description() is false. The place is found by an attribute with a random value, set on the head tag
	 * and taken out again.
	 *
	 * @param string $description The description, as plain text.
	 * @return string
	 */
	public function with_description( $description ) {
		if ( ! $this->head_lacks_description() ) {
			return $this->html;
		}
		$marker = 'laminarflow' . strtolower( wp_generate_password( 24, false, false ) );
		$tags   = new \WP_HTML_Tag_Processor( $this->html );
		if ( ! $tags->next_tag( 'HEAD' ) ) {
			return $this->html;
		}
		// A ">" in an attribute of the head tag would be read below as the tag's end: such a page stays as it is.
		foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
			$value = $tags->get_attribute( $name );
			if ( is_string( $value ) && false !== strpos( $value, '>' ) ) {
				return $this->html;
			}
		}
		if ( ! $tags->set_attribute( 'data-laminarflow-head', $marker ) ) {
			return $this->html;
		}
		$marked = $tags->get_updated_html();
		$mark   = 'data-laminarflow-head="' . $marker . '"';
		$at     = strpos( $marked, $mark );
		if ( false === $at || false !== strpos( $marked, $mark, $at + 1 ) ) {
			return $this->html;
		}
		$end = strpos( $marked, '>', $at );
		if ( false === $end ) {
			return $this->html;
		}
		$from = ' ' === substr( $marked, $at - 1, 1 ) ? $at - 1 : $at;
		$page = substr( $marked, 0, $from ) . substr( $marked, $at + strlen( $mark ), $end + 1 - $at - strlen( $mark ) )
			. "\n" . '<meta name="description" content="' . esc_attr( $description ) . '" />'
			. substr( $marked, $end + 1 );

		return $page;
	}

	/**
	 * Whether the page has an opening and a closing head tag, with no meta description and no body tag before the
	 * closing one.
	 *
	 * @return bool
	 */
	private function head_lacks_description() {
		$tags   = new \WP_HTML_Tag_Processor( $this->html );
		$opened = false;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( 'HEAD' === $tag ) {
				if ( ! $tags->is_tag_closer() ) {
					$opened = true;
					continue;
				}

				return $opened;
			}
			if ( 'META' === $tag && ! $tags->is_tag_closer() && 'description' === strtolower( trim( (string) $tags->get_attribute( 'name' ) ) ) ) {
				return false;
			}
			if ( 'BODY' === $tag ) {
				return false;
			}
		}

		return false;
	}
}
