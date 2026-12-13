<?php
/**
 * Prints the plugin's page and its dashboard widget.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the plugin's page (the quick check and LaminarFlow's part) and its dashboard widget.
 */
final class View {

	// ------------------------------------------------------------------------------------------------- the page

	/**
	 * Prints the LaminarFlow page: the quick check, LaminarFlow's part, and the button that shows a hidden dashboard
	 * widget again.
	 *
	 * @return void
	 */
	public static function page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which part of the page shows.
		$view       = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$flash      = Admin::take_flash();
		$admin      = current_user_can( 'manage_options' );
		$connection = $admin && ! is_multisite() ? Connection::get() : null;
		// A sign-up under way shows again after a reload, unless the address asks for the quick check.
		$signing = $admin && ! $connection && ( 'signup' === $view || ( 'quick' !== $view && Connection::signup() ) );
		$ended   = $admin && ! $connection && ! $signing ? Connection::ended() : null;

		echo '<div class="wrap laminarflow">';
		echo '<h1 class="laminarflow-title">' . esc_html__( 'LaminarFlow', 'laminarflow' ) . '</h1>';
		if ( ! $signing ) {
			self::notice( $flash );
		}
		self::quick_check( Checkup::result(), Checkup::run(), $admin && ! $connection && ! $signing, $ended );
		self::service_part( $connection, $signing, $ended, $flash );
		if ( get_user_meta( get_current_user_id(), Admin::HIDDEN_META, true ) ) {
			echo '<div class="laminarflow-muted laminarflow-foot">';
			self::post_button( 'laminarflow_widget_show', 'laminarflow_widget', __( 'Show LaminarFlow on my dashboard again', 'laminarflow' ), 'button' );
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Prints LaminarFlow's part: the sign-up, the connection, or how the last one ended. A recently kept status is printed
	 * at once unless LaminarFlow is at work; otherwise the page's script loads it.
	 *
	 * @param array|null $connection The connection, or null.
	 * @param bool       $signing    Whether the sign-up shows.
	 * @param array|null $ended      How the last connection ended, or null.
	 * @param array|null $flash      The message of the last form, or null.
	 * @return void
	 */
	private static function service_part( $connection, $signing, $ended, $flash ) {
		$editor = ! current_user_can( 'manage_options' ) && Connection::get();
		if ( ! $connection && ! $signing && ! $ended && ! $editor ) {
			return;
		}
		echo '<section class="laminarflow-service" id="laminarflow-service" aria-label="' . esc_attr__( 'LaminarFlow', 'laminarflow' ) . '">';
		if ( $signing ) {
			self::notice( $flash );
			self::signup( $flash );
		} elseif ( $editor ) {
			self::for_editors();
		} elseif ( $connection ) {
			$kept = Connection::kept_status();
			if ( null !== $kept && ! Connection::at_work( $kept ) && time() - Connection::kept_read_at() < Connection::STATUS_FRESH - 2 ) {
				self::part( $connection, Connection::status() );
			} else {
				self::part_to_load();
			}
		} else {
			self::ended_line( $ended );
			self::ended_score( $ended );
		}
		echo '</section>';
	}

	/**
	 * Prints the quick check: its node, Autopilot's offer beside it when asked, the findings with their fixes, and the
	 * lists of local changes.
	 *
	 * @param array|null $result The last check-up, or null.
	 * @param array|null $run    The check-up under way, or null.
	 * @param bool       $offer  Whether Autopilot's node shows beside it.
	 * @param array|null $ended  How the last connection ended, or null.
	 * @return void
	 */
	private static function quick_check( $result, $run, $offer, $ended ) {
		echo '<section class="laminarflow-quick-check" id="laminarflow-quick-check" aria-label="' . esc_attr__( 'Quick check of this site, inside WordPress', 'laminarflow' ) . '">';
		echo '<div class="laminarflow-canvas">';
		if ( $offer ) {
			self::flow();
		}
		self::checkup_node( $result, $run );
		if ( $offer ) {
			self::autopilot_node( $ended );
		}
		echo '</div>';
		if ( $result ) {
			self::findings( $result );
		}
		self::take_off();
		self::changed_here();
		self::hidden_items();
		self::kept_descriptions();
		echo '</section>';
	}

	/**
	 * Prints the choice of a page to take off the site, with the published pages this user may take off and the post named
	 * by "off" in the address, and the posts and pages taken off here, each with Put it back. A site with more pages
	 * than the choice lists (Fixes::OFF_CHOICES) gets a field that finds a page by its title: "off_title" in the
	 * address, which only changes the pages listed.
	 *
	 * @return void
	 */
	private static function take_off() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only preselects a choice of the form below.
		$id = isset( $_GET['off'] ) ? absint( $_GET['off'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses the pages the form below lists.
		$search = isset( $_GET['off_title'] ) ? trim( mb_substr( sanitize_text_field( wp_unslash( $_GET['off_title'] ) ), 0, 100 ) ) : '';
		$off    = Fixes::taken_off();
		$choice = Fixes::off_choices( $id, $search );
		$pages  = $choice['pages'];
		if ( ! $off && ! $pages && '' === $search && ! current_user_can( 'publish_pages' ) ) {
			return;
		}
		echo '<section class="laminarflow-findings laminarflow-off" id="laminarflow-off" aria-labelledby="laminarflow-off-title">';
		echo '<h2 class="laminarflow-h2" id="laminarflow-off-title">' . esc_html__( 'Take a page off your site', 'laminarflow' ) . '</h2>';
		self::para( __( 'It becomes a draft; put it back here whenever you want. Not your home page, blog, privacy policy or shop pages.', 'laminarflow' ) );
		if ( '' !== $search && $pages ) {
			/* translators: %s: the words typed to find a page by its title. */
			self::para( sprintf( __( 'Pages with “%s” in their title:', 'laminarflow' ), $search ) );
		}
		if ( $pages ) {
			echo '<form class="laminarflow-fix laminarflow-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="laminarflow_fix"><input type="hidden" name="fix" value="off">';
			self::nonce( 'laminarflow_fix' );
			echo '<p><label for="laminarflow-off-page">' . esc_html__( 'Page', 'laminarflow' ) . '</label> <select id="laminarflow-off-page" name="key">';
			foreach ( $pages as $page_id => $title ) {
				echo '<option value="' . esc_attr( 'p' . $page_id ) . '"' . selected( $id, $page_id, false ) . '>' . esc_html( $title ) . '</option>';
			}
			echo '</select> <button type="submit" class="button">' . esc_html__( 'Take it off', 'laminarflow' ) . '</button></p></form>';
		} elseif ( '' !== $search ) {
			/* translators: %s: the words typed to find a page by its title. */
			self::para( sprintf( __( 'No page you may take off here has “%s” in its title.', 'laminarflow' ), $search ), 'laminarflow-muted' );
		} else {
			self::para( __( 'There is no page you may take off here.', 'laminarflow' ), 'laminarflow-muted' );
		}
		if ( $choice['more'] || '' !== $search ) {
			if ( $choice['more'] ) {
				self::para(
					'' !== $search
						? __( 'More pages have these words in their title than this list shows: type more of the title.', 'laminarflow' )
						: __( 'Your site has more pages than this list shows: it holds the first ones by title. Find another one by its title.', 'laminarflow' ),
					'laminarflow-muted'
				);
			}
			echo '<form class="laminarflow-form laminarflow-off-find" method="get" action="' . esc_url( admin_url( 'admin.php' ) . '#laminarflow-off' ) . '">';
			echo '<input type="hidden" name="page" value="' . esc_attr( Admin::SLUG ) . '">';
			echo '<p><label for="laminarflow-off-find">' . esc_html__( 'Title of the page', 'laminarflow' ) . '</label> <input type="search" class="regular-text" id="laminarflow-off-find" name="off_title" value="' . esc_attr( $search ) . '"> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Find the page', 'laminarflow' ) . '</button></p></form>';
		}
		self::para( __( 'A post: use Take it off on its row in Posts.', 'laminarflow' ), 'laminarflow-muted' );
		if ( $off ) {
			echo '<h3 class="laminarflow-h3">' . esc_html__( 'Pages taken off here', 'laminarflow' ) . '</h3>';
			echo '<ul class="laminarflow-items">';
			foreach ( $off as $post_id => $at ) {
				echo '<li class="laminarflow-item"><p class="laminarflow-item-head">' . esc_html( self::title_of( $post_id ) ) . ' <span class="laminarflow-muted">' . esc_html( self::day( $at ) ) . '</span></p>';
				self::plain_fix( 'on', 'p' . $post_id, __( 'Put it back', 'laminarflow' ) );
				echo '</li>';
			}
			echo '</ul>';
		}
		echo '</section>';
	}

	/**
	 * Prints the changes of which the plugin keeps a copy (Kept), local ones and LaminarFlow's, each with a button that puts
	 * it back.
	 *
	 * @return void
	 */
	private static function changed_here() {
		$changes = Kept::all();
		if ( ! $changes ) {
			return;
		}
		echo '<section class="laminarflow-findings laminarflow-changed" id="laminarflow-changed" aria-labelledby="laminarflow-changed-title">';
		echo '<h2 class="laminarflow-h2" id="laminarflow-changed-title">' . esc_html__( 'Changed here', 'laminarflow' ) . '</h2>';
		echo '<ul class="laminarflow-items">';
		foreach ( $changes as $id => $change ) {
			echo '<li class="laminarflow-item"><p class="laminarflow-item-head">' . esc_html( $change['title'] ) . ' <span class="laminarflow-muted">' . esc_html( self::ago( $change['at'] ) ) . ( 'service' === $change['by'] ? ', ' . esc_html__( 'changed by LaminarFlow', 'laminarflow' ) : '' ) . '</span></p>';
			self::plain_fix( 'undo', $id, __( 'Put it back as it was', 'laminarflow' ) );
			echo '</li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Prints a fix's form with one button, which the page's script does not send itself.
	 *
	 * @param string $fix   The fix.
	 * @param string $key   The item's key.
	 * @param string $label The button's words.
	 * @return void
	 */
	private static function plain_fix( $fix, $key, $label ) {
		echo '<form class="laminarflow-fix" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::fix_fields( $fix, $key );
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Returns a post's title as plain text, or its number.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	private static function title_of( $post_id ) {
		$title = trim( wp_strip_all_tags( (string) get_the_title( $post_id ) ) );

		return '' !== $title ? $title : '#' . (int) $post_id;
	}

	/**
	 * Prints the classic menu items the plugin hid, each with Show it again, for a user who may edit theme options.
	 *
	 * @return void
	 */
	private static function hidden_items() {
		$hidden = current_user_can( 'edit_theme_options' ) ? Theme_Places::hidden() : array();
		if ( ! $hidden ) {
			return;
		}
		echo '<section class="laminarflow-findings laminarflow-hidden-items" id="laminarflow-hidden_items" aria-labelledby="laminarflow-hidden-title">';
		echo '<h2 class="laminarflow-h2" id="laminarflow-hidden-title">' . esc_html__( 'Menu items the plugin hid', 'laminarflow' ) . '</h2>';
		echo '<ul class="laminarflow-items">';
		foreach ( $hidden as $id => $item ) {
			echo '<li class="laminarflow-item"><p class="laminarflow-item-head">' . esc_html( $item['title'] ) . ' <code class="laminarflow-url">' . esc_html( $item['url'] ) . '</code></p>';
			self::plain_fix( 'menu_show', (string) $id, __( 'Show it again', 'laminarflow' ) );
			echo '</li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Prints the descriptions the plugin keeps, each with its field and Remove, for the posts this user may edit.
	 *
	 * @return void
	 */
	private static function kept_descriptions() {
		$kept = Fixes::kept_descriptions();
		if ( ! $kept ) {
			return;
		}
		$own = Seo_Plugins::OWN === Seo_Plugins::active()['plugin'];
		echo '<section class="laminarflow-findings laminarflow-kept" id="laminarflow-kept" aria-labelledby="laminarflow-kept-title">';
		echo '<details class="laminarflow-finding"><summary><span class="laminarflow-finding-head"><span class="laminarflow-finding-title" id="laminarflow-kept-title">' . esc_html(
			sprintf(
				/* translators: %s: how many descriptions. */
				_n( '%s description this plugin gives search engines', '%s descriptions this plugin gives search engines', count( $kept ), 'laminarflow' ),
				number_format_i18n( count( $kept ) )
			)
		) . '</span></span></summary><div class="laminarflow-finding-body">';
		self::para(
			$own
				? __( 'With no SEO plugin, the plugin adds these to the pages’ heads. Change one here, or remove it.', 'laminarflow' )
				: __( 'An SEO plugin is active, so these are not shown now: the plugin keeps them for when none is. Change one here, or remove it.', 'laminarflow' )
		);
		echo '<ul class="laminarflow-items">';
		foreach ( $kept as $item ) {
			$key = 'p' . $item['id'];
			$id  = 'laminarflow-kept-' . $item['id'];
			echo '<li class="laminarflow-item">';
			self::post_line( $item['id'], array( 'title' => $item['title'] ) );
			echo '<form class="laminarflow-fix laminarflow-fix-text" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::fix_fields( 'kept_save', $key );
			echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html(
				sprintf(
					/* translators: %s: the title of a page or post. */
					__( 'Description of “%s”', 'laminarflow' ),
					$item['title']
				)
			) . '</label>';
			echo '<input type="text" id="' . esc_attr( $id ) . '" name="text" required maxlength="' . esc_attr( (string) MAX_DESCRIPTION_LENGTH ) . '" value="' . esc_attr( $item['text'] ) . '">';
			echo '<button type="submit" class="button">' . esc_html__( 'Save', 'laminarflow' ) . '</button></form>';
			echo '<form class="laminarflow-fix" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::fix_fields( 'kept_remove', $key );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Remove', 'laminarflow' ) . '</button></form>';
			echo '</li>';
		}
		echo '</ul></div></details></section>';
	}

	/**
	 * Returns the message shown when LaminarFlow does not know the connection's token.
	 *
	 * @return string
	 */
	public static function forgotten_message() {
		return __( 'Your site is unchanged. Someone who can open your LaminarFlow account removed this site from it, or connected it again from another WordPress, or the account was deleted. Removing a site leaves the account and its other websites as they were. To connect this site again, click Connect again.', 'laminarflow' );
	}

	/**
	 * Returns the details shown under that message.
	 *
	 * @return string
	 */
	public static function forgotten_details() {
		return __( 'The plugin forgot the connection and deleted the key LaminarFlow signed its requests with: this site refuses them now. What LaminarFlow changed stays.', 'laminarflow' );
	}

	/**
	 * Prints how the last connection ended, with its details.
	 *
	 * @param array $ended Connection::ended().
	 * @return void
	 */
	private static function ended_line( array $ended ) {
		// An end that came from this WordPress shows without the red alert.
		$chosen = in_array( $ended['why'], array( 'disconnected', 'deactivated', 'network', 'key', 'moved' ), true );
		echo '<div class="' . esc_attr( $chosen ? 'laminarflow-ended laminarflow-ended-chosen' : 'laminarflow-ended' ) . '" id="laminarflow-ended" role="status">';
		self::icon( $chosen ? 'unlink' : 'alert', $chosen ? '' : 'red' );
		echo '<div>';
		if ( 'deactivated' === $ended['why'] ) {
			echo '<p><strong>' . esc_html__( 'This site is disconnected from LaminarFlow.', 'laminarflow' ) . '</strong> ' . esc_html(
				sprintf(
					/* translators: %s: a date. */
					__( 'The plugin was deactivated on %s, which deleted the connection and the key LaminarFlow signed its requests with. Your content is unchanged. Connect again to use Autopilot.', 'laminarflow' ),
					self::day( (int) $ended['at'] )
				)
			) . '</p>';
		} elseif ( 'network' === $ended['why'] ) {
			echo '<p><strong>' . esc_html__( 'This site is disconnected from LaminarFlow.', 'laminarflow' ) . '</strong> ' . esc_html( Connection::multisite_words() ) . '</p>';
		} elseif ( 'moved' === $ended['why'] ) {
			echo '<p><strong>' . esc_html__( 'This site is disconnected from LaminarFlow.', 'laminarflow' ) . '</strong> ' . esc_html__( 'It was connected under another address (it is a copy, or its address changed), so the plugin forgot the connection here and told LaminarFlow nothing.', 'laminarflow' ) . '</p>';
		} elseif ( 'key' === $ended['why'] ) {
			echo '<p><strong>' . esc_html__( 'This site is disconnected from LaminarFlow.', 'laminarflow' ) . '</strong> ' . esc_html__( 'A version of the plugin before 1.5.0 ended this connection. Connect again to use Autopilot.', 'laminarflow' ) . '</p>';
		} elseif ( 'disconnected' === $ended['why'] ) {
			echo '<p><strong>' . esc_html__( 'This site is disconnected from LaminarFlow.', 'laminarflow' ) . '</strong> ' . esc_html(
				sprintf(
					/* translators: %s: a date. */
					__( 'You disconnected it here on %s. Your content is unchanged.', 'laminarflow' ),
					self::day( (int) $ended['at'] )
				)
			) . '</p>';
		} else {
			echo '<p><strong>' . esc_html__( 'This site is no longer connected to LaminarFlow.', 'laminarflow' ) . '</strong> ' . esc_html( self::forgotten_message() ) . '</p>';
		}
		if ( $chosen ) {
			self::details( __( 'The plugin deleted the connection and the key LaminarFlow signed its requests with: this site refuses them now. What LaminarFlow changed stays.', 'laminarflow' ) );
		} else {
			$details = self::forgotten_details();
			if ( '' !== $ended['message'] ) {
				/* translators: %s: LaminarFlow's own words. */
				$details .= ' ' . sprintf( __( 'LaminarFlow said: %s', 'laminarflow' ), $ended['message'] );
			}
			self::details( $details );
		}
		echo '</div></div>';
	}

	/**
	 * Prints LaminarFlow's score kept from the last connection; nothing when none is kept.
	 *
	 * @param array $ended Connection::ended().
	 * @return void
	 */
	private static function ended_score( array $ended ) {
		$last = $ended['checkup'];
		if ( ! $last ) {
			return;
		}
		echo '<section class="laminarflow-summary laminarflow-summary-last" id="laminarflow-score" aria-labelledby="laminarflow-node-score">';
		echo '<h2 class="laminarflow-summary-label" id="laminarflow-node-score">' . esc_html__( 'LaminarFlow’s score at the last check-up', 'laminarflow' ) . '</h2>';
		self::ring( (int) $last['score'] );
		self::para( $last['grade'], 'laminarflow-grade' );
		echo '<div class="laminarflow-summary-notes">';
		$checked = '' !== $last['at'] ? strtotime( $last['at'] ) : false;
		if ( $checked ) {
			/* translators: %s: when, such as "20 hours ago" or "yesterday". */
			echo '<p class="laminarflow-node-note">' . esc_html( sprintf( __( 'Checked %s, before the connection ended.', 'laminarflow' ), self::ago( $checked ) ) ) . '</p>';
		}
		echo '</div></section>';
	}

	/**
	 * Prints LaminarFlow's part for a user who is not an administrator: who manages it.
	 *
	 * @return void
	 */
	private static function for_editors() {
		echo '<div class="laminarflow-canvas"><section class="laminarflow-node" id="laminarflow-next" aria-labelledby="laminarflow-node-next">';
		echo '<h2 class="laminarflow-node-label" id="laminarflow-node-next">';
		self::icon( 'link' );
		echo esc_html__( 'LaminarFlow', 'laminarflow' ) . '</h2>';
		echo '<p class="laminarflow-node-value">' . esc_html__( 'This site is connected to LaminarFlow', 'laminarflow' ) . '</p>';
		self::para( __( 'An administrator of this site manages LaminarFlow.', 'laminarflow' ), 'laminarflow-node-note laminarflow-muted' );
		echo '</section></div>';
	}

	/**
	 * Prints the quick check's node: its progress, its result in words, or that it has not run yet.
	 *
	 * @param array|null $result The last check-up, or null.
	 * @param array|null $run    The check-up under way, or null.
	 * @return void
	 */
	private static function checkup_node( $result, $run ) {
		echo '<section class="laminarflow-node" aria-labelledby="laminarflow-node-checkup">';
		echo '<h2 class="laminarflow-node-label" id="laminarflow-node-checkup">';
		self::icon( 'search' );
		echo esc_html__( 'Quick check of this site', 'laminarflow' ) . '</h2>';
		if ( $run ) {
			$total = max( (int) $run['total'], (int) $run['checked'] );
			echo '<div class="laminarflow-progress" data-laminarflow-run>';
			echo '<progress max="' . esc_attr( (string) max( $total, 1 ) ) . '" value="' . esc_attr( (string) (int) $run['checked'] ) . '"></progress>';
			echo '<p class="laminarflow-node-note" role="status" data-laminarflow-progress>' . esc_html(
				sprintf(
					/* translators: 1: how many pages and posts were read, 2: how many there are. */
					__( 'Checking: %1$s of %2$s pages and posts read.', 'laminarflow' ),
					number_format_i18n( (int) $run['checked'] ),
					number_format_i18n( $total )
				)
			) . '</p>';
			echo '</div>';
			self::checkup_form( __( 'Continue the check-up', 'laminarflow' ), true, true );
		} elseif ( $result ) {
			echo '<div class="laminarflow-checkup-score">';
			echo '<p class="laminarflow-node-value">' . esc_html( self::quick_words( $result ) ) . '</p>';
			echo '</div>';
			echo '<p class="laminarflow-node-note">' . esc_html(
				sprintf(
					/* translators: 1: how many pages and posts were read, 2: when, such as "5 minutes ago" or "just now". */
					_n( '%1$s page or post read, %2$s.', '%1$s pages and posts read, %2$s.', (int) $result['checked'], 'laminarflow' ),
					number_format_i18n( (int) $result['checked'] ),
					self::ago( (int) $result['checked_at'] )
				)
			) . '</p>';
			if ( $result['findings'] ) {
				echo '<p class="laminarflow-actions"><a class="button button-primary" data-laminarflow-cta href="#laminarflow-found">' . esc_html__( 'See what to fix', 'laminarflow' ) . '</a></p>';
			}
			self::checkup_form( __( 'Check again', 'laminarflow' ), ! $result['findings'], false );
		} else {
			echo '<p class="laminarflow-node-value">' . esc_html__( 'Not run yet', 'laminarflow' ) . '</p>';
			echo '<p class="laminarflow-node-note">' . esc_html__( 'Links to missing pages, photos and pages without a description, the year in your footer, your settings.', 'laminarflow' ) . '</p>';
			self::checkup_form( __( 'Check my site', 'laminarflow' ), true, false );
		}
		echo '<p class="laminarflow-node-note laminarflow-muted">' . esc_html__( 'Runs inside your WordPress: nothing is sent to LaminarFlow or anyone else.', 'laminarflow' ) . '</p>';
		echo '</section>';
	}

	/**
	 * Returns the quick check's result in words.
	 *
	 * @param array $result The last check-up.
	 * @return string
	 */
	private static function quick_words( array $result ) {
		return $result['findings'] ? __( 'Your site has things to fix', 'laminarflow' ) : __( 'Nothing to fix in what was checked', 'laminarflow' );
	}

	/**
	 * Prints the node that offers to connect the site, or to connect it again after a connection ended.
	 *
	 * @param array|null $ended How the last connection ended, or null.
	 * @return void
	 */
	private static function autopilot_node( $ended ) {
		$signup = Connection::signup();
		echo '<section class="laminarflow-node" id="laminarflow-autopilot" aria-labelledby="laminarflow-node-autopilot">';
		echo '<h2 class="laminarflow-node-label" id="laminarflow-node-autopilot">';
		self::icon( $ended && ! $signup ? 'link' : 'sparkle' );
		echo esc_html__( 'Autopilot, by LaminarFlow', 'laminarflow' ) . '</h2>';
		if ( $ended && ! $signup ) {
			echo '<p class="laminarflow-node-value">' . esc_html__( 'Connect again to use Autopilot', 'laminarflow' ) . '</p>';
			echo '<p class="laminarflow-node-note">' . esc_html(
				in_array( $ended['why'], array( 'disconnected', 'deactivated' ), true )
					? __( 'Your site and its history stay in your LaminarFlow account.', 'laminarflow' )
					: __( 'Autopilot then reads your site again.', 'laminarflow' )
			) . '</p>';
		} else {
			echo '<p class="laminarflow-node-value">' . esc_html__( 'Optional: Autopilot fixes more for you', 'laminarflow' ) . '</p>';
			echo '<p class="laminarflow-node-note">' . esc_html__( 'It reads your pages as visitors see them and prepares most of its fixes with an AI model. The quick check and its fixes here are free and never need it.', 'laminarflow' ) . '</p>';
			echo '<p class="laminarflow-node-note">' . esc_html( self::fix_costs() ) . '</p>';
		}
		$url = add_query_arg(
			array(
				'page' => Admin::SLUG,
				'view' => 'signup',
			),
			admin_url( 'admin.php' )
		) . '#laminarflow-service';
		if ( $signup ) {
			$label = __( 'Finish connecting', 'laminarflow' );
		} elseif ( $ended ) {
			$label = __( 'Connect again', 'laminarflow' );
		} else {
			$label = __( 'Connect my site to LaminarFlow', 'laminarflow' );
		}
		echo '<p class="laminarflow-actions"><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
		echo '<p class="laminarflow-node-note laminarflow-offer">' . ( $ended ? '' : '<span class="laminarflow-free">' . esc_html( self::free_start() ) . '</span> ' );
		self::external_link( Service::page_url( '/pricing' ), __( 'Plans', 'laminarflow' ) );
		echo '</p>';
		echo '</section>';
	}

	/**
	 * Returns the words about the free trial.
	 *
	 * @return string
	 */
	public static function free_start() {
		return __( 'Free trial: 25 AI fixes for 30 days, no card.', 'laminarflow' );
	}

	/**
	 * Returns the words about what a fix costs and when it changes the site.
	 *
	 * @return string
	 */
	public static function fix_costs() {
		return __( 'Most fixes use one AI fix; the Fix button says how many. Your site changes only as you approve or choose in LaminarFlow.', 'laminarflow' );
	}

	// ------------------------------------------------------------------------------------------------- connected

	/**
	 * Prints LaminarFlow's part for a connected site, in the page or in the answer to its script (Admin::handle_state()).
	 *
	 * @param array $connection The connection.
	 * @param array $status     LaminarFlow's status, as Connection::status() gives it.
	 * @return void
	 */
	public static function part( array $connection, array $status ) {
		echo '<div class="laminarflow-part" id="laminarflow-part">';
		self::connected( $connection, $status );
		echo '</div>';
	}

	/**
	 * Prints the place of LaminarFlow's part while the page's script loads it, with a button that reads it without the
	 * script.
	 *
	 * @return void
	 */
	private static function part_to_load() {
		echo '<div class="laminarflow-part" id="laminarflow-part" data-laminarflow-part><div class="laminarflow-canvas">';
		echo '<section class="laminarflow-node" id="laminarflow-next" aria-labelledby="laminarflow-node-next">';
		echo '<h2 class="laminarflow-node-label" id="laminarflow-node-next">';
		self::icon( 'refresh' );
		echo esc_html__( 'LaminarFlow', 'laminarflow' ) . '</h2>';
		echo '<p class="laminarflow-node-value" role="status" data-laminarflow-part-note>' . esc_html__( 'Loading your LaminarFlow status.', 'laminarflow' ) . '</p>';
		echo '<noscript><div class="laminarflow-actions">';
		self::post_button( 'laminarflow_refresh', 'laminarflow_refresh', __( 'Show it', 'laminarflow' ), 'button' );
		echo '</div></noscript>';
		echo '</section></div></div>';
	}

	/**
	 * Prints the score, the next step, what Autopilot fixes, what needs the user, and the account. When the status could
	 * not be read, a message and Try again replace all but the account.
	 *
	 * @param array $connection The connection.
	 * @param array $status     LaminarFlow's status, as Connection::status() gives it.
	 * @return void
	 */
	private static function connected( array $connection, array $status ) {
		if ( $status['ok'] ) {
			self::follow( $status['status'] );
			self::score_node( $status['status'] );
		}
		echo '<div class="laminarflow-canvas">';
		if ( $status['ok'] ) {
			self::flow();
			self::next_node( $status['status'] );
			$card  = self::fixes_card( $status['status'] );
			$lines = self::needs_lines( $status['status'] );
			if ( $card || $lines ) {
				echo '<div class="laminarflow-side">';
				if ( $card ) {
					self::fixes_node( $card );
				}
				if ( $lines ) {
					self::needs_you( $lines, false === $status['status']['account']['verified'] );
				}
				echo '</div>';
			}
		} else {
			echo '<section class="laminarflow-node laminarflow-node-amber" id="laminarflow-next" aria-labelledby="laminarflow-node-next">';
			echo '<h2 class="laminarflow-node-label" id="laminarflow-node-next">';
			self::icon( 'refresh' );
			echo esc_html__( 'LaminarFlow', 'laminarflow' ) . '</h2>';
			echo '<p class="laminarflow-node-value">' . esc_html__( 'Nothing changed on your site.', 'laminarflow' ) . '</p>';
			echo '<p class="laminarflow-node-note">' . esc_html__( 'The plugin could not load your LaminarFlow status just now.', 'laminarflow' ) . '</p>';
			self::para( $status['message'], 'laminarflow-node-note laminarflow-muted' );
			echo '<div class="laminarflow-actions">';
			self::post_button( 'laminarflow_refresh', 'laminarflow_refresh', __( 'Try again', 'laminarflow' ), 'button' );
			echo '</div></section>';
		}
		echo '</div>';
		// Not on a connection without a signing key (kept from a version before 1.5.0): Connect again comes first.
		if ( ! Connection::confirmed() && ! Connection::needs_key() && ! ( isset( $connection['verified'] ) && false === $connection['verified'] ) ) {
			echo '<div class="laminarflow-section" id="laminarflow-allow">';
			self::access_line( 'allow' );
			self::post_button( 'laminarflow_allow', 'laminarflow_allow', __( 'Allow LaminarFlow to change this site', 'laminarflow' ), 'button' );
			echo '</div>';
		}
		self::account( $connection, $status );
	}

	/**
	 * Prints the mark assets/admin.js follows: the fingerprint of the status, and whether LaminarFlow is at work.
	 *
	 * @param array $model LaminarFlow's status.
	 * @return void
	 */
	private static function follow( array $model ) {
		echo '<div hidden data-laminarflow-follow="' . esc_attr( Connection::stamp( $model ) ) . '" data-laminarflow-working="' . esc_attr( Connection::at_work( $model ) ? '1' : '0' ) . '"></div>';
	}

	/**
	 * Prints LaminarFlow's check-up: its score in a ring, the word for it, and when it was checked.
	 *
	 * @param array $model LaminarFlow's status.
	 * @return void
	 */
	private static function score_node( array $model ) {
		// Without a check-up state, the site's own score and time.
		$model_checkup = null !== $model['checkup']['state'];
		$score         = $model_checkup ? $model['checkup']['score'] : $model['site']['score'];
		$at            = $model_checkup ? $model['checkup']['at'] : $model['site']['checked_at'];
		$running       = $model_checkup ? 'running' === $model['checkup']['state'] : $model['site']['working'];
		$grade         = $model_checkup && isset( $model['checkup']['grade'] ) ? (string) $model['checkup']['grade'] : '';
		echo '<section class="laminarflow-summary" id="laminarflow-score" aria-labelledby="laminarflow-node-score">';
		echo '<h2 class="laminarflow-summary-label" id="laminarflow-node-score">' . esc_html__( 'LaminarFlow’s check-up', 'laminarflow' ) . '</h2>';
		if ( null !== $score ) {
			self::ring( (int) $score );
			self::para( $grade, 'laminarflow-grade' );
		} else {
			echo '<p class="laminarflow-score" aria-hidden="true"><svg class="laminarflow-ring" viewBox="0 0 52 52" focusable="false"><circle class="laminarflow-ring-track" cx="26" cy="26" r="22"></circle></svg></p>';
			echo '<p class="laminarflow-grade">' . esc_html( $running ? __( 'Checking now', 'laminarflow' ) : __( 'Not checked yet', 'laminarflow' ) ) . '</p>';
		}
		echo '<div class="laminarflow-summary-notes">';
		if ( null !== $score ) {
			$checked = $at ? strtotime( $at ) : false;
			if ( $checked ) {
				/* translators: %s: when, such as "20 hours ago" or "yesterday". */
				echo '<p class="laminarflow-node-note">' . esc_html( sprintf( __( 'Checked %s.', 'laminarflow' ), self::ago( $checked ) ) ) . '</p>';
			}
		} elseif ( $running ) {
			echo '<p class="laminarflow-node-note">' . esc_html__( 'Its score shows here once Autopilot has read your site.', 'laminarflow' ) . '</p>';
		}
		echo '<p class="laminarflow-node-note laminarflow-muted">' . esc_html__( 'LaminarFlow reads your pages as visitors see them.', 'laminarflow' ) . '</p>';
		echo '</div></section>';
	}

	/**
	 * Prints LaminarFlow's next action in its own words, with its button: a form that acts from here, a link to a finding
	 * of the quick check, or a button that opens LaminarFlow.
	 *
	 * @param array $model LaminarFlow's status.
	 * @return void
	 */
	private static function next_node( array $model ) {
		$next = $model['next'];
		if ( ! $model['model'] ) {
			// A next action of an unknown kind has no words to show.
			$next = array(
				'kind'   => '',
				'tone'   => '',
				'title'  => __( 'Connected to LaminarFlow', 'laminarflow' ),
				'text'   => '',
				'action' => '',
				'link'   => null,
				'count'  => null,
				'date'   => '',
			);
		}
		$tone = self::next_tone( $next, $model );
		$when = self::when( $next );
		echo '<section class="' . esc_attr( 'blue' === $tone ? 'laminarflow-node' : 'laminarflow-node laminarflow-node-' . $tone ) . '" id="laminarflow-next" aria-labelledby="laminarflow-node-next" data-laminarflow-next="' . esc_attr( $next['kind'] ) . '">';
		echo '<h2 class="laminarflow-node-label" id="laminarflow-node-next">';
		self::icon( self::next_icon( $next['kind'], $tone ) );
		echo esc_html( self::next_label( $next ) ) . '</h2>';
		echo '<p class="laminarflow-node-value">' . esc_html( $next['title'] ) . '</p>';
		if ( 'site_down' === $next['kind'] ) {
			self::para( $when, 'laminarflow-node-note laminarflow-node-when' );
		}
		self::para( $next['text'], 'laminarflow-node-note' );
		if ( 'site_down' !== $next['kind'] ) {
			self::para( $when, 'laminarflow-node-note' );
		}
		$reason = isset( $model['connection']['paused_reason'] ) ? (string) $model['connection']['paused_reason'] : '';
		if ( in_array( $next['kind'], array( 'paused', 'resume' ), true ) && 'laminarflow' === $model['connection']['paused_by'] && '' !== $reason ) {
			/* translators: %s: why LaminarFlow paused the changes, in the words of whoever paused them. */
			self::para( sprintf( __( 'Why: %s', 'laminarflow' ), $reason ), 'laminarflow-node-note laminarflow-node-why' );
		}
		// The notes to read, unless LaminarFlow's words mention them.
		$notes = isset( $model['counts']['notes'] ) ? (int) $model['counts']['notes'] : 0;
		if ( $notes > 0 && 'inbox' === $next['link'] && false === stripos( $next['title'] . ' ' . $next['text'], 'note' ) ) {
			self::para(
				sprintf(
					/* translators: %s: how many notes. */
					_n( '%s note to read', '%s notes to read', $notes, 'laminarflow' ),
					number_format_i18n( $notes )
				),
				'laminarflow-node-note laminarflow-muted'
			);
		}
		$reconnect = 'connect_again' === $next['kind'] && '' !== $next['action'];
		if ( 'connect_again' === $next['kind'] ) {
			$said    = isset( $model['connection']['details'] ) ? (string) $model['connection']['details'] : '';
			$details = '';
			if ( '' !== $said ) {
				/* translators: %s: WordPress's own answer, word for word. */
				$details = sprintf( __( 'WordPress said: %s', 'laminarflow' ), $said );
			}
			if ( $reconnect ) {
				$details = trim( $details . ' ' . self::key_details() );
			}
			self::details( $details );
		}
		if ( 'fix' === $next['kind'] ) {
			self::free_first();
			self::check_first();
		}
		echo '<div class="laminarflow-actions">';
		if ( $reconnect ) {
			self::reconnect_form( $next['action'] );
			echo '</div>';
			self::para( __( 'Sends LaminarFlow this connection’s token, the plugin’s version and the box you ticked, nothing else. LaminarFlow calls this site back once to check its address, then gives the plugin a new signing key, which replaces the one before.', 'laminarflow' ), 'laminarflow-node-note laminarflow-muted' );
		} elseif ( 'confirm_address' === $next['kind'] && isset( $next['code'] ) && true === $next['code'] ) {
			echo '</div>';
			self::code_form( '' !== $next['action'] ? $next['action'] : __( 'Confirm', 'laminarflow' ) );
		} elseif ( 'confirm_address' === $next['kind'] && '' !== $next['action'] ) {
			// Sends a new code, or the link again when the account's emails carry no code.
			self::post_button( 'laminarflow_resend', 'laminarflow_resend', $next['action'], 'button' );
			echo '</div>';
		} elseif ( 'owner' === $next['kind'] && isset( $model['owner_only'][0]['type'] ) && in_array( $model['owner_only'][0]['type'], self::fixed_here(), true ) ) {
			echo '<a class="button" href="' . esc_url( '#laminarflow-' . $model['owner_only'][0]['type'] ) . '">' . esc_html__( 'Fix it here, free', 'laminarflow' ) . '</a>';
			echo '</div>';
		} elseif ( 'contact' === $next['link'] && '' !== $next['action'] ) {
			echo '<a class="button" href="' . esc_url( Service::page_url( '/contact' ) ) . '" target="_blank" rel="noopener">' . esc_html( $next['action'] );
			self::glyph( 'external' );
			echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'laminarflow' ) . '</span></a>';
			echo '</div>';
			self::para( __( 'LaminarFlow’s contact page opens in a new tab.', 'laminarflow' ), 'laminarflow-node-note laminarflow-muted' );
		} elseif ( '' !== $next['action'] && null !== $next['link'] ) {
			self::link_button( $next['link'], self::in_laminarflow( $next['action'] ) );
			echo '</div>';
			self::para( isset( $next['uses'] ) ? (string) $next['uses'] : '', 'laminarflow-node-note laminarflow-uses' );
			self::para( self::opens( $next['link'], $next['kind'] ), 'laminarflow-node-note laminarflow-muted' );
		} else {
			self::link_button( 'site', __( 'Open my site in LaminarFlow', 'laminarflow' ) );
			echo '</div>';
		}
		echo '</section>';
	}

	/**
	 * Returns the words of a button that opens LaminarFlow: the action, then the place.
	 *
	 * @param string $action LaminarFlow's words for the action, such as "Answer".
	 * @return string
	 */
	private static function in_laminarflow( $action ) {
		// An action that ends with "in the inbox" names its place.
		$inbox = ' in the inbox';
		if ( strlen( $action ) > strlen( $inbox ) && substr( $action, -strlen( $inbox ) ) === $inbox ) {
			/* translators: %s: the words of an action on LaminarFlow's page, without its place, such as "See them". */
			return sprintf( __( '%s in LaminarFlow’s inbox', 'laminarflow' ), substr( $action, 0, -strlen( $inbox ) ) );
		}
		/* translators: %s: the words of an action on LaminarFlow's page, such as "Answer" or "Fix them". */
		return sprintf( __( '%s in LaminarFlow', 'laminarflow' ), $action );
	}

	/**
	 * Returns the icon of the next action: by its tone when red or green, else by its kind.
	 *
	 * @param string $kind The next action's kind.
	 * @param string $tone Its colour.
	 * @return string
	 */
	private static function next_icon( $kind, $tone ) {
		if ( 'red' === $tone ) {
			return 'alert';
		}
		if ( 'green' === $tone ) {
			return 'check';
		}
		$icons = array(
			'answer'          => 'question',
			'review'          => 'inbox',
			'fix'             => 'sparkle',
			'owner'           => 'person',
			'working'         => 'refresh',
			'checkup'         => 'search',
			'fixes_used'      => 'sparkle',
			'confirm_address' => 'mail',
			'paused'          => 'pause',
			'resume'          => 'pause',
			'connect_again'   => 'link',
			'site_down'       => 'alert',
		);

		return isset( $icons[ $kind ] ) ? $icons[ $kind ] : 'link';
	}

	/**
	 * Returns the label of the next action: Working, Done for now, All good or Next step.
	 *
	 * @param array $next The next action.
	 * @return string
	 */
	private static function next_label( array $next ) {
		if ( 'working' === $next['kind'] ) {
			return __( 'Working', 'laminarflow' );
		}
		if ( 'nothing' === $next['kind'] ) {
			return ! empty( $next['count'] ) ? __( 'Done for now', 'laminarflow' ) : __( 'All good', 'laminarflow' );
		}

		return __( 'Next step', 'laminarflow' );
	}

	/**
	 * Returns the words for the date of the next action, in WordPress's time zone, or an empty string.
	 *
	 * @param array $next The next action.
	 * @return string
	 */
	private static function when( array $next ) {
		$at = isset( $next['date'] ) && '' !== $next['date'] ? strtotime( $next['date'] ) : false;
		if ( ! $at ) {
			return '';
		}
		$day = self::day( $at );
		switch ( $next['kind'] ) {
			case 'site_down':
				/* translators: %s: a date and a time. */
				return sprintf( __( 'Not answering since %s.', 'laminarflow' ), $day . ' ' . self::time_of( $at ) );
			case 'paused':
			case 'resume':
				/* translators: %s: a date. */
				return sprintf( __( 'Paused since %s.', 'laminarflow' ), $day );
			case 'fixes_used':
				/* translators: %s: a date. */
				return sprintf( __( 'Your AI fixes start again on %s.', 'laminarflow' ), $day );
		}

		return '';
	}

	/**
	 * Returns the colour of the next action, from its tone or, without one, from its kind.
	 *
	 * @param array $next  The next action.
	 * @param array $model LaminarFlow's status.
	 * @return string
	 */
	private static function next_tone( array $next, array $model ) {
		$tones = array(
			'stop' => 'red',
			'wait' => 'amber',
			'fix'  => 'amber',
			'run'  => 'blue',
			'ok'   => 'green',
		);
		if ( isset( $next['tone'] ) && isset( $tones[ $next['tone'] ] ) ) {
			return $tones[ $next['tone'] ];
		}
		switch ( $next['kind'] ) {
			case 'connect_again':
			case 'site_down':
				return 'red';
			case 'review':
				return $model['counts']['ready'] > 0 ? 'amber' : 'red';
			case 'checkup':
				return 'failed' === $model['checkup']['state'] ? 'red' : 'amber';
			case 'working':
			case '':
				return 'blue';
			case 'nothing':
				return 'green';
		}

		return 'amber';
	}

	/**
	 * Returns the words that say what a button opens in LaminarFlow and, for "start", what happens there.
	 *
	 * @param string $to   inbox, site, start, choose, plans or account.
	 * @param string $kind The next action's kind, for "start".
	 * @return string
	 */
	private static function opens( $to, $kind = '' ) {
		if ( 'start' === $to ) {
			$starts = array(
				'fix'       => __( 'LaminarFlow opens in a new tab and starts the fix.', 'laminarflow' ),
				'checkup'   => __( 'LaminarFlow opens in a new tab and starts the check-up.', 'laminarflow' ),
				'site_down' => __( 'LaminarFlow opens in a new tab and tries your site again.', 'laminarflow' ),
				'resume'    => __( 'LaminarFlow opens in a new tab and resumes the changes.', 'laminarflow' ),
			);

			return isset( $starts[ $kind ] ) ? $starts[ $kind ] : __( 'LaminarFlow opens in a new tab and does it.', 'laminarflow' );
		}
		$words = array(
			'choose'  => __( 'LaminarFlow opens in a new tab, with the choice in your inbox.', 'laminarflow' ),
			'inbox'   => __( 'Your LaminarFlow inbox opens in a new tab.', 'laminarflow' ),
			'site'    => __( 'Your site’s page in LaminarFlow opens in a new tab.', 'laminarflow' ),
			'plans'   => __( 'LaminarFlow’s plans open in a new tab.', 'laminarflow' ),
			'account' => __( 'Your LaminarFlow account opens in a new tab.', 'laminarflow' ),
		);

		return isset( $words[ $to ] ) ? $words[ $to ] : '';
	}

	/**
	 * Returns the lines of Needs you, without what the next step says: changes not sent, questions, changes ready, notes,
	 * and what only the user or the host can do.
	 *
	 * @param array $model LaminarFlow's status.
	 * @return array[] Each line: title, detail, action, to, dot, tag, count, type.
	 */
	private static function needs_lines( array $model ) {
		$next   = $model['next'];
		$counts = $model['counts'];
		$notes  = isset( $counts['notes'] ) ? (int) $counts['notes'] : 0;
		$stuck  = 'review' === $next['kind'] && ( isset( $next['tone'] ) && '' !== $next['tone'] ? 'stop' === $next['tone'] : 0 === $counts['ready'] && 0 === $notes );
		// The next step says the changes ready when it is about them, or counts them with the questions.
		$ready = ( 'review' === $next['kind'] && ! $stuck )
			|| ( 'answer' === $next['kind'] && null !== $next['count'] && $next['count'] >= $counts['questions'] + $counts['ready'] );
		$lines = array();
		$line  = function ( $title, $detail, $action, $to, $dot, $tag = '', $count = 1, $type = '' ) {
			return array(
				'title'  => $title,
				'detail' => $detail,
				'action' => $action,
				'to'     => $to,
				'dot'    => $dot,
				'tag'    => $tag,
				'count'  => $count,
				'type'   => $type,
			);
		};
		if ( ! $stuck && $counts['stuck'] > 0 ) {
			$lines[] = $line(
				/* translators: %s: how many changes. */
				sprintf( _n( '%s change could not be sent', '%s changes could not be sent', $counts['stuck'], 'laminarflow' ), number_format_i18n( $counts['stuck'] ) ),
				_n( 'It is not on your site. The inbox says why.', 'They are not on your site. The inbox says why.', $counts['stuck'], 'laminarflow' ),
				__( 'See them in the inbox', 'laminarflow' ),
				'inbox',
				'red'
			);
		}
		if ( 'answer' !== $next['kind'] && $counts['questions'] > 0 ) {
			$listed = isset( $model['questions'] ) && is_array( $model['questions'] ) ? array_slice( $model['questions'], 0, $counts['questions'] ) : array();
			foreach ( $listed as $question ) {
				$lines[] = $line( '' !== $question['question'] ? $question['question'] : __( 'What should this say now?', 'laminarflow' ), $question['title'], __( 'Answer', 'laminarflow' ), 'inbox', 'amber' );
			}
			if ( $counts['questions'] > count( $listed ) ) {
				$lines[] = $line(
					/* translators: %s: how many questions. */
					sprintf( _n( 'LaminarFlow has %s question for you', 'LaminarFlow has %s questions for you in all', $counts['questions'], 'laminarflow' ), number_format_i18n( $counts['questions'] ) ),
					'',
					__( 'Answer', 'laminarflow' ),
					'inbox',
					'amber',
					'',
					$counts['questions'] - count( $listed )
				);
			}
		}
		if ( ! $ready && $counts['ready'] > 0 ) {
			$lines[] = $line(
				/* translators: %s: how many changes. */
				sprintf( _n( '%s change ready', '%s changes ready', $counts['ready'], 'laminarflow' ), number_format_i18n( $counts['ready'] ) ),
				__( 'Your site changes only as you approve or choose in LaminarFlow.', 'laminarflow' ),
				__( 'Review and approve', 'laminarflow' ),
				'inbox',
				'amber'
			);
		}
		// A next step that leads to the inbox says the notes itself.
		if ( ! $ready && 'inbox' !== $next['link'] && $notes > 0 ) {
			$lines[] = $line(
				/* translators: %s: how many notes. */
				sprintf( _n( '%s note to read', '%s notes to read', $notes, 'laminarflow' ), number_format_i18n( $notes ) ),
				1 === $notes ? __( 'Autopilot could not do this one itself: the note says what to do in WordPress.', 'laminarflow' ) : __( 'Autopilot could not do these itself: each note says what to do in WordPress.', 'laminarflow' ),
				1 === $notes ? __( 'Read the note', 'laminarflow' ) : __( 'Read the notes', 'laminarflow' ),
				'inbox',
				''
			);
		}
		// The next step names the first one.
		$owners = 'owner' === $next['kind'] ? array_slice( $model['owner_only'], 1 ) : $model['owner_only'];
		foreach ( $owners as $owner ) {
			$to      = isset( $owner['link'] ) && in_array( $owner['link'], Connection::LINKS, true ) ? $owner['link'] : 'site';
			$button  = isset( $owner['button'] ) && '' !== $owner['button'] && 'site' !== $to ? $owner['button'] : __( 'See what to do', 'laminarflow' );
			$lines[] = $line( $owner['title'], $owner['action'], $button, $to, 'amber', 'host' === $owner['who'] ? __( 'Needs your host', 'laminarflow' ) : '', 1, isset( $owner['type'] ) ? $owner['type'] : '' );
		}
		$more = (int) $counts['owner'] - ( 'owner' === $next['kind'] ? 1 : 0 ) - count( $owners );
		if ( $more > 0 ) {
			$lines[] = $line(
				/* translators: %s: how many things. */
				sprintf( _n( 'LaminarFlow lists %s thing only you or your host can do', 'LaminarFlow lists %s things only you or your host can do', (int) $counts['owner'], 'laminarflow' ), number_format_i18n( (int) $counts['owner'] ) ),
				'',
				__( 'See what to do', 'laminarflow' ),
				'site',
				'amber',
				'',
				$more
			);
		}
		return $lines;
	}

	/**
	 * Prints Needs you: its count and its lines, each with a link to a finding here or a button that opens LaminarFlow. An
	 * account whose address is not confirmed gets a line about it instead of those buttons.
	 *
	 * @param array[] $lines      The lines of needs_lines().
	 * @param bool    $unverified Whether the account's address is not confirmed.
	 * @return void
	 */
	private static function needs_you( array $lines, $unverified = false ) {
		echo '<section class="laminarflow-node laminarflow-needs laminarflow-node-amber" id="laminarflow-needs" aria-labelledby="laminarflow-needs-title">';
		echo '<h2 class="laminarflow-node-label" id="laminarflow-needs-title">';
		self::icon( 'person' );
		echo esc_html__( 'Needs you', 'laminarflow' ) . ' <span class="laminarflow-count">' . esc_html( number_format_i18n( array_sum( array_column( $lines, 'count' ) ) ) ) . '</span></h2>';
		echo '<ul class="laminarflow-needs-list">';
		foreach ( $lines as $item ) {
			$here = in_array( $item['type'], self::fixed_here(), true );
			echo '<li' . ( '' !== $item['type'] ? ' data-laminarflow-type="' . esc_attr( $item['type'] ) . '"' : '' ) . '><span class="' . esc_attr( 'laminarflow-dot' . ( '' !== $item['dot'] ? ' laminarflow-dot-' . $item['dot'] : '' ) ) . '" aria-hidden="true"></span><span class="laminarflow-needs-text"><span class="laminarflow-needs-title">' . esc_html( $item['title'] ) . '</span>';
			if ( '' !== $item['detail'] ) {
				echo ' <span class="laminarflow-muted">' . esc_html( $item['detail'] ) . '</span>';
			}
			echo '</span> <span class="laminarflow-needs-acts">';
			if ( '' !== $item['tag'] ) {
				echo '<span class="laminarflow-tag laminarflow-tag-amber">' . esc_html( $item['tag'] ) . '</span> ';
			}
			if ( $here ) {
				echo '<a class="button" href="' . esc_url( '#laminarflow-' . $item['type'] ) . '">' . esc_html__( 'Fix it here, free', 'laminarflow' ) . '</a>';
			} elseif ( ! $unverified ) {
				self::link_button( $item['to'], self::in_laminarflow( $item['action'] ) );
			}
			echo '</span></li>';
		}
		if ( $unverified ) {
			echo '<li class="laminarflow-needs-first"><span aria-hidden="true"></span><span class="laminarflow-muted">' . esc_html__( 'Confirm your email first: then LaminarFlow shows what to do.', 'laminarflow' ) . '</span></li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Returns the issues Autopilot can fix, as the status gives them, or null when the next step is Fix or Working, or when
	 * every one of them has a fix here.
	 *
	 * @param array $model LaminarFlow's status.
	 * @return array|null The card, or null.
	 */
	private static function fixes_card( array $model ) {
		$card = isset( $model['fixes'] ) && is_array( $model['fixes'] ) ? $model['fixes'] : null;
		if ( ! $card || 'fix' === $model['next']['kind'] || 'working' === $model['next']['kind'] ) {
			return null;
		}
		$issues  = isset( $card['issues'] ) && is_array( $card['issues'] ) ? $card['issues'] : array();
		$here    = self::fixed_here();
		$offered = array_filter(
			$issues,
			static function ( $issue ) use ( $here ) {
				return ! in_array( (string) $issue['type'], $here, true );
			}
		);
		$more    = ( isset( $card['count'] ) ? (int) $card['count'] : 0 ) - count( $issues );

		return $offered || $more > 0 ? $card : null;
	}

	/**
	 * Returns the kinds of finding with a fix this user may make here.
	 *
	 * @return string[]
	 */
	private static function fixed_here() {
		$result = Checkup::result();
		$types  = array();
		foreach ( $result ? $result['findings'] : array() as $finding ) {
			if ( self::has_fix( $finding ) ) {
				$types[] = (string) $finding['type'];
			}
		}

		return $types;
	}

	/**
	 * Whether a finding has an item, or a setting, this user may change here.
	 *
	 * @param array $finding The finding.
	 * @return bool
	 */
	private static function has_fix( array $finding ) {
		$data  = isset( $finding['data'] ) && is_array( $finding['data'] ) ? $finding['data'] : array();
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
		switch ( $finding['type'] ) {
			case 'search_engines_off':
				return current_user_can( 'manage_options' ) && ! Fixes::coming_soon();
			case 'copyright':
				foreach ( isset( $data['places'] ) && is_array( $data['places'] ) ? $data['places'] : array() as $place ) {
					if ( isset( $place['kind'], $place['id'] ) && Theme_Places::may_change( (string) $place['kind'], (string) $place['id'] ) ) {
						return true;
					}
				}
				return false;
			case 'missing_heading':
				foreach ( $items as $item ) {
					if ( ! empty( $item['h2'] ) && current_user_can( 'edit_post', (int) $item['id'] ) ) {
						return true;
					}
				}
				return false;
			case 'images_without_alt':
				foreach ( $items as $item ) {
					if ( self::may_describe_photo( $item ) ) {
						return true;
					}
				}
				return false;
			case 'missing_description':
				foreach ( $items as $item ) {
					if ( self::may_describe_page( $item, $data ) ) {
						return true;
					}
				}
				return false;
			case 'broken_links':
				foreach ( $items as $item ) {
					if ( isset( $item['place']['kind'] ) ? Theme_Places::may_change( (string) $item['place']['kind'], (string) $item['place']['id'] ) : self::may_change_link( $item ) ) {
						return true;
					}
				}
				return false;
		}

		return false;
	}

	/**
	 * Prints links to the findings this user may fix here; nothing when there are none.
	 *
	 * @return void
	 */
	private static function free_first() {
		$result = Checkup::result();
		$here   = self::fixed_here();
		$links  = array();
		foreach ( $result ? $result['findings'] : array() as $finding ) {
			if ( in_array( $finding['type'], $here, true ) ) {
				$links[] = '<a href="' . esc_url( '#laminarflow-' . $finding['type'] ) . '">' . esc_html( self::finding_title( $finding ) ) . '</a>';
			}
		}
		if ( $links ) {
			echo '<p class="laminarflow-node-note laminarflow-free-first">' . esc_html__( 'Free, in the quick check:', 'laminarflow' ) . ' ' . wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => true ) ) ) . '</p>';
		}
	}

	/**
	 * Prints what the quick check does, while it has not run.
	 *
	 * @return void
	 */
	private static function check_first() {
		if ( ! Checkup::result() ) {
			self::para( __( 'Check my site, above, finds dead links, missing descriptions and the footer year, and fixes them here free.', 'laminarflow' ), 'laminarflow-node-note' );
		}
	}

	/**
	 * Prints the issues Autopilot can fix, those with a fix here first, with the button that opens LaminarFlow.
	 *
	 * @param array $card The card of fixes_card().
	 * @return void
	 */
	private static function fixes_node( array $card ) {
		echo '<section class="laminarflow-node laminarflow-fixes" id="laminarflow-fixes" aria-labelledby="laminarflow-fixes-title">';
		echo '<h2 class="laminarflow-node-label" id="laminarflow-fixes-title">';
		self::icon( 'sparkle' );
		echo esc_html( '' !== $card['label'] ? $card['label'] : __( 'Autopilot can also fix', 'laminarflow' ) );
		// The count leaves out the issues with a fix here.
		$here    = self::fixed_here();
		$free    = count(
			array_filter(
				isset( $card['issues'] ) && is_array( $card['issues'] ) ? $card['issues'] : array(),
				static function ( $issue ) use ( $here ) {
					return in_array( (string) $issue['type'], $here, true );
				}
			)
		);
		$offered = ( isset( $card['count'] ) ? (int) $card['count'] : 0 ) - $free;
		if ( $offered > 0 ) {
			echo ' <span class="laminarflow-count">' . esc_html( number_format_i18n( $offered ) ) . '</span>';
		}
		echo '</h2>';
		if ( $free > 0 ) {
			// LaminarFlow's words and cost include those issues: other words, and a button that only opens the site's page.
			self::para( __( 'What the quick check fixes free comes first. For the rest, your site changes only as you approve or choose in LaminarFlow.', 'laminarflow' ), 'laminarflow-node-note' );
			self::fix_lines( $card, 'laminarflow-needs-list laminarflow-fixes-list' );
			echo '<div class="laminarflow-fixes-go">';
			self::link_button( 'site', __( 'See the rest in LaminarFlow', 'laminarflow' ) );
			echo '</div></section>';
			return;
		}
		self::para( $card['words'], 'laminarflow-node-note' );
		self::check_first();
		self::fix_lines( $card, 'laminarflow-needs-list laminarflow-fixes-list' );
		if ( '' !== $card['action'] ) {
			echo '<div class="laminarflow-fixes-go">';
			self::link_button( isset( $card['link'] ) ? $card['link'] : 'site', self::in_laminarflow( $card['action'] ) );
			if ( '' !== $card['uses'] ) {
				/* translators: %s: how many AI fixes it may use, in LaminarFlow's words, such as "uses up to 3 of your 23 AI fixes". */
				echo ' <span class="laminarflow-muted laminarflow-uses">' . esc_html( sprintf( __( 'It %s.', 'laminarflow' ), $card['uses'] ) ) . '</span>';
			}
			echo '</div>';
		}
		echo '</section>';
	}

	/**
	 * Prints a line for each issue, those with a fix here first and linked to their finding, then how many LaminarFlow lists.
	 *
	 * @param array  $card      The card of fixes_card().
	 * @param string $css_class The list's classes.
	 * @return void
	 */
	private static function fix_lines( array $card, $css_class ) {
		$issues = isset( $card['issues'] ) && is_array( $card['issues'] ) ? $card['issues'] : array();
		if ( ! $issues ) {
			return;
		}
		echo '<ul class="' . esc_attr( $css_class ) . '">';
		$here = self::fixed_here();
		$free = array();
		$rest = array();
		foreach ( $issues as $issue ) {
			if ( in_array( (string) $issue['type'], $here, true ) ) {
				$free[] = $issue;
			} else {
				$rest[] = $issue;
			}
		}
		foreach ( array_merge( $free, $rest ) as $issue ) {
			echo '<li' . ( '' !== $issue['type'] ? ' data-laminarflow-type="' . esc_attr( $issue['type'] ) . '"' : '' ) . '><span class="laminarflow-dot laminarflow-dot-blue" aria-hidden="true"></span><span class="laminarflow-needs-text"><span class="laminarflow-needs-title">' . esc_html( $issue['title'] ) . '</span></span>';
			if ( in_array( (string) $issue['type'], $here, true ) ) {
				echo ' <span class="laminarflow-needs-acts"><a class="button laminarflow-here" href="' . esc_url( '#laminarflow-' . $issue['type'] ) . '">' . esc_html__( 'Fix it here, free', 'laminarflow' ) . '</a></span>';
			}
			echo '</li>';
		}
		$all = isset( $card['count'] ) ? (int) $card['count'] : 0;
		if ( $all > count( $issues ) ) {
			/* translators: %s: how many issues. */
			echo '<li><span class="laminarflow-dot laminarflow-dot-blue" aria-hidden="true"></span><span class="laminarflow-needs-text laminarflow-muted">' . esc_html( sprintf( __( 'LaminarFlow lists %s in all.', 'laminarflow' ), number_format_i18n( $all ) ) ) . '</span></li>';
		}
		echo '</ul>';
	}

	/**
	 * Prints the account: its address, Plans and My account, the plan, the author of the articles, Refresh and Disconnect.
	 *
	 * @param array $connection The connection.
	 * @param array $status     LaminarFlow's status.
	 * @return void
	 */
	private static function account( array $connection, array $status ) {
		$email = (string) $connection['email'];
		echo '<section class="laminarflow-section laminarflow-account" id="laminarflow-account" aria-labelledby="laminarflow-account-title">';
		echo '<h2 class="laminarflow-h2" id="laminarflow-account-title">' . esc_html__( 'Your LaminarFlow account', 'laminarflow' ) . '</h2>';
		echo '<div class="laminarflow-account-card"><div class="laminarflow-account-main"><div class="laminarflow-account-who">';
		// assets/admin.css draws the first letter from the attribute.
		echo '<span class="laminarflow-avatar" data-initial="' . esc_attr( substr( $email, 0, 1 ) ) . '" aria-hidden="true"></span>';
		echo '<p class="laminarflow-account-email">' . esc_html( $email ) . '</p>';
		$unverified = $status['ok'] && false === $status['status']['account']['verified'];
		if ( ! $unverified ) {
			echo '<div class="laminarflow-account-buttons">';
			self::link_button( 'plans', __( 'Plans', 'laminarflow' ) );
			self::link_button( 'account', __( 'My account', 'laminarflow' ) );
			echo '</div>';
		}
		echo '</div>';
		// When the status could not be read, the plan of the last one.
		$plan = $status['ok'] ? $status['status']['plan'] : ( isset( $status['plan'] ) && is_array( $status['plan'] ) ? $status['plan'] : null );
		if ( $plan && '' !== $plan['name'] ) {
			self::plan_box( $plan, $unverified );
		}
		self::works_as();
		echo '<form class="laminarflow-form laminarflow-author" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="laminarflow_author">';
		self::nonce( 'laminarflow_author' );
		self::para( __( 'For Autopilot’s articles (a service):', 'laminarflow' ), 'laminarflow-muted' );
		self::author_field( Connection::author() );
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save', 'laminarflow' ) . '</button></p></form>';
		echo '</div><div class="laminarflow-account-foot">';
		echo '<div class="laminarflow-read">';
		if ( $status['ok'] ) {
			self::post_button( 'laminarflow_refresh', 'laminarflow_refresh', __( 'Refresh', 'laminarflow' ), 'button laminarflow-icon-button', array(), 'refresh' );
		}
		if ( $status['ok'] && $status['read_at'] ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: when, such as "3 minutes ago" or "just now". */
					__( 'Read from LaminarFlow %s.', 'laminarflow' ),
					self::ago( (int) $status['read_at'] )
				)
			) . '</p>';
		}
		echo '</div>';
		$label = __( 'Disconnect', 'laminarflow' );
		echo '<div class="laminarflow-danger"><details class="laminarflow-disconnect" id="laminarflow-disconnect"><summary class="button laminarflow-button-delete">' . esc_html( $label ) . '</summary>';
		echo '<div class="laminarflow-disconnect-ask" role="group" aria-label="' . esc_attr__( 'Disconnect this site', 'laminarflow' ) . '">';
		// A connection kept from a version before 1.5.0 has no signing key until Connect again: there is none to delete.
		$ends = Connection::needs_key()
			? __( 'The plugin deletes the connection here at once, then tells LaminarFlow. This connection has no signing key, so the plugin refuses every request of LaminarFlow already. Your site stays in your LaminarFlow account.', 'laminarflow' )
			: __( 'The plugin deletes the connection and the key LaminarFlow signs its requests with here at once, so this site refuses them, then tells LaminarFlow. Your site stays in your LaminarFlow account.', 'laminarflow' );
		echo '<p><strong>' . esc_html__( 'Disconnect this site?', 'laminarflow' ) . '</strong> ' . esc_html( $ends ) . '</p>';
		self::post_button( 'laminarflow_disconnect', 'laminarflow_disconnect', __( 'Yes, disconnect', 'laminarflow' ), 'button laminarflow-button-delete' );
		echo '</div></details></div></div></div></section>';
	}

	/**
	 * Prints how LaminarFlow reaches this site, and what it may read and change.
	 *
	 * @return void
	 */
	private static function works_as() {
		self::para( self::key_details(), 'laminarflow-muted laminarflow-works-as' );
	}

	/**
	 * Prints the choice of the author of the articles, among the users who may publish posts.
	 *
	 * @param int $selected The user chosen, or 0.
	 * @return void
	 */
	private static function author_field( $selected ) {
		echo '<p><label for="laminarflow-author">' . esc_html__( 'Author of articles', 'laminarflow' ) . '</label> ';
		wp_dropdown_users(
			array(
				'id'                => 'laminarflow-author',
				'name'              => 'author',
				'capability'        => array( 'publish_posts' ),
				'selected'          => (int) $selected,
				'show_option_none'  => $selected > 0 ? '' : __( 'Choose a user', 'laminarflow' ),
				'option_none_value' => '0',
			)
		);
		echo '</p>';
		self::para( __( 'Articles you approve or choose in LaminarFlow arrive here as drafts under this user’s name: LaminarFlow cannot publish, you publish them in WordPress.', 'laminarflow' ), 'laminarflow-muted' );
	}

	/**
	 * Prints the plan's name with the AI fixes left, that the trial ended, or that it starts once the address is confirmed.
	 *
	 * @param array $plan       The plan of the status.
	 * @param bool  $unverified Whether the account's address is not confirmed.
	 * @return void
	 */
	private static function plan_box( array $plan, $unverified = false ) {
		// A trial without AI fixes left shows as ended.
		$used = $plan['trial'] && ! $unverified && empty( $plan['pending'] ) && (int) $plan['trial']['fixes_left'] < 1;
		echo '<div class="laminarflow-plan"><p class="laminarflow-plan-head">' . esc_html__( 'Plan', 'laminarflow' ) . ' <span class="laminarflow-plan-badge">' . esc_html( $used ? __( 'Free plan', 'laminarflow' ) : $plan['name'] ) . '</span></p>';
		if ( $used ) {
			echo '<p class="laminarflow-plan-left">' . esc_html__( 'Your free trial has ended: AI fixes come with a paid plan.', 'laminarflow' ) . '</p>';
		} elseif ( $plan['trial'] ) {
			$ends = strtotime( $plan['trial']['ends_at'] );
			$left = (int) $plan['trial']['fixes_left'];
			echo '<p class="laminarflow-plan-left">' . wp_kses(
				sprintf(
					/* translators: 1: how many AI fixes are left, 2: a date. */
					_n( '%1$s AI fix left until %2$s.', '%1$s AI fixes left until %2$s.', $left, 'laminarflow' ),
					'<strong>' . esc_html( number_format_i18n( $left ) ) . '</strong>',
					esc_html( $ends ? self::day( $ends ) : (string) $plan['trial']['ends_at'] )
				),
				array( 'strong' => array() )
			) . '</p>';
		} elseif ( null !== $plan['fixes_left'] ) {
			$left = (int) $plan['fixes_left'];
			echo '<p class="laminarflow-plan-left">' . wp_kses(
				sprintf(
					/* translators: %s: how many AI fixes are left. */
					_n( '%s AI fix left this month.', '%s AI fixes left this month.', $left, 'laminarflow' ),
					'<strong>' . esc_html( number_format_i18n( $left ) ) . '</strong>'
				),
				array( 'strong' => array() )
			) . '</p>';
		} elseif ( $unverified && null === $plan['fixes_left'] && ! empty( $plan['pending'] ) ) {
			echo '<p class="laminarflow-plan-left">' . esc_html__( 'It starts once you confirm your email.', 'laminarflow' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Returns a user's display name, or the login when it is empty.
	 *
	 * @param \WP_User $user The user.
	 * @return string
	 */
	private static function user_name( \WP_User $user ) {
		$name = trim( wp_strip_all_tags( (string) $user->display_name ) );

		return '' !== $name ? $name : (string) $user->user_login;
	}

	/**
	 * Returns the words about the signing key and what LaminarFlow may read and change with it.
	 *
	 * @return string
	 */
	private static function key_details() {
		return __( 'The plugin makes no WordPress user, no role and no application password for LaminarFlow, and sends it nothing that signs in to WordPress. LaminarFlow makes a signing key for this site and gives it to the plugin once, when the site is connected: the key works for nothing else in WordPress (no login, no admin screen, none of WordPress’s other routes).', 'laminarflow' ) . ' ' . __( 'Inside WordPress, LaminarFlow reads and changes this site only through this plugin’s own routes, each request signed with that key, and only as written here. It reads your published posts, pages and products without a password as WordPress stores them (also where a membership plugin hides them from visitors), the status alone of one that is not published, the posts it added, the files of your media library (address, alt text, title, caption, sizes), your categories and tags, your site’s name, tagline, addresses and list of REST namespaces and whether it has products, what your home page shows and the IDs of your own pages (home, blog, privacy policy, shop), and this plugin’s version with your SEO plugin’s name and version and the display name of the author of articles. Once you confirm your LaminarFlow account here, and only as you approve or choose in LaminarFlow: in your published posts, pages and products without a password, but not your home page, blog, privacy policy or shop pages, it may change words (a title and a product’s short description too), an alt text, the words of a title attribute and a link’s address, take out a link (its words kept) or a paragraph, list item or heading of text, and put back what its own change replaced. It leaves alone shortcodes and what they hold, buttons, covers and other plugins’ blocks, what a page builder made and any text WordPress’s KSES filter would change. It may also save descriptions for search engines (and remove one it added) and alt texts in the media library as plain text, and add posts under the author you choose here, always as drafts: it cannot publish a post, you publish it in WordPress. Every text is saved through WordPress’s KSES filter, as for a user who may not save code. The plugin’s routes change no status, address, author or publication date of existing content, no menu, widget, footer, theme, setting, price or stock, delete no post, page or file, and manage no user, plugin, theme or comment. You decide: LaminarFlow changes this site only as you approve or choose there, nothing is changed until you confirm your account here, and Disconnect deletes the key at once.', 'laminarflow' );
	}

	/**
	 * Prints the layer in which assets/admin.js draws the lines between the nodes of a canvas.
	 *
	 * @return void
	 */
	private static function flow() {
		echo '<svg class="laminarflow-lines" aria-hidden="true" focusable="false" data-laminarflow-lines></svg>';
	}

	/**
	 * Prints an icon in its tile, drawn by assets/admin.css.
	 *
	 * @param string $name The icon's name in assets/admin.css.
	 * @param string $tone amber, red, green, or an empty string.
	 * @return void
	 */
	private static function icon( $name, $tone = '' ) {
		echo '<span class="' . esc_attr( 'laminarflow-icon laminarflow-i-' . $name . ( '' !== $tone ? ' laminarflow-tone-' . $tone : '' ) ) . '" aria-hidden="true"></span>';
	}

	/**
	 * Prints a small icon without a tile.
	 *
	 * @param string $name The icon's name in assets/admin.css.
	 * @return void
	 */
	private static function glyph( $name ) {
		echo '<span class="' . esc_attr( 'laminarflow-glyph laminarflow-i-' . $name ) . '" aria-hidden="true"></span>';
	}

	/**
	 * Prints a score in its ring, with "/100" for screen readers.
	 *
	 * @param int $score The score, from 0 to 100.
	 * @return void
	 */
	private static function ring( $score ) {
		$score  = max( 0, min( 100, (int) $score ) );
		$around = 2 * M_PI * 22;
		echo '<p class="' . esc_attr( 'laminarflow-score laminarflow-tone-' . self::score_tone( $score ) ) . '">';
		echo '<svg class="laminarflow-ring" viewBox="0 0 52 52" aria-hidden="true" focusable="false"><circle class="laminarflow-ring-track" cx="26" cy="26" r="22"></circle>';
		echo '<circle class="laminarflow-ring-value" cx="26" cy="26" r="22" stroke-dasharray="' . esc_attr( sprintf( '%.2F %.2F', $around * $score / 100, $around ) ) . '"></circle></svg>';
		echo '<span class="laminarflow-score-number">' . esc_html( (string) $score ) . '</span><span class="laminarflow-score-of screen-reader-text">/100</span></p>';
	}

	/**
	 * Prints the form that starts or continues a check-up.
	 *
	 * @param string $label     The button's words.
	 * @param bool   $primary   Whether it is a primary button.
	 * @param bool   $continues Whether it continues the one under way.
	 * @return void
	 */
	private static function checkup_form( $label, $primary, $continues ) {
		echo '<form class="laminarflow-actions" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-laminarflow-checkup>';
		echo '<input type="hidden" name="action" value="laminarflow_checkup">';
		if ( $continues ) {
			echo '<input type="hidden" name="continue" value="1">';
		}
		self::nonce( 'laminarflow_checkup' );
		echo '<button type="submit" class="' . esc_attr( $primary ? 'button button-primary' : 'button' ) . '"' . ( $primary ? ' data-laminarflow-cta' : '' ) . '>' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Prints, in full view beside a button that connects the site or lets LaminarFlow change it, the one sentence that
	 * says what LaminarFlow can then read and change here through the plugin's routes, and how to end it. The Details
	 * fold (key_fold()) holds the whole list.
	 *
	 * @param string $at Where it is printed: "connect" (a sign-up, Connect again), "code" (the code of a sign-up, which
	 *                   also confirms the account here), "typed" (Try again once that code was typed), "again" (Connect
	 *                   again on a connection already confirmed here), "confirm" (the account's code on a connected
	 *                   site) or "allow".
	 * @return void
	 */
	private static function access_line( $at ) {
		if ( 'code' === $at ) {
			$line = __( 'Typing this code connects your site and confirms your account here: through this plugin, LaminarFlow can then read your published content and media library and, as you approve or choose there, change words, links, alt texts and search descriptions in it and add draft posts, nothing else in WordPress, until you click Disconnect.', 'laminarflow' );
		} elseif ( 'typed' === $at ) {
			$line = __( 'The code you typed confirms your account here: once connected, LaminarFlow can read your published content and media library through this plugin and, as you approve or choose there, change words, links, alt texts and search descriptions in it and add draft posts, nothing else in WordPress, until you click Disconnect.', 'laminarflow' );
		} elseif ( 'again' === $at ) {
			$line = __( 'Once connected again, LaminarFlow can read your published content and media library through this plugin and, as you approve or choose there, change words, links, alt texts and search descriptions in it and add draft posts, nothing else in WordPress, until you click Disconnect.', 'laminarflow' );
		} elseif ( 'confirm' === $at ) {
			$line = __( 'Typing this code confirms your account here: through this plugin, LaminarFlow, which already reads your published content and media library, can then change words, links, alt texts and search descriptions in it and add draft posts, as you approve or choose there, nothing else in WordPress, until you click Disconnect.', 'laminarflow' );
		} elseif ( 'allow' === $at ) {
			$line = __( 'LaminarFlow only reads your published content and media library until you allow more: through this plugin it can then, as you approve or choose there, change words, links, alt texts and search descriptions in it and add draft posts, nothing else in WordPress, until you click Disconnect.', 'laminarflow' );
		} else {
			$line = __( 'Once connected, LaminarFlow can read your published content and media library through this plugin and, once you confirm your account here and as you approve or choose there, change words, links, alt texts and search descriptions in it and add draft posts, nothing else in WordPress, until you click Disconnect.', 'laminarflow' );
		}
		echo '<p class="laminarflow-access" data-laminarflow-access="' . esc_attr( $at ) . '">' . esc_html( $line ) . '</p>';
	}

	/**
	 * Prints the Details fold about the signing key and what LaminarFlow may read and change.
	 *
	 * @param string $after One more sentence, or an empty string.
	 * @return void
	 */
	private static function key_fold( $after ) {
		echo '<details class="laminarflow-details"><summary>' . esc_html__( 'Details', 'laminarflow' ) . '</summary><p>' . esc_html( trim( self::key_details() . ' ' . $after ) ) . '</p></details>';
	}

	// ------------------------------------------------------------------------------------------------- findings

	/**
	 * Prints what could not be checked, the findings, the posts made with a page builder, and the checks that passed.
	 *
	 * @param array $result The last check-up.
	 * @return void
	 */
	private static function findings( array $result ) {
		echo '<h2 class="laminarflow-h2" id="laminarflow-found">' . esc_html__( 'What the quick check found', 'laminarflow' );
		// A stored result may hold a kind that has no title: it is neither counted nor listed.
		$titled = count( array_filter( array_map( array( self::class, 'finding_title' ), $result['findings'] ), 'strlen' ) );
		if ( $titled > 0 ) {
			echo ' <span class="laminarflow-count">' . esc_html( number_format_i18n( $titled ) ) . '</span>';
		}
		echo '</h2>';
		echo '<p class="laminarflow-node-note laminarflow-muted" data-laminarflow-scope>' . esc_html__( 'The quick check reads your pages, posts and products, your menus, widgets, footer and synced patterns, and the links within your site.', 'laminarflow' ) . '</p>';
		if ( ! $result['findings'] ) {
			echo '<p class="laminarflow-all-good"><span class="laminarflow-dot laminarflow-dot-green" aria-hidden="true"></span>' . esc_html__( 'Nothing to fix in what was checked.', 'laminarflow' ) . '</p>';
		}
		self::unchecked( $result );
		echo '<div class="laminarflow-findings">';
		foreach ( $result['findings'] as $finding ) {
			if ( '' === self::finding_title( $finding ) ) {
				continue;
			}
			$tone = self::tone( $finding );
			$who  = self::who_fixes( $finding );
			echo '<details class="laminarflow-finding laminarflow-tone-' . esc_attr( $tone ) . '" id="' . esc_attr( 'laminarflow-' . $finding['type'] ) . '" data-laminarflow-type="' . esc_attr( $finding['type'] ) . '">';
			echo '<summary><span class="laminarflow-dot laminarflow-dot-' . esc_attr( $tone ) . '" aria-hidden="true"></span>';
			echo '<span class="laminarflow-finding-head"><span class="laminarflow-finding-title" data-laminarflow-title>' . esc_html( self::finding_title( $finding ) ) . '</span> ';
			echo '<span class="laminarflow-finding-level" data-laminarflow-level>' . esc_html( '' !== $who['line'] ? self::level( $finding ) . ', ' . $who['line'] : self::level( $finding ) ) . '</span></span>';
			if ( '' !== $who['tag'] ) {
				echo ' <span class="laminarflow-tag laminarflow-tag-amber">' . esc_html( $who['tag'] ) . '</span>';
			}
			echo '</summary><div class="laminarflow-finding-body">';
			self::finding_body( $finding );
			echo '</div></details>';
		}
		echo '</div>';
		self::builder_row( $result );

		self::passed( $result );
	}

	/**
	 * Prints the row of the posts made with a page builder; nothing when there are none.
	 *
	 * @param array $result The last check-up.
	 * @return void
	 */
	private static function builder_row( array $result ) {
		$count = isset( $result['builder']['count'] ) ? (int) $result['builder']['count'] : 0;
		$items = isset( $result['builder']['items'] ) && is_array( $result['builder']['items'] ) ? $result['builder']['items'] : array();
		if ( $count < 1 ) {
			return;
		}
		$names = array();
		foreach ( $items as $item ) {
			$names[ isset( $item['builder'] ) ? (string) $item['builder'] : '' ] = true;
		}
		$name  = 1 === count( $names ) && '' !== (string) key( $names ) ? (string) key( $names ) : __( 'a page builder', 'laminarflow' );
		$title = sprintf(
			/* translators: 1: how many pages and posts, 2: the page builder's name, such as "Elementor", or "a page builder". */
			_n( '%1$s page is made with %2$s', '%1$s pages are made with %2$s', $count, 'laminarflow' ),
			number_format_i18n( $count ),
			$name
		);
		self::builder_details( $title, Fixes::builder_line( $count ), $items );
	}

	/**
	 * Prints a row of posts made with a page builder: its title, its line, and the posts folded under it.
	 *
	 * @param string $title Its title.
	 * @param string $line  Its one line.
	 * @param array  $items The posts (id, type, title, builder), or none.
	 * @return void
	 */
	private static function builder_details( $title, $line, array $items ) {
		echo '<details class="laminarflow-finding laminarflow-tone-grey" id="laminarflow-builder_pages" data-laminarflow-type="builder_pages" data-laminarflow-builder>';
		echo '<summary><span class="laminarflow-dot laminarflow-dot-grey" aria-hidden="true"></span>';
		echo '<span class="laminarflow-finding-head"><span class="laminarflow-finding-title" data-laminarflow-title>' . esc_html( $title ) . '</span> ';
		echo '<span class="laminarflow-finding-level" data-laminarflow-level data-laminarflow-builder-line>' . esc_html( $line ) . '</span></span>';
		echo '</summary><div class="laminarflow-finding-body">';
		if ( ! $items ) {
			self::para( $line, 'laminarflow-muted' );
		}
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['id'], $item['title'] ) ) {
				self::post_line( (int) $item['id'], $item, isset( $item['builder'] ) ? (string) $item['builder'] : '' );
			}
		}
		echo '</div></details>';
	}

	/**
	 * Returns how much a finding matters, in words.
	 *
	 * @param array $finding The finding.
	 * @return string
	 */
	private static function level( array $finding ) {
		$severity = (int) $finding['severity'];
		if ( $severity >= Checkup::HIGH ) {
			return __( 'Important', 'laminarflow' );
		}

		return Checkup::MEDIUM === $severity ? __( 'Worth fixing', 'laminarflow' ) : __( 'Small detail', 'laminarflow' );
	}

	/**
	 * Returns who can fix a finding, for its line, and a tag when the host is the one.
	 *
	 * @param array $finding The finding.
	 * @return array{line: string, tag: string}
	 */
	private static function who_fixes( array $finding ) {
		switch ( $finding['type'] ) {
			case 'search_engines_off':
				if ( Fixes::coming_soon() ) {
					return array(
						'line' => __( 'you launch your site on WordPress.com', 'laminarflow' ),
						'tag'  => '',
					);
				}
				return array(
					'line' => current_user_can( 'manage_options' ) ? __( 'you can fix it here in one click', 'laminarflow' ) : __( 'an administrator can fix it here', 'laminarflow' ),
					'tag'  => '',
				);
			case 'no_https':
				return array(
					'line' => __( 'your host switches it on', 'laminarflow' ),
					'tag'  => __( 'Needs your host', 'laminarflow' ),
				);
		}
		return array(
			'line' => self::has_fix( $finding ) ? __( 'you can fix it here', 'laminarflow' ) : '',
			'tag'  => '',
		);
	}

	/**
	 * Returns the colour of a finding by its severity: red, amber or grey.
	 *
	 * @param array $finding The finding.
	 * @return string
	 */
	private static function tone( array $finding ) {
		$severity = (int) $finding['severity'];
		if ( $severity >= Checkup::HIGH ) {
			return 'red';
		}

		return Checkup::MEDIUM === $severity ? 'amber' : 'grey';
	}

	/**
	 * Returns how long ago a time was: whole minutes and hours, then calendar days, weeks, months and years in WordPress's
	 * time zone.
	 *
	 * @param int $time A Unix time.
	 * @return string
	 */
	public static function ago( $time ) {
		$seconds = max( 0, time() - (int) $time );
		if ( $seconds < MINUTE_IN_SECONDS ) {
			return __( 'just now', 'laminarflow' );
		}
		if ( $seconds < HOUR_IN_SECONDS ) {
			$minutes = (int) floor( $seconds / MINUTE_IN_SECONDS );

			/* translators: %s: a number of minutes. */
			return sprintf( _n( '%s minute ago', '%s minutes ago', $minutes, 'laminarflow' ), number_format_i18n( $minutes ) );
		}
		$zone = wp_timezone();
		$then = ( new \DateTimeImmutable( '@' . (int) $time ) )->setTimezone( $zone );
		$now  = ( new \DateTimeImmutable( '@' . time() ) )->setTimezone( $zone );
		$days = (int) ( new \DateTimeImmutable( $then->format( 'Y-m-d' ) ) )->diff( new \DateTimeImmutable( $now->format( 'Y-m-d' ) ) )->format( '%a' );
		if ( 0 === $days || $seconds <= 12 * HOUR_IN_SECONDS ) {
			$hours = (int) floor( $seconds / HOUR_IN_SECONDS );

			/* translators: %s: a number of hours. */
			return sprintf( _n( '%s hour ago', '%s hours ago', $hours, 'laminarflow' ), number_format_i18n( $hours ) );
		}
		if ( $days < 7 ) {
			/* translators: %s: a number of days. */
			return 1 === $days ? __( 'yesterday', 'laminarflow' ) : sprintf( _n( '%s day ago', '%s days ago', $days, 'laminarflow' ), number_format_i18n( $days ) );
		}
		$months = ( (int) $now->format( 'Y' ) - (int) $then->format( 'Y' ) ) * 12 + (int) $now->format( 'n' ) - (int) $then->format( 'n' );
		if ( $days < 28 || 0 === $months ) {
			$weeks = (int) round( $days / 7 );

			/* translators: %s: a number of weeks. */
			return sprintf( _n( '%s week ago', '%s weeks ago', $weeks, 'laminarflow' ), number_format_i18n( $weeks ) );
		}
		if ( $months < 12 ) {
			/* translators: %s: a number of months. */
			return 1 === $months ? __( 'last month', 'laminarflow' ) : sprintf( _n( '%s month ago', '%s months ago', $months, 'laminarflow' ), number_format_i18n( $months ) );
		}
		$years = (int) $now->format( 'Y' ) - (int) $then->format( 'Y' );

		/* translators: %s: a number of years. */
		return 1 === $years ? __( 'last year', 'laminarflow' ) : sprintf( _n( '%s year ago', '%s years ago', $years, 'laminarflow' ), number_format_i18n( $years ) );
	}

	/**
	 * Returns the colour of a score: green from 70, amber from 50, red below.
	 *
	 * @param int $score The score.
	 * @return string
	 */
	public static function score_tone( $score ) {
		return $score >= 70 ? 'green' : ( $score >= 50 ? 'amber' : 'red' );
	}

	/**
	 * Returns a finding's title, or an empty string for a kind without one.
	 *
	 * @param array $finding The finding (type, count, data).
	 * @return string
	 */
	public static function finding_title( array $finding ) {
		$count = (int) $finding['count'];
		$n     = number_format_i18n( $count );
		switch ( $finding['type'] ) {
			case 'search_engines_off':
				return __( 'Search engines are asked to stay away', 'laminarflow' );
			case 'no_https':
				return __( 'Your site has no padlock', 'laminarflow' );
			case 'missing_heading':
				/* translators: %s: how many pages. */
				return sprintf( _n( '%s page has no main heading', '%s pages have no main heading', $count, 'laminarflow' ), $n );
			case 'broken_links':
				/* translators: %s: how many links. */
				return sprintf( _n( '%s link leads nowhere within your site', '%s links lead nowhere within your site', $count, 'laminarflow' ), $n );
			case 'images_without_alt':
				if ( ! empty( $finding['data']['filled_by'] ) ) {
					/* translators: %s: how many photos. */
					return sprintf( _n( '%s photo has no description of its own', '%s photos have no description of their own', $count, 'laminarflow' ), $n );
				}
				/* translators: %s: how many photos. */
				return sprintf( _n( '%s photo has no description', '%s photos have no description', $count, 'laminarflow' ), $n );
			case 'missing_description':
				if ( isset( $finding['data']['listed'] ) && ! $finding['data']['listed'] ) {
					return __( 'Your pages have no description for search engines', 'laminarflow' );
				}
				/* translators: %s: how many pages and posts. */
				return sprintf( _n( '%s page has no description for search engines', '%s pages have no description for search engines', $count, 'laminarflow' ), $n );
			case 'copyright':
				/* translators: %d: a year. */
				return sprintf( __( '© %d in the footer', 'laminarflow' ), isset( $finding['data']['year'] ) ? (int) $finding['data']['year'] : 0 );
		}

		return '';
	}

	/**
	 * Prints what a finding means, what to do, and its items with their fixes.
	 *
	 * @param array $finding The finding.
	 * @return void
	 */
	private static function finding_body( array $finding ) {
		$data  = $finding['data'];
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();

		switch ( $finding['type'] ) {
			case 'search_engines_off':
				if ( Fixes::coming_soon() ) {
					// Launching a site on WordPress.com is left to WordPress.com.
					self::para( __( 'Your site is “Coming soon” on WordPress.com: search engines and visitors who are not signed in see a coming soon page.', 'laminarflow' ) );
					self::para( __( 'Launch it from WordPress.com when it is ready.', 'laminarflow' ) );
					return;
				}
				self::para( __( 'Settings, Reading asks search engines to leave your site out of their results. Untick it once your site is live.', 'laminarflow' ) );
				if ( current_user_can( 'manage_options' ) ) {
					self::fix_button( 'search_engines', '', __( 'Let search engines in', 'laminarflow' ) );
				} else {
					self::para( __( 'An administrator of this site can change it.', 'laminarflow' ), 'laminarflow-muted' );
				}
				return;

			case 'no_https':
				self::para( __( 'Browsers mark your site “Not secure”: its address starts with http://.', 'laminarflow' ) );
				self::para( __( 'Ask your host for a certificate (most are free), then use https:// in both addresses of Settings, General.', 'laminarflow' ) );
				if ( current_user_can( 'manage_options' ) ) {
					self::para_link( admin_url( 'options-general.php' ), __( 'Open Settings, General', 'laminarflow' ) );
				}
				return;

			case 'copyright':
				self::para( __( 'Visitors read an old year at the bottom of every page as a site nobody looks after.', 'laminarflow' ) );
				$places = isset( $data['places'] ) && is_array( $data['places'] ) ? $data['places'] : array();
				if ( $places ) {
					self::year_places( $places );
					return;
				}
				self::para( __( 'Change it where your theme keeps its footer.', 'laminarflow' ) );
				if ( current_user_can( 'edit_theme_options' ) ) {
					if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
						self::para_link( admin_url( 'site-editor.php?postType=wp_template_part' ), __( 'Open Appearance, Editor, then your footer', 'laminarflow' ) );
					} else {
						self::para_link( admin_url( 'customize.php' ), __( 'Open Appearance, Customize (or Widgets, or your theme’s settings)', 'laminarflow' ) );
					}
				}
				return;

			case 'missing_description':
				self::description_intro( $data );
				break;

			case 'missing_heading':
				self::para( __( 'The main heading (Heading 1) says what a page is about: your theme shows none on these, and their text has none.', 'laminarflow' ) );
				break;

			case 'images_without_alt':
				self::para( __( 'A photo’s description tells blind visitors and search engines what it shows.', 'laminarflow' ) );
				self::para( __( 'Type it here once: it goes into the media library, if you may edit the photo, and each page listed.', 'laminarflow' ) );
				if ( ! empty( $data['filled_by'] ) ) {
					self::para(
						sprintf(
							/* translators: %s: the name of a plugin, such as "Rank Math". */
							__( '%s gives visitors a description made from each file name (its Image SEO setting), so these photos are not counted against your site.', 'laminarflow' ),
							(string) $data['filled_by']
						)
					);
					self::para( __( 'A file name rarely says what a photo shows: type a real one.', 'laminarflow' ) );
				}
				break;

			case 'broken_links':
				self::para( __( 'Removing a link keeps its words: rewrite the sentence when it needs it.', 'laminarflow' ) );
				self::para( __( 'A redirect set up on your server is not seen here: open the link first to check it.', 'laminarflow' ), 'laminarflow-muted' );
				break;

		}

		if ( $items ) {
			echo '<ul class="laminarflow-items">';
			foreach ( $items as $item ) {
				echo '<li class="laminarflow-item">';
				self::item( $finding['type'], $item, $data );
				echo '</li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Prints where a typed description goes, or why none can be typed here.
	 *
	 * @param array $data The finding's data.
	 * @return void
	 */
	private static function description_intro( array $data ) {
		$names  = array(
			'yoast'     => 'Yoast SEO',
			'rank_math' => 'Rank Math',
			'seopress'  => 'SEOPress',
			'aioseo'    => 'All in One SEO',
		);
		$plugin = isset( $data['plugin'] ) && isset( $names[ $data['plugin'] ] ) ? $names[ $data['plugin'] ] : '';

		if ( isset( $data['plugin'] ) && Seo_Plugins::OWN === $data['plugin'] ) {
			if ( empty( $data['writable'] ) ) {
				// The plugin cannot add a description on this WordPress (Seo_Plugins::can_show_own()).
				self::para( isset( $data['reason'] ) ? (string) $data['reason'] : '' );
				if ( current_user_can( 'install_plugins' ) ) {
					self::para_link( admin_url( 'plugin-install.php?s=seo&tab=search&type=tag' ), __( 'Find an SEO plugin', 'laminarflow' ) );
				}
				return;
			}
			if ( self::seo_changed( $data ) ) {
				self::para( __( 'An SEO plugin is active since the check-up. Check again to type the descriptions here.', 'laminarflow' ) );
				return;
			}
			self::para( __( 'Search engines show this description under a page’s title. No SEO plugin is active, so LaminarFlow keeps what you type here and gives it to search engines on that page, 320 characters at most. Your page itself does not change.', 'laminarflow' ) );
			self::para( __( 'Once an SEO plugin is active, its descriptions are shown instead. Deleting the plugin deletes these descriptions.', 'laminarflow' ) );
			return;
		}

		if ( '' === $plugin ) {
			self::para( __( 'Search engines show a short description under a page’s title. WordPress has no field for it: an SEO plugin adds one, such as Yoast SEO.', 'laminarflow' ) );
			self::para( __( 'Once one is active, check again and type the descriptions here.', 'laminarflow' ) );
			if ( current_user_can( 'install_plugins' ) ) {
				self::para_link( admin_url( 'plugin-install.php?s=seo&tab=search&type=tag' ), __( 'Find an SEO plugin', 'laminarflow' ) );
			}
			return;
		}

		if ( empty( $data['writable'] ) ) {
			self::para( isset( $data['reason'] ) ? (string) $data['reason'] : '' );
			return;
		}

		if ( self::seo_changed( $data ) ) {
			self::para(
				sprintf(
					/* translators: %s: the name of the SEO plugin, such as "Yoast SEO". */
					__( 'The check-up read these descriptions in %s, which is no longer the active SEO plugin. Check again to type them here.', 'laminarflow' ),
					$plugin
				)
			);
			return;
		}

		self::para(
			sprintf(
				/* translators: %s: the name of the SEO plugin, such as "Yoast SEO". */
				__( 'Search engines show this description under a page’s title. What you type here goes into %s, 320 characters at most.', 'laminarflow' ),
				$plugin
			)
		);
	}

	/**
	 * Whether the active SEO plugin differs from the one the check-up read the descriptions in.
	 *
	 * @param array $data The data of the description finding.
	 * @return bool
	 */
	private static function seo_changed( array $data ) {
		$active = Seo_Plugins::active();

		return ( isset( $data['plugin'] ) ? $data['plugin'] : null ) !== $active['plugin'];
	}

	/**
	 * Prints one item of a finding, with its fix when this user may make it.
	 *
	 * @param string $type The kind.
	 * @param array  $item The item.
	 * @param array  $data The finding's data.
	 * @return void
	 */
	private static function item( $type, array $item, array $data ) {
		$key = Checkup::key_of( $type, $item );
		switch ( $type ) {
			case 'missing_description':
				$id = (int) $item['id'];
				self::post_line( $id, $item );
				if ( self::may_describe_page( $item, $data ) ) {
					self::fix_form(
						'description',
						$key,
						/* translators: %s: the title of a page or post. */
						sprintf( __( 'Description of “%s”', 'laminarflow' ), $item['title'] ),
						__( 'What this page offers, in a sentence or two', 'laminarflow' ),
						MAX_DESCRIPTION_LENGTH
					);
				}
				return;

			case 'missing_heading':
				$id = (int) $item['id'];
				self::post_line( $id, $item );
				if ( ! current_user_can( 'edit_post', $id ) ) {
					return;
				}
				if ( ! empty( $item['h2'] ) ) {
					self::fix_button( 'heading', $key, __( 'Make the first Heading 2 the main heading', 'laminarflow' ) );
				} else {
					self::para( __( 'It has no Heading 2 to use: add a heading in the editor, in your words.', 'laminarflow' ), 'laminarflow-muted' );
				}
				return;

			case 'images_without_alt':
				$attachment = (int) $item['attachment'];
				$thumbnail  = $attachment > 0 ? wp_get_attachment_image(
					$attachment,
					'thumbnail',
					false,
					array(
						'class' => 'laminarflow-thumb',
						'alt'   => '',
					)
				) : '';
				$name       = wp_basename( (string) wp_parse_url( (string) $item['src'], PHP_URL_PATH ) );
				echo '<div class="laminarflow-photo">';
				if ( $thumbnail ) {
					echo wp_kses_post( $thumbnail );
				} else {
					echo '<span class="laminarflow-thumb laminarflow-thumb-none" aria-hidden="true"></span>';
				}
				echo '<div><p class="laminarflow-item-head">' . esc_html( '' !== $name ? $name : __( 'A photo', 'laminarflow' ) ) . '</p>';
				self::where( $item );
				echo '</div></div>';
				if ( self::may_describe_photo( $item ) ) {
					self::fix_form(
						'alt',
						$key,
						/* translators: %s: a file name. */
						sprintf( __( 'Description of the photo %s', 'laminarflow' ), $name ),
						__( 'What the photo shows', 'laminarflow' ),
						Fixes::MAX_ALT_LENGTH
					);
				}
				return;

			case 'broken_links':
				$reasons = array(
					Link_Resolver::MISSING      => __( 'does not exist', 'laminarflow' ),
					Link_Resolver::DRAFT        => __( 'not published', 'laminarflow' ),
					Link_Resolver::PRIVATE_PAGE => __( 'private', 'laminarflow' ),
					Link_Resolver::TRASH        => __( 'in the trash', 'laminarflow' ),
					Link_Resolver::FILE         => __( 'file not found', 'laminarflow' ),
					Link_Resolver::UNREACHABLE  => __( 'not on the web', 'laminarflow' ),
				);
				$shown   = isset( $item['written'][0] ) ? (string) $item['written'][0] : (string) $item['url'];
				echo '<p class="laminarflow-item-head"><code class="laminarflow-url">' . esc_html( $shown ) . '</code> <span class="laminarflow-tag laminarflow-tag-red">' . esc_html( isset( $reasons[ $item['reason'] ] ) ? $reasons[ $item['reason'] ] : '' ) . '</span></p>';
				if ( isset( $item['place']['kind'] ) ) {
					self::place_link( $key, $item );
					return;
				}
				self::where( $item );
				if ( ! self::may_change_link( $item ) ) {
					return;
				}
				if ( ! empty( $item['plain'] ) ) {
					self::fix_button( 'unlink', $key, __( 'Remove the link, keep its words', 'laminarflow' ) );
				}
				self::address_form( $key, ! empty( $item['button'] ) );
				return;

		}
	}

	/**
	 * Prints the places that hold the old footer year, each with its fix or the link to where it can be changed.
	 *
	 * @param array $places The places (kind, id, title, year).
	 * @return void
	 */
	private static function year_places( array $places ) {
		$year = (int) gmdate( 'Y' );
		echo '<ul class="laminarflow-items">';
		foreach ( $places as $place ) {
			if ( ! is_array( $place ) || ! isset( $place['kind'], $place['id'], $place['title'], $place['year'] ) ) {
				continue;
			}
			echo '<li class="laminarflow-item"><p class="laminarflow-item-head">' . esc_html( (string) $place['title'] ) . ' <span class="laminarflow-muted">' . esc_html( (string) (int) $place['year'] ) . '</span></p>';
			if ( Theme_Places::may_change( (string) $place['kind'], (string) $place['id'] ) ) {
				echo '<form class="laminarflow-fix" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				self::fix_fields( 'year', $place['kind'] . ':' . $place['id'] );
				echo '<button type="submit" class="button">' . esc_html(
					sprintf(
						/* translators: 1: a year, 2: this year. */
						__( 'Change %1$s to %2$s', 'laminarflow' ),
						(string) (int) $place['year'],
						(string) $year
					)
				) . '</button></form>';
			} else {
				self::place_edit_link( (string) $place['kind'], (string) $place['id'] );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Prints where a dead link sits in the theme's places, with its fix or the link to where it can be changed.
	 *
	 * @param string $key  The item's key.
	 * @param array  $item The item, with its place.
	 * @return void
	 */
	private static function place_link( $key, array $item ) {
		$kind = (string) $item['place']['kind'];
		$id   = (string) $item['place']['id'];
		/* translators: %s: where a link is, such as "The menu Main" or "Contact, in Footer". */
		echo '<p class="laminarflow-muted laminarflow-where">' . esc_html( sprintf( __( 'In: %s', 'laminarflow' ), (string) $item['place']['title'] ) ) . '</p>';
		if ( ! Theme_Places::may_change( $kind, $id ) ) {
			self::place_edit_link( $kind, $id, isset( $item['place']['menu'] ) ? (int) $item['place']['menu'] : 0 );
			return;
		}
		if ( 'menu_item' === $kind && Theme_Places::has_items_under( (int) $id ) ) {
			self::para( Theme_Places::items_under_words(), 'laminarflow-muted' );
			self::place_edit_link( $kind, $id, isset( $item['place']['menu'] ) ? (int) $item['place']['menu'] : 0 );
		} elseif ( 'menu_item' === $kind ) {
			self::fix_button( 'unlink', $key, __( 'Hide it from the menu', 'laminarflow' ) );
		} elseif ( 'navigation' === $kind ) {
			self::fix_button( 'unlink', $key, __( 'Remove it from the menu', 'laminarflow' ) );
		} elseif ( ! empty( $item['plain'] ) ) {
			self::fix_button( 'unlink', $key, __( 'Remove the link, keep its words', 'laminarflow' ) );
		}
		if ( ! in_array( $kind, array( 'menu_item', 'navigation' ), true ) ) {
			self::address_form( $key, ! empty( $item['button'] ) );
		}
	}

	/**
	 * Prints the field for another address of a link.
	 *
	 * @param string $key    The item's key.
	 * @param bool   $button Whether one of its links is a button's, or in a block that needs it.
	 * @return void
	 */
	private static function address_form( $key, $button ) {
		if ( $button ) {
			self::para( __( 'A button, or a block that needs its link, such as a file: give it another address.', 'laminarflow' ), 'laminarflow-muted laminarflow-address' );
		}
		self::fix_form( 'address', $key, __( 'Another address for this link', 'laminarflow' ), '/contact/', Fixes::MAX_ADDRESS_LENGTH );
	}

	/**
	 * Prints the link to where this user may change a place, or that an administrator can change it.
	 *
	 * @param string $kind The place's kind.
	 * @param string $id   Its id.
	 * @param int    $menu A classic menu's id, or 0.
	 * @return void
	 */
	private static function place_edit_link( $kind, $id, $menu = 0 ) {
		$url = Theme_Places::edit_url( $kind, $id, $menu );
		if ( '' !== $url ) {
			self::para_link( $url, __( 'Change it in WordPress', 'laminarflow' ) );
		} else {
			self::para( __( 'An administrator of this site can change it.', 'laminarflow' ), 'laminarflow-muted' );
		}
	}

	/**
	 * Whether this user may type a photo's description here: in the media library, or in a post that no page builder made.
	 *
	 * @param array $item The item (attachment, posts).
	 * @return bool
	 */
	private static function may_describe_photo( array $item ) {
		$attachment = isset( $item['attachment'] ) ? (int) $item['attachment'] : 0;
		// An item of one language (Checkup::by_language()) goes into its posts only, not into the media library.
		$may = ! isset( $item['lang'] ) && $attachment > 0 && current_user_can( 'edit_post', $attachment );
		foreach ( isset( $item['posts'] ) ? (array) $item['posts'] : array() as $post_id ) {
			$may = $may || ( current_user_can( 'edit_post', (int) $post_id ) && ! Fixes::content_is_copy( (int) $post_id ) );
		}

		return $may;
	}

	/**
	 * Whether this user may type a page's description here: it can be written, the SEO plugin is the one of the check-up,
	 * and both WordPress and that plugin let this user edit it.
	 *
	 * @param array $item The item (id).
	 * @param array $data The finding's data.
	 * @return bool
	 */
	private static function may_describe_page( array $item, array $data ) {
		$id = isset( $item['id'] ) ? (int) $item['id'] : 0;

		return $id > 0 && ! empty( $data['writable'] ) && ! self::seo_changed( $data ) && current_user_can( 'edit_post', $id ) && Seo_Plugins::user_may_edit( isset( $data['plugin'] ) ? $data['plugin'] : null );
	}

	/**
	 * Whether this user may edit one of the posts that hold a link, and that no page builder made.
	 *
	 * @param array $item The item (posts).
	 * @return bool
	 */
	private static function may_change_link( array $item ) {
		foreach ( isset( $item['posts'] ) ? (array) $item['posts'] : array() as $post_id ) {
			if ( current_user_can( 'edit_post', (int) $post_id ) && ! Fixes::content_is_copy( (int) $post_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Prints a post's line: its title linked to the page, its type, a note, and the link to its editor.
	 *
	 * @param int    $post_id The post.
	 * @param array  $item    The item (its title).
	 * @param string $note    More words, or an empty string.
	 * @return void
	 */
	private static function post_line( $post_id, array $item, $note = '' ) {
		$types = array(
			'post'    => __( 'Post', 'laminarflow' ),
			'page'    => __( 'Page', 'laminarflow' ),
			'product' => __( 'Product', 'laminarflow' ),
		);
		echo '<p class="laminarflow-item-head">';
		$url = get_permalink( $post_id );
		if ( $url ) {
			echo '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $item['title'] ) . '</a>';
		} else {
			echo esc_html( (string) $item['title'] );
		}
		if ( isset( $item['type'], $types[ $item['type'] ] ) ) {
			echo ' <span class="laminarflow-muted">' . esc_html( $types[ $item['type'] ] ) . '</span>';
		}
		if ( '' !== $note ) {
			echo ' <span class="laminarflow-muted">' . esc_html( $note ) . '</span>';
		}
		$edit = get_edit_post_link( $post_id, 'raw' );
		if ( $edit ) {
			echo ' <a class="laminarflow-edit" href="' . esc_url( $edit ) . '">' . esc_html__( 'Open the editor', 'laminarflow' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * Prints the posts in which a photo or a link was found, each linked.
	 *
	 * @param array $item The item (posts, featured).
	 * @return void
	 */
	private static function where( array $item ) {
		$places = array();
		foreach ( (array) $item['posts'] as $post_id ) {
			$places[] = self::post_link( (int) $post_id );
		}
		foreach ( isset( $item['featured'] ) ? (array) $item['featured'] : array() as $post_id ) {
			$places[] = 'product' === get_post_type( (int) $post_id )
				/* translators: %s: the title of a product, linked. */
				? sprintf( esc_html__( 'photos of %s', 'laminarflow' ), self::post_link( (int) $post_id ) )
				/* translators: %s: the title of a post, linked. */
				: sprintf( esc_html__( 'featured image of %s', 'laminarflow' ), self::post_link( (int) $post_id ) );
		}
		if ( $places ) {
			echo wp_kses(
				/* translators: %s: a list of posts and pages. */
				'<p class="laminarflow-muted laminarflow-where">' . sprintf( esc_html__( 'In: %s', 'laminarflow' ), implode( ', ', $places ) ) . '</p>',
				array(
					'p' => array( 'class' => array() ),
					'a' => array( 'href' => array() ),
				)
			);
		}
	}

	/**
	 * Returns a post's title, escaped, linked to its editor or, without the right to edit it, to its page.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	private static function post_link( $post_id ) {
		$title = get_the_title( $post_id );
		$title = '' === trim( wp_strip_all_tags( $title ) ) ? __( '(no title)', 'laminarflow' ) : wp_strip_all_tags( $title );
		$url   = current_user_can( 'edit_post', $post_id ) ? get_edit_post_link( $post_id, 'raw' ) : get_permalink( $post_id );

		return $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
	}

	/**
	 * Prints the checks that passed, folded under one line; nothing when there are none.
	 *
	 * @param array $result The last check-up.
	 * @return void
	 */
	private static function passed( array $result ) {
		$found = array();
		foreach ( $result['findings'] as $finding ) {
			$found[ $finding['type'] ] = true;
		}
		$lines  = array(
			'search_engines_off'  => __( 'Search engines may visit your site.', 'laminarflow' ),
			'no_https'            => __( 'Your site has its padlock: it is on https.', 'laminarflow' ),
			'broken_links'        => __( 'Every link to your own pages seems to lead somewhere.', 'laminarflow' ),
			'images_without_alt'  => __( 'Every photo of your pages and posts has a description.', 'laminarflow' ),
			'missing_description' => __( 'Every page and post has a description for search engines.', 'laminarflow' ),
			'missing_heading'     => __( 'No page was found without a main heading.', 'laminarflow' ),
			'copyright'           => __( 'Your footer shows no year that is behind.', 'laminarflow' ),
		);
		$passed = array();
		foreach ( Checkup::KINDS as $kind ) {
			if ( isset( $found[ $kind ] ) || ! isset( $lines[ $kind ] ) ) {
				continue;
			}
			if ( 'missing_heading' === $kind && ! empty( $result['headings_unread'] ) ) {
				continue;
			}
			if ( 'copyright' === $kind && isset( $result['footer'] ) && 'yes' !== $result['footer'] ) {
				continue;
			}
			if ( 'missing_description' === $kind && isset( $result['descriptions_elsewhere'] ) ) {
				continue;
			}
			if ( 'search_engines_off' === $kind && isset( $result['visibility'] ) && ! in_array( $result['visibility'], array( '0', '1' ), true ) ) {
				continue;
			}
			$passed[] = $lines[ $kind ];
		}
		if ( ! $passed ) {
			return;
		}

		echo '<details class="laminarflow-passed"><summary><span class="laminarflow-dot laminarflow-dot-green" aria-hidden="true"></span>' . esc_html(
			sprintf(
				/* translators: %s: how many checks passed. */
				_n( '%s check passed', '%s checks passed', count( $passed ), 'laminarflow' ),
				number_format_i18n( count( $passed ) )
			)
		) . '</summary><ul>';
		foreach ( $passed as $line ) {
			echo '<li><span class="laminarflow-dot laminarflow-dot-green" aria-hidden="true"></span>' . esc_html( $line ) . '</li>';
		}
		echo '</ul></details>';
	}

	/**
	 * Prints what could not be checked, and why, and what to look at first.
	 *
	 * @param array $result The last check-up.
	 * @return void
	 */
	private static function unchecked( array $result ) {
		$unchecked = array();
		if ( isset( $result['footer'] ) && 'yes' !== $result['footer'] ) {
			$unchecked[] = __( 'The year in your footer was not checked: your home page did not answer the plugin.', 'laminarflow' );
		}
		if ( isset( $result['visibility'] ) && ! in_array( $result['visibility'], array( '0', '1' ), true ) ) {
			$unchecked[] = __( 'Search engines were not checked: something other than the box of Settings, Reading decides who may visit your site (a plugin, or your host).', 'laminarflow' );
		}
		if ( ! empty( $result['headings_unread'] ) ) {
			$unchecked[] = __( 'Main headings were not all checked: a page did not answer the plugin.', 'laminarflow' );
		}
		if ( isset( $result['descriptions_elsewhere'] ) ) {
			$by          = (string) $result['descriptions_elsewhere'];
			$unchecked[] = '' !== $by
				/* translators: %s: the name of an SEO plugin, such as "The SEO Framework". */
				? sprintf( __( 'Descriptions were not checked: %s keeps them, and the quick check reads only Yoast SEO, Rank Math, SEOPress and All in One SEO.', 'laminarflow' ), $by )
				: __( 'Your home page has a description from your theme or a plugin: look at a page’s head before you type one here.', 'laminarflow' );
		}
		if ( $unchecked ) {
			echo '<ul class="laminarflow-unchecked">';
			foreach ( $unchecked as $line ) {
				echo '<li><span class="laminarflow-dot" aria-hidden="true"></span>' . esc_html( $line ) . '</li>';
			}
			echo '</ul>';
		}
	}

	// ------------------------------------------------------------------------------------------------- the sign-up

	/**
	 * Prints the sign-up: its form, the step of the code, Try again after a click without an answer, the full plan, or why
	 * this site cannot connect.
	 *
	 * @param array|null $flash The message of the last form with its values, or null.
	 * @return void
	 */
	private static function signup( $flash ) {
		$signup = Connection::signup();
		$user   = wp_get_current_user();
		// The address that shows the page without the sign-up, even while one waits for its code.
		$back = add_query_arg(
			array(
				'page' => Admin::SLUG,
				'view' => 'quick',
			),
			admin_url( 'admin.php' )
		);

		echo '<div class="laminarflow-signup">';
		echo '<p><a class="laminarflow-back" href="' . esc_url( $back ) . '">';
		self::glyph( 'back' );
		echo esc_html__( 'Not now', 'laminarflow' ) . '</a></p>';
		echo '<div class="laminarflow-canvas laminarflow-canvas-form">';

		if ( is_multisite() ) {
			echo '<section class="laminarflow-node laminarflow-panel laminarflow-node-amber">';
			self::panel_label( 'alert' );
			self::para( Connection::multisite_words() );
			echo '</section></div></div>';

			return;
		}

		if ( $signup && 'start' === Connection::unsure_of( $signup ) ) {
			self::start_again( $signup );
		} elseif ( $signup ) {
			self::code_step( $signup );
		} elseif ( $flash && ! empty( $flash['form']['limit'] ) ) {
			self::plan_full( $flash );
		} else {
			self::signup_form( $flash, $user );
		}
		echo '</div></div>';
	}

	/**
	 * Prints LaminarFlow's words when the plan has no room for this site, with See the plans and Use another email.
	 *
	 * @param array $flash The message of the last form.
	 * @return void
	 */
	private static function plan_full( array $flash ) {
		echo '<section class="laminarflow-node laminarflow-panel laminarflow-node-amber" id="laminarflow-plan-full">';
		self::panel_label( 'alert' );
		// The first sentence is the title, the rest goes under it.
		$message = (string) $flash['message'];
		$cut     = strpos( $message, '. ' );
		echo '<h2>' . esc_html( false !== $cut ? substr( $message, 0, $cut + 1 ) : $message ) . '</h2>';
		self::para( false !== $cut ? trim( substr( $message, $cut + 2 ) ) : '' );
		echo '<p class="laminarflow-submit"><a class="button button-hero" href="' . esc_url( Service::page_url( '/pricing' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the plans', 'laminarflow' );
		self::glyph( 'external' );
		echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'laminarflow' ) . '</span></a></p>';
		self::para( __( 'No code was emailed and nothing changed on your site.', 'laminarflow' ), 'laminarflow-muted' );
		$other = add_query_arg(
			array(
				'page' => Admin::SLUG,
				'view' => 'signup',
				'full' => '1',
			),
			admin_url( 'admin.php' )
		);
		echo '<div class="laminarflow-account-actions"><a class="button" href="' . esc_url( $other ) . '">' . esc_html__( 'Use another email', 'laminarflow' ) . '</a></div>';
		echo '</section>';
	}

	/**
	 * Prints the line above the title of a sign-up step, with the step's icon.
	 *
	 * @param string $icon The icon.
	 * @return void
	 */
	private static function panel_label( $icon ) {
		echo '<p class="laminarflow-node-label">';
		self::icon( $icon );
		echo esc_html__( 'Autopilot, by LaminarFlow', 'laminarflow' ) . '</p>';
	}

	/**
	 * Prints the sign-up form: the email, the terms, the author of the articles, the backup box and the button. After a
	 * connection ended, Connect again replaces it unless another email is asked for.
	 *
	 * @param array|null $flash The message of the last form with its values, or null.
	 * @param \WP_User   $user  The user.
	 * @return void
	 */
	private static function signup_form( $flash, \WP_User $user ) {
		$form  = $flash && ! empty( $flash['form'] ) ? $flash['form'] : array();
		$ended = Connection::ended();
		$email = isset( $form['email'] ) ? $form['email'] : ( $ended ? '' : $user->user_email );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which form shows.
		$full = ! empty( $form['full'] ) || isset( $_GET['full'] )
			|| ( $ended && isset( $form['email'] ) && 0 !== strcasecmp( (string) $form['email'], $ended['email'] ) );
		if ( $ended && '' !== $ended['email'] && ! $full ) {
			self::connect_again_form( $ended['email'] );
			return;
		}
		echo '<section class="laminarflow-node laminarflow-panel">';
		self::panel_label( $ended ? 'link' : 'sparkle' );
		if ( $ended ) {
			echo '<h2>' . esc_html__( 'Connect this site', 'laminarflow' ) . '</h2>';
			self::para( __( 'If your email has a LaminarFlow account, we email you a code. If not, this click makes a free one and connects this site.', 'laminarflow' ) );
		} else {
			echo '<h2>' . esc_html__( 'Connect your site to LaminarFlow', 'laminarflow' ) . '</h2>';
			self::para( __( 'One step makes your free account and connects this site. If your email has an account already, we email you a code.', 'laminarflow' ) );
			self::para( self::free_start(), 'laminarflow-free' );
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="laminarflow-form" data-laminarflow-busy="' . esc_attr( self::busy_click() ) . '">';
		echo '<input type="hidden" name="action" value="laminarflow_signup_start">';
		self::nonce( 'laminarflow_signup' );
		echo '<p><label for="laminarflow-email">' . esc_html__( 'Email', 'laminarflow' ) . '</label>';
		echo '<input type="email" id="laminarflow-email" name="email" class="regular-text" required autocomplete="email" value="' . esc_attr( $email ) . '"></p>';
		echo '<p class="laminarflow-check"><input type="checkbox" id="laminarflow-terms" name="terms" value="1" required> <label for="laminarflow-terms">';
		echo wp_kses(
			sprintf(
				/* translators: 1: a link to the terms, 2: a link to the privacy policy. */
				__( 'I accept LaminarFlow’s %1$s and its %2$s.', 'laminarflow' ),
				'<a href="' . esc_url( Service::page_url( '/terms' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'terms', 'laminarflow' ) . '</a>',
				'<a href="' . esc_url( Service::page_url( '/privacy' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'privacy policy', 'laminarflow' ) . '</a>'
			),
			array(
				'a' => array(
					'href'   => array(),
					'target' => array(),
					'rel'    => array(),
				),
			)
		);
		echo '</label></p>';
		self::author_field( get_current_user_id() );
		self::backup_box( 'laminarflow-backup' );
		self::access_line( 'connect' );
		echo '<p class="laminarflow-submit"><button type="submit" class="button button-hero">' . ( $ended ? esc_html__( 'Connect my site', 'laminarflow' ) : esc_html__( 'Create my free account', 'laminarflow' ) ) . '</button></p>';
		echo '<p class="laminarflow-muted laminarflow-sent">' . esc_html(
			sprintf(
				/* translators: %s: the name of the WordPress user who is signed in. */
				__( 'This click sends LaminarFlow your email, your name (%s), this site’s address, the boxes you ticked and the plugin’s version: no WordPress user is made, and no password is sent. LaminarFlow calls this site back once to check its address, then gives the plugin a signing key that works only on this plugin’s routes.', 'laminarflow' ),
				self::user_name( $user )
			)
		) . '</p>';
		self::key_fold( '' );
		echo '</form></section>';
	}

	/**
	 * Prints Connect again for the account of the connection that ended here: the author of the articles, the backup box,
	 * the button, and Use another email.
	 *
	 * @param string $email The account's address.
	 * @return void
	 */
	private static function connect_again_form( $email ) {
		echo '<section class="laminarflow-node laminarflow-panel" id="laminarflow-connect-again">';
		self::panel_label( 'link' );
		echo '<h2>' . esc_html__( 'Connect again', 'laminarflow' ) . '</h2>';
		echo '<p>' . wp_kses(
			sprintf(
				/* translators: %s: an email address. */
				esc_html__( 'We email a code to %s to connect this site to your account again.', 'laminarflow' ),
				'<strong>' . esc_html( $email ) . '</strong>'
			),
			array( 'strong' => array() )
		) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="laminarflow-form" data-laminarflow-busy="' . esc_attr( self::busy_click() ) . '">';
		echo '<input type="hidden" name="action" value="laminarflow_signup_start"><input type="hidden" name="again" value="1">';
		self::nonce( 'laminarflow_signup' );
		self::author_field( get_current_user_id() );
		self::backup_box( 'laminarflow-backup' );
		self::access_line( 'connect' );
		echo '<p class="laminarflow-submit"><button type="submit" class="button button-hero">' . esc_html__( 'Connect again', 'laminarflow' ) . '</button></p>';
		echo '<p class="laminarflow-muted laminarflow-sent">' . esc_html__( 'This click sends LaminarFlow your email, your name, this site’s address, the box you ticked and the plugin’s version: no WordPress user is made, and no password is sent.', 'laminarflow' ) . '</p>';
		self::key_fold( '' );
		echo '</form>';
		$other = add_query_arg(
			array(
				'page' => Admin::SLUG,
				'view' => 'signup',
				'full' => '1',
			),
			admin_url( 'admin.php' )
		);
		echo '<div class="laminarflow-account-actions"><a class="button" href="' . esc_url( $other ) . '">' . esc_html__( 'Use another email', 'laminarflow' ) . '</a></div>';
		echo '</section>';
	}

	/**
	 * Prints Try again for a click whose answer was not seen: it sends the same email again.
	 *
	 * @param array $signup The sign-up under way.
	 * @return void
	 */
	private static function start_again( array $signup ) {
		echo '<section class="laminarflow-node laminarflow-panel">';
		self::panel_label( 'clock' );
		echo '<h2>' . esc_html( self::again( $signup['email'] ) ? __( 'Connect again', 'laminarflow' ) : __( 'Connect your site', 'laminarflow' ) ) . '</h2>';
		self::para( __( 'LaminarFlow has not said yet whether your account is made and your site connected: it may still be connecting your site. Wait a minute, then try again.', 'laminarflow' ) );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="laminarflow-form" data-laminarflow-busy="' . esc_attr( self::busy_click() ) . '">';
		echo '<input type="hidden" name="action" value="laminarflow_signup_resend">';
		self::nonce( 'laminarflow_signup' );
		self::access_line( 'connect' );
		echo '<p class="laminarflow-submit"><button type="submit" class="button">' . esc_html__( 'Try again', 'laminarflow' ) . '</button></p>';
		echo '<p class="laminarflow-muted laminarflow-sent">' . esc_html(
			sprintf(
				/* translators: %s: an email address. */
				__( 'Try again sends LaminarFlow the same email (%s), your name, this site’s address, the boxes you ticked and the plugin’s version again: no password.', 'laminarflow' ),
				$signup['email']
			)
		) . '</p>';
		self::key_fold( '' );
		echo '</form>';

		echo '<div class="laminarflow-account-actions">';
		self::post_button( 'laminarflow_signup_cancel', 'laminarflow_signup', __( 'Use another email', 'laminarflow' ), 'button' );
		echo '</div></section>';
	}

	/**
	 * Prints the field of the emailed code, or Try again when the code was right or its answer was not seen.
	 *
	 * @param array $signup The sign-up under way.
	 * @return void
	 */
	private static function code_step( array $signup ) {
		$waiting = Connection::waiting( $signup );
		// A new account's request has no code: LaminarFlow emailed none.
		$coded = ! isset( $signup['code_needed'] ) || ! empty( $signup['code_needed'] );
		$retry = $waiting || ! $coded || Connection::code_was_right( $signup );
		// The code was right, and the plan has no room for this site.
		$limit = ! $waiting && $retry && isset( $signup['refusal_kind'] ) && 'site_limit' === $signup['refusal_kind'];
		$again = self::again( $signup['email'] );
		echo '<section class="laminarflow-node laminarflow-panel">';
		self::panel_label( $waiting ? 'clock' : ( $retry ? 'alert' : 'mail' ) );
		if ( $waiting ) {
			echo '<h2>' . esc_html( $again ? __( 'Connect again', 'laminarflow' ) : __( 'Connect your site', 'laminarflow' ) ) . '</h2>';
			self::para( $coded ? __( 'LaminarFlow has not said yet whether your site is connected: it may still be connecting your site. Wait a minute, then try again with the same code.', 'laminarflow' ) : __( 'LaminarFlow has not said yet whether your site is connected: it may still be connecting your site. Wait a minute, then try again.', 'laminarflow' ) );
		} elseif ( $retry ) {
			echo '<h2>' . esc_html( $again ? __( 'Connect again', 'laminarflow' ) : __( 'Connect your site', 'laminarflow' ) ) . '</h2>';
			// The refusal is kept with the sign-up: the message at the top shows once.
			$refusal = isset( $signup['refusal'] ) ? trim( (string) $signup['refusal'] ) : '';
			echo '<p>' . ( '' !== $refusal
				? ( $limit ? ( $coded ? esc_html__( 'Your code was right.', 'laminarflow' ) : esc_html__( 'Your account is made.', 'laminarflow' ) ) : ( $coded ? esc_html__( 'Your code was right, and LaminarFlow did not connect your site:', 'laminarflow' ) : esc_html__( 'Your account is made, and LaminarFlow did not connect your site:', 'laminarflow' ) ) ) . ' ' . esc_html( $refusal )
				: ( $coded ? esc_html__( 'Your code was right, and LaminarFlow did not connect your site.', 'laminarflow' ) : esc_html__( 'Your account is made, and LaminarFlow has not connected your site yet.', 'laminarflow' ) ) );
			echo '</p>';
			if ( $limit ) {
				echo '<p class="laminarflow-submit"><a class="button button-hero" href="' . esc_url( Service::page_url( '/pricing' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the plans', 'laminarflow' );
				self::glyph( 'external' );
				echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'laminarflow' ) . '</span></a></p>';
				echo '<p class="laminarflow-muted" id="laminarflow-plan-full-after">' . esc_html__( 'Nothing changed on your site, and it is not connected to your account.', 'laminarflow' ) . '</p>';
			}
			self::para(
				sprintf(
					/* translators: %s: a time of day, such as "4:30 pm". */
					__( 'Once that is fixed, try again before %s, your site’s time: no new code is needed until then.', 'laminarflow' ),
					self::time_of( Connection::ends_at( $signup ) )
				)
			);
		} elseif ( $again ) {
			echo '<h2>' . esc_html__( 'Connect again', 'laminarflow' ) . '</h2>';
			echo '<p>' . wp_kses(
				sprintf(
					/* translators: 1: an email address, 2: a time of day, such as "4:30 pm". */
					esc_html__( 'LaminarFlow emailed a 6-digit code to %1$s. Type it here to connect this site again. It works until %2$s, your site’s time.', 'laminarflow' ),
					'<strong>' . esc_html( $signup['email'] ) . '</strong>',
					esc_html( self::time_of( isset( $signup['expires_at'] ) ? (int) $signup['expires_at'] : 0 ) )
				),
				array( 'strong' => array() )
			) . '</p>';
		} else {
			echo '<h2>' . esc_html__( 'Connect this site to your account', 'laminarflow' ) . '</h2>';
			echo '<p>' . wp_kses(
				sprintf(
					/* translators: 1: an email address, 2: a time of day, such as "4:30 pm". */
					esc_html__( '%1$s already has a LaminarFlow account. To connect this site to it, type the 6-digit code LaminarFlow emailed there. It works until %2$s, your site’s time.', 'laminarflow' ),
					'<strong>' . esc_html( $signup['email'] ) . '</strong>',
					esc_html( self::time_of( isset( $signup['expires_at'] ) ? (int) $signup['expires_at'] : 0 ) )
				),
				array( 'strong' => array() )
			) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="laminarflow-form" data-laminarflow-busy="' . esc_attr__( 'Connecting your site. This can take up to a minute.', 'laminarflow' ) . '">';
		echo '<input type="hidden" name="action" value="laminarflow_signup_confirm">';
		self::nonce( 'laminarflow_signup' );
		// A code typed for this sign-up also confirms the account here; a new account's sign-up has none.
		if ( ! $coded ) {
			self::access_line( 'connect' );
		} else {
			self::access_line( $retry ? 'typed' : 'code' );
		}
		if ( ! $retry ) {
			echo '<div class="laminarflow-code-row"><p><label for="laminarflow-code">' . esc_html__( 'Code', 'laminarflow' ) . '</label>';
			echo '<input type="text" id="laminarflow-code" name="code" class="laminarflow-code" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7"></p>';
		}
		echo '<p class="laminarflow-submit"><button type="submit" class="button">' . esc_html( $retry ? __( 'Try again', 'laminarflow' ) : ( $again ? __( 'Connect again', 'laminarflow' ) : __( 'Connect my site', 'laminarflow' ) ) ) . '</button></p>';
		if ( ! $retry ) {
			echo '</div>';
		}
		if ( $retry ) {
			$sent = __( 'Try again sends LaminarFlow the request of this sign-up again, with the code you typed if one was emailed, the backup box and the plugin’s version. LaminarFlow calls this site back once to check its address, then gives the plugin a signing key that works only on this plugin’s routes: Autopilot changes your site as you approve or choose in LaminarFlow.', 'laminarflow' );
		} else {
			$sent = __( 'The code goes to LaminarFlow with the request of this sign-up, the backup box you ticked and the plugin’s version, nothing else. LaminarFlow calls this site back once to check its address, then gives the plugin a signing key that works only on this plugin’s routes: Autopilot changes your site as you approve or choose in LaminarFlow. Send a new code sends LaminarFlow what the first click sent again. Connecting can take up to a minute.', 'laminarflow' );
		}
		echo '<p class="laminarflow-muted laminarflow-sent">' . esc_html( $sent ) . '</p>';
		self::key_fold( '' );
		echo '</form>';

		echo '<div class="laminarflow-account-actions">';
		if ( ! $retry ) {
			self::post_button( 'laminarflow_signup_resend', 'laminarflow_signup', __( 'Send a new code', 'laminarflow' ), 'button' );
		}
		self::post_button( 'laminarflow_signup_cancel', 'laminarflow_signup', __( 'Use another email', 'laminarflow' ), 'button' );
		echo '</div></section>';
	}

	/**
	 * Returns what a sign-up form says while it waits for LaminarFlow.
	 *
	 * @return string
	 */
	private static function busy_click() {
		return __( 'Waiting for LaminarFlow: making an account and connecting a site can take up to a minute.', 'laminarflow' );
	}

	/**
	 * Whether an email is the address of the account whose connection ended here.
	 *
	 * @param string $email The email of the sign-up.
	 * @return bool
	 */
	private static function again( $email ) {
		$ended = Connection::ended();

		return $ended && '' !== $ended['email'] && 0 === strcasecmp( (string) $email, $ended['email'] );
	}

	/**
	 * Returns a time of day in the site's time zone, in the site's format when the plugin's words are in the page's
	 * language.
	 *
	 * @param int $time A Unix time.
	 * @return string
	 */
	private static function time_of( $time ) {
		if ( ! self::in_site_language() ) {
			// The site's format when it is a 24-hour clock in figures, which reads the same in any language.
			$format = (string) get_option( 'time_format' );
			$clock  = preg_match( '/[GH]/', $format ) && ! preg_match( '/[^GHisv:.\s]/', $format ) ? $format : 'g:i a';
			return ( new \DateTimeImmutable( '@' . (int) $time ) )->setTimezone( wp_timezone() )->format( $clock );
		}

		return (string) wp_date( (string) get_option( 'time_format' ), (int) $time );
	}

	/**
	 * Whether the plugin's words are in the page's language: English, or a language the plugin has a translation for.
	 *
	 * @return bool
	 */
	private static function in_site_language() {
		static $in = null;
		if ( null === $in ) {
			// Asking for one of its words loads the plugin's translation, when there is one.
			__( 'Plan', 'laminarflow' );
			$in = 0 === strpos( (string) determine_locale(), 'en' ) || is_textdomain_loaded( 'laminarflow' );
		}

		return $in;
	}

	/**
	 * Returns a date in the site's time zone, in the site's format when the plugin's words are in the page's language, else
	 * in the English one.
	 *
	 * @param int $time A Unix time.
	 * @return string
	 */
	public static function day( $time ) {
		if ( ! self::in_site_language() ) {
			return ( new \DateTimeImmutable( '@' . (int) $time ) )->setTimezone( wp_timezone() )->format( 'F j, Y' );
		}

		return (string) wp_date( (string) get_option( 'date_format' ), (int) $time );
	}

	// ------------------------------------------------------------------------------------------------- the widget

	/**
	 * Prints the dashboard widget: the quick check, a link to the plugin's page for a connected site, and Hide this.
	 *
	 * @return void
	 */
	public static function widget() {
		$page = add_query_arg( 'page', Admin::SLUG, admin_url( 'admin.php' ) );
		echo '<div class="laminarflow laminarflow-widget">';
		self::widget_quick( $page );
		if ( Connection::get() ) {
			echo '<p class="laminarflow-widget-service">' . esc_html__( 'This site is connected to LaminarFlow.', 'laminarflow' ) . ' <a href="' . esc_url( $page ) . '">' . esc_html__( 'Open the plugin’s page', 'laminarflow' ) . '</a></p>';
		}
		$hide = wp_nonce_url( admin_url( 'admin-post.php?action=laminarflow_widget_hide' ), 'laminarflow_widget' );
		echo '<p class="laminarflow-widget-foot"><a class="laminarflow-hide" href="' . esc_url( $hide ) . '">' . esc_html__( 'Hide this', 'laminarflow' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Prints the widget's quick check: its result with each kind found and the button to the page, or the button that
	 * starts a check.
	 *
	 * @param string $page The address of the plugin's page.
	 * @return void
	 */
	private static function widget_quick( $page ) {
		$result = Checkup::result();
		$run    = Checkup::run();
		$button = 'button button-primary';
		if ( $result ) {
			echo '<div class="laminarflow-widget-quick">';
			if ( $result['findings'] ) {
				echo '<p class="laminarflow-widget-quick-words">' . esc_html( self::quick_words( $result ) ) . '</p>';
			}
			echo '<p class="laminarflow-muted">' . esc_html(
				sprintf(
					/* translators: %s: when, such as "5 minutes ago" or "just now". */
					__( 'Quick check of this site, %s. It runs inside WordPress.', 'laminarflow' ),
					self::ago( (int) $result['checked_at'] )
				)
			) . '</p></div>';
			if ( $result['findings'] ) {
				echo '<ul class="laminarflow-widget-list">';
				foreach ( $result['findings'] as $finding ) {
					if ( '' === self::finding_title( $finding ) ) {
						continue;
					}
					$tone = self::tone( $finding );
					echo '<li><span class="laminarflow-dot laminarflow-dot-' . esc_attr( $tone ) . '" aria-hidden="true"></span>' . esc_html( self::finding_title( $finding ) ) . '</li>';
				}
				echo '</ul>';
			} else {
				echo '<p><span class="laminarflow-dot laminarflow-dot-green" aria-hidden="true"></span>' . esc_html__( 'Nothing to fix in what was checked.', 'laminarflow' ) . '</p>';
			}
			$label = __( 'See the details', 'laminarflow' );
		} elseif ( $run ) {
			echo '<p>' . esc_html__( 'A quick check is under way: open the page to let it finish.', 'laminarflow' ) . '</p>';
			$label = __( 'Continue the check-up', 'laminarflow' );
		} else {
			echo '<p>' . esc_html__( 'Check your site for free: links that lead nowhere, photos and pages without a description, and more.', 'laminarflow' ) . '</p>';
			echo '<p class="laminarflow-muted">' . esc_html__( 'It runs inside WordPress: nothing is sent anywhere.', 'laminarflow' ) . '</p>';
			echo '<form class="laminarflow-widget-actions" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-laminarflow-busy="' . esc_attr__( 'Checking your site: its result opens in a moment.', 'laminarflow' ) . '">';
			echo '<input type="hidden" name="action" value="laminarflow_checkup"><input type="hidden" name="from" value="dashboard">';
			self::nonce( 'laminarflow_checkup' );
			echo '<span class="laminarflow-submit"><button type="submit" class="' . esc_attr( $button ) . '" data-laminarflow-cta>' . esc_html__( 'Check my site', 'laminarflow' ) . '</button></span></form>';
			return;
		}
		echo '<p class="laminarflow-widget-actions"><a class="' . esc_attr( $button ) . '" href="' . esc_url( $page ) . '">' . esc_html( $label ) . '</a></p>';
	}

	// ------------------------------------------------------------------------------------------------- helpers

	/**
	 * Prints the message of the last form as a notice.
	 *
	 * @param array|null $flash The message, or null.
	 * @return void
	 */
	private static function notice( $flash ) {
		// plan_full() shows that message.
		if ( ! $flash || empty( $flash['message'] ) || ! empty( $flash['form']['limit'] ) ) {
			return;
		}
		$type = in_array( $flash['type'], array( 'success', 'warning', 'error' ), true ) ? $flash['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline laminarflow-notice" role="' . esc_attr( 'error' === $type ? 'alert' : 'status' ) . '"><p>' . esc_html( (string) $flash['message'] );
		echo '</p></div>';
	}

	/**
	 * Prints a paragraph of plain words; nothing for an empty text.
	 *
	 * @param string $text      The words.
	 * @param string $css_class A class, or an empty string.
	 * @return void
	 */
	private static function para( $text, $css_class = '' ) {
		if ( '' === $text ) {
			return;
		}
		echo '<p' . ( '' !== $css_class ? ' class="' . esc_attr( $css_class ) . '"' : '' ) . '>' . esc_html( $text ) . '</p>';
	}

	/**
	 * Prints a closed Details fold; nothing for an empty text.
	 *
	 * @param string $text The words.
	 * @return void
	 */
	private static function details( $text ) {
		if ( '' === $text ) {
			return;
		}
		echo '<details class="laminarflow-details"><summary>' . esc_html__( 'Details', 'laminarflow' ) . '</summary><p>' . esc_html( $text ) . '</p></details>';
	}

	/**
	 * Prints a paragraph with one link.
	 *
	 * @param string $url  The address.
	 * @param string $text The words.
	 * @return void
	 */
	private static function para_link( $url, $text ) {
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a></p>';
	}

	/**
	 * Prints a link that opens in a new tab.
	 *
	 * @param string $url  The address.
	 * @param string $text The words.
	 * @return void
	 */
	private static function external_link( $url, $text ) {
		echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text );
		self::glyph( 'external' );
		echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'laminarflow' ) . '</span></a>';
	}

	/**
	 * Prints a form with one button, posted to admin-post.php.
	 *
	 * @param string $action    The admin-post action.
	 * @param string $nonce     The nonce's action.
	 * @param string $label     The button's words.
	 * @param string $css_class The button's class.
	 * @param array  $attrs     More attributes for the form.
	 * @param string $icon      The icon shown instead of the words, or an empty string.
	 * @return void
	 */
	private static function post_button( $action, $nonce, $label, $css_class, array $attrs = array(), $icon = '' ) {
		echo '<form class="laminarflow-inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"';
		foreach ( $attrs as $name => $value ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		echo '><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		self::nonce( $nonce );
		if ( '' !== $icon ) {
			echo '<button type="submit" class="' . esc_attr( $css_class ) . '" title="' . esc_attr( $label ) . '">';
			self::glyph( $icon );
			echo '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button></form>';
			return;
		}
		echo '<button type="submit" class="' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Prints the form of Connect again for a connected site, with the backup box and the line shown while it waits.
	 *
	 * @param string $label The button's words.
	 * @return void
	 */
	private static function reconnect_form( $label ) {
		echo '<form class="laminarflow-form laminarflow-reconnect" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-laminarflow-busy="' . esc_attr__( 'Connecting your site again: LaminarFlow calls it back to check its address. This can take up to a minute.', 'laminarflow' ) . '">';
		echo '<input type="hidden" name="action" value="laminarflow_reconnect">';
		self::nonce( 'laminarflow_reconnect' );
		self::backup_box( 'laminarflow-reconnect-backup' );
		// Connect again changes the key only: a connection confirmed here stays so, and LaminarFlow can write at once.
		self::access_line( Connection::confirmed() ? 'again' : 'connect' );
		echo '<p class="laminarflow-submit"><button type="submit" class="button">' . esc_html( $label ) . '</button></p></form>';
	}

	/**
	 * Prints the required box about the site's backup, with links to LaminarFlow's terms and to WordPress's guide.
	 *
	 * @param string $id The box's id.
	 * @return void
	 */
	private static function backup_box( $id ) {
		echo '<p class="laminarflow-check laminarflow-backup"><input type="checkbox" id="' . esc_attr( $id ) . '" name="backup" value="1" required> <label for="' . esc_attr( $id ) . '">';
		echo esc_html__( 'I have a complete backup of this website (its files and its database), kept outside it, and I know how to restore it.', 'laminarflow' ) . ' ';
		echo wp_kses(
			sprintf(
				/* translators: %s: a link to the section of LaminarFlow's terms about backups. */
				__( 'See LaminarFlow’s terms: %s.', 'laminarflow' ),
				'<a href="' . esc_url( Service::page_url( '/terms#your-websites-and-your-backups' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Your websites and your backups', 'laminarflow' ) . '</a>'
			),
			array(
				'a' => array(
					'href'   => array(),
					'target' => array(),
					'rel'    => array(),
				),
			)
		);
		echo '</label></p>';
		echo '<p class="laminarflow-backup-help laminarflow-muted">' . esc_html__( 'No backup yet?', 'laminarflow' ) . ' ';
		echo '<a href="' . esc_url( 'https://wordpress.org/documentation/article/wordpress-backups/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'How to make one', 'laminarflow' );
		self::glyph( 'external' );
		echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'laminarflow' ) . '</span></a></p>';
	}

	/**
	 * Prints the form of the emailed code that confirms the account's address, and the button that sends a new one.
	 *
	 * @param string $label The button's words.
	 * @return void
	 */
	private static function code_form( $label ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="laminarflow-form laminarflow-verify" data-laminarflow-busy="' . esc_attr__( 'Confirming your address.', 'laminarflow' ) . '">';
		echo '<input type="hidden" name="action" value="laminarflow_verify">';
		self::nonce( 'laminarflow_verify' );
		self::access_line( 'confirm' );
		echo '<div class="laminarflow-code-row"><p><label for="laminarflow-verify-code">' . esc_html__( 'Code', 'laminarflow' ) . '</label>';
		echo '<input type="text" id="laminarflow-verify-code" name="code" class="laminarflow-code" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7"></p>';
		echo '<p class="laminarflow-submit"><button type="submit" class="button">' . esc_html( $label ) . '</button></p></div></form>';
		echo '<div class="laminarflow-code-again">';
		self::post_button( 'laminarflow_resend', 'laminarflow_resend', __( 'Send a new code', 'laminarflow' ), 'button' );
		echo '</div>';
	}

	/**
	 * Prints a button that opens a page of LaminarFlow in a new tab; its link is asked for at the click.
	 *
	 * @param string $to        One of Connection::LINKS.
	 * @param string $label     The button's words.
	 * @param string $css_class Its class.
	 * @return void
	 */
	private static function link_button( $to, $label, $css_class = 'button' ) {
		echo '<form class="laminarflow-inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" target="_blank">';
		echo '<input type="hidden" name="action" value="laminarflow_link"><input type="hidden" name="to" value="' . esc_attr( $to ) . '">';
		self::nonce( 'laminarflow_link' );
		echo '<button type="submit" class="' . esc_attr( $css_class ) . '">' . esc_html( $label );
		self::glyph( 'external' );
		echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'laminarflow' ) . '</span></button></form>';
	}

	/**
	 * Prints a fix's form with one button, sent by the page's script.
	 *
	 * @param string $fix   The fix.
	 * @param string $key   The item's key.
	 * @param string $label The button's words.
	 * @return void
	 */
	private static function fix_button( $fix, $key, $label ) {
		echo '<form class="laminarflow-fix" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-laminarflow-fix>';
		self::fix_fields( $fix, $key );
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button>';
		echo '<span class="laminarflow-result" role="status" data-laminarflow-result></span></form>';
	}

	/**
	 * Prints a fix's form with one line of text to type, sent by the page's script.
	 *
	 * @param string $fix         The fix.
	 * @param string $key         The item's key.
	 * @param string $label       The field's label, for screen readers.
	 * @param string $placeholder An example of what to type.
	 * @param int    $max         The most characters.
	 * @return void
	 */
	private static function fix_form( $fix, $key, $label, $placeholder, $max ) {
		$id = 'laminarflow-' . $fix . '-' . substr( md5( $key ), 0, 8 );
		echo '<form class="laminarflow-fix laminarflow-fix-text" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-laminarflow-fix>';
		self::fix_fields( $fix, $key );
		echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="text" required maxlength="' . esc_attr( (string) $max ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'laminarflow' ) . '</button>';
		echo '<span class="laminarflow-result" role="status" data-laminarflow-result></span></form>';
	}

	/**
	 * Prints a form's nonce without the id of wp_nonce_field(), which would repeat on the page.
	 *
	 * @param string $action The nonce's action.
	 * @return void
	 */
	private static function nonce( $action ) {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
	}

	/**
	 * Prints the hidden fields of a fix's form.
	 *
	 * @param string $fix The fix.
	 * @param string $key The item's key.
	 * @return void
	 */
	private static function fix_fields( $fix, $key ) {
		echo '<input type="hidden" name="action" value="laminarflow_fix">';
		echo '<input type="hidden" name="fix" value="' . esc_attr( $fix ) . '">';
		echo '<input type="hidden" name="key" value="' . esc_attr( $key ) . '">';
		self::nonce( 'laminarflow_fix' );
	}
}
