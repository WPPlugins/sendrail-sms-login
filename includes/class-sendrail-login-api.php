<?php
/**
 * Sendrail API client.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around the verification part of the Sendrail HTTP API.
 */
class Sendrail_Login_API {

	const DEFAULT_BASE_URL = 'https://api.sendrail.cz';

	/**
	 * Base URL of the API, without a trailing slash.
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = defined( 'SENDRAIL_LOGIN_API_BASE' ) && SENDRAIL_LOGIN_API_BASE ? SENDRAIL_LOGIN_API_BASE : self::DEFAULT_BASE_URL;

		/**
		 * Filters the base URL of the Sendrail API (useful for automated tests).
		 *
		 * @since 1.0.0
		 *
		 * @param string $url Base URL.
		 */
		$url = apply_filters( 'sendrail_login_api_base_url', $url );

		return untrailingslashit( (string) $url );
	}

	/**
	 * Whether the API key comes from wp-config.php.
	 *
	 * @return bool
	 */
	public static function key_is_constant() {
		return defined( 'SENDRAIL_LOGIN_API_KEY' ) && '' !== trim( (string) SENDRAIL_LOGIN_API_KEY );
	}

	/**
	 * API key: the SENDRAIL_LOGIN_API_KEY constant, or the saved setting.
	 *
	 * @return string
	 */
	public static function api_key() {
		if ( self::key_is_constant() ) {
			return trim( (string) SENDRAIL_LOGIN_API_KEY );
		}
		return trim( (string) get_option( 'sendrail_login_api_key', '' ) );
	}

	/**
	 * Whether the key is a Sendrail test key: everything is checked, nothing is sent,
	 * and the code comes back in the answer instead of by SMS.
	 *
	 * @return bool
	 */
	public static function is_test_key() {
		return 0 === strpos( self::api_key(), 'sr_test_' );
	}

	/**
	 * Perform a request.
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $path    Path starting with a slash.
	 * @param array|null  $body    Data sent as JSON.
	 * @param int         $timeout Seconds to wait for the answer.
	 * @param string|null $key     API key to use instead of the saved one.
	 * @return array|WP_Error Decoded response, or WP_Error with the API error code. Error data holds `status` (0 for transport errors).
	 */
	public static function request( $method, $path, $body = null, $timeout = 15, $key = null ) {
		$key = null === $key ? self::api_key() : $key;
		if ( '' === $key ) {
			return new WP_Error( 'sendrail_login_no_key', __( 'The Sendrail API key is not set.', 'sendrail-sms-login' ), array( 'status' => 401 ) );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => 'sendrail-sms-login/' . SENDRAIL_LOGIN_VERSION,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::base_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'sendrail_login_http', $response->get_error_message(), array( 'status' => 0 ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( $status < 200 || $status >= 300 ) {
			$code    = 'http_' . $status;
			$message = '';
			if ( isset( $data['error'] ) && is_array( $data['error'] ) ) {
				$code    = isset( $data['error']['code'] ) ? sanitize_key( $data['error']['code'] ) : $code;
				$message = isset( $data['error']['message'] ) ? sanitize_text_field( $data['error']['message'] ) : '';
			}
			if ( '' === $message ) {
				/* translators: %d: HTTP status code. */
				$message = sprintf( __( 'Unexpected answer from Sendrail (HTTP %d).', 'sendrail-sms-login' ), $status );
			}
			return new WP_Error( $code, $message, array( 'status' => $status ) );
		}

		return $data;
	}

	/**
	 * Ask Sendrail to make a code and send it by SMS.
	 *
	 * @param string $to     Phone number in the international format.
	 * @param string $locale Locale of the person, picks the language of the SMS.
	 * @return array|WP_Error
	 */
	public static function send_code( $to, $locale = '' ) {
		$lang = strtolower( substr( (string) $locale, 0, 2 ) );
		$body = array(
			'to'     => $to,
			'length' => Sendrail_Login_Flow::CODE_LENGTH,
			'ttl'    => Sendrail_Login_Flow::CODE_TTL,
			'lang'   => in_array( $lang, array( 'cs', 'sk' ), true ) ? $lang : 'en',
		);

		$name = trim( preg_replace( '/[^\x20-\x7E]/', '', remove_accents( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) ) );
		/**
		 * Filters the name put in front of the text of the SMS (20 characters at most, empty for none).
		 *
		 * @since 1.0.0
		 *
		 * @param string $name Site name without diacritics.
		 */
		$name = trim( substr( (string) apply_filters( 'sendrail_login_sms_name', $name ), 0, 20 ) );
		if ( '' !== $name ) {
			$body['app'] = $name;
		}

		return self::request( 'POST', '/v1/verify', $body );
	}

	/**
	 * Ask Sendrail whether the typed code is right.
	 *
	 * @param string $verify_id ID returned by send_code().
	 * @param string $code      Code as typed.
	 * @return array|WP_Error
	 */
	public static function check_code( $verify_id, $code ) {
		return self::request( 'POST', '/v1/verify/' . rawurlencode( $verify_id ) . '/check', array( 'code' => $code ) );
	}

	/**
	 * Account information (credit).
	 *
	 * @param string|null $key     API key to check instead of the saved one.
	 * @param int         $timeout Seconds to wait for the answer.
	 * @return array|WP_Error
	 */
	public static function account( $key = null, $timeout = 15 ) {
		return self::request( 'GET', '/v1/account', null, $timeout, $key );
	}

	/**
	 * Key that hides stored test codes from somebody who can read the database but not wp-config.php.
	 *
	 * @return string
	 */
	private static function test_code_key() {
		return hash_hmac( 'sha256', 'sendrail-login-test-code', wp_salt( 'auth' ), true );
	}

	/**
	 * The `test_code` of an answer (test keys only), encrypted for storing until the page shows it.
	 *
	 * @param array $result Answer of send_code().
	 * @return string Empty without a test code.
	 */
	public static function seal_test_code( $result ) {
		$code = is_array( $result ) && isset( $result['test_code'] ) ? substr( (string) $result['test_code'], 0, 32 ) : '';
		if ( '' === $code ) {
			return '';
		}
		$nonce = random_bytes( 16 );
		$pad   = hash_hmac( 'sha256', $nonce, self::test_code_key(), true );
		return base64_encode( $nonce . ( $code ^ substr( $pad, 0, strlen( $code ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary to text for storage.
	}

	/**
	 * Read a test code stored by seal_test_code().
	 *
	 * @param string $sealed Stored value.
	 * @return string Empty when there is none.
	 */
	public static function open_test_code( $sealed ) {
		$raw = base64_decode( (string) $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reverses seal_test_code().
		if ( false === $raw || strlen( $raw ) <= 16 || strlen( $raw ) > 48 ) {
			return '';
		}
		$code = substr( $raw, 16 );
		$pad  = hash_hmac( 'sha256', substr( $raw, 0, 16 ), self::test_code_key(), true );
		return $code ^ substr( $pad, 0, strlen( $code ) );
	}

	/**
	 * Text for administrators about an error of the API: what it means and what to do.
	 *
	 * @param WP_Error $error Error returned by request().
	 * @return string
	 */
	public static function admin_error( $error ) {
		$code   = $error->get_error_code();
		$status = self::error_status( $error );
		switch ( $code ) {
			case 'invalid_api_key':
			case 'unauthorized':
			case 'http_401':
				return __( 'Sendrail does not know this API key, or the key is paused. Check the key in the Sendrail dashboard and in the settings.', 'sendrail-sms-login' );
			case 'sendrail_login_no_key':
				return $error->get_error_message();
			case 'insufficient_credit':
				return __( 'The credit of the Sendrail account has run out. Top up the credit in the Sendrail dashboard.', 'sendrail-sms-login' );
			case 'trial_exhausted':
				return __( 'The free trial messages of the Sendrail account are used up. Top up the credit to go on sending.', 'sendrail-sms-login' );
			case 'plan_requires_credit':
				return __( 'The plan of this API key is paid only from topped-up credit. Top up the credit or use a key on the Standard plan.', 'sendrail-sms-login' );
			case 'trial_recipient':
				return __( 'The Sendrail account is in trial mode and sends only to the phone number verified in that account. Top up the credit to send to other numbers.', 'sendrail-sms-login' );
			case 'phone_not_verified':
				return __( 'The Sendrail account has no verified phone number yet. Verify it in the Sendrail dashboard.', 'sendrail-sms-login' );
			case 'account_blocked':
				return __( 'The Sendrail account is blocked. Contact Sendrail support.', 'sendrail-sms-login' );
			case 'daily_limit_reached':
				return __( 'The API key has reached its limit of messages or spend per 24 hours. Raise the limit of the key in the Sendrail dashboard, or wait until older messages fall out of the 24 hours.', 'sendrail-sms-login' );
			case 'rate_limited':
				return __( 'Too many requests to Sendrail in a short time. Codes will go out again in a moment.', 'sendrail-sms-login' );
			case 'verify_rate_limited':
				return __( 'Too many codes were asked for one number: Sendrail sends at most three in ten minutes.', 'sendrail-sms-login' );
			case 'country_not_allowed':
				return __( 'The API key does not allow sending to this country. Check the allowed countries of the key in the Sendrail dashboard.', 'sendrail-sms-login' );
			case 'country_not_supported':
				return __( 'Sendrail does not send to this country on the plan of this key.', 'sendrail-sms-login' );
			case 'recipient_not_allowed':
				return __( 'The API key may send only to a list of numbers, and this one is not on it. Change the rules of the key in the Sendrail dashboard.', 'sendrail-sms-login' );
			case 'recipient_opted_out':
				return __( 'The number is on the opt-out list of the Sendrail account.', 'sendrail-sms-login' );
			case 'gateway_error':
				return __( 'Sendrail could not hand the message over to the network. Nothing was charged; try again in a moment.', 'sendrail-sms-login' );
			case 'sendrail_login_http':
				/* translators: %s: what went wrong with the connection, e.g. "the connection timed out". */
				return sprintf( __( 'Sendrail is unreachable from this server: %s. Codes cannot be sent until the server can connect to api.sendrail.cz (HTTPS, port 443).', 'sendrail-sms-login' ), self::connection_problem( $error->get_error_message() ) );
		}
		if ( $status >= 500 ) {
			/* translators: %d: HTTP status code. */
			return sprintf( __( 'Sendrail is temporarily unavailable (HTTP %d). Try again in a moment.', 'sendrail-sms-login' ), $status );
		}
		/* translators: 1: error code, 2: error message of the API (in English). */
		return sprintf( __( 'Sendrail refused the request (%1$s): %2$s', 'sendrail-sms-login' ), $code, $error->get_error_message() );
	}

	/**
	 * The common connection errors of the HTTP transport (cURL numbers and texts) in plain words.
	 *
	 * @param string $message Technical message of the transport, e.g. "cURL error 7: Failed to connect to …".
	 * @return string
	 */
	private static function connection_problem( $message ) {
		$errno = preg_match( '/cURL error (\d+)/', $message, $match ) ? (int) $match[1] : 0;
		if ( 28 === $errno || false !== stripos( $message, 'timed out' ) ) {
			return __( 'the connection timed out', 'sendrail-sms-login' );
		}
		if ( 6 === $errno || false !== stripos( $message, 'resolve' ) ) {
			return __( 'the name api.sendrail.cz could not be looked up (DNS)', 'sendrail-sms-login' );
		}
		if ( 5 === $errno ) {
			return __( 'the proxy server could not be looked up (DNS)', 'sendrail-sms-login' );
		}
		if ( 7 === $errno || false !== stripos( $message, 'refused' ) ) {
			return __( 'the connection was refused or blocked by a firewall', 'sendrail-sms-login' );
		}
		if ( in_array( $errno, array( 35, 51, 53, 54, 58, 59, 60, 77, 80, 83, 90, 91 ), true ) || preg_match( '/SSL|TLS|certificate/i', $message ) ) {
			return __( 'the secure connection (TLS) failed; the server’s CA certificates or OpenSSL may be out of date', 'sendrail-sms-login' );
		}
		if ( in_array( $errno, array( 52, 55, 56 ), true ) ) {
			return __( 'the connection was closed unexpectedly', 'sendrail-sms-login' );
		}
		if ( false !== stripos( $message, 'blocked requests through HTTP' ) ) {
			return __( 'this site blocks outgoing requests (WP_HTTP_BLOCK_EXTERNAL in wp-config.php)', 'sendrail-sms-login' );
		}
		return __( 'a network error', 'sendrail-sms-login' );
	}

	/**
	 * The technical text of a connection error, for administrators who want the details.
	 *
	 * @param WP_Error $error Error returned by request().
	 * @return string Empty for errors that are not connection errors.
	 */
	public static function technical_detail( $error ) {
		return 'sendrail_login_http' === $error->get_error_code() ? $error->get_error_message() : '';
	}

	/**
	 * HTTP status stored in an error returned by request().
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	public static function error_status( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Text of a failed send that can be shown to the person logging in or setting up a number.
	 * Problems of the site's Sendrail account are not theirs to read, so they get a general text.
	 *
	 * @param WP_Error $error Error returned by send_code().
	 * @return string
	 */
	public static function public_error( $error ) {
		switch ( $error->get_error_code() ) {
			case 'invalid_number':
				return __( 'This is not a valid mobile number.', 'sendrail-sms-login' );
			case 'country_not_allowed':
				return __( 'Codes cannot be sent to numbers in this country.', 'sendrail-sms-login' );
			case 'recipient_opted_out':
			case 'recipient_not_allowed':
				return __( 'Messages to this number are blocked.', 'sendrail-sms-login' );
			case 'verify_rate_limited':
			case 'rate_limited':
				return __( 'Too many codes were sent to this number. Wait ten minutes and try again.', 'sendrail-sms-login' );
		}
		return __( 'The SMS could not be sent. Try again in a moment or contact the administrator of this site.', 'sendrail-sms-login' );
	}

	/**
	 * Whether a failed send is a problem of the site's Sendrail account or of the connection,
	 * as opposed to a problem of one phone number.
	 *
	 * @param WP_Error $error Error returned by send_code().
	 * @return bool
	 */
	public static function is_site_problem( $error ) {
		$number = array( 'invalid_number', 'country_not_allowed', 'recipient_opted_out', 'recipient_not_allowed', 'verify_rate_limited', 'rate_limited' );
		return ! in_array( $error->get_error_code(), $number, true );
	}
}
