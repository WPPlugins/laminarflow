<?php
/**
 * The calls to LaminarFlow's API.
 *
 * @package LaminarFlow
 */

namespace LaminarFlow;

defined( 'ABSPATH' ) || exit;

/**
 * Calls LaminarFlow's API under /api/wordpress/v1, in JSON. /start and /confirm are the sign-up's and carry no token;
 * every other call carries the site's token.
 */
final class Service {

	/**
	 * LaminarFlow's address.
	 */
	const URL = 'https://www.laminarflow.ai';

	/**
	 * Seconds a call may take by default.
	 */
	const TIMEOUT = 20;

	/**
	 * Seconds /start, /confirm and /reconnect may take.
	 */
	const CONNECT_TIMEOUT = 60;

	/**
	 * LaminarFlow's address, without a trailing slash: always URL. No constant, option or filter changes where the
	 * plugin sends its calls.
	 *
	 * @return string
	 */
	public static function base_url() {
		return self::URL;
	}

	/**
	 * The address of a page of LaminarFlow's site.
	 *
	 * @param string $path The path, starting with a slash.
	 * @return string
	 */
	public static function page_url( $path ) {
		return self::base_url() . $path;
	}

	/**
	 * POST /start: a sign-up. LaminarFlow answers with a request (202), and emails a code when the address has an
	 * account. Nothing that signs in to WordPress is sent: no user name, no password.
	 *
	 * @param string $email  The email of the account.
	 * @param string $name   The display name of the user who clicked.
	 * @param bool   $backup Whether the backup box was ticked.
	 * @param bool   $again  Whether an ended connection is made again: "again" is sent in place of "terms".
	 * @return array The answer (see request()).
	 */
	public static function start( $email, $name, $backup, $again = false ) {
		$body = array(
			'email'  => $email,
			'name'   => $name,
			// home_url() would take the scheme of this request.
			'site'   => Checkup::site_address(),
			'terms'  => true,
			'plugin' => VERSION,
			'backup' => (bool) $backup,
		);
		if ( $again ) {
			unset( $body['terms'] );
			$body['again'] = true;
		}

		return self::request( 'POST', '/start', $body, '', self::CONNECT_TIMEOUT );
	}

	/**
	 * POST /confirm: the sign-up's request, with the code of its email when one was sent. LaminarFlow answers with the
	 * site's token and the key it signs its requests with.
	 *
	 * @param string $request The sign-up's request.
	 * @param string $code    The 6 digits, or an empty string when no code was emailed.
	 * @param bool   $backup  Whether the backup box was ticked.
	 * @return array The answer (see request()).
	 */
	public static function confirm( $request, $code, $backup ) {
		$body = array(
			'request' => $request,
			'backup'  => (bool) $backup,
		);
		if ( '' !== (string) $code ) {
			// A string, so that a leading zero is kept.
			$body['code'] = (string) $code;
		}

		return self::request( 'POST', '/confirm', $body, '', self::CONNECT_TIMEOUT );
	}

	/**
	 * GET /status: LaminarFlow's status of the site.
	 *
	 * @param string $token   The site's token.
	 * @param int    $timeout Seconds to wait.
	 * @param bool   $follow  Whether "follow=1" is added, for a read by the page's script.
	 * @return array The answer (see request()).
	 */
	public static function status( $token, $timeout = self::TIMEOUT, $follow = false ) {
		return self::request( 'GET', $follow ? '/status?follow=1' : '/status', null, $token, $timeout );
	}

	/**
	 * POST /link: a link that opens a page of LaminarFlow signed in.
	 *
	 * @param string $token The site's token.
	 * @param string $to    One of Connection::LINKS.
	 * @return array The answer (see request()).
	 */
	public static function link( $token, $to ) {
		return self::request( 'POST', '/link', array( 'to' => $to ), $token );
	}

	/**
	 * POST /disconnect: says that the site was disconnected or the plugin deleted.
	 *
	 * @param string $token   The site's token.
	 * @param int    $timeout Seconds to wait.
	 * @param string $reason  disconnect or uninstall.
	 * @return array The answer (see request()).
	 */
	public static function disconnect( $token, $timeout = self::TIMEOUT, $reason = 'disconnect' ) {
		return self::request( 'POST', '/disconnect', array( 'reason' => 'uninstall' === $reason ? 'uninstall' : 'disconnect' ), $token, $timeout );
	}

	/**
	 * POST /reconnect, for a connected site. Without a request: LaminarFlow answers with one (202). With it: LaminarFlow
	 * answers with a new signing key.
	 *
	 * @param string $token   The site's token.
	 * @param string $request The request LaminarFlow gave, or an empty string to ask for one.
	 * @param bool   $backup  Whether the backup box was ticked.
	 * @return array The answer (see request()).
	 */
	public static function reconnect( $token, $request, $backup ) {
		$body = array( 'backup' => (bool) $backup );
		if ( '' !== (string) $request ) {
			$body['request'] = (string) $request;
		}

		return self::request( 'POST', '/reconnect', $body, $token, self::CONNECT_TIMEOUT );
	}

	/**
	 * POST /resend: asks for the email that confirms the account's address again.
	 *
	 * @param string $token The site's token.
	 * @return array The answer (see request()).
	 */
	public static function resend( $token ) {
		return self::request( 'POST', '/resend', array(), $token );
	}

	/**
	 * POST /verify: the 6-digit code of that email.
	 *
	 * @param string $token The site's token.
	 * @param string $code  The 6 digits.
	 * @return array The answer (see request()).
	 */
	public static function verify( $token, $code ) {
		// A string, so that a leading zero is kept.
		return self::request( 'POST', '/verify', array( 'code' => (string) $code ), $token );
	}

	/**
	 * Sends one request. A "status" of 0 means that no answer came ("reason" says why); "error" and "message" are set
	 * when the answer is not a success.
	 *
	 * @param string     $method  GET or POST.
	 * @param string     $path    The path below /api/wordpress/v1.
	 * @param array|null $body    The JSON body, or null for none.
	 * @param string     $token   The site's token, or an empty string.
	 * @param int        $timeout Seconds to wait.
	 * @return array{status: int, body: array, error: string, message: string, reason: string, retry_after: int}
	 */
	private static function request( $method, $path, $body = null, $token = '', $timeout = self::TIMEOUT ) {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => 'LaminarFlow-WordPress/' . VERSION,
			'headers'     => array( 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( (object) $body );
		}
		if ( '' !== $token ) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}

		$url      = self::base_url() . '/api/wordpress/v1' . $path;
		$response = 'GET' === $method ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			$reason = Text_Signals::cut( sanitize_text_field( $response->get_error_message() ), 200 );

			return array(
				'status'      => 0,
				'body'        => array(),
				'error'       => 'unreachable',
				// The error of the HTTP request is in "reason" only.
				'message'     => __( 'LaminarFlow could not be reached. Try again in a minute.', 'laminarflow' ),
				'reason'      => $reason,
				'retry_after' => 0,
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		$answer  = array(
			'status'      => $status,
			'body'        => $decoded,
			'error'       => '',
			'message'     => '',
			'reason'      => '',
			'retry_after' => absint( wp_remote_retrieve_header( $response, 'retry-after' ) ),
		);
		if ( $status >= 200 && $status < 300 ) {
			return $answer;
		}

		$answer['error']   = isset( $decoded['error'] ) && is_string( $decoded['error'] ) && '' !== $decoded['error'] ? sanitize_key( $decoded['error'] ) : 'http_' . $status;
		$answer['message'] = isset( $decoded['message'] ) && is_string( $decoded['message'] ) ? sanitize_text_field( $decoded['message'] ) : '';
		if ( '' === $answer['message'] ) {
			$answer['message'] = sprintf(
				/* translators: %d: an HTTP status code, such as 500. */
				__( 'LaminarFlow answered with an error (%d). Try again in a minute.', 'laminarflow' ),
				$status
			);
		}

		return $answer;
	}
}
