<?php
/**
 * The copies kept of what a change replaced, so that it can be put back.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps what LaminarFlow's changes replaced, for KEEP seconds, and what the local fixes replaced where WordPress keeps no
 * revision, until it is put back or the plugin is deleted. The page lists them for whoever may edit their place, with Put
 * it back; the plugin's restore route puts back a change that LaminarFlow made to a post. An option lists them; the texts
 * of a post are rows of its meta META, the others are in the list.
 */
final class Kept {

	/**
	 * The option of the list.
	 */
	const OPTION = 'laminarflow_kept';

	/**
	 * The option that keeps two requests from changing the list at once.
	 */
	const LOCK_OPTION = 'laminarflow_kept_lock';

	/**
	 * The post meta of the texts, one row each.
	 */
	const META = '_laminarflow_kept';

	/**
	 * Seconds a copy of a change of LaminarFlow is kept.
	 */
	const KEEP = 30 * DAY_IN_SECONDS;

	/**
	 * The most copies of LaminarFlow's changes the list holds at once. With that many, its next change is not made (no
	 * copy, no change) until copies leave the list (KEEP): the list cannot grow without end.
	 */
	const MOST = 2000;

	/**
	 * Whether the list holds MOST copies of LaminarFlow's changes.
	 *
	 * @return bool
	 */
	private static function full() {
		$count = 0;
		foreach ( self::stored() as $entry ) {
			if ( 'service' === $entry['by'] ) {
				++$count;
			}
		}

		return $count >= self::MOST;
	}

	/**
	 * Keeps fields of a post that a change is about to replace.
	 *
	 * @param \WP_Post              $post   The post.
	 * @param array<string, string> $before The fields as they are: content, title or excerpt.
	 * @param array<string, string> $after  The same fields as the change leaves them.
	 * @param string                $by     "fix" for a local fix, "service" for a change of LaminarFlow.
	 * @return string Its id, or an empty string when it could not be kept.
	 */
	public static function add( \WP_Post $post, array $before, array $after, $by ) {
		if ( 'service' === $by && self::full() ) {
			return '';
		}
		$id    = strtolower( wp_generate_password( 20, false ) );
		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );
		add_post_meta(
			$post->ID,
			self::META,
			wp_slash(
				array(
					'id'     => $id,
					'at'     => time(),
					'by'     => $by,
					'fields' => array_map( 'strval', $before ),
					'after'  => self::hashes( $after ),
				)
			)
		);
		self::list_one( $id, 'post:' . $post->ID, '' !== $title ? $title : '#' . $post->ID, $by );

		if ( null === self::row( $post->ID, $id ) || '' === self::listed( $id ) ) {
			self::delete_row( $post->ID, $id );
			self::forget( $id );

			return '';
		}

		return $id;
	}

	/**
	 * Keeps the words of a widget that a fix is about to change.
	 *
	 * @param string $widget The widget's id.
	 * @param string $field  Its setting.
	 * @param string $title  Its title, for the list.
	 * @param string $before The words as they are.
	 * @param string $after  The words as the fix leaves them.
	 * @return string Its id, or an empty string when it could not be kept.
	 */
	public static function add_widget( $widget, $field, $title, $before, $after ) {
		$id = strtolower( wp_generate_password( 20, false ) );
		self::list_one( $id, 'widget:' . $widget . ':' . $field, $title, 'fix', (string) $before, hash( 'sha256', (string) $after ) );

		return self::listed( $id );
	}

	/**
	 * Keeps a description or an alt text that LaminarFlow is about to replace.
	 *
	 * @param string $kind   "description" or "alt".
	 * @param int    $id     The post, or the image.
	 * @param string $before The text as it is.
	 * @param string $after  The text as the change leaves it.
	 * @return string Its id, or an empty string when it could not be kept.
	 */
	public static function add_text( $kind, $id, $before, $after ) {
		if ( self::full() ) {
			return '';
		}
		$kept  = strtolower( wp_generate_password( 20, false ) );
		$title = trim( wp_strip_all_tags( (string) get_the_title( $id ) ) );
		self::list_one( $kept, $kind . ':' . (int) $id, '' !== $title ? $title : '#' . (int) $id, 'service', (string) $before, hash( 'sha256', (string) $after ) );

		return self::listed( $kept );
	}

	/**
	 * Records a description or an alt text as it is stored.
	 *
	 * @param string $id    Its id.
	 * @param string $after The text.
	 * @return void
	 */
	public static function saved_text( $id, $after ) {
		self::lock();
		$list = self::stored();
		if ( isset( $list[ $id ] ) ) {
			$list[ $id ]['after'] = hash( 'sha256', (string) $after );
			self::save( $list );
		}
		self::unlock();
	}

	/**
	 * Records the fields of a post as WordPress stored them.
	 *
	 * @param string                $id      The id.
	 * @param int                   $post_id The post.
	 * @param array<string, string> $after   The fields stored.
	 * @return void
	 */
	public static function saved( $id, $post_id, array $after ) {
		$row = self::row( $post_id, $id );
		if ( null !== $row ) {
			$new          = $row;
			$new['after'] = self::hashes( $after );
			update_post_meta( $post_id, self::META, wp_slash( $new ), $row );
		}
	}

	/**
	 * Deletes one.
	 *
	 * @param string $id Its id.
	 * @return void
	 */
	public static function forget( $id ) {
		self::lock();
		$list = self::stored();
		if ( isset( $list[ $id ] ) ) {
			$parts = explode( ':', $list[ $id ]['where'], 2 );
			if ( 'post' === $parts[0] ) {
				self::delete_row( (int) $parts[1], $id );
			}
			unset( $list[ $id ] );
			self::save( $list );
		}
		self::unlock();
	}

	/**
	 * Deletes those of LaminarFlow's changes older than KEEP.
	 *
	 * @return void
	 */
	public static function expire() {
		foreach ( self::stored() as $id => $entry ) {
			if ( self::is_over( $entry ) ) {
				self::forget( $id );
			}
		}
	}

	/**
	 * Whether the time of a copy is over: KEEP for a change of LaminarFlow, none for a fix made here.
	 *
	 * @param array $entry An entry of the list, or a row.
	 * @return bool
	 */
	private static function is_over( array $entry ) {
		return 'service' === $entry['by'] && time() - (int) $entry['at'] >= self::KEEP;
	}

	/**
	 * A field of a post as the oldest copy of LaminarFlow's changes has it, or null without one.
	 *
	 * @param int    $post_id The post.
	 * @param string $field   content, title or excerpt.
	 * @return string|null
	 */
	public static function oldest( $post_id, $field ) {
		$found = null;
		$at    = PHP_INT_MAX;
		foreach ( (array) get_post_meta( (int) $post_id, self::META, false ) as $row ) {
			if ( is_array( $row ) && isset( $row['at'], $row['by'], $row['fields'][ $field ] ) && 'service' === $row['by'] && (int) $row['at'] < $at && ! self::is_over( $row ) ) {
				$found = (string) $row['fields'][ $field ];
				$at    = (int) $row['at'];
			}
		}

		return $found;
	}

	/**
	 * Whether there is any.
	 *
	 * @return bool
	 */
	public static function any() {
		return array() !== self::stored();
	}

	/**
	 * Deletes all of them.
	 *
	 * @return void
	 */
	public static function delete_all() {
		delete_option( self::OPTION );
		delete_option( self::LOCK_OPTION );
		delete_post_meta_by_key( self::META );
	}

	/**
	 * The fields kept for a post under an id, with the hashes of the fields as the change left them, or null.
	 *
	 * @param int    $post_id The post.
	 * @param string $id      The id.
	 * @return array{id: string, at: int, by: string, fields: array<string, string>, after: array<string, string>}|null
	 */
	public static function row( $post_id, $id ) {
		foreach ( (array) get_post_meta( (int) $post_id, self::META, false ) as $row ) {
			if ( is_array( $row ) && isset( $row['id'], $row['at'], $row['by'], $row['fields'], $row['after'] ) && $row['id'] === $id && is_array( $row['fields'] ) && is_array( $row['after'] ) && ! self::is_over( $row ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Whether the fields of a post are as a change left them.
	 *
	 * @param \WP_Post $post The post.
	 * @param array    $row  What row() gave.
	 * @return bool
	 */
	public static function unchanged( \WP_Post $post, array $row ) {
		foreach ( $row['after'] as $field => $hash ) {
			if ( ! isset( Content_Routes::FIELDS[ $field ] ) || ! hash_equals( (string) $hash, hash( 'sha256', (string) $post->{ Content_Routes::FIELDS[ $field ] } ) ) ) {
				return false;
			}
		}

		return array() !== $row['after'];
	}

	/**
	 * Those this user may put back now, the latest first.
	 *
	 * @return array<string, array{at: int, title: string, by: string}>
	 */
	public static function all() {
		$list = array();
		foreach ( array_reverse( self::stored(), true ) as $id => $entry ) {
			if ( ! self::is_over( $entry ) && self::may_change( $entry['where'] ) && self::ready( $id, $entry ) ) {
				$list[ $id ] = array(
					'at'    => $entry['at'],
					'title' => $entry['title'],
					'by'    => $entry['by'],
				);
			}
		}

		return $list;
	}

	/**
	 * Puts one back, when its place is still as the change left it.
	 *
	 * @param string $id Its id.
	 * @return array{ok: bool, message: string}
	 */
	public static function put_back( $id ) {
		$list = self::stored();
		if ( ! isset( $list[ $id ] ) ) {
			return self::outcome( false, __( 'This change is no longer in the list.', 'laminarflow' ) );
		}
		$entry = $list[ $id ];
		if ( ! self::may_change( $entry['where'] ) ) {
			return self::outcome( false, __( 'Sorry, you are not allowed to change this.', 'laminarflow' ) );
		}
		if ( ! self::ready( $id, $entry ) ) {
			return self::outcome( false, __( 'It changed since, so nothing was changed.', 'laminarflow' ) );
		}
		$parts = explode( ':', $entry['where'], 3 );
		if ( 'widget' === $parts[0] ) {
			$done = self::write_widget( $parts[1], $parts[2], $entry );
		} elseif ( 'post' !== $parts[0] ) {
			$done = self::write_text( $parts[0], (int) $parts[1], $entry['value'] );
		} else {
			$done = self::write_post( (int) $parts[1], $id );
		}
		if ( true !== $done ) {
			return self::outcome( false, $done );
		}
		self::forget( $id );

		return self::outcome( true, __( 'Put back as it was. Check again to see it in the list.', 'laminarflow' ) );
	}

	/**
	 * Whether a place is as the change left it.
	 *
	 * @param string $id    The id.
	 * @param array  $entry Its entry in the list.
	 * @return bool
	 */
	private static function ready( $id, array $entry ) {
		$parts = explode( ':', $entry['where'], 3 );
		if ( 'widget' === $parts[0] ) {
			$now = self::widget_now( $parts[1], $parts[2] );

			return null !== $now && hash_equals( $entry['after'], hash( 'sha256', $now ) );
		}
		if ( 'post' !== $parts[0] ) {
			$now = self::text_now( $parts[0], (int) $parts[1] );

			return null !== $now && hash_equals( $entry['after'], hash( 'sha256', $now ) );
		}
		$post = get_post( (int) $parts[1] );
		$row  = $post instanceof \WP_Post && 'trash' !== $post->post_status ? self::row( $post->ID, $id ) : null;

		return null !== $row && self::unchanged( $post, $row );
	}

	/**
	 * Writes the words of a widget back.
	 *
	 * @param string $widget The widget's id.
	 * @param string $field  Its setting.
	 * @param array  $entry  Its entry in the list.
	 * @return true|string True, or why it was not written.
	 */
	private static function write_widget( $widget, $field, array $entry ) {
		if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $entry['value'] ) !== $entry['value'] ) {
			return self::unsafe();
		}
		$written = Widgets::save_field( $widget, $field, (string) self::widget_now( $widget, $field ), $entry['value'] );

		return is_wp_error( $written ) ? $written->get_error_message() : true;
	}

	/**
	 * Writes fields of a post back, only when WordPress's filters for this user leave them as they were, but for how a
	 * tag is written.
	 *
	 * @param int    $post_id The post.
	 * @param string $id      The id of the copy.
	 * @return true|string True, or why they were not written as they were.
	 */
	private static function write_post( $post_id, $id ) {
		if ( '' !== Fixes::editor_of( $post_id ) ) {
			return __( 'Someone is editing it in WordPress right now, so nothing was changed. Try again once they are done.', 'laminarflow' );
		}
		$fields = self::row( $post_id, $id )['fields'];
		$asked  = array();
		$stores = array();
		foreach ( $fields as $field => $value ) {
			$column = Content_Routes::FIELDS[ $field ];
			// What WordPress stores of it for this user: the copy itself, or the copy with its tags written otherwise.
			$kept = wp_unslash( sanitize_post_field( $column, wp_slash( $value ), $post_id, 'db' ) );
			if ( ! is_string( $kept ) || ! Exact_Save::same_but_tags( $value, $kept ) ) {
				return self::unsafe();
			}
			$asked[ $column ]  = $value;
			$stores[ $column ] = $kept;
		}
		$before = get_post( $post_id );
		$run    = Exact_Save::run( $before, $asked );
		if ( is_string( $run ) && '' !== $run ) {
			return Exact_Save::words( $run );
		}
		$said = Fixes::outcome_of_save( $post_id, $before, $stores );
		if ( '' === $said ) {
			return true;
		}
		// The copy stays in the list, with the fields as they are now.
		$stored = array();
		foreach ( array_keys( $fields ) as $field ) {
			$stored[ $field ] = (string) get_post_field( Content_Routes::FIELDS[ $field ], $post_id, 'raw' );
		}
		self::saved( $id, $post_id, $stored );

		return $said;
	}

	/**
	 * Writes a description or an alt text back.
	 *
	 * @param string $kind  description or alt.
	 * @param int    $id    The post, or the image.
	 * @param string $value The text.
	 * @return true|string True, or why it was not written.
	 */
	private static function write_text( $kind, $id, $value ) {
		if ( 'alt' === $kind ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $value ) );
		} else {
			$written = Seo_Plugins::write( Seo_Plugins::active()['plugin'], $id, $value );
			if ( is_wp_error( $written ) ) {
				return $written->get_error_message();
			}
		}

		return self::text_now( $kind, $id ) === $value ? true : __( 'WordPress did not save this change.', 'laminarflow' );
	}

	/**
	 * A description or an alt text as it is, or null when it cannot be read.
	 *
	 * @param string $kind description or alt.
	 * @param int    $id   The post, or the image.
	 * @return string|null
	 */
	private static function text_now( $kind, $id ) {
		if ( 'alt' === $kind ) {
			return get_post( $id ) instanceof \WP_Post ? (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) : null;
		}
		$seo = Seo_Plugins::active();

		return $seo['writable'] && Seo_Plugins::user_may_edit( $seo['plugin'] ) ? (string) Seo_Plugins::read( $seo['plugin'], $id ) : null;
	}

	/**
	 * Why a text is not written back.
	 *
	 * @return string
	 */
	private static function unsafe() {
		return __( 'WordPress would change more of it as you save it, so nothing was changed. An administrator can put it back.', 'laminarflow' );
	}

	/**
	 * The words of a widget as they are, or null when it is gone.
	 *
	 * @param string $widget The widget's id.
	 * @param string $field  Its setting.
	 * @return string|null
	 */
	private static function widget_now( $widget, $field ) {
		$found = Widgets::find( $widget );

		return null !== $found && isset( $found['instance'][ $field ] ) && is_string( $found['instance'][ $field ] ) ? $found['instance'][ $field ] : null;
	}

	/**
	 * Whether this user may change a place.
	 *
	 * @param string $where The place.
	 * @return bool
	 */
	private static function may_change( $where ) {
		$parts = explode( ':', $where, 3 );

		return 'widget' === $parts[0] ? Theme_Places::may_change( 'widget', $parts[1] ) : current_user_can( 'edit_post', (int) $parts[1] );
	}

	/**
	 * An id when the list holds it, else an empty string.
	 *
	 * @param string $id The id.
	 * @return string
	 */
	private static function listed( $id ) {
		return isset( self::stored()[ $id ] ) ? $id : '';
	}

	/**
	 * Adds one to the list.
	 *
	 * @param string $id    Its id.
	 * @param string $where Its place: post:12, alt:12, description:12, or widget:text-2:text.
	 * @param string $title Its title.
	 * @param string $by    fix or service.
	 * @param string $value The text replaced, but a post's.
	 * @param string $after The hash of that text as the change leaves it.
	 * @return void
	 */
	private static function list_one( $id, $where, $title, $by, $value = '', $after = '' ) {
		self::lock();
		$list        = self::stored();
		$list[ $id ] = array(
			'at'    => time(),
			'where' => $where,
			'title' => sanitize_text_field( $title ),
			'by'    => $by,
			'value' => $value,
			'after' => $after,
		);
		self::save( $list );
		self::unlock();
		Connection::daily();
	}

	/**
	 * Takes a lock: an option no other request has set, or that is older than some seconds.
	 *
	 * @param string $option  The option.
	 * @param int    $seconds After how long a lock counts no more.
	 * @return bool Whether it was taken.
	 */
	public static function take( $option, $seconds ) {
		// Read past the option cache: another request may have set or deleted it.
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( add_option( $option, (string) time(), '', false ) ) {
			return true;
		}
		wp_cache_delete( $option, 'options' );
		if ( time() - (int) get_option( $option ) < $seconds ) {
			return false;
		}

		return update_option( $option, (string) time(), false );
	}

	/**
	 * Takes a lock, waiting 6 seconds at most for another request to release it.
	 *
	 * @param string $option  The option.
	 * @param int    $seconds After how long a lock counts no more.
	 * @return bool Whether it was taken.
	 */
	public static function wait( $option, $seconds ) {
		for ( $tries = 0; $tries < 120; $tries++ ) {
			if ( self::take( $option, $seconds ) ) {
				return true;
			}
			usleep( 50000 );
		}

		return false;
	}

	/**
	 * Keeps other requests from the list, and reads it past the option cache from then on.
	 *
	 * @return void
	 */
	private static function lock() {
		self::wait( self::LOCK_OPTION, 5 );
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Lets other requests change the list.
	 *
	 * @return void
	 */
	private static function unlock() {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Deletes the row of a post.
	 *
	 * @param int    $post_id The post.
	 * @param string $id      The id.
	 * @return void
	 */
	private static function delete_row( $post_id, $id ) {
		foreach ( (array) get_post_meta( $post_id, self::META, false ) as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && $row['id'] === $id ) {
				delete_post_meta( $post_id, self::META, wp_slash( $row ) );
			}
		}
	}

	/**
	 * The hashes of some fields.
	 *
	 * @param array<string, string> $fields The fields.
	 * @return array<string, string>
	 */
	private static function hashes( array $fields ) {
		$hashes = array();
		foreach ( $fields as $field => $value ) {
			$hashes[ $field ] = hash( 'sha256', (string) $value );
		}

		return $hashes;
	}

	/**
	 * The list, each entry of its type, the oldest first.
	 *
	 * @return array
	 */
	private static function stored() {
		$list  = get_option( self::OPTION );
		$valid = array();
		foreach ( is_array( $list ) ? $list : array() as $id => $entry ) {
			if ( is_array( $entry ) && isset( $entry['at'], $entry['where'], $entry['title'], $entry['by'], $entry['value'], $entry['after'] ) && is_string( $entry['where'] ) && 1 === preg_match( '/^(?:(?:post|alt|description):\d+|widget:[^:]+:[^:]+)$/', $entry['where'] ) ) {
				$valid[ (string) $id ] = array(
					'at'    => (int) $entry['at'],
					'where' => $entry['where'],
					'title' => (string) $entry['title'],
					'by'    => (string) $entry['by'],
					'value' => (string) $entry['value'],
					'after' => (string) $entry['after'],
				);
			}
		}

		return $valid;
	}

	/**
	 * Saves the list, or deletes it when it is empty.
	 *
	 * @param array $entries The list.
	 * @return void
	 */
	private static function save( array $entries ) {
		if ( $entries ) {
			update_option( self::OPTION, $entries, false );
		} else {
			delete_option( self::OPTION );
		}
	}

	/**
	 * What became of a click.
	 *
	 * @param bool   $ok      Whether it was done.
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
