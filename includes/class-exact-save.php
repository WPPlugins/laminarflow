<?php
/**
 * The saves of posts that exist.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Saves columns of a post with wp_update_post(), WordPress's filters on, KSES included: every text the change names goes
 * through all the filters of the user who saves. wp_update_post() also sends the texts the change does not name through
 * them; those keep the bytes already stored (hold()), so that changing a title never rewrites the content an
 * administrator saved. No new text ever skips a filter: the stored bytes are the post as it is.
 */
final class Exact_Save {

	/**
	 * The texts of a post, each with the filter WordPress runs before it stores it.
	 */
	const TEXTS = array(
		'post_title'            => 'title_save_pre',
		'post_content'          => 'content_save_pre',
		'post_excerpt'          => 'excerpt_save_pre',
		'post_content_filtered' => 'content_filtered_save_pre',
	);

	/**
	 * The start of the options that keep two requests from saving the same post at once; LOCKS ends their names.
	 */
	const LOCK = 'laminarflow_save_';

	/**
	 * The last hexadecimal digit of a post's ID, one option each.
	 */
	const LOCKS = '0123456789abcdef';

	/**
	 * Why a post is not saved, before anything is written: "filtered" when a plugin keeps its text in another form too,
	 * "renamed" when WordPress would change its address name as it saves it, "scheduled" when it is published with a date
	 * to come, which WordPress would schedule as it saves it. An empty string when it can be. (A post whose stored content
	 * KSES would change is refused before this, by the route that writes for LaminarFlow: Content_Routes::write().)
	 *
	 * @param \WP_Post              $post  The post as it is.
	 * @param array<string, string> $asked The columns to save.
	 * @return string
	 */
	public static function refusal( \WP_Post $post, array $asked ) {
		if ( '' !== (string) $post->post_content_filtered ) {
			return 'filtered';
		}
		// A save of texts never changes a status: a published post with a date to come would become a scheduled one.
		if ( ! isset( $asked['post_status'] ) && 'publish' === $post->post_status && Fixes::is_to_come( $post ) ) {
			return 'scheduled';
		}
		// WordPress gives a post another address name as it saves it when its own is taken or reserved (all digits,
		// "feed", "embed", a duplicate): such a save is not run.
		if ( ! isset( $asked['post_status'] ) && '' !== (string) $post->post_name && in_array( $post->post_status, array( 'publish', 'future', 'private' ), true )
			&& wp_unique_post_slug( $post->post_name, $post->ID, $post->post_status, $post->post_type, $post->post_parent ) !== $post->post_name ) {
			return 'renamed';
		}

		return '';
	}

	/**
	 * Saves columns of a post while no other request saves it, when it is still as given.
	 *
	 * @param \WP_Post              $post  The post as it was read.
	 * @param array<string, string> $asked The columns to save: texts, or a status.
	 * @return string|\WP_Error An empty string when the save was run, "busy", "changed", what refusal() says, or WordPress's
	 *                          error, after which something may be stored.
	 */
	public static function run( \WP_Post $post, array $asked ) {
		$lock = self::LOCK . dechex( $post->ID % 16 );
		if ( ! Kept::wait( $lock, MINUTE_IN_SECONDS ) ) {
			return 'busy';
		}
		$kept = array();
		try {
			clean_post_cache( $post->ID );
			$now = get_post( $post->ID );
			if ( ! $now instanceof \WP_Post || ! self::is_same( $post, $now ) ) {
				return 'changed';
			}
			$said = self::refusal( $now, $asked );
			if ( '' !== $said ) {
				return $said;
			}
			$kept  = self::hold( $now, $asked );
			$saved = wp_update_post(
				wp_slash(
					$asked + array(
						'ID'            => $post->ID,
						'page_template' => null,
					)
				),
				true
			);

			return is_wp_error( $saved ) ? $saved : '';
		} finally {
			self::release( $kept );
			delete_option( $lock );
		}
	}

	/**
	 * The words for what run() or refusal() says; an empty string for an empty one.
	 *
	 * @param string $said What it says.
	 * @return string
	 */
	public static function words( $said ) {
		$words = array(
			'filtered'  => __( 'A plugin keeps this text in another form too (Markdown, for example), so nothing was changed. Change it in WordPress.', 'laminarflow' ),
			'altered'   => __( 'WordPress would change more of it as you save it, so nothing was changed. An administrator can do it.', 'laminarflow' ),
			'renamed'   => __( 'WordPress would give this another address as it saves it (its address name is taken, or one WordPress keeps for itself), so nothing was changed. Change it in WordPress.', 'laminarflow' ),
			'busy'      => __( 'This is being changed by another request. Try again in a minute.', 'laminarflow' ),
			'scheduled' => __( 'This is published with a date to come: WordPress would schedule it as it saves it, so nothing was changed. Change it in WordPress.', 'laminarflow' ),
			'changed'   => __( 'It changed meanwhile, so nothing was changed.', 'laminarflow' ),
		);

		return isset( $words[ $said ] ) ? $words[ $said ] : '';
	}

	/**
	 * Whether WordPress's filters for this user (KSES among them) leave a text as it is when they store it, but for how a
	 * tag is written (the "/" of an element without an end, the quotes and the spaces in it).
	 *
	 * @param string $field content, title or excerpt.
	 * @param string $text  The text.
	 * @return bool
	 */
	public static function kses_exact( $field, $text ) {
		$text = (string) $text;

		return self::same_but_tags( $text, wp_unslash( sanitize_post_field( Content_Routes::FIELDS[ $field ], wp_slash( $text ), 0, 'db' ) ) );
	}

	/**
	 * A text as WordPress's filters for this user store it, when that differs from the text only in how tags are
	 * written; the text itself otherwise.
	 *
	 * @param string $field content, title or excerpt.
	 * @param string $text  The text.
	 * @return string
	 */
	public static function as_stored( $field, $text ) {
		$text = (string) $text;
		$kept = wp_unslash( sanitize_post_field( Content_Routes::FIELDS[ $field ], wp_slash( $text ), 0, 'db' ) );

		return is_string( $kept ) && self::same_but_tags( $text, $kept ) ? $kept : $text;
	}

	/**
	 * Whether two texts are the same but for how their tags are written: the "/" of an element without an end, the
	 * quotes and the spaces in a tag, the order of its attributes (WordPress 7.2's KSES writes them in alphabetical
	 * order). The same elements, attributes and values, every text between tags byte for byte.
	 *
	 * @param string $text One text.
	 * @param string $kept The other.
	 * @return bool
	 */
	public static function same_but_tags( $text, $kept ) {
		$text = (string) $text;
		$kept = (string) $kept;
		if ( $kept === $text ) {
			return true;
		}
		if ( ! Markup_Guard::available() ) {
			return false;
		}
		// Texts at the even places, tags and comments at the odd ones.
		$was = wp_html_split( $text );
		$now = wp_html_split( $kept );
		if ( count( $was ) !== count( $now ) ) {
			return false;
		}
		foreach ( $was as $index => $part ) {
			if ( $part !== $now[ $index ] && ( 0 === $index % 2 || ! self::is_same_tag( $part, $now[ $index ] ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether two tags are the same element with the same attributes and values, in any order.
	 *
	 * @param string $was A tag.
	 * @param string $now Another.
	 * @return bool
	 */
	private static function is_same_tag( $was, $now ) {
		$one  = self::tag( $was );
		$runs = array( Markup_Guard::runs( $was ), Markup_Guard::runs( $now ) );
		sort( $runs[0] );
		sort( $runs[1] );

		return null !== $one && self::tag( $now ) === $one && $runs[0] === $runs[1];
	}

	/**
	 * What a tag says, or null when it is none.
	 *
	 * @param string $tag The tag.
	 * @return array|null
	 */
	private static function tag( $tag ) {
		$read = new \WP_HTML_Tag_Processor( $tag );
		if ( ! $read->next_token() || '#tag' !== $read->get_token_type() ) {
			return null;
		}
		$says  = array( (string) $read->get_tag(), (bool) $read->is_tag_closer() );
		$names = (array) ( $says[1] ? array() : $read->get_attribute_names_with_prefix( '' ) );
		// By name: the order of the attributes is how a tag is written, not what it says.
		sort( $names, SORT_STRING );
		foreach ( $names as $name ) {
			$value  = $read->get_attribute( $name );
			$says[] = $name . '=' . ( true === $value ? '' : (string) $value );
		}

		return $says;
	}

	/**
	 * Makes WordPress store the texts a save does not name as they are: each text's filter gives the stored one, once,
	 * after the other filters. Only for texts the save does not name: those it names are never held, and go through
	 * every filter of the user, KSES included.
	 *
	 * @param \WP_Post              $post  The post.
	 * @param array<string, string> $asked The columns to save.
	 * @return array<string, callable> The filters added, by column.
	 */
	private static function hold( \WP_Post $post, array $asked ) {
		$kept = array();
		foreach ( self::TEXTS as $column => $hook ) {
			if ( isset( $asked[ $column ] ) ) {
				continue;
			}
			$stored          = (string) $post->$column;
			$kept[ $column ] = static function ( $value ) use ( &$kept, $column, $hook, $stored ) {
				remove_filter( $hook, $kept[ $column ], PHP_INT_MAX );

				return is_string( $value ) ? wp_slash( $stored ) : $value;
			};
			add_filter( $hook, $kept[ $column ], PHP_INT_MAX );
		}

		return $kept;
	}

	/**
	 * Removes the filters of hold() that have not run.
	 *
	 * @param array<string, callable> $kept What hold() gave.
	 * @return void
	 */
	private static function release( array $kept ) {
		foreach ( $kept as $column => $filter ) {
			remove_filter( self::TEXTS[ $column ], $filter, PHP_INT_MAX );
		}
	}

	/**
	 * Whether a post has the texts and the status it had.
	 *
	 * @param \WP_Post $was The post as it was read.
	 * @param \WP_Post $now The post as it is.
	 * @return bool
	 */
	private static function is_same( \WP_Post $was, \WP_Post $now ) {
		foreach ( array_merge( array( 'post_status', 'post_password' ), array_keys( self::TEXTS ) ) as $column ) {
			if ( (string) $was->$column !== (string) $now->$column ) {
				return false;
			}
		}

		return true;
	}
}
