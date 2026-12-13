<?php
/**
 * The sign-up and the connection to LaminarFlow.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * The sign-up and the connection.
 *
 * The connection (the site's token, the account's email, the key LaminarFlow signs its requests with) and the sign-up
 * under way are options that are not autoloaded. The plugin makes no WordPress user, no role and no application
 * password, and sends LaminarFlow nothing that signs in to WordPress: the signing key is made by LaminarFlow, given
 * once in its answer, and works only on this plugin's routes (Signature).
 */
final class Connection {

	/**
	 * The option of the connection.
	 */
	const OPTION = 'laminarflow_connection';

	/**
	 * The option of the sign-up under way.
	 */
	const SIGNUP_OPTION = 'laminarflow_signup';

	/**
	 * The WP-Cron event that runs expire() once the sign-up's time is over.
	 */
	const EXPIRY_HOOK = 'laminarflow_signup_expiry';

	/**
	 * The transient of LaminarFlow's last status, kept 5 minutes, or of a failed read, kept 1 minute.
	 */
	const STATUS_TRANSIENT = 'laminarflow_status';

	/**
	 * Seconds a kept status is used, by default, before status() reads it again.
	 */
	const STATUS_FRESH = 30;

	/**
	 * Seconds between two reads of the status by the page's script, and the least age at which status() reads it again
	 * when no fresh one is asked.
	 */
	const POLL_SECONDS = 5;

	/**
	 * The option of how the last connection ended (ended()), deleted at the next connection.
	 */
	const ENDED_OPTION = 'laminarflow_ended';

	/**
	 * The daily WP-Cron event that runs clean_up().
	 */
	const DAILY_HOOK = 'laminarflow_daily';

	/**
	 * Seconds the email and the score of a connection that ended are kept.
	 */
	const ENDED_KEEP = 30 * DAY_IN_SECONDS;

	/**
	 * The kinds of next action a status may hold.
	 */
	const NEXT_KINDS = array( 'confirm_address', 'connect_again', 'site_down', 'resume', 'paused', 'working', 'answer', 'review', 'beyond_plan', 'checkup', 'fix', 'fixes_used', 'owner', 'nothing' );

	/**
	 * The option of the request LaminarFlow gave for Connect again (request, at, proof), until its answer.
	 */
	const RECONNECT_OPTION = 'laminarflow_reconnect';

	/**
	 * The errors of /start and /confirm that are a refusal: they clear the doubt an earlier request left.
	 */
	const REFUSALS = array( 'code_wrong', 'code_expired', 'connect_failed', 'site_limit', 'invalid', 'backup_required', 'no_account' );

	/**
	 * Seconds a sign-up stays usable after its code was right or an answer was not seen, and a request of Connect again
	 * at most.
	 */
	const RETRY_WINDOW = 900;

	/**
	 * The pages of LaminarFlow that link() may ask a link for.
	 */
	const LINKS = array( 'inbox', 'site', 'plans', 'account', 'start', 'choose', 'fix' );

	/**
	 * Where the next action's button may lead: a page for link(), or LaminarFlow's public contact page.
	 */
	const NEXT_LINKS = array( 'inbox', 'site', 'plans', 'account', 'start', 'choose', 'contact' );

	/**
	 * The tones a next action may have.
	 */
	const TONES = array( 'stop', 'wait', 'fix', 'run', 'ok' );

	/**
	 * The connection, or null: there is none, or it was made for another address of the site (a copy of it).
	 *
	 * @return array|null
	 */
	public static function get() {
		$connection = self::kept_connection();

		return $connection && ( ! isset( $connection['address'] ) || self::address() === $connection['address'] ) ? $connection : null;
	}

	/**
	 * The connection as kept, whatever the site's address, or null.
	 *
	 * @return array|null
	 */
	private static function kept_connection() {
		$connection = get_option( self::OPTION );

		return is_array( $connection ) && ! empty( $connection['token'] ) && is_string( $connection['token'] ) ? $connection : null;
	}

	/**
	 * An address of the site as a connection keeps it: its host without "www." and its path, whatever its scheme.
	 *
	 * @param string|null $url The address, or null for the one this request has.
	 * @return string
	 */
	private static function address( $url = null ) {
		$home = wp_parse_url( null === $url ? (string) get_option( 'home' ) : $url );

		return (string) preg_replace( '/^www\./', '', strtolower( isset( $home['host'] ) ? $home['host'] : '' ) ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . rtrim( isset( $home['path'] ) ? $home['path'] : '', '/' );
	}

	/**
	 * The address WordPress stores, which a constant or a plugin can change for a request.
	 *
	 * @return string
	 */
	private static function stored_address() {
		$options = wp_load_alloptions();

		return self::address( isset( $options['home'] ) ? (string) $options['home'] : '' );
	}

	/**
	 * Whether the site has another address than a connection's, for this request and as stored.
	 *
	 * @param array $connection The connection.
	 * @return bool
	 */
	private static function moved( array $connection ) {
		return isset( $connection['address'], $connection['stored_address'] ) && self::address() !== $connection['address'] && self::stored_address() !== $connection['stored_address'];
	}

	/**
	 * The sign-up under way, or null when there is none or its time is over.
	 *
	 * @return array|null
	 */
	public static function signup() {
		$signup = get_option( self::SIGNUP_OPTION );

		return is_array( $signup ) && ! self::is_over( $signup ) ? $signup : null;
	}

	/**
	 * Whether a sign-up's time is over, or nothing of it is under way.
	 *
	 * @param array $signup The sign-up.
	 * @return bool
	 */
	private static function is_over( array $signup ) {
		return ( empty( $signup['request'] ) && ! self::waiting( $signup ) ) || time() >= self::until( $signup );
	}

	/**
	 * When a sign-up ends: at its code's expiry, or RETRY_WINDOW after the right code or the last answer not seen when that
	 * is later; RETRY_WINDOW after its first click at the latest.
	 *
	 * @param array $signup The sign-up.
	 * @return int A Unix time.
	 */
	private static function until( array $signup ) {
		$until = isset( $signup['expires_at'] ) ? (int) $signup['expires_at'] : 0;
		foreach ( array( 'code_ok_at', 'unsure_at' ) as $since ) {
			if ( ! empty( $signup[ $since ] ) ) {
				$until = max( $until, (int) $signup[ $since ] + self::RETRY_WINDOW );
			}
		}

		return min( $until, ( isset( $signup['started_at'] ) ? (int) $signup['started_at'] : 0 ) + self::RETRY_WINDOW );
	}

	/**
	 * When a sign-up ends, for the page.
	 *
	 * @param array $signup The sign-up.
	 * @return int A Unix time.
	 */
	public static function ends_at( array $signup ) {
		return self::until( $signup );
	}

	/**
	 * Saves the sign-up and plans its expiry.
	 *
	 * @param array $signup The sign-up.
	 * @return void
	 */
	private static function save_signup( array $signup ) {
		update_option( self::SIGNUP_OPTION, $signup, false );
		if ( ! wp_next_scheduled( self::EXPIRY_HOOK ) ) {
			wp_schedule_single_event( self::until( $signup ) + 1, self::EXPIRY_HOOK );
		}
	}

	/**
	 * The WP-Cron event of the sign-up's expiry: plans it again for a sign-up under way, and runs clean_up(), which
	 * deletes one that is over.
	 *
	 * @return void
	 */
	public static function expire() {
		$signup = self::signup();
		if ( $signup ) {
			self::save_signup( $signup );
		}
		self::clean_up();
	}

	/**
	 * Deletes the sign-up and its WP-Cron event.
	 *
	 * @return void
	 */
	private static function delete_signup() {
		delete_option( self::SIGNUP_OPTION );
		wp_clear_scheduled_hook( self::EXPIRY_HOOK );
	}

	/**
	 * Whether the sign-up's code was found right, so that the connection can be tried again without typing it.
	 *
	 * @param array $signup The sign-up.
	 * @return bool
	 */
	public static function code_was_right( array $signup ) {
		return ! empty( $signup['code_ok_at'] );
	}

	/**
	 * Whether the answer to the sign-up's last request was not seen: LaminarFlow may have taken it.
	 *
	 * @param array $signup The sign-up.
	 * @return bool
	 */
	public static function waiting( array $signup ) {
		return ! empty( $signup['unsure_at'] );
	}

	/**
	 * The request whose answer was not seen: "start", "confirm", or an empty string.
	 *
	 * @param array $signup The sign-up.
	 * @return string
	 */
	public static function unsure_of( array $signup ) {
		if ( ! self::waiting( $signup ) ) {
			return '';
		}

		return isset( $signup['unsure_of'] ) && 'start' === $signup['unsure_of'] ? 'start' : 'confirm';
	}

	/**
	 * Signs up: sends the email, the name and the site's address to LaminarFlow, which answers with a request, and
	 * emails a code when the address has an account. With no code to type, the request is confirmed at once
	 * (confirm()). With no clear answer the sign-up stays, for Try again.
	 *
	 * @param \WP_User $user   The user who clicked.
	 * @param string   $email  The email of the account.
	 * @param bool     $backup Whether the backup box was ticked; confirm() sends it again.
	 * @param bool     $again  Whether the site is connected again to the account of its ended connection.
	 * @param int      $author The user to publish articles as, or 0 for the sign-up's choice, else the user who clicked.
	 * @return array{ok: bool, kind: string, message: string, tries_left: int, account_new: bool}
	 */
	public static function start( \WP_User $user, $email, $backup, $again = false, $author = 0 ) {
		self::clean_up();
		if ( is_multisite() ) {
			return self::failed( 'error', self::multisite_words() );
		}
		if ( self::get() ) {
			return self::failed( 'connected', __( 'This site is connected to LaminarFlow already.', 'laminarflow' ) );
		}
		$signup = self::signup();
		if ( $signup && 0 !== strcasecmp( (string) $signup['email'], $email ) ) {
			self::delete_signup();
			$signup = null;
		}

		// Recorded before the request leaves, so that it is known when PHP stops while it waits.
		$doubt_before = $signup && ! empty( $signup['unsure_at'] ) ? (int) $signup['unsure_at'] : 0;
		$of_before    = $signup ? self::unsure_of( $signup ) : '';
		$signup       = array_merge(
			array(
				'request'     => '',
				'expires_at'  => 0,
				'code_ok_at'  => 0,
				'code'        => '',
				'code_needed' => true,
			),
			$signup ? $signup : array( 'started_at' => time() ),
			array(
				'email'     => $email,
				'user_id'   => (int) $user->ID,
				'unsure_at' => time(),
				'unsure_of' => 'start',
				'again'     => (bool) $again,
				'backup'    => $backup ? time() : 0,
				'proof'     => false,
			)
		);
		if ( $author > 0 || empty( $signup['author_id'] ) ) {
			$signup['author_id'] = $author > 0 ? (int) $author : (int) $user->ID;
		}
		self::save_signup( $signup );

		$answer = Service::start( $email, self::name_of( $user ), (bool) $backup, (bool) $again );
		$status = (int) $answer['status'];
		$body   = $answer['body'];
		if ( 202 === $status && ! empty( $body['request'] ) && is_string( $body['request'] ) ) {
			$signup['unsure_at'] = 0;
			$signup['unsure_of'] = '';
			if ( self::get() ) {
				self::delete_signup();

				return self::failed( 'connected', __( 'This site is connected to LaminarFlow already.', 'laminarflow' ) );
			}
			$expires_in = isset( $body['expires_in'] ) ? min( self::RETRY_WINDOW, absint( $body['expires_in'] ) ) : self::RETRY_WINDOW;
			$signup     = array_merge(
				$signup,
				array(
					'request'     => sanitize_text_field( $body['request'] ),
					'expires_at'  => time() + ( $expires_in > 0 ? $expires_in : self::RETRY_WINDOW ),
					'code_ok_at'  => 0,
					'code'        => '',
					// False only for a new account: LaminarFlow emailed no code for this request.
					'code_needed' => ! isset( $body['code'] ) || false !== $body['code'],
				)
			);
			self::save_signup( $signup );
			if ( ! $signup['code_needed'] ) {
				return self::confirm( $user, '' );
			}

			return array(
				'ok'          => true,
				'kind'        => 'code',
				'message'     => '',
				'tries_left'  => 0,
				'account_new' => false,
			);
		}

		// A definite answer without a request: only an error of REFUSALS clears the doubt an earlier request left.
		if ( ( $status >= 400 && $status < 500 ) || ( 503 === $status && 'mail_failed' === $answer['error'] ) ) {
			$refused = in_array( $answer['error'], self::REFUSALS, true );
			if ( 'mail_failed' === $answer['error'] && ! self::code_was_right( $signup ) ) {
				// No code can be typed after this error: the request is dropped.
				$signup['request']    = '';
				$signup['expires_at'] = 0;
				$signup['code']       = '';
			}
			$signup['unsure_at'] = $refused ? 0 : $doubt_before;
			$signup['unsure_of'] = $refused ? '' : $of_before;
			if ( '' === (string) $signup['request'] && ! self::waiting( $signup ) ) {
				self::delete_signup();
			} else {
				self::save_signup( $signup );
			}

			return self::failed( in_array( $answer['error'], array( 'site_limit', 'connect_failed', 'no_account' ), true ) ? $answer['error'] : 'error', self::message_of( $answer ) );
		}

		// No clear answer: the sign-up stays as saved above, for Try again.
		if ( 0 === $status ) {
			$message = __( 'LaminarFlow did not answer in time.', 'laminarflow' );
		} elseif ( $status >= 500 && isset( $body['message'] ) && is_string( $body['message'] ) && '' !== trim( $body['message'] ) ) {
			$message = self::message_of( $answer );
		} elseif ( $status >= 500 ) {
			/* translators: %d: an HTTP status code, such as 502. */
			$message = sprintf( __( 'LaminarFlow answered with an error (%d) before it said whether your sign-up began.', 'laminarflow' ), $status );
		} else {
			$message = __( 'LaminarFlow gave an answer the plugin does not understand.', 'laminarflow' );
		}

		return self::failed( 'unsure', $message );
	}

	/**
	 * Confirms the sign-up's request, with the code typed when one was emailed. LaminarFlow then calls this site once at
	 * the plugin's /signup route with the request (proves()), and answers with the connection and its signing key. With
	 * no clear answer the sign-up stays as saved, for Try again.
	 *
	 * @param \WP_User $user The user who clicked.
	 * @param string   $code The code typed; the saved one is used when it was right or its answer was not seen.
	 * @return array{ok: bool, kind: string, message: string, tries_left: int, account_new: bool}
	 */
	public static function confirm( \WP_User $user, $code ) {
		unset( $user );
		self::clean_up();
		if ( self::get() ) {
			return self::failed( 'connected', __( 'This site is connected to LaminarFlow already.', 'laminarflow' ) );
		}
		$signup = self::signup();
		if ( $signup && 'start' === self::unsure_of( $signup ) ) {
			return self::failed( 'unsure', __( 'LaminarFlow has not said yet whether your sign-up began. Try again first.', 'laminarflow' ) );
		}
		if ( ! $signup || '' === (string) $signup['request'] ) {
			return self::failed( 'expired', self::signup_over() );
		}

		$code = (string) preg_replace( '/\D/', '', (string) $code );
		if ( empty( $signup['code_needed'] ) ) {
			$code = '';
		} elseif ( ( self::code_was_right( $signup ) || self::waiting( $signup ) ) && ! empty( $signup['code'] ) ) {
			$code = (string) $signup['code'];
		} elseif ( 6 !== strlen( $code ) ) {
			return self::failed( 'code_wrong', __( 'Type the 6 digits of the code from the email.', 'laminarflow' ) );
		}

		// Recorded before the request leaves: the request is open to LaminarFlow's one call of /signup from now on.
		$sent_at             = time();
		$doubt_before        = isset( $signup['unsure_at'] ) ? (int) $signup['unsure_at'] : 0;
		$of_before           = self::unsure_of( $signup );
		$signup['code']      = $code;
		$signup['unsure_at'] = $sent_at;
		$signup['unsure_of'] = 'confirm';
		$signup['proof']     = true;
		self::save_signup( $signup );

		$answer = Service::confirm( (string) $signup['request'], $code, ! empty( $signup['backup'] ) );
		$body   = $answer['body'];
		if ( 200 === $answer['status'] && ! empty( $body['token'] ) && is_string( $body['token'] ) && isset( $body['secret'] ) && self::is_secret( $body['secret'] ) ) {
			$account = self::connected( $body, (string) $signup['email'], isset( $signup['author_id'] ) ? (int) $signup['author_id'] : 0, ! empty( $signup['code_needed'] ) );

			return array(
				'ok'          => true,
				'kind'        => 'connected',
				'message'     => '',
				'tries_left'  => 0,
				'account_new' => ! empty( $account['new'] ),
			);
		}
		// Whatever the answer, the request is closed to /signup again.
		$signup['proof'] = false;

		$status     = (int) $answer['status'];
		$tries_left = isset( $body['tries_left'] ) ? absint( $body['tries_left'] ) : 0;
		if ( $status >= 400 && $status < 500 ) {
			// A definite answer without a connection: only an error of REFUSALS clears the doubt an earlier request
			// left.
			$doubt               = in_array( $answer['error'], self::REFUSALS, true ) ? 0 : $doubt_before;
			$signup['unsure_at'] = $doubt;
			$signup['unsure_of'] = $doubt ? $of_before : '';
			switch ( $answer['error'] ) {
				case 'code_wrong':
					if ( 0 === $tries_left ) {
						self::delete_signup();

						return self::failed( 'expired', self::message_of( $answer ) );
					}
					$signup['code'] = '';
					self::save_signup( $signup );
					$failed               = self::failed( 'code_wrong', self::message_of( $answer ) );
					$failed['tries_left'] = $tries_left;

					return $failed;
				case 'code_expired':
					self::delete_signup();

					return self::failed( 'expired', self::message_of( $answer ) );
				case 'site_limit':
				case 'connect_failed':
					// After these errors the code counts as right, and the message is kept for the page.
					if ( ! self::code_was_right( $signup ) ) {
						$signup['code_ok_at'] = $sent_at;
					}
					$signup['refusal']      = self::message_of( $answer );
					$signup['refusal_kind'] = $answer['error'];
					self::save_signup( $signup );

					return self::failed( $answer['error'], self::message_of( $answer ) );
			}
			if ( ! self::code_was_right( $signup ) && ! self::waiting( $signup ) ) {
				$signup['code'] = '';
			}
			self::save_signup( $signup );

			return self::failed( 'error', self::message_of( $answer ) );
		}
		self::save_signup( $signup );

		// No clear answer: the sign-up stays as saved above, for Try again.
		if ( 0 === $status ) {
			$message = __( 'LaminarFlow did not answer in time.', 'laminarflow' );
		} elseif ( $status >= 500 ) {
			/* translators: %d: an HTTP status code, such as 502. */
			$message = sprintf( __( 'LaminarFlow answered with an error (%d) before it said whether your site is connected.', 'laminarflow' ), $status );
		} else {
			$message = __( 'LaminarFlow gave an answer the plugin does not understand.', 'laminarflow' );
		}

		return self::failed( 'unsure', $message );
	}

	/**
	 * Whether a value is a signing key as LaminarFlow gives it: 64 hexadecimal characters.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	private static function is_secret( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{64}\z/', $value );
	}

	/**
	 * The key LaminarFlow signs its requests to this site with, or an empty string: no connection for this address, or
	 * one without a key (a connection made by a version before 1.5.0, until Connect again).
	 *
	 * @return string
	 */
	public static function secret() {
		$connection = self::get();

		return $connection && isset( $connection['secret'] ) && self::is_secret( $connection['secret'] ) ? $connection['secret'] : '';
	}

	/**
	 * Whether the site is connected without a signing key: LaminarFlow reaches it only after Connect again.
	 *
	 * @return bool
	 */
	public static function needs_key() {
		return null !== self::get() && '' === self::secret();
	}

	/**
	 * Whether a request named to the plugin's /signup route is the one this site waits an answer for: the sign-up's,
	 * after confirm() sent it, or Connect again's. True once per sending; the request is closed again at once. This is how
	 * LaminarFlow knows that the site at this address is the one it is answering, before it connects it.
	 *
	 * @param string $named The request named.
	 * @return bool
	 */
	public static function proves( $named ) {
		if ( is_multisite() || ! is_string( $named ) || '' === $named ) {
			return false;
		}
		// Read past the option cache: another request may have saved them just now. Of the list of missing options, only
		// these two names are taken out.
		$missing = wp_cache_get( 'notoptions', 'options' );
		foreach ( array( self::SIGNUP_OPTION, self::RECONNECT_OPTION ) as $cached ) {
			wp_cache_delete( $cached, 'options' );
			if ( is_array( $missing ) ) {
				unset( $missing[ $cached ] );
			}
		}
		if ( is_array( $missing ) ) {
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
		$signup = get_option( self::SIGNUP_OPTION );
		if ( is_array( $signup ) && ! self::is_over( $signup ) && ! empty( $signup['proof'] ) && ! empty( $signup['request'] ) && is_string( $signup['request'] ) && hash_equals( $signup['request'], $named ) ) {
			$signup['proof'] = false;
			update_option( self::SIGNUP_OPTION, $signup, false );

			return true;
		}
		$again = get_option( self::RECONNECT_OPTION );
		if ( is_array( $again ) && ! empty( $again['proof'] ) && ! empty( $again['request'] ) && is_string( $again['request'] ) && isset( $again['at'] ) && time() - (int) $again['at'] < self::RETRY_WINDOW
			&& null !== self::get() && hash_equals( $again['request'], $named ) ) {
			$again['proof'] = false;
			update_option( self::RECONNECT_OPTION, $again, false );

			return true;
		}

		return false;
	}

	/**
	 * Saves the connection LaminarFlow answered with, its signing key included, and ends the sign-up.
	 *
	 * @param array  $body   LaminarFlow's answer.
	 * @param string $email  The email of the sign-up.
	 * @param int    $author The user chosen as the author of the articles.
	 * @param bool   $code   Whether the account's code was typed here.
	 * @return array The account part of the answer.
	 */
	private static function connected( array $body, $email, $author, $code ) {
		$account    = isset( $body['account'] ) && is_array( $body['account'] ) ? $body['account'] : array();
		$named      = isset( $account['email'] ) && is_string( $account['email'] ) ? sanitize_email( $account['email'] ) : '';
		$connection = array(
			'token'          => sanitize_text_field( $body['token'] ),
			'secret'         => (string) $body['secret'],
			'site'           => isset( $body['site'] ) && is_string( $body['site'] ) ? sanitize_text_field( $body['site'] ) : '',
			'email'          => '' !== $named ? $named : (string) $email,
			'new'            => ! empty( $account['new'] ),
			'connected_at'   => time(),
			'address'        => self::address(),
			'stored_address' => self::stored_address(),
			'author_id'      => self::may_author( $author ) ? (int) $author : get_current_user_id(),
			'confirmed'      => (bool) $code,
		);
		if ( isset( $account['verified'] ) && is_bool( $account['verified'] ) ) {
			$connection['verified'] = $account['verified'];
		}
		update_option( self::OPTION, $connection, false );
		self::delete_signup();
		delete_option( self::RECONNECT_OPTION );
		delete_option( Signature::NONCES_OPTION );
		delete_option( self::ENDED_OPTION );
		delete_transient( self::STATUS_TRANSIENT );
		self::daily();

		return $account;
	}

	/**
	 * Takes from a connection made by a version before 1.5.0 what it kept of that version's user and application
	 * password, once Legacy::remove() deleted those application passwords themselves. The connection stays, without a
	 * signing key (needs_key()), and notes the user Legacy::remove() left in place, if any, for the page.
	 *
	 * @param int $left The ID of that user, or 0.
	 * @return void
	 */
	public static function drop_legacy( $left = 0 ) {
		$connection = self::kept_connection();
		if ( $connection && ( isset( $connection['user_id'] ) || isset( $connection['password_uuid'] ) ) ) {
			unset( $connection['user_id'], $connection['password_uuid'], $connection['key_uuid'], $connection['linked'], $connection['disconnect_failed'] );
			if ( (int) $left > 0 ) {
				$connection['legacy_left'] = (int) $left;
			}
			update_option( self::OPTION, $connection, false );
			delete_transient( self::STATUS_TRANSIENT );
		}
	}

	/**
	 * Whether a user may be the author of the articles: one who may publish posts.
	 *
	 * @param int $chosen The user chosen.
	 * @return bool
	 */
	public static function may_author( $chosen ) {
		return (int) $chosen > 0 && user_can( (int) $chosen, 'publish_posts' );
	}

	/**
	 * The message for a network of sites, where the plugin does not connect to LaminarFlow.
	 *
	 * @return string
	 */
	public static function multisite_words() {
		return __( 'This site is part of a network of sites (multisite): the plugin does not connect a network’s sites to LaminarFlow. The quick check and its fixes work as on any site.', 'laminarflow' );
	}

	/**
	 * How the last connection ended ("why": disconnected, deactivated, removed, network, key or moved), or null. Its email and its
	 * score are given for ENDED_KEEP seconds.
	 *
	 * @return array{why: string, at: int, email: string, message: string, checkup: array|null}|null
	 */
	public static function ended() {
		$ended = get_option( self::ENDED_OPTION );
		if ( ! is_array( $ended ) || ! isset( $ended['why'] ) || ! in_array( $ended['why'], array( 'disconnected', 'deactivated', 'removed', 'network', 'key', 'moved' ), true ) ) {
			return null;
		}
		$kept = isset( $ended['at'] ) && time() - (int) $ended['at'] < self::ENDED_KEEP;

		return array(
			'why'     => $ended['why'],
			'at'      => isset( $ended['at'] ) ? (int) $ended['at'] : 0,
			'email'   => $kept && isset( $ended['email'] ) && is_string( $ended['email'] ) ? $ended['email'] : '',
			'message' => isset( $ended['message'] ) && is_string( $ended['message'] ) ? $ended['message'] : '',
			'checkup' => $kept && isset( $ended['checkup'] ) ? self::clean_checkup( $ended['checkup'] ) : null,
		);
	}

	/**
	 * A check-up kept with the connection (its score, its word, its time), each of its type; null without a score.
	 *
	 * @param mixed $checkup The value kept.
	 * @return array{score: int, grade: string, at: string}|null
	 */
	private static function clean_checkup( $checkup ) {
		if ( ! is_array( $checkup ) || ! isset( $checkup['score'] ) || ! is_numeric( $checkup['score'] ) ) {
			return null;
		}

		return array(
			'score' => max( 0, min( 100, (int) $checkup['score'] ) ),
			'grade' => isset( $checkup['grade'] ) && is_string( $checkup['grade'] ) ? Text_Signals::cut( sanitize_text_field( $checkup['grade'] ), 60 ) : '',
			'at'    => isset( $checkup['at'] ) && is_string( $checkup['at'] ) ? sanitize_text_field( $checkup['at'] ) : '',
		);
	}

	/**
	 * The score of a status: the check-up's when the status has one, else the site's; null without a score.
	 *
	 * @param array $status A status, as clean_status() gives it.
	 * @return array{score: int, grade: string, at: string}|null
	 */
	public static function checkup_of( array $status ) {
		$model = null !== $status['checkup']['state'];

		return self::clean_checkup(
			array(
				'score' => $model ? $status['checkup']['score'] : $status['site']['score'],
				'grade' => $model ? $status['checkup']['grade'] : '',
				'at'    => (string) ( $model ? $status['checkup']['at'] : $status['site']['checked_at'] ),
			)
		);
	}

	/**
	 * Whether a status says LaminarFlow works on the site; the page's script then reads it again (assets/admin.js).
	 *
	 * @param array $status A status, as clean_status() gives it.
	 * @return bool
	 */
	public static function at_work( array $status ) {
		return 'working' === $status['next']['kind'] || 'running' === $status['checkup']['state'] || ! empty( $status['site']['working'] );
	}

	/**
	 * A hash of what the page shows of a status: the page's script reloads the page when it changes.
	 *
	 * @param array $status A status, as clean_status() gives it.
	 * @return string
	 */
	public static function stamp( array $status ) {
		return md5(
			(string) wp_json_encode(
				array(
					$status['next'],
					$status['counts'],
					$status['checkup'],
					$status['connection'],
					$status['plan'],
					$status['account'],
					$status['owner_only'],
					$status['questions'],
					isset( $status['fixes'] ) ? $status['fixes'] : null,
					$status['site']['score'],
				)
			)
		);
	}

	/**
	 * Records how the connection ended, for ended().
	 *
	 * @param string $why        disconnected, deactivated, removed, network, key or moved.
	 * @param string $message    LaminarFlow's words, or an empty string.
	 * @param array  $connection The connection that ended.
	 * @return void
	 */
	private static function remember_end( $why, $message, array $connection ) {
		update_option(
			self::ENDED_OPTION,
			array(
				'why'     => $why,
				'at'      => time(),
				'email'   => isset( $connection['email'] ) && is_string( $connection['email'] ) ? $connection['email'] : '',
				'message' => Text_Signals::cut( (string) $message, 400 ),
				'checkup' => isset( $connection['checkup'] ) ? self::clean_checkup( $connection['checkup'] ) : null,
			),
			false
		);
		self::daily();
	}

	/**
	 * Activation: runs activate_site() on this site, or on every site of the network.
	 *
	 * @param bool $network_wide Whether it was activated on every site of the network.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( ! is_multisite() || ! $network_wide ) {
			self::activate_site();

			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site ) {
			switch_to_blog( (int) $site );
			self::activate_site();
			restore_current_blog();
		}
	}

	/**
	 * Activation on one site: runs run_upgrade(), and schedules clean_up() when an ended connection or a copy is kept.
	 *
	 * @return void
	 */
	private static function activate_site() {
		run_upgrade();
		if ( is_array( get_option( self::ENDED_OPTION ) ) || Kept::any() ) {
			self::daily();
		}
	}

	/**
	 * The name sent with the sign-up: the user's display name, else the login, cut to 120 characters.
	 *
	 * @param \WP_User $user The user.
	 * @return string
	 */
	private static function name_of( \WP_User $user ) {
		$name = trim( wp_strip_all_tags( (string) $user->display_name ) );

		return Text_Signals::cut( '' !== $name ? $name : (string) $user->user_login, 120 );
	}

	/**
	 * Cancels the sign-up: deletes it.
	 *
	 * @return void
	 */
	public static function cancel() {
		self::delete_signup();
	}

	/**
	 * Deactivation: runs deactivate_site() on this site, or on every site of the network.
	 *
	 * @param bool $network_wide Whether it was deactivated on every site of the network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( ! is_multisite() || ! $network_wide ) {
			self::deactivate_site();

			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site ) {
			switch_to_blog( (int) $site );
			self::deactivate_site();
			restore_current_blog();
		}
	}

	/**
	 * Deactivation on one site: deletes the sign-up and the connection with its signing key, removes what a version
	 * before 1.5.0 left (Legacy), and clears the WP-Cron events of this class. When there was a connection, LaminarFlow
	 * is then told, waiting 5 seconds at most.
	 *
	 * @return void
	 */
	private static function deactivate_site() {
		$connection = self::get();
		// First: Legacy reads what the connection and the sign-up of a version before 1.5.0 recorded.
		Legacy::remove();
		self::delete_signup();
		self::forget();
		wp_clear_scheduled_hook( self::EXPIRY_HOOK );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		if ( $connection ) {
			self::remember_end( 'deactivated', '', array_merge( $connection, array( 'email' => '' ) ) );
			wp_clear_scheduled_hook( self::DAILY_HOOK );
			Service::disconnect( $connection['token'], 5, 'disconnect' );
		}
	}

	/**
	 * Deletes what is over: the sign-up, the request of Connect again, the email and score of an ended connection; the
	 * connection on a network of sites or at another address; the copies of Kept too old. Called by WP-Cron and by the
	 * plugin's POST handlers.
	 *
	 * @return void
	 */
	public static function clean_up() {
		$signup = get_option( self::SIGNUP_OPTION );
		if ( is_array( $signup ) && self::is_over( $signup ) ) {
			self::delete_signup();
			$signup = null;
		}
		$again = get_option( self::RECONNECT_OPTION );
		if ( false !== $again && ( ! is_array( $again ) || time() - ( isset( $again['at'] ) ? (int) $again['at'] : 0 ) >= self::RETRY_WINDOW ) ) {
			delete_option( self::RECONNECT_OPTION );
		}
		$connection = self::kept_connection();
		if ( $connection && self::moved( $connection ) ) {
			// A copy of the site, or a site with a new address. LaminarFlow is told nothing.
			self::end_here( 'moved', '', array_merge( $connection, array( 'email' => '' ) ) );
			$connection = null;
		}
		if ( $connection && is_multisite() ) {
			$here = null !== self::get();
			self::end_here( 'network', '', $connection );
			if ( $here ) {
				Service::disconnect( $connection['token'], 5, 'disconnect' );
			}
			$connection = null;
		}
		$ended = get_option( self::ENDED_OPTION );
		if ( is_array( $ended ) && ( ! empty( $ended['email'] ) || ! empty( $ended['checkup'] ) ) && time() - ( isset( $ended['at'] ) ? (int) $ended['at'] : 0 ) >= self::ENDED_KEEP ) {
			$ended['email']   = '';
			$ended['checkup'] = null;
			update_option( self::ENDED_OPTION, $ended, false );
		}
		Kept::expire();
		Signature::prune();
		if ( ! $connection && ! is_array( $signup ) && ! Kept::any() && ( ! is_array( $ended ) || ( empty( $ended['email'] ) && empty( $ended['checkup'] ) ) ) ) {
			wp_clear_scheduled_hook( self::DAILY_HOOK );
		}
	}

	/**
	 * Plans clean_up() at once when something is left to delete, for the page: a page read deletes nothing itself.
	 *
	 * @return void
	 */
	public static function plan_clean_up() {
		$signup     = get_option( self::SIGNUP_OPTION );
		$connection = self::kept_connection();
		if ( ( is_array( $signup ) && self::is_over( $signup ) ) || ( $connection && ( is_multisite() || self::moved( $connection ) ) ) ) {
			wp_clear_scheduled_hook( self::EXPIRY_HOOK );
			wp_schedule_single_event( time(), self::EXPIRY_HOOK );
		}
	}

	/**
	 * Plans the daily clean_up().
	 *
	 * @return void
	 */
	public static function daily() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Ends the connection on this site: deletes the sign-up, the connection with its signing key and the status, and
	 * records how it ended. LaminarFlow's requests are refused from then on.
	 *
	 * @param string $why        disconnected, deactivated, removed, network or moved.
	 * @param string $message    LaminarFlow's words, or an empty string.
	 * @param array  $connection The connection.
	 * @return void
	 */
	private static function end_here( $why, $message, array $connection ) {
		self::delete_signup();
		self::forget();
		self::remember_end( $why, $message, $connection );
	}

	/**
	 * LaminarFlow's status of the site, as kept or read again. A refused token ends the connection; a failed read is
	 * kept 1 minute, with the plan of the status before.
	 *
	 * @param bool $fresh   Whether to read it again, whatever its age.
	 * @param int  $max_age Seconds up to which the kept status is used (POLL_SECONDS at least).
	 * @param bool $follow  Whether the page's script asks (Service::status()).
	 * @return array{ok: bool, status: array|null, read_at: int, message: string, forgotten: bool, plan: array|null}
	 */
	public static function status( $fresh = false, $max_age = self::STATUS_FRESH, $follow = false ) {
		$connection = self::get();
		$none       = array(
			'ok'        => false,
			'status'    => null,
			'read_at'   => 0,
			'message'   => '',
			'forgotten' => false,
			'plan'      => null,
		);
		if ( ! $connection ) {
			return $none;
		}

		$kept = get_transient( self::STATUS_TRANSIENT );
		if ( ! $fresh && is_array( $kept ) && isset( $kept['status'], $kept['read_at'] ) && time() - (int) $kept['read_at'] < max( self::POLL_SECONDS, (int) $max_age ) ) {
			return array_merge(
				$none,
				array(
					'ok'      => true,
					'status'  => $kept['status'],
					'read_at' => (int) $kept['read_at'],
				)
			);
		}
		if ( ! $fresh && is_array( $kept ) && isset( $kept['error'] ) ) {
			return array_merge(
				$none,
				array(
					'message' => (string) $kept['error'],
					'plan'    => isset( $kept['plan'] ) && is_array( $kept['plan'] ) ? $kept['plan'] : null,
				)
			);
		}

		$answer = Service::status( $connection['token'], Service::TIMEOUT, (bool) $follow );
		if ( 200 === $answer['status'] ) {
			$status = self::with_key_state( self::clean_status( $answer['body'] ) );
			// Kept with the connection, for a page whose status read fails and for ended().
			$verified = $status['account']['verified'];
			$checkup  = self::checkup_of( $status );
			$stored   = self::stored();
			if ( is_array( $stored ) && isset( $stored['token'] ) && $stored['token'] === $connection['token'] ) {
				$connection = $stored;
				if ( null !== $verified ) {
					$connection['verified'] = $verified;
				}
				if ( null !== $checkup ) {
					$connection['checkup'] = $checkup;
				}
				if ( $connection !== $stored ) {
					update_option( self::OPTION, $connection, false );
				}
			}
			set_transient(
				self::STATUS_TRANSIENT,
				array(
					'status'  => $status,
					'read_at' => time(),
				),
				5 * MINUTE_IN_SECONDS
			);

			return array_merge(
				$none,
				array(
					'ok'      => true,
					'status'  => $status,
					'read_at' => time(),
				)
			);
		}

		if ( 'token_invalid' === $answer['error'] ) {
			self::forget();
			self::remember_end( 'removed', self::message_of( $answer ), $connection );

			return array_merge(
				$none,
				array(
					'message'   => self::message_of( $answer ),
					'forgotten' => true,
				)
			);
		}

		// The failure replaces the kept status; only its plan stays, cleaned when it was kept.
		$plan = null;
		if ( is_array( $kept ) && isset( $kept['status']['plan'] ) && is_array( $kept['status']['plan'] ) ) {
			$plan = $kept['status']['plan'];
		} elseif ( is_array( $kept ) && isset( $kept['plan'] ) && is_array( $kept['plan'] ) ) {
			$plan = $kept['plan'];
		}
		set_transient(
			self::STATUS_TRANSIENT,
			array(
				'error'   => self::message_of( $answer ),
				'read_at' => time(),
				'plan'    => $plan,
			),
			MINUTE_IN_SECONDS
		);

		return array_merge(
			$none,
			array(
				'message' => self::message_of( $answer ),
				'plan'    => $plan,
			)
		);
	}

	/**
	 * A status as the page shows it while the connection has no signing key (a connection made by a version before
	 * 1.5.0): its next action is Connect again, in the plugin's words, whatever LaminarFlow says.
	 *
	 * @param array $status A status, as clean_status() gives it.
	 * @return array
	 */
	private static function with_key_state( array $status ) {
		if ( ! self::needs_key() ) {
			return $status;
		}
		$connection = self::get();
		$left       = $connection && ! empty( $connection['legacy_left'] ) ? get_userdata( (int) $connection['legacy_left'] ) : false;
		$removed    = $left instanceof \WP_User && $left->exists()
			/* translators: %s: the login of a WordPress user. */
			? sprintf( __( 'The update removed the role and the application passwords that versions before 1.5.0 made for LaminarFlow. Their user “%s” is still under Users, without them: delete it there if nobody uses it. What LaminarFlow changed stays.', 'laminarflow' ), $left->user_login )
			: __( 'The update removed what versions before 1.5.0 made for LaminarFlow on this site: their application passwords and, where they made one, the user “LaminarFlow” with its role. What LaminarFlow changed stays.', 'laminarflow' );

		$status['model']                = true;
		$status['connection']['state']  = 'unreachable';
		$status['connection']['reason'] = 'key';
		$status['connection']['title']  = '';
		$status['next']                 = array_merge(
			$status['next'],
			array(
				'kind'   => 'connect_again',
				'tone'   => 'stop',
				'title'  => __( 'Connect this site again', 'laminarflow' ),
				'text'   => __( 'This version of the plugin works without a WordPress user and without an application password: LaminarFlow now signs its requests with a key that works only on this plugin’s routes.', 'laminarflow' ) . ' ' . $removed . ' ' . __( 'Click Connect again to get that key. Until then the plugin refuses every request of LaminarFlow.', 'laminarflow' ),
				'action' => __( 'Connect again', 'laminarflow' ),
				'link'   => null,
				'fixes'  => null,
				'uses'   => '',
				'code'   => null,
				'count'  => null,
				'date'   => '',
			)
		);

		return $status;
	}

	/**
	 * Asks LaminarFlow for a link that opens one of its pages signed in. A refused token ends the connection.
	 *
	 * @param string $to One of LINKS.
	 * @return array{ok: bool, url: string, message: string, forgotten: bool}
	 */
	public static function link( $to ) {
		$connection = self::get();
		if ( ! $connection || ! in_array( $to, self::LINKS, true ) ) {
			return array(
				'ok'        => false,
				'url'       => '',
				'message'   => $connection ? __( 'LaminarFlow has no such page to open.', 'laminarflow' ) : __( 'This site is not connected to LaminarFlow.', 'laminarflow' ),
				'forgotten' => false,
			);
		}

		$answer = Service::link( $connection['token'], $to );
		$url    = 200 === $answer['status'] && isset( $answer['body']['url'] ) && is_string( $answer['body']['url'] ) ? esc_url_raw( $answer['body']['url'], array( 'http', 'https' ) ) : '';
		// The link signs its account in: only an address with LaminarFlow's own host and scheme is accepted.
		$base = Service::base_url();
		if ( '' !== $url && wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( $base, PHP_URL_HOST )
			&& strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) === strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) ) ) {
			return array(
				'ok'        => true,
				'url'       => $url,
				'message'   => '',
				'forgotten' => false,
			);
		}

		$forgotten = 'token_invalid' === $answer['error'];
		if ( $forgotten ) {
			self::forget();
			self::remember_end( 'removed', self::message_of( $answer ), $connection );
		}

		return array(
			'ok'        => false,
			'url'       => '',
			'message'   => 200 === $answer['status'] ? __( 'LaminarFlow did not give a link to open. Try again in a minute.', 'laminarflow' ) : self::message_of( $answer ),
			'forgotten' => $forgotten,
		);
	}

	/**
	 * Disconnects: ends the connection on this site first (end_here()), then tells LaminarFlow. "ok" is always true;
	 * "told": LaminarFlow accepted the call or refused the token; "forgotten": it refused the token.
	 *
	 * @param int $timeout Seconds to wait for LaminarFlow.
	 * @return array{ok: bool, told: bool, message: string, forgotten: bool}
	 */
	public static function disconnect( $timeout = Service::TIMEOUT ) {
		$connection = self::get();
		if ( ! $connection ) {
			return array(
				'ok'        => true,
				'told'      => true,
				'message'   => '',
				'forgotten' => false,
			);
		}
		self::end_here( 'disconnected', '', $connection );

		$answer    = Service::disconnect( $connection['token'], $timeout, 'disconnect' );
		$forgotten = 'token_invalid' === $answer['error'];
		$told      = ( $answer['status'] >= 200 && $answer['status'] < 300 ) || $forgotten;
		if ( $forgotten ) {
			self::remember_end( 'removed', self::message_of( $answer ), $connection );
		}

		return array(
			'ok'        => true,
			'told'      => $told,
			'message'   => $told && ! $forgotten ? '' : self::message_of( $answer ),
			'forgotten' => $forgotten,
		);
	}

	/**
	 * Deletion of the plugin: deletes the connection with its signing key and the sign-up, removes what a version
	 * before 1.5.0 left (Legacy), then tells LaminarFlow.
	 *
	 * @param int $timeout Seconds to wait for LaminarFlow.
	 * @return void
	 */
	public static function uninstall( $timeout ) {
		$connection = self::get();
		// First: Legacy reads what the connection and the sign-up of a version before 1.5.0 recorded.
		Legacy::remove();
		self::delete_signup();
		self::forget();
		if ( $connection ) {
			Service::disconnect( $connection['token'], $timeout, 'uninstall' );
		}
	}

	/**
	 * Connect again, while the status asks for it or the connection has no signing key: asks LaminarFlow for a request,
	 * then confirms it; LaminarFlow calls this site once at the plugin's /signup route with the request (proves()) and
	 * answers with a new signing key, which replaces the one before.
	 *
	 * @param bool $backup Whether the backup box was ticked.
	 * @return array{ok: bool, message: string, forgotten: bool}
	 */
	public static function reconnect( $backup ) {
		self::clean_up();
		$connection = self::get();
		if ( ! $connection ) {
			return array(
				'ok'        => false,
				'message'   => __( 'This site is not connected to LaminarFlow.', 'laminarflow' ),
				'forgotten' => false,
			);
		}
		if ( ! self::needs_key() ) {
			$read = self::status();
			if ( ! $read['ok'] || 'connect_again' !== $read['status']['next']['kind'] ) {
				return array(
					'ok'        => false,
					'message'   => $read['ok'] || $read['forgotten'] ? __( 'LaminarFlow does not ask for a new key now: this page shows what it asks.', 'laminarflow' ) : $read['message'],
					'forgotten' => $read['forgotten'],
				);
			}
		}
		$answer = Service::reconnect( $connection['token'], '', (bool) $backup );
		if ( 202 === (int) $answer['status'] && ! empty( $answer['body']['request'] ) && is_string( $answer['body']['request'] ) ) {
			// Recorded before the request leaves: it is open to LaminarFlow's one call of /signup from now on.
			update_option(
				self::RECONNECT_OPTION,
				array(
					'request' => sanitize_text_field( $answer['body']['request'] ),
					'at'      => time(),
					'proof'   => true,
				),
				false
			);
			$answer = Service::reconnect( $connection['token'], sanitize_text_field( $answer['body']['request'] ), (bool) $backup );
		}
		delete_option( self::RECONNECT_OPTION );
		delete_transient( self::STATUS_TRANSIENT );
		$status    = (int) $answer['status'];
		$forgotten = 'token_invalid' === $answer['error'];
		if ( 200 === $status && isset( $answer['body']['connected'], $answer['body']['secret'] ) && true === $answer['body']['connected'] && self::is_secret( $answer['body']['secret'] ) ) {
			// Read again: another request may have ended or replaced the connection.
			$now = self::stored();
			if ( ! is_array( $now ) || ! isset( $now['token'] ) || $now['token'] !== $connection['token'] ) {
				return array(
					'ok'        => false,
					'message'   => __( 'This site was disconnected from LaminarFlow while it was being connected again, so nothing was kept.', 'laminarflow' ),
					'forgotten' => false,
				);
			}
			$now['secret'] = (string) $answer['body']['secret'];
			unset( $now['legacy_left'] );
			update_option( self::OPTION, $now, false );
			delete_option( Signature::NONCES_OPTION );

			return array(
				'ok'        => true,
				'message'   => '',
				'forgotten' => false,
			);
		}
		if ( $forgotten ) {
			self::forget();
			self::remember_end( 'removed', self::message_of( $answer ), $connection );
		}
		if ( 0 === $status ) {
			$message = __( 'LaminarFlow did not answer in time. Click Connect again in a minute.', 'laminarflow' );
		} elseif ( $status >= 200 && $status < 300 ) {
			$message = __( 'LaminarFlow gave an answer the plugin does not understand. Click Connect again in a minute.', 'laminarflow' );
		} else {
			$message = self::message_of( $answer );
		}

		return array(
			'ok'        => false,
			'message'   => $message,
			'forgotten' => $forgotten,
		);
	}

	/**
	 * The user chosen as the author of the articles, or 0 when there is none who may publish posts (may_author()).
	 *
	 * @return int
	 */
	public static function author() {
		$connection = self::get();

		return $connection && ! empty( $connection['author_id'] ) && self::may_author( (int) $connection['author_id'] ) ? (int) $connection['author_id'] : 0;
	}

	/**
	 * Saves the user chosen as the author of the articles.
	 *
	 * @param int $user_id The user.
	 * @return bool Whether it was saved.
	 */
	public static function save_settings( $user_id ) {
		$connection = self::get();
		if ( ! $connection || ! self::may_author( $user_id ) ) {
			return false;
		}
		$connection['author_id'] = (int) $user_id;
		// What a version before this one kept of "Articles arrive as": articles always arrive as drafts now.
		unset( $connection['articles'] );
		update_option( self::OPTION, $connection, false );

		return true;
	}

	/**
	 * Whether the administrator confirmed the account in the plugin: its code typed here, or Allow clicked.
	 *
	 * @return bool
	 */
	public static function confirmed() {
		$connection = self::get();

		return $connection && ! empty( $connection['confirmed'] );
	}

	/**
	 * Lets LaminarFlow change the site, at the administrator's click, when the account's address is confirmed and the
	 * connection has its signing key (without one, Connect again comes first).
	 *
	 * @return bool Whether it was saved.
	 */
	public static function allow() {
		$connection = self::get();
		if ( ! $connection || self::needs_key() || ( isset( $connection['verified'] ) && false === $connection['verified'] ) ) {
			return false;
		}
		$connection['confirmed'] = true;
		update_option( self::OPTION, $connection, false );

		return true;
	}

	/**
	 * Records the site's address with a connection kept without one.
	 *
	 * @return void
	 */
	public static function mark_address() {
		$connection = self::kept_connection();
		if ( $connection && ! isset( $connection['address'] ) ) {
			$connection['address']        = self::address();
			$connection['stored_address'] = self::stored_address();
			update_option( self::OPTION, $connection, false );
		}
	}

	/**
	 * Asks LaminarFlow to email the account's address again, with a code or a link to confirm it. A refused token ends
	 * the connection.
	 *
	 * @return array{ok: bool, message: string, forgotten: bool}
	 */
	public static function resend() {
		$connection = self::get();
		if ( ! $connection ) {
			return array(
				'ok'        => false,
				'message'   => __( 'This site is not connected to LaminarFlow.', 'laminarflow' ),
				'forgotten' => false,
			);
		}
		$answer = Service::resend( $connection['token'] );
		if ( $answer['status'] >= 200 && $answer['status'] < 300 ) {
			$email = isset( $answer['body']['email'] ) && is_string( $answer['body']['email'] ) ? sanitize_email( $answer['body']['email'] ) : '';
			delete_transient( self::STATUS_TRANSIENT );
			if ( isset( $answer['body']['code'] ) && true === $answer['body']['code'] ) {
				return array(
					'ok'        => true,
					'message'   => sprintf(
						/* translators: %s: an email address. */
						__( 'We sent a new code to %s. The code of an earlier email no longer works.', 'laminarflow' ),
						'' !== $email ? $email : $connection['email']
					),
					'forgotten' => false,
				);
			}

			return array(
				'ok'        => true,
				'message'   => sprintf(
					/* translators: %s: an email address. */
					__( 'We sent the link again to %s. Click it and Autopilot starts.', 'laminarflow' ),
					'' !== $email ? $email : $connection['email']
				),
				'forgotten' => false,
			);
		}
		if ( 'token_invalid' === $answer['error'] ) {
			self::forget();
			self::remember_end( 'removed', self::message_of( $answer ), $connection );

			return array(
				'ok'        => false,
				'message'   => self::message_of( $answer ),
				'forgotten' => true,
			);
		}
		if ( 409 === $answer['status'] && 'confirmed' === $answer['error'] ) {
			// The kept status was read before the confirmation.
			delete_transient( self::STATUS_TRANSIENT );

			return array(
				'ok'        => true,
				'message'   => self::message_of( $answer ),
				'forgotten' => false,
			);
		}

		return array(
			'ok'        => false,
			'message'   => self::message_of( $answer ),
			'forgotten' => false,
		);
	}

	/**
	 * Sends the code that confirms the account's address. A refused token ends the connection. The "kind" is verified,
	 * forgotten, waiting, refused, unsure or error.
	 *
	 * @param string $code The code typed.
	 * @return array{ok: bool, kind: string, message: string, forgotten: bool}
	 */
	public static function verify( $code ) {
		$connection = self::get();
		if ( ! $connection ) {
			return array(
				'ok'        => false,
				'kind'      => 'error',
				'message'   => __( 'This site is not connected to LaminarFlow.', 'laminarflow' ),
				'forgotten' => false,
			);
		}
		if ( 1 !== preg_match( '/^\d{6}$/', (string) $code ) ) {
			return array(
				'ok'        => false,
				'kind'      => 'error',
				'message'   => __( 'Type the 6 digits of the code from the email.', 'laminarflow' ),
				'forgotten' => false,
			);
		}
		$answer = Service::verify( $connection['token'], $code );
		$status = (int) $answer['status'];
		if ( 200 === $status && isset( $answer['body']['verified'] ) && true === $answer['body']['verified'] ) {
			// Read again: another request may have ended or replaced the connection.
			$now = self::stored();
			if ( is_array( $now ) && isset( $now['token'] ) && $now['token'] === $connection['token'] ) {
				$now['verified']  = true;
				$now['confirmed'] = true;
				update_option( self::OPTION, $now, false );
			}
			delete_transient( self::STATUS_TRANSIENT );

			return array(
				'ok'        => true,
				'kind'      => 'verified',
				'message'   => __( 'Your email address is confirmed. Autopilot starts now.', 'laminarflow' ),
				'forgotten' => false,
			);
		}
		if ( 'token_invalid' === $answer['error'] ) {
			self::forget();
			self::remember_end( 'removed', self::message_of( $answer ), $connection );

			return array(
				'ok'        => false,
				'kind'      => 'forgotten',
				'message'   => self::message_of( $answer ),
				'forgotten' => true,
			);
		}
		delete_transient( self::STATUS_TRANSIENT );
		if ( $status >= 400 && $status < 500 ) {
			return array(
				'ok'        => false,
				'kind'      => 409 === $status ? 'waiting' : 'refused',
				'message'   => self::message_of( $answer ),
				'forgotten' => false,
			);
		}
		if ( 0 === $status ) {
			$why = __( 'LaminarFlow did not answer in time.', 'laminarflow' );
		} elseif ( $status >= 500 ) {
			/* translators: %d: an HTTP status code, such as 502. */
			$why = sprintf( __( 'LaminarFlow answered with an error (%d).', 'laminarflow' ), $status );
		} else {
			$why = __( 'LaminarFlow gave an answer the plugin does not understand.', 'laminarflow' );
		}

		return array(
			'ok'        => false,
			'kind'      => 'unsure',
			'message'   => $why . ' ' . __( 'So the plugin cannot say whether your address is confirmed: if this page still asks for the code, type it again in a minute.', 'laminarflow' ),
			'forgotten' => false,
		);
	}

	/**
	 * Whether the account's address is to be confirmed, as the status says or, without one, as kept with the connection.
	 *
	 * @param array $connection The connection.
	 * @param array $status     The status, as status() gives it.
	 * @return bool
	 */
	public static function unconfirmed( array $connection, array $status ) {
		if ( $status['ok'] && isset( $status['status']['account']['verified'] ) ) {
			return false === $status['status']['account']['verified'];
		}

		return isset( $connection['verified'] ) && false === $connection['verified'];
	}

	/**
	 * The option of the connection, read past the option cache: another request may have changed it.
	 *
	 * @return mixed
	 */
	private static function stored() {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return get_option( self::OPTION );
	}

	/**
	 * Deletes the connection with its signing key, the request of Connect again, the numbers of LaminarFlow's requests
	 * and the status.
	 *
	 * @return void
	 */
	public static function forget() {
		delete_option( self::OPTION );
		delete_option( self::RECONNECT_OPTION );
		delete_option( Signature::NONCES_OPTION );
		delete_option( Signature::LOCK_OPTION );
		delete_transient( self::STATUS_TRANSIENT );
	}

	/**
	 * The kept status, without a call to LaminarFlow; null when none is kept.
	 *
	 * @return array|null
	 */
	public static function kept_status() {
		$kept = self::get() ? get_transient( self::STATUS_TRANSIENT ) : false;

		return is_array( $kept ) && isset( $kept['status'], $kept['read_at'] ) && is_array( $kept['status'] ) ? $kept['status'] : null;
	}

	/**
	 * Whether the kept status says LaminarFlow works on the site; Admin::handle_state() then reads it again for the
	 * page.
	 *
	 * @return bool
	 */
	public static function kept_at_work() {
		$kept = self::kept_status();

		return null !== $kept && self::at_work( $kept );
	}

	/**
	 * When the kept status was read (a Unix time), or 0 when none is kept.
	 *
	 * @return int
	 */
	public static function kept_read_at() {
		$kept = self::get() ? get_transient( self::STATUS_TRANSIENT ) : false;

		return is_array( $kept ) && isset( $kept['status'], $kept['read_at'] ) ? (int) $kept['read_at'] : 0;
	}

	/**
	 * The message for a sign-up whose time is over or that another tab ended.
	 *
	 * @return string
	 */
	public static function signup_over() {
		return __( 'This sign-up is no longer under way: its time is over, or it was ended from another tab. Start again with your email.', 'laminarflow' );
	}

	/**
	 * The message of a failed answer: LaminarFlow's, or the plugin's when it gave none.
	 *
	 * @param array $answer The answer.
	 * @return string
	 */
	private static function message_of( array $answer ) {
		if ( '' !== $answer['message'] ) {
			return $answer['message'];
		}

		return __( 'LaminarFlow gave an answer the plugin does not understand. Try again in a minute.', 'laminarflow' );
	}

	/**
	 * A failed result of start() or confirm().
	 *
	 * @param string $kind    What happened.
	 * @param string $message The message for the page.
	 * @return array{ok: bool, kind: string, message: string, tries_left: int, account_new: bool}
	 */
	private static function failed( $kind, $message ) {
		return array(
			'ok'          => false,
			'kind'        => $kind,
			'message'     => $message,
			'tries_left'  => 0,
			'account_new' => false,
		);
	}

	/**
	 * LaminarFlow's status as the plugin keeps and shows it: known fields only, each made of its type.
	 *
	 * @param array $body The JSON body.
	 * @return array
	 */
	private static function clean_status( array $body ) {
		$site       = isset( $body['site'] ) && is_array( $body['site'] ) ? $body['site'] : array();
		$plan       = isset( $body['plan'] ) && is_array( $body['plan'] ) ? $body['plan'] : array();
		$trial      = isset( $plan['trial'] ) && is_array( $plan['trial'] ) ? $plan['trial'] : null;
		$account    = isset( $body['account'] ) && is_array( $body['account'] ) ? $body['account'] : array();
		$connection = isset( $body['connection'] ) && is_array( $body['connection'] ) ? $body['connection'] : array();
		$checkup    = isset( $body['checkup'] ) && is_array( $body['checkup'] ) ? $body['checkup'] : array();
		$counts     = isset( $body['counts'] ) && is_array( $body['counts'] ) ? $body['counts'] : array();
		$next       = isset( $body['next'] ) && is_array( $body['next'] ) ? $body['next'] : array();
		$owner_only = array();
		foreach ( isset( $body['owner_only'] ) && is_array( $body['owner_only'] ) ? $body['owner_only'] : array() as $line ) {
			if ( is_array( $line ) && '' !== self::words( $line, 'title', 200 ) ) {
				$owner_only[] = array(
					// The page may handle this type itself; any other is left out.
					'type'   => isset( $line['type'] ) && 'search_engines_off' === $line['type'] ? 'search_engines_off' : '',
					'title'  => self::words( $line, 'title', 200 ),
					'who'    => isset( $line['who'] ) && 'host' === $line['who'] ? 'host' : 'you',
					'action' => self::words( $line, 'action', 200 ),
					'link'   => isset( $line['link'] ) && in_array( $line['link'], self::LINKS, true ) ? $line['link'] : 'site',
					'button' => self::words( $line, 'button', 80 ),
				);
			}
		}
		$questions = array();
		foreach ( isset( $body['questions'] ) && is_array( $body['questions'] ) ? $body['questions'] : array() as $line ) {
			if ( is_array( $line ) ) {
				$questions[] = array(
					'question' => self::words( $line, 'question', 300 ),
					'title'    => self::words( $line, 'title', 200 ),
				);
			}
		}
		// The card of the other fixes, kept only with its words.
		$card   = isset( $body['fixes'] ) && is_array( $body['fixes'] ) ? $body['fixes'] : array();
		$issues = array();
		foreach ( isset( $card['issues'] ) && is_array( $card['issues'] ) ? $card['issues'] : array() as $line ) {
			if ( is_array( $line ) && '' !== self::words( $line, 'title', 200 ) ) {
				$issues[] = array(
					'type'  => isset( $line['type'] ) && is_string( $line['type'] ) ? sanitize_key( $line['type'] ) : '',
					'title' => self::words( $line, 'title', 200 ),
				);
			}
		}
		$fixes = '' !== self::words( $card, 'words', 300 ) ? array(
			'label'  => self::words( $card, 'label', 80 ),
			'words'  => self::words( $card, 'words', 300 ),
			'held'   => isset( $card['held'] ) && is_numeric( $card['held'] ) ? absint( $card['held'] ) : 0,
			'action' => self::words( $card, 'action', 80 ),
			'uses'   => self::words( $card, 'uses', 200 ),
			'link'   => isset( $card['link'] ) && in_array( $card['link'], self::LINKS, true ) ? $card['link'] : 'site',
			'count'  => isset( $card['count'] ) && is_numeric( $card['count'] ) ? absint( $card['count'] ) : count( $issues ),
			'issues' => $issues,
		) : null;

		return array(
			// Whether the answer has a next action of a known kind.
			'model'      => isset( $next['kind'] ) && in_array( $next['kind'], self::NEXT_KINDS, true ),
			'connection' => array(
				'state'         => isset( $connection['state'] ) && in_array( $connection['state'], array( 'connected', 'unreachable', 'paused', 'unconfirmed' ), true ) ? $connection['state'] : 'connected',
				'reason'        => isset( $connection['reason'] ) && in_array( $connection['reason'], array( 'key', 'down' ), true ) ? $connection['reason'] : null,
				'title'         => self::words( $connection, 'title', 200 ),
				'paused_by'     => isset( $connection['paused_by'] ) && in_array( $connection['paused_by'], array( 'you', 'laminarflow' ), true ) ? $connection['paused_by'] : null,
				'paused_reason' => self::words( $connection, 'paused_reason', 400 ),
				'details'       => self::words( $connection, 'details', 400 ),
			),
			'checkup'    => array(
				'state' => isset( $checkup['state'] ) && in_array( $checkup['state'], array( 'never', 'running', 'done', 'failed' ), true ) ? $checkup['state'] : null,
				'score' => isset( $checkup['score'] ) && is_numeric( $checkup['score'] ) ? max( 0, min( 100, (int) $checkup['score'] ) ) : null,
				'at'    => isset( $checkup['at'] ) && is_string( $checkup['at'] ) ? sanitize_text_field( $checkup['at'] ) : null,
				'grade' => self::words( $checkup, 'grade', 60 ),
			),
			'counts'     => array(
				'to_prepare' => isset( $counts['to_prepare'] ) ? absint( $counts['to_prepare'] ) : 0,
				'questions'  => isset( $counts['questions'] ) ? absint( $counts['questions'] ) : 0,
				'ready'      => isset( $counts['ready'] ) ? absint( $counts['ready'] ) : 0,
				'stuck'      => isset( $counts['stuck'] ) ? absint( $counts['stuck'] ) : 0,
				'owner'      => isset( $counts['owner'] ) ? absint( $counts['owner'] ) : 0,
				'fixed'      => isset( $counts['fixed'] ) ? absint( $counts['fixed'] ) : 0,
				// Drafts with nothing to approve.
				'notes'      => self::count_of( $body, $counts, 'notes' ),
			),
			'next'       => array(
				'kind'   => isset( $next['kind'] ) && in_array( $next['kind'], self::NEXT_KINDS, true ) ? $next['kind'] : '',
				'tone'   => isset( $next['tone'] ) && in_array( $next['tone'], self::TONES, true ) ? $next['tone'] : '',
				'title'  => self::words( $next, 'title', 200 ),
				'text'   => self::words( $next, 'text', 600 ),
				'action' => self::words( $next, 'action', 80 ),
				'link'   => isset( $next['link'] ) && in_array( $next['link'], self::NEXT_LINKS, true ) ? $next['link'] : null,
				'fixes'  => isset( $next['fixes'] ) && is_numeric( $next['fixes'] ) ? absint( $next['fixes'] ) : null,
				// What the action costs, shown under its button.
				'uses'   => self::words( $next, 'uses', 200 ),
				// For confirm_address: true for a code to type; otherwise the button asks for a new email.
				'code'   => isset( $next['code'] ) && is_bool( $next['code'] ) ? $next['code'] : null,
				'count'  => isset( $next['count'] ) && is_numeric( $next['count'] ) ? absint( $next['count'] ) : null,
				'date'   => isset( $next['date'] ) && is_string( $next['date'] ) && false !== strtotime( sanitize_text_field( $next['date'] ) ) ? sanitize_text_field( $next['date'] ) : '',
			),
			'owner_only' => $owner_only,
			'questions'  => $questions,
			'fixes'      => $fixes,
			'account'    => array(
				'verified' => isset( $account['verified'] ) && is_bool( $account['verified'] ) ? $account['verified'] : null,
			),
			'site'       => array(
				'url'        => isset( $site['url'] ) && is_string( $site['url'] ) ? esc_url_raw( $site['url'] ) : '',
				'score'      => isset( $site['score'] ) && is_numeric( $site['score'] ) ? max( 0, min( 100, (int) $site['score'] ) ) : null,
				'checked_at' => isset( $site['checked_at'] ) && is_string( $site['checked_at'] ) ? sanitize_text_field( $site['checked_at'] ) : null,
				'working'    => ! empty( $site['working'] ),
				'connected'  => ! isset( $site['connected'] ) || ! empty( $site['connected'] ),
				'findings'   => isset( $site['findings'] ) ? absint( $site['findings'] ) : 0,
			),
			'waiting'    => isset( $body['waiting'] ) ? absint( $body['waiting'] ) : 0,
			'plan'       => array(
				'name'       => isset( $plan['name'] ) && is_string( $plan['name'] ) ? sanitize_text_field( $plan['name'] ) : '',
				'trial'      => $trial ? array(
					'fixes_left' => isset( $trial['fixes_left'] ) ? absint( $trial['fixes_left'] ) : 0,
					'ends_at'    => isset( $trial['ends_at'] ) && is_string( $trial['ends_at'] ) ? sanitize_text_field( $trial['ends_at'] ) : '',
				) : null,
				'fixes_left' => isset( $plan['fixes_left'] ) && is_numeric( $plan['fixes_left'] ) ? absint( $plan['fixes_left'] ) : null,
				'pending'    => isset( $plan['pending'] ) && true === $plan['pending'],
			),
		);
	}

	/**
	 * A count given at the top of the answer or among its counts, or null.
	 *
	 * @param array  $body   The answer.
	 * @param array  $counts Its counts.
	 * @param string $key    The field.
	 * @return int|null
	 */
	private static function count_of( array $body, array $counts, $key ) {
		foreach ( array( $body, $counts ) as $part ) {
			if ( isset( $part[ $key ] ) && is_numeric( $part[ $key ] ) ) {
				return absint( $part[ $key ] );
			}
		}

		return null;
	}

	/**
	 * A field of the answer as plain text cut to a length, or an empty string when it is not a string.
	 *
	 * @param array  $data The answer's part.
	 * @param string $key  The field.
	 * @param int    $max  The most characters.
	 * @return string
	 */
	private static function words( array $data, $key, $max ) {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? Text_Signals::cut( sanitize_text_field( $data[ $key ] ), $max ) : '';
	}
}
