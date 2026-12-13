<?php
/**
 * The LaminarFlow page in wp-admin, its dashboard widget, and the forms they send.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the menu page and the dashboard widget, and answers their forms through admin-post.php; the batches of the
 * quick check, the fixes and LaminarFlow's state also through admin-ajax.php. Every handler checks its form's nonce,
 * then a capability.
 */
final class Admin {

	/**
	 * The page's slug.
	 */
	const SLUG = 'laminarflow';

	/**
	 * The user meta of a message shown once, after a form.
	 */
	const FLASH_META = 'laminarflow_flash';

	/**
	 * The user meta that hides the dashboard widget.
	 */
	const HIDDEN_META = 'laminarflow_widget_hidden';

	/**
	 * Hooks into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_dashboard_setup', array( self::class, 'dashboard' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( self::class, 'action_links' ) );
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_action( 'load-toplevel_page_' . self::SLUG, array( Connection::class, 'plan_clean_up' ) );

		foreach ( array( 'checkup', 'fix', 'signup_start', 'signup_confirm', 'signup_resend', 'signup_cancel', 'link', 'reconnect', 'resend', 'verify', 'disconnect', 'author', 'allow', 'refresh', 'widget_hide', 'widget_show' ) as $action ) {
			add_action( 'admin_post_laminarflow_' . $action, array( self::class, 'handle_' . $action ) );
		}
		add_action( 'wp_ajax_laminarflow_step', array( self::class, 'handle_step' ) );
		add_action( 'wp_ajax_laminarflow_fix', array( self::class, 'handle_fix' ) );
		add_action( 'wp_ajax_laminarflow_state', array( self::class, 'handle_state' ) );
	}

	/**
	 * Adds the menu page, for users who can edit posts.
	 *
	 * @return void
	 */
	public static function menu() {
		add_menu_page(
			__( 'LaminarFlow', 'laminarflow' ),
			'LaminarFlow',
			'edit_posts',
			self::SLUG,
			array( View::class, 'page' ),
			self::icon(),
			81
		);
	}

	/**
	 * Adds the dashboard widget, for users it shows to (shows_box()).
	 *
	 * @return void
	 */
	public static function dashboard() {
		if ( ! self::shows_box() ) {
			return;
		}
		wp_add_dashboard_widget( 'laminarflow_checkup', __( 'LaminarFlow', 'laminarflow' ), array( View::class, 'widget' ) );
	}

	/**
	 * Whether the dashboard widget shows to this user: one who can edit posts and did not hide it.
	 *
	 * @return bool
	 */
	private static function shows_box() {
		return current_user_can( 'edit_posts' ) && ! get_user_meta( get_current_user_id(), self::HIDDEN_META, true );
	}

	/**
	 * Filters post_row_actions and page_row_actions: a way to take a post or page off the site, on its row.
	 *
	 * @param string[] $actions The row's actions.
	 * @param \WP_Post $post    The post.
	 * @return string[]
	 */
	public static function row_actions( $actions, $post ) {
		if ( is_array( $actions ) && $post instanceof \WP_Post && Fixes::may_take_off( $post->ID ) ) {
			$url = add_query_arg(
				array(
					'page' => self::SLUG,
					'off'  => $post->ID,
				),
				admin_url( 'admin.php' )
			) . '#laminarflow-off';

			$actions['laminarflow_off'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Take it off', 'laminarflow' ) . '</a>';
		}

		return $actions;
	}

	/**
	 * Adds a link to the plugin's page on its row of the Plugins screen, for users who may open that page.
	 *
	 * @param string[] $links The row's links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return $links;
		}
		$open = '<a href="' . esc_url( add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Open LaminarFlow', 'laminarflow' ) . '</a>';

		return array_merge( array( 'open' => $open ), (array) $links );
	}

	/**
	 * Loads the style and the script, on the plugin's page and on a dashboard with the widget only.
	 *
	 * @param string $hook The admin page.
	 * @return void
	 */
	public static function assets( $hook ) {
		$on_page = 'toplevel_page_' . self::SLUG === $hook;
		if ( ! $on_page && ( 'index.php' !== $hook || ! self::shows_box() ) ) {
			return;
		}
		wp_enqueue_style( 'laminarflow-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array(), VERSION );
		wp_enqueue_script( 'laminarflow-admin', plugins_url( 'assets/admin.js', PLUGIN_FILE ), array(), VERSION, true );
		wp_add_inline_script(
			'laminarflow-admin',
			'var laminarflowAdmin = ' . wp_json_encode(
				array(
					'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
					// For handle_state(): its nonce, and the seconds between two reads.
					'state'     => wp_create_nonce( 'laminarflow_state' ),
					'every'     => Connection::POLL_SECONDS,
					'unread'    => __( 'The plugin could not load your LaminarFlow status just now. Your site is fine: reload the page to try again.', 'laminarflow' ),
					/* translators: 1: how many pages and posts were read, 2: how many there are. */
					'checking'  => __( 'Checking: %1$s of %2$s pages and posts read.', 'laminarflow' ),
					'finishing' => __( 'Reading your footer and your settings.', 'laminarflow' ),
					'failed'    => __( 'The check-up stopped: your site did not answer. Reload the page to continue it.', 'laminarflow' ),
					'unsaved'   => Checkup::unsaved_words( true ),
					'saving'    => __( 'Saving.', 'laminarflow' ),
					'error'     => __( 'This did not work: reload the page and try again.', 'laminarflow' ),
					'done'      => __( 'Done', 'laminarflow' ),
				)
			) . ';',
			'before'
		);
	}

	// ------------------------------------------------------------------------------------------------- LaminarFlow's state

	/**
	 * Answers the page's script with LaminarFlow's status, never the token. With "part" = 1, LaminarFlow's part of the
	 * page in HTML, empty without a connection; otherwise, in JSON, whether LaminarFlow is at work and a fingerprint of
	 * the status.
	 *
	 * @return void
	 */
	public static function handle_state() {
		check_ajax_referer( 'laminarflow_state' );
		self::allow( 'manage_options' );
		$part       = isset( $_POST['part'] ) && '1' === sanitize_key( wp_unslash( $_POST['part'] ) );
		$connection = is_multisite() ? null : Connection::get();
		$read       = null;
		if ( $connection ) {
			$read = $part ? Connection::status( Connection::kept_at_work() ) : Connection::status( false, Connection::POLL_SECONDS, true );
		}
		if ( $part ) {
			nocache_headers();
			header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
			if ( $read && ! $read['forgotten'] ) {
				View::part( $connection, $read );
			}
			exit;
		}
		wp_send_json(
			array(
				'connected' => null !== $read,
				'ok'        => $read && $read['ok'],
				'working'   => $read && $read['ok'] && Connection::at_work( $read['status'] ),
				'stamp'     => $read && $read['ok'] ? Connection::stamp( $read['status'] ) : ( $read && $read['forgotten'] ? 'forgotten' : 'none' ),
			)
		);
	}

	// ------------------------------------------------------------------------------------------------- the quick check

	/**
	 * Starts or continues a quick check without the page's script: runs up to 20 seconds (3 from the dashboard), then
	 * goes back to the page, with a message when the check could not be stored.
	 *
	 * @return void
	 */
	public static function handle_checkup() {
		check_admin_referer( 'laminarflow_checkup' );
		self::allow( 'edit_posts' );
		$continue = isset( $_POST['continue'] ) && '' !== sanitize_key( wp_unslash( $_POST['continue'] ) );
		$stored   = $continue && Checkup::run() ? true : null !== Checkup::start();
		// From the dashboard: a short run, which the plugin's page continues.
		$dashboard = isset( $_POST['from'] ) && 'dashboard' === sanitize_key( wp_unslash( $_POST['from'] ) );
		$progress  = $stored ? Checkup::run_for( $dashboard ? 3.0 : 20.0 ) : array( 'failed' => true );
		if ( ! empty( $progress['failed'] ) ) {
			self::flash( 'error', Checkup::unsaved_words( false ) );
		}
		self::back( array( 'quick' => '1' ) );
	}

	/**
	 * One batch of the quick check, for the page's script: starts one first when asked. Answers its progress in JSON,
	 * with "failed" when the check could not be stored.
	 *
	 * @return void
	 */
	public static function handle_step() {
		check_ajax_referer( 'laminarflow_checkup' );
		self::allow( 'edit_posts' );
		$start = isset( $_POST['start'] ) && '' !== sanitize_key( wp_unslash( $_POST['start'] ) );
		if ( ( $start || ! Checkup::run() ) && null === Checkup::start() ) {
			// The check could not be stored: the page says so.
			wp_send_json_success(
				array(
					'done'    => false,
					'checked' => 0,
					'total'   => 0,
					'failed'  => true,
				)
			);
		}
		wp_send_json_success( Checkup::step( 4.0 ) );
	}

	/**
	 * Makes one fix of the page, or takes one back. Answers in JSON to the page's script (admin-ajax.php); a plain form
	 * (admin-post.php) goes back to the page with a message.
	 *
	 * @return void
	 */
	public static function handle_fix() {
		if ( wp_doing_ajax() ) {
			check_ajax_referer( 'laminarflow_fix' );
		} else {
			check_admin_referer( 'laminarflow_fix' );
		}
		self::allow( 'edit_posts' );
		$fix  = isset( $_POST['fix'] ) ? sanitize_key( wp_unslash( $_POST['fix'] ) ) : '';
		$key  = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';

		switch ( $fix ) {
			case 'description':
				$type   = 'missing_description';
				$result = Fixes::description( absint( substr( $key, 1 ) ), $text );
				break;
			case 'alt':
				$type   = 'images_without_alt';
				$result = Fixes::alt( $key, $text );
				break;
			case 'unlink':
				$type   = 'broken_links';
				$result = Fixes::unlink( $key );
				break;
			case 'heading':
				$type   = 'missing_heading';
				$result = Fixes::heading( $key );
				break;
			case 'address':
				$type   = 'broken_links';
				$result = Fixes::address( $key, isset( $_POST['text'] ) ? esc_url_raw( wp_unslash( $_POST['text'] ), array( 'http', 'https' ) ) : '' );
				break;
			case 'search_engines':
				$type   = 'search_engines_off';
				$result = Fixes::search_engines();
				break;
			case 'year':
				$type   = 'copyright';
				$result = Fixes::year( $key );
				break;
			case 'menu_show':
				$type   = 'hidden_items';
				$result = Fixes::show_menu_item( $key );
				break;
			case 'off':
				$type   = 'off';
				$result = Fixes::take_off( absint( substr( $key, 1 ) ) );
				break;
			case 'on':
				$type   = 'off';
				$result = Fixes::put_on( absint( substr( $key, 1 ) ) );
				break;
			case 'undo':
				$type   = 'changed';
				$result = Kept::put_back( $key );
				break;
			case 'kept_save':
				$type   = 'kept';
				$result = Fixes::kept_save( absint( substr( $key, 1 ) ), $text );
				break;
			case 'kept_remove':
				$type   = 'kept';
				$result = Fixes::kept_remove( absint( substr( $key, 1 ) ) );
				break;
			default:
				$type   = '';
				$result = array(
					'ok'      => false,
					'message' => __( 'This fix does not exist.', 'laminarflow' ),
				);
		}

		// The kept status may list this setting: the next page reads it again.
		if ( $result['ok'] && 'search_engines_off' === $type ) {
			delete_transient( Connection::STATUS_TRANSIENT );
		}
		if ( wp_doing_ajax() ) {
			$checkup = Checkup::result();
			$count   = 0;
			// Whether the item is in the list after the fix: one found changed is taken out.
			$listed = false;
			$data   = array();
			if ( $checkup ) {
				foreach ( $checkup['findings'] as $finding ) {
					if ( $finding['type'] === $type ) {
						$count  = (int) $finding['count'];
						$data   = $finding['data'];
						$listed = 'search_engines' === $fix;
						foreach ( isset( $finding['data']['items'] ) ? $finding['data']['items'] : array() as $item ) {
							$listed = $listed || Checkup::key_of( $type, $item ) === $key;
						}
					}
				}
			}
			wp_send_json(
				array(
					'ok'      => $result['ok'],
					'message' => $result['message'],
					'listed'  => $listed,
					'count'   => $count,
					'title'   => $checkup && $count > 0 ? View::finding_title(
						array(
							'type'  => $type,
							'count' => $count,
							'data'  => $data,
						)
					) : '',
				),
				$result['ok'] ? 200 : 400
			);
		}

		self::flash( $result['ok'] ? 'success' : 'error', $result['message'] );
		self::back( array(), '' !== $type ? 'laminarflow-' . $type : '' );
	}

	// ------------------------------------------------------------------------------------------------- the sign-up

	/**
	 * The sign-up's click: checks the form, then Connection::start() sends LaminarFlow the email, the user's name and
	 * the site's address. Nothing that signs in to WordPress is sent.
	 *
	 * @return void
	 */
	public static function handle_signup_start() {
		check_admin_referer( 'laminarflow_signup' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		self::single_site_only();
		$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$terms  = isset( $_POST['terms'] ) && '1' === sanitize_key( wp_unslash( $_POST['terms'] ) );
		$backup = isset( $_POST['backup'] ) && '1' === sanitize_key( wp_unslash( $_POST['backup'] ) );
		$author = isset( $_POST['author'] ) ? absint( $_POST['author'] ) : 0;
		$form   = array( 'email' => $email );

		// Connect again, with the email of the connection that ended: its form has no email field and no terms box.
		$ended = Connection::ended();
		if ( isset( $_POST['again'] ) && '1' === sanitize_key( wp_unslash( $_POST['again'] ) ) && $ended && '' !== $ended['email'] ) {
			if ( ! $backup ) {
				self::flash( 'error', self::backup_required() );
				self::back( array( 'view' => 'signup' ), 'laminarflow-service' );
			}
			self::after_signup( Connection::start( wp_get_current_user(), $ended['email'], true, true, $author ), array( 'email' => $ended['email'] ) );
		}

		if ( ! is_email( $email ) ) {
			self::flash( 'error', __( 'Type a valid email address: it is the address of your LaminarFlow account.', 'laminarflow' ), $form );
			self::back( array( 'view' => 'signup' ), 'laminarflow-service' );
		}
		if ( ! $terms ) {
			self::flash( 'error', __( 'Tick the box to accept the terms and the privacy policy: LaminarFlow needs it to make your account or connect your site.', 'laminarflow' ), $form );
			self::back( array( 'view' => 'signup' ), 'laminarflow-service' );
		}
		if ( ! $backup ) {
			self::flash( 'error', self::backup_required(), $form );
			self::back( array( 'view' => 'signup' ), 'laminarflow-service' );
		}

		self::after_signup( Connection::start( wp_get_current_user(), $email, true, false, $author ), $form );
	}

	/**
	 * Sends LaminarFlow the code of its email (Connection::confirm()).
	 *
	 * @return void
	 */
	public static function handle_signup_confirm() {
		check_admin_referer( 'laminarflow_signup' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		self::single_site_only();
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

		$signup = Connection::signup();
		self::after_signup( Connection::confirm( wp_get_current_user(), $code ), $signup ? array( 'email' => $signup['email'] ) : array() );
	}

	/**
	 * Sends the sign-up under way again, with its email: for a new code, or when LaminarFlow's answer was not seen.
	 *
	 * @return void
	 */
	public static function handle_signup_resend() {
		check_admin_referer( 'laminarflow_signup' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		self::single_site_only();
		$signup = Connection::signup();
		if ( ! $signup ) {
			self::flash( 'error', Connection::signup_over() );
			self::back( array( 'view' => 'signup' ), 'laminarflow-service' );
		}
		$again   = 'start' === Connection::unsure_of( $signup );
		$started = Connection::start( wp_get_current_user(), (string) $signup['email'], ! empty( $signup['backup'] ), ! empty( $signup['again'] ), isset( $signup['author_id'] ) ? (int) $signup['author_id'] : 0 );
		if ( $started['ok'] && 'code' === $started['kind'] && ! $again ) {
			self::flash( 'success', __( 'A new code is on its way. The one before no longer works.', 'laminarflow' ) );
		}
		self::after_signup( $started, array( 'email' => $signup['email'] ) );
	}

	/**
	 * Goes on after LaminarFlow's answer to the sign-up: to the page once connected, otherwise to the sign-up again,
	 * with a message. An answer not seen gives a warning, not an error.
	 *
	 * @param array $result What Connection::start() or confirm() gave.
	 * @param array $form   The form's values to show again.
	 * @return void
	 */
	private static function after_signup( array $result, array $form ) {
		if ( $result['ok'] && 'connected' === $result['kind'] ) {
			self::flash(
				'success',
				$result['account_new']
					? __( 'Your LaminarFlow account is made and your site is connected.', 'laminarflow' )
					: __( 'Your site is connected to your LaminarFlow account. LaminarFlow is checking it now.', 'laminarflow' )
			);
			self::back();
		}
		if ( 'connected' === $result['kind'] ) {
			self::flash( 'warning', $result['message'] );
			self::back();
		}
		if ( ! $result['ok'] ) {
			$signup = Connection::signup();
			// A refusal after the right code is shown by the code's step itself.
			$kept = in_array( $result['kind'], array( 'site_limit', 'connect_failed' ), true ) && $signup && Connection::code_was_right( $signup ) && ! Connection::waiting( $signup );
			if ( 'site_limit' === $result['kind'] && ! $kept ) {
				// The sign-up shows this refusal in a panel of its own, without the form.
				self::flash( 'error', $result['message'], array_merge( $form, array( 'limit' => '1' ) ) );
			} elseif ( 'no_account' === $result['kind'] ) {
				// Connect again for an address without an account: the whole form, with its terms box.
				self::flash( 'error', $result['message'], array_merge( $form, array( 'full' => '1' ) ) );
			} elseif ( ! $kept ) {
				self::flash( 'unsure' === $result['kind'] ? 'warning' : 'error', $result['message'], $form );
			}
		}
		self::back( array( 'view' => 'signup' ), 'laminarflow-service' );
	}

	/**
	 * Forgets the sign-up under way.
	 *
	 * @return void
	 */
	public static function handle_signup_cancel() {
		check_admin_referer( 'laminarflow_signup' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		Connection::cancel();
		// The whole form, to type another email.
		self::back(
			array(
				'view' => 'signup',
				'full' => '1',
			),
			'laminarflow-service'
		);
	}

	// ------------------------------------------------------------------------------------------------- the connection

	/**
	 * Asks LaminarFlow for a signed link to one of its pages, then sends the browser there.
	 *
	 * @return void
	 */
	public static function handle_link() {
		check_admin_referer( 'laminarflow_link' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		$to   = isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : '';
		$link = Connection::link( $to );
		if ( ! $link['ok'] ) {
			// When the connection was forgotten, the page says so itself.
			if ( ! $link['forgotten'] ) {
				self::flash( 'error', $link['message'] );
			}
			self::back();
		}

		add_filter( 'allowed_redirect_hosts', array( self::class, 'allow_laminarflow' ) );
		wp_safe_redirect( $link['url'] );
		exit;
	}

	/**
	 * Filter allowed_redirect_hosts, for handle_link() only: lets wp_safe_redirect() go to LaminarFlow.
	 *
	 * @param string[] $hosts The hosts allowed.
	 * @return string[]
	 */
	public static function allow_laminarflow( $hosts ) {
		$hosts[] = (string) wp_parse_url( Service::base_url(), PHP_URL_HOST );

		return $hosts;
	}

	/**
	 * Connect again, when LaminarFlow's status asks for it or the connection has no signing key:
	 * Connection::reconnect() asks LaminarFlow for a new signing key.
	 *
	 * @return void
	 */
	public static function handle_reconnect() {
		check_admin_referer( 'laminarflow_reconnect' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		self::single_site_only();
		if ( ! isset( $_POST['backup'] ) || '1' !== sanitize_key( wp_unslash( $_POST['backup'] ) ) ) {
			self::flash( 'error', self::backup_required() );
			self::back();
		}
		$again = Connection::reconnect( true );
		if ( $again['ok'] ) {
			self::flash( 'success', __( 'Your site is connected to LaminarFlow again.', 'laminarflow' ) );
		} elseif ( ! $again['forgotten'] ) {
			self::flash( 'error', $again['message'] );
		}
		self::back();
	}

	/**
	 * Asks LaminarFlow to email the confirmation of the account's address again (Connection::resend()).
	 *
	 * @return void
	 */
	public static function handle_resend() {
		check_admin_referer( 'laminarflow_resend' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		$sent = Connection::resend();
		if ( $sent['ok'] ) {
			self::flash( 'success', $sent['message'] );
		} elseif ( ! $sent['forgotten'] ) {
			self::flash( 'error', $sent['message'] );
		}
		self::back();
	}

	/**
	 * Sends LaminarFlow the 6-digit code that confirms the account's address (Connection::verify()).
	 *
	 * @return void
	 */
	public static function handle_verify() {
		check_admin_referer( 'laminarflow_verify' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		$code = isset( $_POST['code'] ) ? (string) preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : '';
		$done = Connection::verify( $code );
		if ( $done['ok'] ) {
			self::flash( 'success', $done['message'] );
		} elseif ( ! $done['forgotten'] ) {
			self::flash( in_array( $done['kind'], array( 'unsure', 'waiting' ), true ) ? 'warning' : 'error', $done['message'] );
		}
		self::back();
	}

	/**
	 * Ends the connection: Connection::disconnect() deletes the connection with its signing key, then tells
	 * LaminarFlow. A warning when LaminarFlow could not be told.
	 *
	 * @return void
	 */
	public static function handle_disconnect() {
		check_admin_referer( 'laminarflow_disconnect' );
		self::allow( 'manage_options' );
		// A connection kept from a version before 1.5.0 has no signing key until Connect again: there is none to delete.
		$keyless = Connection::needs_key();
		$ended   = Connection::disconnect();
		if ( empty( $ended['told'] ) ) {
			self::flash(
				'warning',
				$keyless
					? __( 'Disconnected here: the plugin deleted the connection, which had no signing key, and refuses every request of LaminarFlow. LaminarFlow could not be told just now. Your site stays in your LaminarFlow account.', 'laminarflow' )
					: __( 'Disconnected here: the plugin deleted the key LaminarFlow signs its requests with, so this site refuses them from now on. LaminarFlow could not be told just now: it learns it at its next try.', 'laminarflow' )
			);
		}
		self::back();
	}

	/**
	 * Lets LaminarFlow change the site.
	 *
	 * @return void
	 */
	public static function handle_allow() {
		check_admin_referer( 'laminarflow_allow' );
		self::allow( 'manage_options' );
		if ( Connection::allow() ) {
			self::flash( 'success', __( 'LaminarFlow may change this site as you approve or choose there.', 'laminarflow' ) );
		} else {
			self::flash( 'error', Connection::needs_key() ? __( 'Connect this site again first.', 'laminarflow' ) : __( 'Confirm your LaminarFlow account first.', 'laminarflow' ) );
		}
		self::back( array(), 'laminarflow-service' );
	}

	/**
	 * Keeps the user chosen as the author of the articles.
	 *
	 * @return void
	 */
	public static function handle_author() {
		check_admin_referer( 'laminarflow_author' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		$chosen = isset( $_POST['author'] ) ? absint( $_POST['author'] ) : 0;
		if ( Connection::save_settings( $chosen ) ) {
			self::flash( 'success', __( 'Saved.', 'laminarflow' ) );
		} else {
			self::flash( 'error', __( 'Choose a user who may publish posts.', 'laminarflow' ) );
		}
		self::back( array(), 'laminarflow-account' );
	}

	/**
	 * Reads LaminarFlow's status, whatever the age of the one kept.
	 *
	 * @return void
	 */
	public static function handle_refresh() {
		check_admin_referer( 'laminarflow_refresh' );
		self::allow( 'manage_options' );
		Connection::clean_up();
		Connection::status( true );
		self::back();
	}

	// ------------------------------------------------------------------------------------------------- the widget

	/**
	 * Hides the dashboard widget for this user.
	 *
	 * @return void
	 */
	public static function handle_widget_hide() {
		check_admin_referer( 'laminarflow_widget' );
		self::allow( 'edit_posts' );
		update_user_meta( get_current_user_id(), self::HIDDEN_META, 1 );
		wp_safe_redirect( admin_url( 'index.php' ) );
		exit;
	}

	/**
	 * Shows the dashboard widget again for this user.
	 *
	 * @return void
	 */
	public static function handle_widget_show() {
		check_admin_referer( 'laminarflow_widget' );
		self::allow( 'edit_posts' );
		delete_user_meta( get_current_user_id(), self::HIDDEN_META );
		self::flash( 'success', __( 'LaminarFlow shows on your dashboard again.', 'laminarflow' ) );
		self::back();
	}

	// ------------------------------------------------------------------------------------------------- helpers

	/**
	 * What the page says when the box of the site's backup is not ticked.
	 *
	 * @return string
	 */
	public static function backup_required() {
		return __( 'Tick the box to confirm you have a complete backup of this website (its files and its database), kept outside it, that you know how to restore: LaminarFlow connects a website only then.', 'laminarflow' );
	}

	/**
	 * On a network of sites, goes back to the page with the reason the plugin connects nothing there.
	 *
	 * @return void
	 */
	private static function single_site_only() {
		if ( is_multisite() ) {
			self::flash( 'error', Connection::multisite_words() );
			self::back();
		}
	}

	/**
	 * Stops the request unless the user has the capability.
	 *
	 * @param string $capability The capability.
	 * @return void
	 */
	private static function allow( $capability ) {
		if ( current_user_can( $capability ) ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			wp_send_json(
				array(
					'ok'      => false,
					'message' => __( 'Sorry, you are not allowed to do that.', 'laminarflow' ),
				),
				403
			);
		}
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'laminarflow' ), '', array( 'response' => 403 ) );
	}

	/**
	 * Keeps a message for the user's next page.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message The words.
	 * @param array  $form    The sign-up form's values to show again.
	 * @return void
	 */
	public static function flash( $type, $message, array $form = array() ) {
		update_user_meta(
			get_current_user_id(),
			self::FLASH_META,
			array(
				'type'    => $type,
				'message' => $message,
				'form'    => $form,
			)
		);
	}

	/**
	 * The message kept for this user, deleted as it is read; null when there is none.
	 *
	 * @return array|null
	 */
	public static function take_flash() {
		$user  = get_current_user_id();
		$flash = get_user_meta( $user, self::FLASH_META, true );
		if ( ! is_array( $flash ) || empty( $flash['message'] ) ) {
			return null;
		}
		delete_user_meta( $user, self::FLASH_META );

		return $flash;
	}

	/**
	 * Goes back to the plugin's page.
	 *
	 * @param array  $args   Query arguments (view, full, quick).
	 * @param string $anchor The id to scroll to.
	 * @return void
	 */
	private static function back( array $args = array(), $anchor = '' ) {
		$url = add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $url . ( '' !== $anchor ? '#' . $anchor : '' ) );
		exit;
	}

	/**
	 * The menu icon, one of WordPress's Dashicons.
	 *
	 * @return string
	 */
	private static function icon() {
		return 'dashicons-chart-area';
	}
}
