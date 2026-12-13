<?php
/**
 * The quick check of the site.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the published posts, pages and products in batches, then the site's settings, the theme's places and the home
 * page, and keeps every finding in an option, worst first. Links are judged from WordPress's own records, without a
 * request (Link_Resolver). The requests are to the site's own pages: the home page, and one page per kind of template.
 */
final class Checkup {

	/**
	 * The option that keeps the last result.
	 */
	const RESULT_OPTION = 'laminarflow_checkup';

	/**
	 * The option that keeps a check under way.
	 */
	const RUN_OPTION = 'laminarflow_checkup_run';

	/**
	 * The option that keeps two requests from working on a batch at the same time.
	 */
	const LOCK_OPTION = 'laminarflow_checkup_lock';

	/**
	 * The posts read per query.
	 */
	const BATCH = 20;

	/**
	 * The bytes of a run or of a result, written as JSON, above which it is kept in parts (keep()): an option each, so
	 * that no write to the database is larger than one part.
	 */
	const WHOLE_BYTES = 150000;

	/**
	 * The bytes of a part.
	 */
	const PART_BYTES = 150000;

	/**
	 * The seconds the read of a page of the site is given, its redirects included.
	 */
	const FOOTER_TIMEOUT = 10;

	/**
	 * The most redirects of a page followed.
	 */
	const FOOTER_HOPS = 3;

	/**
	 * The severity of an important finding.
	 */
	const HIGH = 3;

	/**
	 * The severity of a finding worth fixing.
	 */
	const MEDIUM = 2;

	/**
	 * The severity of a small detail.
	 */
	const LOW = 1;

	/**
	 * The kinds of finding, in the order the passed checks are listed.
	 */
	const KINDS = array( 'search_engines_off', 'no_https', 'broken_links', 'images_without_alt', 'missing_description', 'missing_heading', 'copyright' );

	/**
	 * An address of the site with the scheme of the "home" option: home_url() alone takes https from a request over
	 * https.
	 *
	 * @param string $path A path, such as "/".
	 * @return string
	 */
	public static function site_address( $path = '' ) {
		$stored = strtolower( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_SCHEME ) );

		return get_home_url( null, $path, in_array( $stored, array( 'http', 'https' ), true ) ? $stored : null );
	}

	/**
	 * A post the check reads (a published post, page or product), or null.
	 *
	 * @param int $post_id The post.
	 * @return \WP_Post|null
	 */
	public static function listed_post( $post_id ) {
		$post = get_post( (int) $post_id );

		return $post instanceof \WP_Post && in_array( $post->post_type, self::content_types(), true ) && 'publish' === $post->post_status ? $post : null;
	}

	/**
	 * The last result, or null before the first check.
	 *
	 * @return array|null
	 */
	public static function result() {
		$result = self::kept( self::RESULT_OPTION );

		return is_array( $result ) && isset( $result['findings'] ) && is_array( $result['findings'] ) ? $result : null;
	}

	/**
	 * The check under way, or null: how many posts it read and how many there are. Its lists are read by step() only (a
	 * large run is kept in parts, and this is what its own option holds then).
	 *
	 * @return array|null
	 */
	public static function run() {
		$run = get_option( self::RUN_OPTION );

		return is_array( $run ) && isset( $run['total'], $run['checked'] ) ? $run : null;
	}

	// ------------------------------------------------------------------------------------------------- kept in parts

	/**
	 * Keeps a run or a result: whole in its option while its JSON is WHOLE_BYTES at most, as before; above that, cut in
	 * parts of PART_BYTES, an option each, the option itself holding only how many there are (and $head). On a large
	 * site a single option reached megabytes, and a database refuses a write larger than its limit (MySQL's
	 * max_allowed_packet) without a word. The parts go to the other of two sets, and the option names the new set last:
	 * what was kept stays whole until then.
	 *
	 * @param string $option The option.
	 * @param array  $value  The run or the result.
	 * @param array  $head   What the option holds beside the parts' count, for a reader that needs no part.
	 * @return bool Whether it is stored.
	 */
	private static function keep( $option, array $value, array $head = array() ) {
		$json = wp_json_encode( $value );
		// The set in use as the database names it now, whatever this request read before.
		wp_cache_delete( $option, 'options' );
		$now = get_option( $option );
		$set = is_array( $now ) && isset( $now['in_parts'], $now['set'] ) ? (string) $now['set'] : '';
		// Whole, as before, also for what cannot be written as JSON.
		if ( ! is_string( $json ) || strlen( $json ) <= self::WHOLE_BYTES ) {
			if ( ! self::write( $option, $value ) ) {
				return false;
			}
			if ( '' !== $set ) {
				self::drop( $option, 'a', 0 );
				self::drop( $option, 'b', 0 );
			}

			return true;
		}
		$next  = 'a' === $set ? 'b' : 'a';
		$parts = str_split( $json, self::PART_BYTES );
		foreach ( $parts as $index => $part ) {
			if ( ! self::write( self::part( $option, $next, $index ), array( 'json' => $part ) ) ) {
				return false;
			}
		}
		$head = array_merge(
			$head,
			array(
				'in_parts' => count( $parts ),
				'set'      => $next,
				'bytes'    => strlen( $json ),
			)
		);
		if ( ! self::write( $option, $head ) ) {
			return false;
		}
		// What a longer save of this set left, then the set before.
		self::drop( $option, $next, count( $parts ) );
		self::drop( $option, 'a' === $next ? 'b' : 'a', 0 );

		return true;
	}

	/**
	 * A run or a result as keep() stored it: whole in its option, or put together from its parts. Null when there is
	 * none, or when its parts cannot be read.
	 *
	 * @param string $option The option.
	 * @param bool   $fresh  Whether to read past what this request read before: another request may have saved since.
	 * @return array|null
	 */
	private static function kept( $option, $fresh = false ) {
		// Twice at most: a save between the read of the option and the read of its parts replaces them.
		for ( $tries = 0; $tries < 2; $tries++ ) {
			$past = $fresh || $tries > 0;
			if ( $past ) {
				wp_cache_delete( $option, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
			$head = get_option( $option );
			if ( ! is_array( $head ) ) {
				return null;
			}
			if ( ! isset( $head['in_parts'], $head['set'], $head['bytes'] ) ) {
				return $head;
			}
			$json = '';
			for ( $index = 0; $index < (int) $head['in_parts']; $index++ ) {
				$name = self::part( $option, (string) $head['set'], $index );
				if ( $past ) {
					wp_cache_delete( $name, 'options' );
				}
				$part = get_option( $name );
				if ( ! is_array( $part ) || ! isset( $part['json'] ) || ! is_string( $part['json'] ) ) {
					$json = null;
					break;
				}
				$json .= $part['json'];
			}
			$value = is_string( $json ) && strlen( $json ) === (int) $head['bytes'] ? json_decode( $json, true ) : null;
			if ( is_array( $value ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Deletes a run or a result with its parts.
	 *
	 * @param string $option The option.
	 * @return void
	 */
	public static function forget( $option ) {
		delete_option( $option );
		self::drop( $option, 'a', 0 );
		self::drop( $option, 'b', 0 );
	}

	/**
	 * The option of a part.
	 *
	 * @param string $option The option of the run or of the result.
	 * @param string $set    The set, "a" or "b".
	 * @param int    $index  The part, from 0.
	 * @return string
	 */
	private static function part( $option, $set, $index ) {
		return $option . '_' . ( 'b' === $set ? 'b' : 'a' ) . (int) $index;
	}

	/**
	 * Deletes the parts of a set from one on, as many as there are in a row, the last one first: what a request that
	 * ends halfway leaves is still a row from the first part, which the next call finds.
	 *
	 * @param string $option The option of the run or of the result.
	 * @param string $set    The set.
	 * @param int    $from   The first part to delete.
	 * @return void
	 */
	private static function drop( $option, $set, $from ) {
		wp_cache_delete( 'notoptions', 'options' );
		$end = (int) $from;
		while ( false !== get_option( self::part( $option, $set, $end ) ) ) {
			++$end;
		}
		for ( $index = $end - 1; $index >= (int) $from; $index-- ) {
			delete_option( self::part( $option, $set, $index ) );
		}
	}

	/**
	 * Stores an option and tells whether the database holds it. update_option() answers false for a write the
	 * database refused and for a value that is the stored one already: the option is read again to tell them apart.
	 *
	 * @param string $option The option.
	 * @param array  $value  Its value.
	 * @return bool
	 */
	private static function write( $option, array $value ) {
		if ( update_option( $option, $value, false ) ) {
			return true;
		}
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return get_option( $option ) === $value;
	}

	/**
	 * Stores the run where it stands.
	 *
	 * @param array $run The run.
	 * @return bool Whether it is stored.
	 */
	private static function keep_run( array $run ) {
		return self::keep(
			self::RUN_OPTION,
			$run,
			array(
				'total'   => (int) $run['total'],
				'checked' => (int) $run['checked'],
			)
		);
	}

	/**
	 * What the page says when the run or its result could not be stored.
	 *
	 * @param bool $script Whether the page's script shows it (the page reloaded continues the check by itself).
	 * @return string
	 */
	public static function unsaved_words( $script ) {
		$said = __( 'The check-up stopped: WordPress could not save its progress in the database. Nothing on your site was changed.', 'laminarflow' );

		return $said . ' ' . ( $script ? __( 'Reload the page to try again.', 'laminarflow' ) : __( 'Use the button of the quick check to try again.', 'laminarflow' ) );
	}

	/**
	 * Starts a check, in place of one under way.
	 *
	 * @return array|null The run, or null when it could not be stored.
	 */
	public static function start() {
		$counts = 0;
		foreach ( self::content_types() as $type ) {
			$counted = wp_count_posts( $type );
			$counts += isset( $counted->publish ) ? (int) $counted->publish : 0;
		}

		$seo      = Seo_Plugins::active();
		$readable = $seo['writable'] || ( 'aioseo' === $seo['plugin'] && method_exists( 'AIOSEO\Plugin\Common\Models\Post', 'getPost' ) );
		$run      = array(
			'started'     => time(),
			'total'       => $counts,
			'checked'     => 0,
			// The last ID read, and how many published posts were at or under it (next_posts()).
			'after'       => 0,
			'at'          => 0,
			'items_done'  => false,
			'seo'         => array(
				'plugin'   => $seo['plugin'],
				'writable' => $seo['writable'],
				'readable' => $readable,
				'reason'   => $seo['reason'],
				'other'    => null === $seo['plugin'] ? Seo_Plugins::other() : '',
			),
			'alt_filled'  => Seo_Plugins::fills_alt(),
			'description' => array(
				'count' => 0,
				'items' => array(),
			),
			'headings'    => array(
				'count' => 0,
				'items' => array(),
			),
			'templates'   => array(),
			'images'      => array(),
			'missing'     => array(),
			'srcs'        => array(),
			'links'       => array(),
			'broken'      => array(),
			// The posts made with a page builder, listed apart from the findings.
			'builder'     => array(
				'count' => 0,
				'items' => array(),
			),
		);
		// Parts a save that ended halfway left are not this run's.
		self::drop( self::RUN_OPTION, 'a', 0 );
		self::drop( self::RUN_OPTION, 'b', 0 );

		return self::keep_run( $run ) ? $run : null;
	}

	/**
	 * Works on the check under way for about $seconds, then saves where it stands: batch after batch, one batch at
	 * least unless a page of the site is to be opened. Such a page (the one opened per kind of template, the home
	 * page) is opened only while the step's time is not over, except for the first post of a request, and the run is
	 * saved before and after each: a request that takes too long for the server loses one page at most, and the next
	 * step does not open that page again. The home page and the site's settings are read once every post is, in a step
	 * of their own when the time is over.
	 *
	 * @param float $seconds How long to work.
	 * @param bool  $must    Whether one post at least is read whatever the time: the first step of a request.
	 * @return array{done: bool, checked: int, total: int, failed?: bool} "failed": the run could not be stored.
	 */
	public static function step( $seconds = 4.0, $must = true ) {
		$run = self::run();
		if ( ! $run ) {
			return array(
				'done'    => true,
				'checked' => 0,
				'total'   => 0,
			);
		}
		if ( ! self::lock() ) {
			return self::progress( $run, false );
		}
		// The run as the request that held the lock before left it.
		$run = self::kept( self::RUN_OPTION, true );
		if ( ! is_array( $run ) || ! isset( $run['total'], $run['checked'] ) ) {
			// Ended by another request meanwhile. Or kept in parts that can no longer be read: that run is dropped.
			$lost = false !== get_option( self::RUN_OPTION );
			if ( $lost ) {
				self::forget( self::RUN_OPTION );
			}
			self::unlock();
			$none = array(
				'done'    => true,
				'checked' => 0,
				'total'   => 0,
			);

			return $lost ? self::unsaved( $none ) : $none;
		}
		// A run of a version that read the posts page after page, without the last ID read, starts again.
		if ( ! isset( $run['after'], $run['at'] ) ) {
			$run = self::start();
			if ( ! $run ) {
				self::unlock();

				return self::unsaved(
					array(
						'checked' => 0,
						'total'   => 0,
					)
				);
			}
		}
		// A request ended while it waited for a page of the site (open_page() notes it first): as for a page that does
		// not answer, no other is opened.
		if ( isset( $run['opening'] ) ) {
			unset( $run['opening'] );
			$run['headings_unread'] = true;
		}

		$until = microtime( true ) + $seconds;
		$read  = 0;
		$stop  = false;
		while ( ! $run['items_done'] && ! $stop ) {
			list( $posts, $more ) = self::next_posts( $run );
			if ( ! $posts && $more ) {
				// The list of posts keeps changing: the next step asks again.
				break;
			}
			foreach ( $posts as $post ) {
				$kind = self::kind_to_open( $post, $run );
				if ( '' !== $kind ) {
					// No page is opened once the step's time is over: the next step opens it.
					if ( microtime( true ) >= $until && ( $read > 0 || ! $must ) ) {
						$stop = true;
						break;
					}
					if ( ! self::open_page( $post, $kind, $run ) ) {
						self::unlock();

						return self::unsaved( $run );
					}
				}
				self::check_post( $post, $run );
				++$run['checked'];
				++$run['at'];
				$run['after'] = (int) $post->ID;
				++$read;
			}
			if ( $stop ) {
				break;
			}
			if ( ! $more ) {
				$run['items_done'] = true;
			}
			if ( microtime( true ) >= $until ) {
				break;
			}
		}

		// The home page is one more page to open: in this step while its time is not over, else in the next one.
		if ( $run['items_done'] && ( 0 === $read || microtime( true ) < $until ) ) {
			$result = self::finish( $run );
			self::unlock();

			return null === $result ? self::unsaved( $run ) : self::progress( $run, true );
		}

		$saved = self::keep_run( $run );
		self::unlock();

		return $saved ? self::progress( $run, false ) : self::unsaved( $run );
	}

	/**
	 * Works on the check under way, batch after batch, until it ends, the time is over or the run cannot be stored.
	 *
	 * @param float $seconds How long to work at most.
	 * @return array{done: bool, checked?: int, total?: int, failed?: bool}
	 */
	public static function run_for( $seconds ) {
		$until    = microtime( true ) + $seconds;
		$progress = array( 'done' => false );
		$first    = true;
		while ( ! $progress['done'] && empty( $progress['failed'] ) && microtime( true ) < $until ) {
			$progress = self::step( min( 4.0, max( 0.5, $until - microtime( true ) ) ), $first );
			$first    = false;
		}

		return $progress;
	}

	/**
	 * The next published posts, pages and products above the last ID read, BATCH at most, by ID, and whether there may
	 * be more after them. They are asked by their position, as WordPress pages a list, and the answer is checked
	 * against the last ID read: the post before them must be one already read. A post published or taken off the site
	 * during the check moves the positions: the place is looked for again, so that no post is skipped or read twice.
	 *
	 * @param array $run The run: "after", the last ID read, and "at", how many posts were at or under it (set here).
	 * @return array{0: \WP_Post[], 1: bool}
	 */
	private static function next_posts( array &$run ) {
		$after = (int) $run['after'];
		for ( $tries = 0; $tries < 200; $tries++ ) {
			$from  = max( 0, (int) $run['at'] - 1 );
			$posts = get_posts(
				array(
					'post_type'      => self::content_types(),
					'post_status'    => 'publish',
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'posts_per_page' => self::BATCH + 1,
					'offset'         => $from,
					'no_found_rows'  => true,
				)
			);
			$next  = array();
			foreach ( $posts as $post ) {
				if ( (int) $post->ID > $after ) {
					$next[] = $post;
				}
			}
			if ( $from > 0 && count( $next ) === count( $posts ) ) {
				// The post before them is not one already read: posts under the last ID left the list. Further back.
				$run['at'] = max( 0, $from - self::BATCH + 1 );
				continue;
			}
			if ( ! $next && count( $posts ) > self::BATCH ) {
				// All of them were read already: posts under the last ID joined the list. Further on.
				$run['at'] = $from + count( $posts );
				continue;
			}
			$run['at'] = $from + count( $posts ) - count( $next );

			return array( array_slice( $next, 0, self::BATCH ), count( $posts ) > self::BATCH );
		}

		return array( array(), true );
	}

	/**
	 * What step() answers when the run or its result could not be stored.
	 *
	 * @param array $run The run.
	 * @return array{done: bool, checked: int, total: int, failed: bool}
	 */
	private static function unsaved( array $run ) {
		return array_merge( self::progress( $run, false ), array( 'failed' => true ) );
	}

	/**
	 * Where a check stands.
	 *
	 * @param array $run  The run.
	 * @param bool  $done Whether it finished.
	 * @return array{done: bool, checked: int, total: int}
	 */
	private static function progress( array $run, $done ) {
		return array(
			'done'    => $done,
			'checked' => (int) $run['checked'],
			'total'   => max( (int) $run['total'], (int) $run['checked'] ),
		);
	}

	/**
	 * Takes the lock of a batch, or tells that another request holds it. A lock of a minute or more is taken over.
	 *
	 * @return bool
	 */
	private static function lock() {
		return Kept::take( self::LOCK_OPTION, MINUTE_IN_SECONDS );
	}

	/**
	 * Releases the lock of a batch.
	 *
	 * @return void
	 */
	private static function unlock() {
		delete_option( self::LOCK_OPTION );
	}

	// ------------------------------------------------------------------------------------------------- one post

	/**
	 * Reads one published post, page or product.
	 *
	 * @param \WP_Post $post The post.
	 * @param array    $run  The run, added to.
	 * @return void
	 */
	private static function check_post( \WP_Post $post, array &$run ) {
		if ( self::is_shop_page( $post ) ) {
			return;
		}
		if ( 'product' === $post->post_type ) {
			self::check_product( $post, $run );
			return;
		}
		// A post made with a page builder is listed apart, in no finding.
		$builder = Fixes::builder_of( $post->ID );
		if ( '' !== $builder ) {
			if ( ! isset( $run['builder'] ) ) {
				$run['builder'] = array(
					'count' => 0,
					'items' => array(),
				);
			}
			self::add( $run['builder'], self::item_of( $post, array( 'builder' => $builder ) ) );
			return;
		}

		self::check_description( $post, $run );

		$content = (string) $post->post_content;
		self::check_images( $post, $content, $run );
		self::check_links( $post, $content, $run );
		self::check_heading( $post, $content, $run );
	}

	/**
	 * Notes a post or page without a main heading (H1): its content has none and the theme shows none on the first such
	 * post of its template, which step() opened as a visitor opens it (open_page()). No other post is opened once one
	 * did not answer.
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $content Its content.
	 * @param array    $run     The run, added to.
	 * @return void
	 */
	private static function check_heading( \WP_Post $post, $content, array &$run ) {
		$kind = self::heading_kind( $post );
		if ( '' !== $kind && isset( $run['templates'][ $kind ] ) && 'no' === $run['templates'][ $kind ] ) {
			self::add( $run['headings'], self::item_of( $post, array( 'h2' => Fixes::heading_in( $content ) !== $content ) ) );
		}
	}

	/**
	 * The kind of template of a post whose main heading (H1) only its page can show: its type, its template and
	 * whether it is the front page. An empty string for a post whose content has a main heading, or that asks for a
	 * password.
	 *
	 * @param \WP_Post $post The post.
	 * @return string
	 */
	private static function heading_kind( \WP_Post $post ) {
		if ( false !== stripos( (string) $post->post_content, '<h1' ) || '' !== $post->post_password ) {
			return '';
		}

		return $post->post_type . '|' . (string) get_page_template_slug( $post ) . '|' . ( (int) get_option( 'page_on_front' ) === $post->ID && 'page' === get_option( 'show_on_front' ) ? 'front' : '' );
	}

	/**
	 * The kind of template for which the page of this post is to be opened, or an empty string: check_post() looks at
	 * its main heading (not a product, a shop page or a post of a page builder), no post of its kind was opened in this
	 * run, and no page failed to answer.
	 *
	 * @param \WP_Post $post The post.
	 * @param array    $run  The run.
	 * @return string
	 */
	private static function kind_to_open( \WP_Post $post, array $run ) {
		if ( ! empty( $run['headings_unread'] ) || 'product' === $post->post_type ) {
			return '';
		}
		$kind = self::heading_kind( $post );
		if ( '' === $kind || isset( $run['templates'][ $kind ] ) ) {
			return '';
		}

		return self::is_shop_page( $post ) || '' !== Fixes::builder_of( $post->ID ) ? '' : $kind;
	}

	/**
	 * Opens the page of a post, the first of its kind of template, and notes whether it shows a main heading. The run
	 * is stored before, with a note of the page about to be opened, and after: when the request ends while it waits
	 * for the page, the next step finds the note (step()).
	 *
	 * @param \WP_Post $post The post.
	 * @param string   $kind Its kind of template.
	 * @param array    $run  The run, added to.
	 * @return bool Whether the run is stored.
	 */
	private static function open_page( \WP_Post $post, $kind, array &$run ) {
		$run['opening'] = $kind;
		if ( ! self::keep_run( $run ) ) {
			return false;
		}
		$shown = self::shows_heading( $post );
		unset( $run['opening'] );
		if ( null === $shown ) {
			$run['headings_unread'] = true;
		} else {
			$run['templates'][ $kind ] = $shown ? 'yes' : 'no';
		}

		return self::keep_run( $run );
	}

	/**
	 * Whether a post shows a main heading (H1) to a visitor, or null when it did not answer.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool|null
	 */
	public static function shows_heading( \WP_Post $post ) {
		$url  = (string) get_permalink( $post );
		$read = '' !== $url && Link_Resolver::is_own( $url ) ? self::read_page( $url, 'LaminarFlow quick check' ) : array( 'body' => null );

		return null === $read['body'] ? null : 1 === preg_match( '/<h1[\s>]/i', $read['body'] );
	}

	/**
	 * The post types the check reads: posts, pages, and products when that type exists.
	 *
	 * @return string[]
	 */
	public static function content_types() {
		return post_type_exists( 'product' ) ? array( 'post', 'page', 'product' ) : array( 'post', 'page' );
	}

	/**
	 * The blocks and shortcodes of WooCommerce's cart, checkout, account and order tracking pages.
	 */
	const SHOP_PAGE_MARKERS = '/<!--\s*wp:woocommerce\/(?:cart|checkout|classic-shortcode)[\s\/]|\[woocommerce_(?:cart|checkout|my_account|order_tracking)\b/';

	/**
	 * Whether a page is one of WooCommerce's own (shop, cart, checkout, account), by WooCommerce's options or by
	 * SHOP_PAGE_MARKERS.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	public static function is_shop_page( \WP_Post $post ) {
		if ( 'page' !== $post->post_type ) {
			return false;
		}
		foreach ( array( 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id' ) as $option ) {
			if ( (int) get_option( $option, 0 ) === (int) $post->ID ) {
				return true;
			}
		}

		return 1 === preg_match( self::SHOP_PAGE_MARKERS, (string) $post->post_content );
	}

	/**
	 * Reads a product: the photos of its content, its featured image and its gallery, its links, and its description
	 * for search engines.
	 *
	 * @param \WP_Post $post The product.
	 * @param array    $run  The run, added to.
	 * @return void
	 */
	private static function check_product( \WP_Post $post, array &$run ) {
		$content = (string) $post->post_content;
		self::check_images( $post, $content, $run );
		foreach ( self::gallery( $post->ID ) as $attachment ) {
			$key                   = 'a' . $attachment;
			$run['images'][ $key ] = 1;
			if ( wp_attachment_is_image( $attachment ) && '' === trim( (string) get_post_meta( $attachment, '_wp_attachment_image_alt', true ) ) ) {
				self::add_missing_image( $run, $key, $attachment, (string) wp_get_attachment_url( $attachment ), $post->ID, true );
			}
		}
		self::check_links( $post, $content, $run );
		self::check_description( $post, $run );
	}

	/**
	 * The photos of a product's gallery.
	 *
	 * @param int $post_id The product.
	 * @return int[]
	 */
	public static function gallery( $post_id ) {
		return array_filter( array_map( 'absint', explode( ',', (string) get_post_meta( (int) $post_id, '_product_image_gallery', true ) ) ) );
	}

	/**
	 * Notes a post without a description in the SEO plugin, or any post when that plugin cannot be read.
	 *
	 * @param \WP_Post $post The post.
	 * @param array    $run  The run, added to.
	 * @return void
	 */
	private static function check_description( \WP_Post $post, array &$run ) {
		if ( ! $run['seo']['readable'] || '' === trim( Seo_Plugins::read( $run['seo']['plugin'], $post->ID ) ) ) {
			self::add( $run['description'], self::item_of( $post ) );
		}
	}

	/**
	 * Notes the photos of a post's content and its featured image, and those without alt text, each photo once on the
	 * whole site. Pictures without content are left out (is_decoration()).
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $content Its content.
	 * @param array    $run     The run, added to.
	 * @return void
	 */
	private static function check_images( \WP_Post $post, $content, array &$run ) {
		if ( false !== stripos( $content, '<img' ) ) {
			$tags = new \WP_HTML_Tag_Processor( $content );
			while ( $tags->next_tag( 'img' ) ) {
				if ( self::is_decoration( $tags ) ) {
					continue;
				}
				$src = self::image_src( $tags );
				if ( '' === $src ) {
					continue;
				}
				$alt = $tags->get_attribute( 'alt' );

				list( $key, $attachment ) = self::image_key( $tags, $src, $run );
				$run['images'][ $key ]    = 1;
				if ( ( ! is_string( $alt ) || '' === trim( $alt ) ) && ! self::library_alt_shown( $post->ID, $attachment ) ) {
					self::add_missing_image( $run, $key, $attachment, $src, $post->ID, false );
				}
			}
		}

		$thumbnail = (int) get_post_thumbnail_id( $post );
		if ( $thumbnail > 0 ) {
			$key                   = 'a' . $thumbnail;
			$run['images'][ $key ] = 1;
			if ( '' === trim( (string) get_post_meta( $thumbnail, '_wp_attachment_image_alt', true ) ) ) {
				self::add_missing_image( $run, $key, $thumbnail, (string) wp_get_attachment_url( $thumbnail ), $post->ID, true );
			}
		}
	}

	/**
	 * Whether a photo of a post that a page builder keeps (Fixes::is_builder()) has an alt text in the media library,
	 * the one such a builder shows.
	 *
	 * @param int $post_id    The post.
	 * @param int $attachment The photo's attachment, or 0.
	 * @return bool
	 */
	public static function library_alt_shown( $post_id, $attachment ) {
		return $attachment > 0 && Fixes::is_builder( (int) $post_id )
			&& '' !== trim( (string) get_post_meta( (int) $attachment, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * Whether Polylang or WPML gives the site its languages.
	 *
	 * @return bool
	 */
	public static function has_languages() {
		return function_exists( 'pll_get_post_language' ) || defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * The language Polylang, else WPML, gives a post, or an empty string.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	public static function language_of_post( $post_id ) {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$lang = pll_get_post_language( (int) $post_id, 'slug' );

			return is_string( $lang ) ? $lang : '';
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook.
		$wpml = apply_filters( 'wpml_post_language_details', null, (int) $post_id );

		return is_array( $wpml ) && ! empty( $wpml['language_code'] ) ? (string) $wpml['language_code'] : '';
	}

	/**
	 * The photos without alt text, with one item per language for a photo shown by posts in several languages. Each
	 * such item lists the posts of its language only.
	 *
	 * @param array $items The photos (key, attachment, src, posts, featured).
	 * @return array
	 */
	private static function by_language( array $items ) {
		$out = array();
		foreach ( $items as $item ) {
			$langs = array();
			foreach ( array( 'posts', 'featured' ) as $list ) {
				foreach ( (array) $item[ $list ] as $post_id ) {
					$langs[ self::language_of_post( (int) $post_id ) ][ $list ][] = (int) $post_id;
				}
			}
			if ( count( $langs ) < 2 ) {
				$out[] = $item;
				continue;
			}
			foreach ( $langs as $lang => $lists ) {
				$out[] = array_merge(
					$item,
					array(
						'key'      => $item['key'] . '@' . ( '' !== $lang ? $lang : '-' ),
						'lang'     => (string) $lang,
						'posts'    => isset( $lists['posts'] ) ? $lists['posts'] : array(),
						'featured' => isset( $lists['featured'] ) ? $lists['featured'] : array(),
					)
				);
			}
		}

		return $out;
	}

	/**
	 * Notes a photo without alt text and the post that shows it.
	 *
	 * @param array  $run        The run, added to.
	 * @param string $key        The photo's key.
	 * @param int    $attachment Its attachment, or 0.
	 * @param string $src        Its address.
	 * @param int    $post_id    The post that shows it.
	 * @param bool   $featured   Whether it is that post's featured image.
	 * @return void
	 */
	private static function add_missing_image( array &$run, $key, $attachment, $src, $post_id, $featured ) {
		if ( ! isset( $run['missing'][ $key ] ) ) {
			$run['missing'][ $key ] = array(
				'key'        => $key,
				'attachment' => (int) $attachment,
				'src'        => esc_url_raw( $src ),
				'posts'      => array(),
				'featured'   => array(),
			);
		}
		if ( is_array( $run['missing'][ $key ] ) ) {
			$list = $featured ? 'featured' : 'posts';
			if ( ! in_array( (int) $post_id, $run['missing'][ $key ][ $list ], true ) ) {
				$run['missing'][ $key ][ $list ][] = (int) $post_id;
			}
		}
	}

	/**
	 * Whether a picture is an emoji, is marked as decoration, or is less than 48 pixels wide or high.
	 *
	 * @param \WP_HTML_Tag_Processor $tags At an img tag.
	 * @return bool
	 */
	public static function is_decoration( \WP_HTML_Tag_Processor $tags ) {
		$class = strtolower( (string) $tags->get_attribute( 'class' ) );
		if ( false !== strpos( $class, 'emoji' ) || false !== strpos( $class, 'wp-smiley' ) ) {
			return true;
		}
		if ( in_array( strtolower( (string) $tags->get_attribute( 'role' ) ), array( 'presentation', 'none' ), true )
			|| 'true' === strtolower( (string) $tags->get_attribute( 'aria-hidden' ) ) ) {
			return true;
		}
		$width  = (int) $tags->get_attribute( 'width' );
		$height = (int) $tags->get_attribute( 'height' );

		return ( $width > 0 && $width < 48 ) || ( $height > 0 && $height < 48 );
	}

	/**
	 * The address of a picture, from its lazy loading attributes when its src is empty or holds data, or an empty
	 * string.
	 *
	 * @param \WP_HTML_Tag_Processor $tags At an img tag.
	 * @return string
	 */
	public static function image_src( \WP_HTML_Tag_Processor $tags ) {
		$src = $tags->get_attribute( 'src' );
		$src = is_string( $src ) ? trim( $src ) : '';
		foreach ( array( 'data-src', 'data-lazy-src', 'data-original' ) as $lazy ) {
			$later = $tags->get_attribute( $lazy );
			if ( ( '' === $src || 0 === strpos( $src, 'data:' ) ) && is_string( $later ) && '' !== trim( $later ) ) {
				$src = trim( $later );
			}
		}

		return 0 === strpos( $src, 'data:' ) ? '' : $src;
	}

	/**
	 * The key of a picture (its attachment's when the media library has it, otherwise its address's) and its attachment
	 * ID, or 0.
	 *
	 * @param \WP_HTML_Tag_Processor $tags At an img tag.
	 * @param string                 $src  Its address.
	 * @param array                  $run  The run (its cache of addresses).
	 * @return array{0: string, 1: int}
	 */
	public static function image_key( \WP_HTML_Tag_Processor $tags, $src, array &$run ) {
		if ( preg_match( '/\bwp-image-(\d+)\b/', (string) $tags->get_attribute( 'class' ), $match ) ) {
			return array( 'a' . (int) $match[1], (int) $match[1] );
		}
		$hash = md5( $src );
		if ( ! isset( $run['srcs'][ $hash ] ) ) {
			$run['srcs'][ $hash ] = Link_Resolver::is_own( $src ) ? Link_Resolver::attachment_id( Link_Resolver::absolute( $src ) ) : 0;
		}
		$attachment = (int) $run['srcs'][ $hash ];

		return $attachment > 0 ? array( 'a' . $attachment, $attachment ) : array( 'u' . $hash, 0 );
	}

	/**
	 * Notes the links of a post's content that lead nowhere, block by block.
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $content Its content.
	 * @param array    $run     The run, added to.
	 * @return void
	 */
	private static function check_links( \WP_Post $post, $content, array &$run ) {
		if ( false === stripos( $content, '<a' ) ) {
			return;
		}
		foreach ( Fixes::pieces( $content ) as $piece ) {
			if ( null !== $piece['block'] && false !== stripos( $piece['html'], '<a' ) ) {
				self::check_links_in( $post, $piece['html'], in_array( $piece['block'], Fixes::EDITABLE_BLOCKS, true ), $run );
			}
		}
	}

	/**
	 * Notes the links that lead nowhere in a piece of a post's content.
	 *
	 * @param \WP_Post $post     The post.
	 * @param string   $html     The piece's HTML.
	 * @param bool     $editable Whether its block lets a fix remove a link (Fixes::EDITABLE_BLOCKS).
	 * @param array    $run      The run, added to.
	 * @return void
	 */
	private static function check_links_in( \WP_Post $post, $html, $editable, array &$run ) {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'a' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			$own = Link_Resolver::is_own( $href );
			if ( ! $own && ! Link_Resolver::unreachable( $href ) ) {
				continue;
			}
			$absolute = Link_Resolver::absolute( $href );
			$hash     = md5( $absolute );
			if ( ! isset( $run['links'][ $hash ] ) ) {
				$run['links'][ $hash ] = $own ? Link_Resolver::resolve( $href ) : Link_Resolver::UNREACHABLE;
			}
			$reason = $run['links'][ $hash ];
			if ( Link_Resolver::OK === $reason ) {
				continue;
			}

			if ( ! isset( $run['broken'][ $hash ] ) ) {
				$run['broken'][ $hash ] = array(
					'key'     => $hash,
					'url'     => esc_url_raw( $absolute ),
					'reason'  => $reason,
					'written' => array(),
					'posts'   => array(),
					'button'  => false,
					'plain'   => false,
				);
			}
			if ( is_array( $run['broken'][ $hash ] ) ) {
				$item = &$run['broken'][ $hash ];
				if ( ! in_array( $href, $item['written'], true ) ) {
					$item['written'][] = $href;
				}
				if ( ! in_array( (int) $post->ID, $item['posts'], true ) ) {
					$item['posts'][] = (int) $post->ID;
				}
				// "button": a link that needs an address. "plain": a link a fix can remove.
				if ( ! $editable || self::is_button( $tags ) ) {
					$item['button'] = true;
				} else {
					$item['plain'] = true;
				}
				unset( $item );
			}
		}
	}

	/**
	 * Notes the links that lead nowhere in the theme's places (Theme_Places: widgets, footer parts, synced patterns,
	 * menus), one item per link and place.
	 *
	 * @param array $run The run, added to.
	 * @return void
	 */
	private static function check_places( array &$run ) {
		foreach ( Theme_Places::html_places() as $place ) {
			if ( false === stripos( $place['html'], '<a' ) ) {
				continue;
			}
			foreach ( Fixes::pieces( $place['html'] ) as $piece ) {
				if ( null !== $piece['block'] && false !== stripos( $piece['html'], '<a' ) ) {
					self::check_place_html( $place, $piece['html'], in_array( $piece['block'], Fixes::EDITABLE_BLOCKS, true ), $run );
				}
			}
		}
		foreach ( Theme_Places::menu_links() as $link ) {
			$reason = self::link_reason( $link['url'], $run );
			if ( '' === $reason ) {
				continue;
			}
			$hash = md5( Link_Resolver::absolute( $link['url'] ) );
			$key  = $hash . '@' . $link['kind'] . ':' . $link['id'];
			if ( ! isset( $run['broken'][ $key ] ) ) {
				$run['broken'][ $key ] = array(
					'key'     => $key,
					'url'     => esc_url_raw( Link_Resolver::absolute( $link['url'] ) ),
					'reason'  => $reason,
					'written' => array( $link['url'] ),
					'posts'   => array(),
					'place'   => array(
						'kind'  => $link['kind'],
						'id'    => $link['id'],
						'title' => $link['title'],
						'menu'  => $link['menu'],
					),
					'button'  => false,
					'plain'   => false,
				);
			}
		}
	}

	/**
	 * Notes the links that lead nowhere in a piece of a place's HTML.
	 *
	 * @param array  $place    The place (kind, id, title).
	 * @param string $html     The piece's HTML.
	 * @param bool   $editable Whether its block lets a fix remove a link.
	 * @param array  $run      The run, added to.
	 * @return void
	 */
	private static function check_place_html( array $place, $html, $editable, array &$run ) {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'a' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			$reason = self::link_reason( $href, $run );
			if ( '' === $reason ) {
				continue;
			}
			$hash = md5( Link_Resolver::absolute( $href ) );
			$key  = $hash . '@' . $place['kind'] . ':' . $place['id'];
			if ( ! isset( $run['broken'][ $key ] ) ) {
				$run['broken'][ $key ] = array(
					'key'     => $key,
					'url'     => esc_url_raw( Link_Resolver::absolute( $href ) ),
					'reason'  => $reason,
					'written' => array(),
					'posts'   => array(),
					'place'   => array(
						'kind'  => $place['kind'],
						'id'    => $place['id'],
						'title' => $place['title'],
					),
					'button'  => false,
					'plain'   => false,
				);
			}
			$item = &$run['broken'][ $key ];
			if ( ! in_array( $href, $item['written'], true ) ) {
				$item['written'][] = $href;
			}
			if ( ! $editable || self::is_button( $tags ) ) {
				$item['button'] = true;
			} else {
				$item['plain'] = true;
			}
			unset( $item );
		}
	}

	/**
	 * Why a link leads nowhere (a constant of Link_Resolver), or an empty string. Each address is judged once per run.
	 *
	 * @param string $href The address, as written.
	 * @param array  $run  The run (its links already judged).
	 * @return string
	 */
	private static function link_reason( $href, array &$run ) {
		$own = Link_Resolver::is_own( $href );
		if ( ! $own && ! Link_Resolver::unreachable( $href ) ) {
			return '';
		}
		$hash = md5( Link_Resolver::absolute( $href ) );
		if ( ! isset( $run['links'][ $hash ] ) ) {
			$run['links'][ $hash ] = $own ? Link_Resolver::resolve( $href ) : Link_Resolver::UNREACHABLE;
		}

		return Link_Resolver::OK === $run['links'][ $hash ] ? '' : (string) $run['links'][ $hash ];
	}

	/**
	 * Takes one place out of the copyright finding of the last result, and the finding when no place is left.
	 *
	 * @param string $kind The place's kind.
	 * @param string $id   Its id.
	 * @return void
	 */
	public static function resolve_copyright_place( $kind, $id ) {
		$result = self::fresh_result();
		if ( ! $result ) {
			return;
		}
		foreach ( $result['findings'] as $index => $finding ) {
			if ( 'copyright' !== $finding['type'] ) {
				continue;
			}
			$left = array();
			foreach ( isset( $finding['data']['places'] ) ? (array) $finding['data']['places'] : array() as $place ) {
				if ( ! is_array( $place ) || (string) $place['kind'] !== (string) $kind || (string) $place['id'] !== (string) $id ) {
					$left[] = $place;
				}
			}
			$result['findings'][ $index ]['data']['places'] = $left;
			if ( ! $left ) {
				array_splice( $result['findings'], $index, 1 );
			}
			break;
		}
		self::keep( self::RESULT_OPTION, self::ordered( $result ) );
	}

	/**
	 * The last result as it is stored now, past what this request read before: another request may have changed it.
	 *
	 * @return array|null
	 */
	private static function fresh_result() {
		$result = self::kept( self::RESULT_OPTION, true );

		return is_array( $result ) && isset( $result['findings'] ) && is_array( $result['findings'] ) ? $result : null;
	}

	/**
	 * Whether a link is a button block's, by its class.
	 *
	 * @param \WP_HTML_Tag_Processor $tags At an a tag.
	 * @return bool
	 */
	public static function is_button( \WP_HTML_Tag_Processor $tags ) {
		$class = (string) $tags->get_attribute( 'class' );

		return false !== strpos( $class, 'wp-block-button__link' ) || false !== strpos( $class, 'wp-element-button' );
	}

	// ------------------------------------------------------------------------------------------------- the site

	/**
	 * Reads the site's settings, its home page and the theme's places, keeps the result and ends the run.
	 *
	 * @param array $run The run.
	 * @return array|null The result, or null when the run or the result could not be stored: the run stays.
	 */
	private static function finish( array $run ) {
		$now      = time();
		$findings = array();

		if ( 'https' !== wp_parse_url( self::site_address( '/' ), PHP_URL_SCHEME ) ) {
			$findings[] = self::finding( 'no_https', self::HIGH, 1 );
		}

		// 0: the box of Settings, Reading is ticked. A value other than 0 and 1 is another tool's: no finding.
		$visibility = (string) get_option( 'blog_public' );
		if ( '0' === $visibility ) {
			$findings[] = self::finding( 'search_engines_off', self::HIGH, 1 );
		}

		$footer = self::footer_of( $run );
		if ( null === $footer ) {
			return null;
		}
		// In January, the year before is not late.
		$expected = (int) gmdate( 'Y', $now ) - ( 1 === (int) gmdate( 'n', $now ) ? 1 : 0 );
		if ( $footer['year'] && $footer['year'] < $expected ) {
			$name       = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
			$findings[] = self::finding(
				'copyright',
				self::LOW,
				1,
				array(),
				array(
					'year'   => $footer['year'],
					'places' => Theme_Places::copyright_places( $name, $expected ),
				)
			);
		}

		self::check_places( $run );

		$images  = count( $run['images'] );
		$missing = count( $run['missing'] );
		if ( $missing > 0 ) {
			// Photos to which another plugin gives an alt text as the page is shown weigh less.
			$filled     = isset( $run['alt_filled'] ) ? (string) $run['alt_filled'] : '';
			$findings[] = self::finding(
				'images_without_alt',
				'' !== $filled ? self::LOW : ( $missing / max( $images, 1 ) > 0.3 ? self::HIGH : self::MEDIUM ),
				$missing,
				self::by_language( array_values( array_filter( $run['missing'], 'is_array' ) ) ),
				'' !== $filled ? array(
					'images'    => $images,
					'filled_by' => $filled,
				) : array( 'images' => $images )
			);
		}

		$broken = count( $run['broken'] );
		if ( $broken > 0 ) {
			$findings[] = self::finding( 'broken_links', self::HIGH, $broken, array_values( array_filter( $run['broken'], 'is_array' ) ) );
		}

		// Descriptions another SEO plugin keeps are not read; with no SEO plugin, something else may give them.
		$elsewhere = null;
		if ( ! $run['seo']['readable'] && null === $run['seo']['plugin'] ) {
			$other = isset( $run['seo']['other'] ) ? (string) $run['seo']['other'] : '';
			if ( '' !== $other || $footer['described'] ) {
				$elsewhere = $other;
			}
		}
		if ( Seo_Plugins::OWN === $run['seo']['plugin'] && $footer['described'] && ! self::front_described_here() ) {
			$elsewhere = '';
		}

		// An SEO plugin the check does not read keeps its own: what it found means nothing there.
		if ( $run['description']['count'] > 0 && ( null === $elsewhere || '' === $elsewhere ) ) {
			$findings[] = self::finding(
				'missing_description',
				self::LOW,
				$run['description']['count'],
				$run['description']['items'],
				array(
					'read'     => (int) $run['checked'],
					'plugin'   => $run['seo']['plugin'],
					'writable' => (bool) $run['seo']['writable'],
					'listed'   => (bool) $run['seo']['readable'],
					'reason'   => (string) $run['seo']['reason'],
				)
			);
		}

		if ( $run['headings']['count'] > 0 ) {
			$findings[] = self::finding( 'missing_heading', self::LOW, $run['headings']['count'], $run['headings']['items'] );
		}

		$result = array(
			'checked_at' => $now,
			'checked'    => (int) $run['checked'],
			'seo'        => $run['seo']['plugin'],
			'footer'     => $footer['read'],
			'visibility' => $visibility,
			'findings'   => $findings,
		);
		if ( ! empty( $run['builder']['count'] ) ) {
			$result['builder'] = array(
				'count' => (int) $run['builder']['count'],
				'items' => $run['builder']['items'],
			);
		}
		if ( ! empty( $run['headings_unread'] ) ) {
			$result['headings_unread'] = true;
		}
		if ( null !== $elsewhere ) {
			// An SEO plugin's name, or an empty string for something seen on the home page.
			$result['descriptions_elsewhere'] = $elsewhere;
		}
		$result = self::ordered( $result );

		if ( ! self::keep( self::RESULT_OPTION, $result ) ) {
			return null;
		}
		self::forget( self::RUN_OPTION );

		return $result;
	}

	/**
	 * The home page as read for this run (read_footer()), opened once: what it gave is kept with the run, and the run
	 * is stored before the page is opened, with a note, and after. A request that ended while it waited for the home
	 * page left the note: the page is not opened again, and is said not to have answered in time.
	 *
	 * @param array $run The run, added to.
	 * @return array{year: int|null, read: string, described: bool}|null Null when the run could not be stored.
	 */
	private static function footer_of( array &$run ) {
		if ( isset( $run['footer'] ) && is_array( $run['footer'] ) ) {
			return $run['footer'];
		}
		if ( ! empty( $run['finishing'] ) ) {
			return array(
				'year'      => null,
				'read'      => __( 'no answer in time', 'laminarflow' ),
				'described' => false,
			);
		}
		$run['finishing'] = true;
		if ( ! self::keep_run( $run ) ) {
			return null;
		}
		$run['footer'] = self::read_footer();

		return self::keep_run( $run ) ? $run['footer'] : null;
	}

	/**
	 * Whether the front page is a page with a description kept by this plugin (Seo_Plugins::OWN).
	 *
	 * @return bool
	 */
	private static function front_described_here() {
		$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;

		return $front > 0 && '' !== trim( Seo_Plugins::read( Seo_Plugins::OWN, $front ) );
	}

	/**
	 * Reads the home page: the footer's year, and whether the page gives a description.
	 *
	 * @return array{year: int|null, read: string, described: bool} "read": yes, or why it was not read.
	 */
	private static function read_footer() {
		$page = self::read_page( self::site_address( '/' ) );
		if ( null === $page['body'] ) {
			return array(
				'year'      => null,
				'read'      => $page['read'],
				'described' => false,
			);
		}
		$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		// The older of the page's year and the year of its footer widgets.
		$year    = Text_Signals::copyright_year( Text_Signals::visible_text( $page['body'] ), $name );
		$widgets = self::footer_widgets_year( $page['body'], $name );

		return array(
			'year'      => null !== $widgets && ( null === $year || $widgets < $year ) ? $widgets : $year,
			'read'      => 'yes',
			'described' => Text_Signals::has_description( $page['body'] ),
		);
	}

	/**
	 * Opens a page of the site as a visitor does: no cookies, FOOTER_TIMEOUT seconds in all, FOOTER_HOPS redirects on its
	 * own host.
	 *
	 * @param string $url   The page's address.
	 * @param string $agent The user agent, or an empty string for WordPress's own.
	 * @return array{body: string|null, read: string} Its HTML, or null and why.
	 */
	private static function read_page( $url, $agent = '' ) {
		$until = microtime( true ) + self::FOOTER_TIMEOUT;
		$read  = '';
		for ( $hop = 0; '' !== $url && $hop <= self::FOOTER_HOPS; $hop++ ) {
			$left = $until - microtime( true );
			if ( $left < 0.5 ) {
				$read = __( 'no answer in time', 'laminarflow' );
				break;
			}
			$args = array(
				'timeout'     => $left,
				'redirection' => 0,
				'cookies'     => array(),
				'headers'     => array( 'Accept' => 'text/html' ),
			);
			if ( '' !== $agent ) {
				$args['user-agent'] = $agent;
			}
			$response = wp_remote_get( $url, $args );
			if ( is_wp_error( $response ) ) {
				$read = Text_Signals::cut( sanitize_text_field( $response->get_error_message() ), 160 );
				break;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 300 ) {
				return array(
					'body' => (string) wp_remote_retrieve_body( $response ),
					'read' => 'yes',
				);
			}
			/* translators: %d: an HTTP status code, such as 503. */
			$read = sprintf( __( 'the page answered %d', 'laminarflow' ), $code );
			$url  = $code >= 300 && $code < 400 ? self::home_redirect( wp_remote_retrieve_header( $response, 'location' ), $url ) : '';
		}

		return array(
			'body' => null,
			'read' => $read,
		);
	}

	/**
	 * The oldest year of the copyright notices that name the site in the widgets of the home page's footer, or null. A
	 * widget is an element with the class "widget".
	 *
	 * @param string $html The home page.
	 * @param string $name The site's name.
	 * @return int|null
	 */
	private static function footer_widgets_year( $html, $name ) {
		if ( '' === trim( (string) $name ) || ! class_exists( 'DOMDocument' ) || false === stripos( (string) $html, 'widget' ) ) {
			return null;
		}
		$document = new \DOMDocument();
		$errors   = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $errors );
		if ( ! $loaded ) {
			return null;
		}
		$xpath   = new \DOMXPath( $document );
		$widgets = $xpath->evaluate( "//*[contains(concat(' ', normalize-space(@class), ' '), ' widget ')]" );
		$year    = null;
		foreach ( $widgets instanceof \DOMNodeList ? $widgets : array() as $widget ) {
			if ( ! self::in_footer( $widget ) ) {
				continue;
			}
			$notices = Text_Signals::copyright_notices( Text_Signals::visible_text( (string) $document->saveHTML( $widget ) ) );
			// With an empty notice added, own_notices() gives only the notices that name the site.
			$probe   = $notices;
			$probe[] = array( 'owner' => '' );
			foreach ( Text_Signals::own_notices( $probe, $name ) as $index ) {
				if ( isset( $notices[ $index ] ) ) {
					$found = Text_Signals::notice_year( $notices[ $index ] );
					$year  = null === $year ? $found : min( $year, $found );
				}
			}
		}

		return $year;
	}

	/**
	 * Whether the nearest footer or header around an element, by its tag, its id or its classes, is a footer. Twelve
	 * elements up at most are read.
	 *
	 * @param \DOMNode $node The element.
	 * @return bool
	 */
	private static function in_footer( $node ) {
		// PHP's DOM names its properties in camelCase.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$element = $node->parentNode;
		for ( $depth = 0; $element instanceof \DOMElement && $depth < 12; $depth++, $element = $element->parentNode ) {
			$tag = strtolower( $element->tagName );
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( 'body' === $tag || 'html' === $tag ) {
				return false;
			}
			$names = $element->getAttribute( 'id' ) . ' ' . $element->getAttribute( 'class' );
			if ( 'footer' === $tag || 'header' === $tag || preg_match( '/foot|colophon|header|top[-_ ]?bar/i', $names ) ) {
				return 'footer' === $tag || ( 'header' !== $tag && 1 === preg_match( '/foot|colophon/i', $names ) );
			}
		}

		return false;
	}

	/**
	 * Where a redirect of a page leads, rebuilt without a user or a password, when it stays on the home page's
	 * own host and port (http or https). An empty string for any other.
	 *
	 * @param string|array $location The Location header.
	 * @param string       $from     The address that answered with it.
	 * @return string
	 */
	private static function home_redirect( $location, $from ) {
		$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
		$to       = '' === $location ? false : wp_parse_url( \WP_Http::make_absolute_url( $location, $from ) );
		$home     = wp_parse_url( self::site_address( '/' ) );
		if ( ! is_array( $to ) || ! is_array( $home ) || empty( $to['host'] ) || empty( $home['host'] )
			|| ! in_array( strtolower( isset( $to['scheme'] ) ? $to['scheme'] : '' ), array( 'http', 'https' ), true )
			|| strtolower( $to['host'] ) !== strtolower( $home['host'] )
			|| ( isset( $to['port'] ) ? (int) $to['port'] : 0 ) !== ( isset( $home['port'] ) ? (int) $home['port'] : 0 ) ) {
			return '';
		}
		$rest = ( isset( $to['path'] ) && '' !== $to['path'] ? $to['path'] : '/' ) . ( isset( $to['query'] ) ? '?' . $to['query'] : '' );

		return strtolower( $to['scheme'] ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' )
			. preg_replace_callback(
				'/[^\x21-\x7E]+/',
				static function ( $found ) {
					return rawurlencode( $found[0] );
				},
				$rest
			);
	}

	// ------------------------------------------------------------------------------------------------- the order

	/**
	 * A result with its findings ordered by severity, then by count, then as they were found.
	 *
	 * @param array $result A result.
	 * @return array
	 */
	public static function ordered( array $result ) {
		foreach ( $result['findings'] as $index => $finding ) {
			$result['findings'][ $index ]['order'] = isset( $finding['order'] ) ? $finding['order'] : $index;
		}

		usort(
			$result['findings'],
			static function ( $a, $b ) {
				if ( $b['severity'] !== $a['severity'] ) {
					return $b['severity'] - $a['severity'];
				}
				if ( (int) $b['count'] !== (int) $a['count'] ) {
					return (int) $b['count'] - (int) $a['count'];
				}

				return $a['order'] - $b['order'];
			}
		);
		return $result;
	}

	/**
	 * Takes an item out of a finding of the last result (the whole finding when the key is empty) and orders the
	 * findings again. A finding with nothing left goes.
	 *
	 * @param string $type  The kind of finding.
	 * @param string $key   The item's key, or an empty string.
	 * @param array  $known Values kept with the result (the value of blog_public).
	 * @return array|null The result, or null when there is none.
	 */
	public static function resolve_item( $type, $key, array $known = array() ) {
		// The stored list, not the one this request cached: another request may have changed it.
		$result = self::fresh_result();
		if ( ! $result ) {
			return null;
		}
		foreach ( $result['findings'] as $index => $finding ) {
			if ( $finding['type'] !== $type ) {
				continue;
			}
			if ( '' !== $key ) {
				$items = isset( $finding['data']['items'] ) ? $finding['data']['items'] : array();
				$kept  = array();
				// A photo with an item per language (by_language()) is counted once, until its last item goes.
				$photo   = (string) preg_replace( '/@[^@]*$/', '', $key );
				$sibling = false;
				foreach ( $items as $item ) {
					if ( self::key_of( $type, $item ) !== $key ) {
						$kept[]  = $item;
						$sibling = $sibling || ( isset( $item['lang'] ) && $photo !== $key && (string) preg_replace( '/@[^@]*$/', '', self::key_of( $type, $item ) ) === $photo );
					}
				}
				if ( count( $kept ) === count( $items ) ) {
					return $result;
				}
				$result['findings'][ $index ]['data']['items'] = $kept;
				$result['findings'][ $index ]['count']         = max( 0, (int) $finding['count'] - ( $sibling ? 0 : 1 ) );
			} else {
				$result['findings'][ $index ]['count'] = 0;
			}
			if ( $result['findings'][ $index ]['count'] <= 0 ) {
				array_splice( $result['findings'], $index, 1 );
			}
			break;
		}

		$result = self::ordered( array_merge( $result, $known ) );
		self::keep( self::RESULT_OPTION, $result );

		return $result;
	}

	/**
	 * The key of an item: its own, or "p" and the ID of its post.
	 *
	 * @param string $type The kind of finding.
	 * @param array  $item The item.
	 * @return string
	 */
	public static function key_of( $type, array $item ) {
		if ( isset( $item['key'] ) ) {
			return (string) $item['key'];
		}

		return isset( $item['id'] ) ? 'p' . (int) $item['id'] : '';
	}

	/**
	 * A finding.
	 *
	 * @param string $type     The kind.
	 * @param int    $severity HIGH, MEDIUM or LOW.
	 * @param int    $count    How many.
	 * @param array  $items    Every item found.
	 * @param array  $extra    More data (totals).
	 * @return array
	 */
	private static function finding( $type, $severity, $count, array $items = array(), array $extra = array() ) {
		return array(
			'type'     => $type,
			'severity' => $severity,
			'count'    => (int) $count,
			'data'     => array_merge( $extra, array( 'items' => array_values( $items ) ) ),
		);
	}

	/**
	 * A post as an item of a finding.
	 *
	 * @param \WP_Post $post  The post.
	 * @param array    $extra More about it.
	 * @return array
	 */
	private static function item_of( \WP_Post $post, array $extra = array() ) {
		return array_merge(
			array(
				'id'    => (int) $post->ID,
				'type'  => $post->post_type,
				'title' => self::title_of( $post ),
			),
			$extra
		);
	}

	/**
	 * A post's title as plain text of 120 characters at most, or "(no title)".
	 *
	 * @param \WP_Post $post The post.
	 * @return string
	 */
	private static function title_of( \WP_Post $post ) {
		$title = trim( html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return '' === $title ? __( '(no title)', 'laminarflow' ) : Text_Signals::cut( $title, 120 );
	}

	/**
	 * Adds an item to a kind of finding and counts it.
	 *
	 * @param array $kind The kind's count and items.
	 * @param array $item The item.
	 * @return void
	 */
	private static function add( array &$kind, array $item ) {
		++$kind['count'];
		$kind['items'][] = $item;
	}
}
