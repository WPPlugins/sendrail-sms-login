<?php
/**
 * Holds users whose role must use SMS login until they have set it up.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * A user whose role must use SMS login and who has not set it up yet logs in with the password alone.
 * Until the setup is done, such a session may read pages and set SMS login up, nothing else:
 * the administration sends it to the setup, and REST, XML-RPC, application passwords, admin-ajax,
 * admin-post, uploads and front-end forms refuse it.
 */
class Sendrail_Login_Guard {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_loaded', array( __CLASS__, 'front' ), 0 );
		add_action( 'admin_init', array( __CLASS__, 'admin' ), 0 );
		// After the cookie check of core (100), so that the user is known and a missing nonce has made the request anonymous.
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest' ), 101 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'application_passwords' ), 10, 2 );
	}

	/**
	 * The current user when it has to set SMS login up first.
	 *
	 * @return WP_User|null
	 */
	private static function held_user() {
		if ( ! is_user_logged_in() ) {
			return null;
		}
		$user = wp_get_current_user();
		return Sendrail_Login_User::must_set_up( $user ) ? $user : null;
	}

	/**
	 * Where the user sets SMS login up: the profile, or My account of WooCommerce for users WooCommerce keeps out of
	 * the administration.
	 *
	 * @param WP_User $user User.
	 * @return string
	 */
	public static function setup_url( $user ) {
		if ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'myaccount' ) > 0
			&& ! user_can( $user, 'edit_posts' ) && ! user_can( $user, 'manage_woocommerce' ) && ! user_can( $user, 'view_admin_dashboard' ) ) {
			return wc_get_endpoint_url( 'edit-account', '', wc_get_page_permalink( 'myaccount' ) ) . '#sendrail-login';
		}
		return admin_url( 'profile.php#sendrail-login' );
	}

	/**
	 * Text of a refusal.
	 *
	 * @return string
	 */
	private static function message() {
		return __( 'Your role on this site has to use SMS login. Until you set it up, your account cannot do anything else.', 'sendrail-sms-login' );
	}

	/**
	 * Refuse the request and stop.
	 *
	 * @param WP_User $user Current user.
	 */
	private static function refuse( $user ) {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides the format of the refusal.
		if ( wp_doing_ajax() || wp_is_json_request() || isset( $_GET['rest_route'] ) || false !== strpos( $uri, '/' . rest_get_url_prefix() . '/' ) ) {
			wp_send_json(
				array(
					'code'    => 'sendrail_login_setup_required',
					'message' => self::message(),
					'data'    => array( 'status' => 403 ),
				),
				403
			);
		}
		wp_die(
			'<p>' . esc_html( self::message() ) . '</p><p><a href="' . esc_url( self::setup_url( $user ) ) . '">' . esc_html__( 'Set up SMS login', 'sendrail-sms-login' ) . '</a></p>',
			esc_html__( 'SMS login', 'sendrail-sms-login' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * HTTP method of the request.
	 *
	 * @return string
	 */
	private static function method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * Front end, REST and every other entry point outside the administration: refuse anything but reading.
	 * Runs before WooCommerce handles its forms (account details, addresses, payment methods, cart, checkout).
	 */
	public static function front() {
		global $pagenow;

		if ( is_admin() || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || 'wp-login.php' === $pagenow ) {
			return;
		}
		// Without the login cookie the request cannot belong to a held session; the user is not looked up then,
		// so that application passwords are still tried later in REST requests.
		if ( in_array( self::method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) || empty( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
			return;
		}
		$user = self::held_user();
		if ( $user ) {
			self::refuse( $user );
		}
	}

	/**
	 * Administration: only the profile (and, for administrators, the settings of this plugin) until the setup is done.
	 */
	public static function admin() {
		global $pagenow;

		$user = self::held_user();
		if ( ! $user ) {
			return;
		}

		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compares the name of the action; the action checks its own nonce.
			$action = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '';
			/**
			 * Filters the admin-ajax actions a user may use before setting up SMS login that the role requires.
			 *
			 * @since 1.0.1
			 *
			 * @param string[] $actions Actions of this plugin and of the profile screen.
			 */
			$allowed = (array) apply_filters( 'sendrail_login_setup_ajax_actions', array( 'sendrail_login', 'sendrail_login_test', 'generate-password', 'destroy-sessions' ) );
			if ( 'admin-ajax.php' !== $pagenow || ! in_array( $action, $allowed, true ) ) {
				self::refuse( $user );
			}
			return;
		}

		if ( 'profile.php' === $pagenow || self::is_own_settings( $user ) ) {
			return;
		}
		if ( 'GET' !== self::method() ) {
			self::refuse( $user );
		}
		wp_safe_redirect( self::setup_url( $user ) );
		exit;
	}

	/**
	 * Whether an administrator opens or saves the settings of this plugin, which may be the cause of the duty.
	 *
	 * @param WP_User $user Current user.
	 * @return bool
	 */
	private static function is_own_settings( $user ) {
		global $pagenow;

		if ( ! user_can( $user, 'manage_options' ) ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- Only compares names; options.php checks its nonce.
		if ( 'options-general.php' === $pagenow ) {
			return isset( $_GET['page'] ) && Sendrail_Login_Settings::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) );
		}
		if ( 'options.php' === $pagenow ) {
			return isset( $_POST['option_page'] ) && Sendrail_Login_Settings::GROUP === sanitize_key( wp_unslash( $_POST['option_page'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification
		return false;
	}

	/**
	 * REST API: refuse a held session. Reading the WooCommerce cart (Store API) stays possible, so that shop pages
	 * with cart blocks keep working; changing it does not (front() refuses the POST before it gets here).
	 *
	 * @param WP_Error|null|true $result Result of the authentication so far.
	 * @return WP_Error|null|true
	 */
	public static function rest( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$user = self::held_user();
		if ( ! $user ) {
			return $result;
		}
		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		if ( 'GET' === self::method() && 0 === strpos( $route, '/wc/store/' ) ) {
			return $result;
		}
		return new WP_Error( 'sendrail_login_setup_required', self::message(), array( 'status' => 403 ) );
	}

	/**
	 * No application passwords (neither new nor existing ones) until the required setup is done:
	 * they would skip the second step for good.
	 *
	 * @param bool    $available Whether application passwords are available.
	 * @param WP_User $user      User.
	 * @return bool
	 */
	public static function application_passwords( $available, $user ) {
		return $available && ! Sendrail_Login_User::must_set_up( $user );
	}
}
