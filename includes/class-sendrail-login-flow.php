<?php
/**
 * The second step of the login.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stops a login after the password, sends the code and finishes the login once the code is right.
 */
class Sendrail_Login_Flow {

	const ACTION      = 'sendrail_login';
	const CODE_LENGTH = 6;
	const CODE_TTL    = 300;
	const SESSION_TTL = 900;
	const RESEND_WAIT = 30;
	const REUSE_FOR   = 60;

	/**
	 * Session tokens created during this request, to be destroyed when the login is stopped.
	 *
	 * @var string[]
	 */
	private static $tokens = array();

	/**
	 * Whether this request was authenticated with an application password.
	 *
	 * @var bool
	 */
	private static $app_password = false;

	/**
	 * Whether the plugin itself is finishing a login right now.
	 *
	 * @var bool
	 */
	private static $completing = false;

	/**
	 * Page the person logging in came from, for the link back.
	 *
	 * @var string
	 */
	private static $origin = '';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'set_logged_in_cookie', array( __CLASS__, 'collect_token' ), 10, 6 );
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 1, 2 );
		add_action( 'login_form_' . self::ACTION, array( __CLASS__, 'page' ) );
		add_action( 'application_password_did_authenticate', array( __CLASS__, 'note_app_password' ) );
		add_filter( 'authenticate', array( __CLASS__, 'block_api_password' ), 100 );
		add_action( 'password_reset', array( __CLASS__, 'forget_devices_of' ) );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
	}

	/**
	 * A new password means the old one may have leaked: every device has to show the code again.
	 *
	 * @param WP_User $user User whose password is being reset.
	 */
	public static function forget_devices_of( $user ) {
		if ( $user instanceof WP_User ) {
			Sendrail_Login_User::forget_devices( $user->ID );
		}
	}

	/**
	 * Forget remembered devices when the password is changed on the profile.
	 *
	 * @param int     $user_id User ID.
	 * @param WP_User $old     User before the change.
	 */
	public static function on_profile_update( $user_id, $old = null ) {
		$user = get_userdata( $user_id );
		if ( $user && $old instanceof WP_User && $user->user_pass !== $old->user_pass ) {
			Sendrail_Login_User::forget_devices( $user_id );
		}
	}

	/**
	 * Remember the session token of a cookie set during this request.
	 *
	 * @param string $cookie     Cookie value.
	 * @param int    $expire     Expiry of the cookie.
	 * @param int    $expiration Expiry of the login.
	 * @param int    $user_id    User ID.
	 * @param string $scheme     Cookie scheme.
	 * @param string $token      Session token.
	 */
	public static function collect_token( $cookie, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ) {
		if ( '' !== (string) $token ) {
			self::$tokens[] = (string) $token;
		}
	}

	/**
	 * Note that an application password was used.
	 */
	public static function note_app_password() {
		self::$app_password = true;
	}

	/**
	 * XML-RPC cannot ask for a code, so the account password alone must not be enough there.
	 * Application passwords keep working for users with SMS login on; a user who still has to set up the SMS login
	 * that the role requires has none (see Sendrail_Login_Guard).
	 *
	 * @param WP_User|WP_Error|null $user Result of the authentication so far.
	 * @return WP_User|WP_Error|null
	 */
	public static function block_api_password( $user ) {
		if ( ! $user instanceof WP_User || self::$app_password || sendrail_login_is_off() || ! defined( 'XMLRPC_REQUEST' ) || ! XMLRPC_REQUEST ) {
			return $user;
		}
		if ( Sendrail_Login_User::is_enabled( $user->ID ) ) {
			return new WP_Error( 'sendrail_login_api', __( 'This account logs in with an SMS code. Use an application password here.', 'sendrail-sms-login' ) );
		}
		if ( Sendrail_Login_User::must_set_up( $user ) ) {
			return new WP_Error( 'sendrail_login_api', __( 'This account has to set up SMS login first.', 'sendrail-sms-login' ) );
		}
		return $user;
	}

	/**
	 * Address of the page that asks for the code.
	 *
	 * @param bool $interim Whether the login runs in the "session expired" window.
	 * @return string
	 */
	private static function page_url( $interim = false ) {
		$args = array( 'action' => self::ACTION );
		if ( $interim ) {
			$args['interim-login'] = '1';
		}
		return add_query_arg( $args, wp_login_url() );
	}

	/**
	 * Set or delete a cookie on the paths WordPress uses for the login.
	 *
	 * @param string $name    Cookie name.
	 * @param string $value   Value, empty to delete.
	 * @param int    $expires Expiry as a timestamp.
	 */
	private static function set_cookie( $name, $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		$paths = array_unique( array( COOKIEPATH ? COOKIEPATH : '/', SITECOOKIEPATH ? SITECOOKIEPATH : '/' ) );
		foreach ( $paths as $path ) {
			setcookie(
				$name,
				$value,
				array(
					'expires'  => '' === $value ? time() - YEAR_IN_SECONDS : $expires,
					'path'     => $path,
					'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
	}

	/**
	 * Read one of the plugin's cookies.
	 *
	 * @param string $name Cookie name.
	 * @return string
	 */
	private static function get_cookie( $name ) {
		return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}

	/**
	 * Name of the cookie that holds the unfinished login.
	 *
	 * @return string
	 */
	private static function state_cookie() {
		return 'sendrail_login_' . COOKIEHASH;
	}

	/**
	 * Name of the cookie of a remembered device.
	 *
	 * @return string
	 */
	private static function device_cookie() {
		return 'sendrail_login_device_' . COOKIEHASH;
	}

	/**
	 * Name of the transient that holds an unfinished login.
	 *
	 * @param string $token Secret from the cookie.
	 * @return string
	 */
	private static function state_key( $token ) {
		return 'sendrail_login_s_' . hash( 'sha256', $token );
	}

	/**
	 * Unfinished login of this browser.
	 *
	 * @return array|null State with the key `token`, or null.
	 */
	private static function load_state() {
		$token = self::get_cookie( self::state_cookie() );
		if ( ! preg_match( '/^[A-Za-z0-9]{40}$/', $token ) ) {
			return null;
		}
		$state = get_transient( self::state_key( $token ) );
		if ( ! is_array( $state ) || empty( $state['user_id'] ) ) {
			return null;
		}
		$state['token'] = $token;
		return $state;
	}

	/**
	 * Save an unfinished login.
	 *
	 * @param array $state State with the key `token`.
	 */
	private static function save_state( $state ) {
		$token = $state['token'];
		unset( $state['token'] );
		$left = max( 1, (int) $state['until'] - time() );
		set_transient( self::state_key( $token ), $state, $left );
	}

	/**
	 * Forget an unfinished login.
	 *
	 * @param array $state State with the key `token`.
	 */
	private static function drop_state( $state ) {
		delete_transient( self::state_key( $state['token'] ) );
		self::set_cookie( self::state_cookie(), '', 0 );
	}

	/**
	 * Whether this browser is a remembered device of the user.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function is_known_device( $user_id ) {
		$parts = explode( '|', self::get_cookie( self::device_cookie() ), 2 );
		if ( 2 !== count( $parts ) || (int) $parts[0] !== (int) $user_id ) {
			return false;
		}
		return Sendrail_Login_User::is_known_device( $user_id, $parts[1] );
	}

	/**
	 * Remember or clear the problem that stops codes from being sent, for the notice in the administration.
	 *
	 * @param WP_Error|null $error Error of a failed send, null after a successful one.
	 */
	private static function note_problem( $error ) {
		$problem = get_option( 'sendrail_login_problem', array() );
		if ( null === $error ) {
			if ( $problem ) {
				delete_option( 'sendrail_login_problem' );
			}
			return;
		}
		if ( ! Sendrail_Login_API::is_site_problem( $error ) ) {
			return;
		}
		$same = is_array( $problem ) && isset( $problem['code'] ) && $problem['code'] === $error->get_error_code();
		update_option(
			'sendrail_login_problem',
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'status'  => Sendrail_Login_API::error_status( $error ),
				'since'   => $same ? (int) $problem['since'] : time(),
				'count'   => ( $same ? (int) $problem['count'] : 0 ) + 1,
			),
			false
		);
	}

	/**
	 * Send a code for an unfinished login, or take over the one sent a moment ago for the same user.
	 *
	 * @param WP_User $user  User logging in.
	 * @param array   $state State, changed in place.
	 * @param bool    $fresh Whether a new SMS must be sent.
	 * @return true|WP_Error
	 */
	private static function send_code( $user, &$state, $fresh = false ) {
		$last = get_user_meta( $user->ID, Sendrail_Login_User::META_LAST, true );
		if ( ! $fresh && is_array( $last ) && ! empty( $last['id'] ) && time() - (int) $last['at'] < self::REUSE_FOR ) {
			$state['verify_id'] = (string) $last['id'];
			$state['sent_at']   = (int) $last['at'];
			$state['test_code'] = isset( $last['test_code'] ) ? (string) $last['test_code'] : '';
			return true;
		}

		$result = Sendrail_Login_API::send_code( Sendrail_Login_User::phone( $user->ID ), get_user_locale( $user ) );
		if ( is_wp_error( $result ) ) {
			self::note_problem( $result );
			return $result;
		}
		self::note_problem( null );

		$state['verify_id'] = isset( $result['id'] ) ? (string) $result['id'] : '';
		$state['sent_at']   = time();
		$state['test_code'] = Sendrail_Login_API::seal_test_code( $result );
		update_user_meta(
			$user->ID,
			Sendrail_Login_User::META_LAST,
			array(
				'id'        => $state['verify_id'],
				'at'        => $state['sent_at'],
				'test_code' => $state['test_code'],
			)
		);

		return true;
	}

	/**
	 * Stop a login that passed the password and ask for the code.
	 *
	 * @param string  $user_login Username.
	 * @param WP_User $user       User who has just logged in.
	 */
	public static function on_login( $user_login, $user = null ) {
		if ( self::$completing || sendrail_login_is_off() ) {
			return;
		}
		if ( ! $user instanceof WP_User ) {
			$user = get_user_by( 'login', $user_login );
		}
		if ( ! $user instanceof WP_User || ! Sendrail_Login_User::is_enabled( $user->ID ) || self::is_known_device( $user->ID ) ) {
			return;
		}

		/**
		 * Filters whether this login has to be confirmed with a code.
		 *
		 * @since 1.0.0
		 *
		 * @param bool    $required True for a user with SMS login on an unknown device.
		 * @param WP_User $user     User logging in.
		 */
		if ( ! apply_filters( 'sendrail_login_code_required', true, $user ) ) {
			return;
		}

		// Take back what the password step has just handed out.
		$sessions = WP_Session_Tokens::get_instance( $user->ID );
		foreach ( self::$tokens as $token ) {
			$sessions->destroy( $token );
		}
		self::$tokens = array();
		wp_clear_auth_cookie();

		// phpcs:disable WordPress.Security.NonceVerification -- The login form has no nonce; only the wish where to go next is read.
		$redirect_to = '';
		if ( isset( $_REQUEST['redirect_to'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) );
		} elseif ( isset( $_POST['redirect'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_POST['redirect'] ) );
		} elseif ( isset( $_POST['woocommerce-login-nonce'] ) ) {
			// The shop form sends no target: WooCommerce returns to the page the form was on.
			$redirect_to = esc_url_raw( wp_get_raw_referer() ? wp_get_raw_referer() : home_url( '/' ) );
		}
		$remember = ! empty( $_POST['rememberme'] );
		$interim  = isset( $_REQUEST['interim-login'] );
		// phpcs:enable WordPress.Security.NonceVerification

		$state = array(
			'token'       => wp_generate_password( 40, false ),
			'user_id'     => $user->ID,
			'redirect_to' => $redirect_to,
			'remember'    => $remember,
			'interim'     => $interim,
			'until'       => time() + self::SESSION_TTL,
			'verify_id'   => '',
			'sent_at'     => 0,
			'test_code'   => '',
			'send_error'  => '',
		);

		$sent = self::send_code( $user, $state );
		if ( is_wp_error( $sent ) ) {
			$state['send_error'] = Sendrail_Login_API::public_error( $sent );
		}

		self::save_state( $state );
		self::set_cookie( self::state_cookie(), $state['token'], $state['until'] );

		wp_safe_redirect( self::page_url( $interim ) );
		exit;
	}

	/**
	 * The page that asks for the code (wp-login.php?action=sendrail_login).
	 */
	public static function page() {
		$state = self::load_state();
		$user  = $state ? get_userdata( (int) $state['user_id'] ) : false;
		if ( ! $state || ! $user || sendrail_login_is_off() || ! Sendrail_Login_User::is_enabled( $user->ID ) ) {
			if ( $state ) {
				self::drop_state( $state );
			}
			wp_safe_redirect( wp_login_url() );
			exit;
		}

		$errors = new WP_Error();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

		if ( 'POST' === $method ) {
			$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'sendrail_login_code' ) ) {
				$errors->add( 'expired', __( 'The form has expired. Please try again.', 'sendrail-sms-login' ) );
			} elseif ( isset( $_POST['sendrail_login_resend'] ) ) {
				self::resend( $user, $state, $errors );
			} else {
				$typed = isset( $_POST['sendrail_login_code'] ) ? sanitize_text_field( wp_unslash( $_POST['sendrail_login_code'] ) ) : '';
				if ( self::check( $user, $state, $typed, $errors ) ) {
					self::complete( $user, $state, ! empty( $_POST['sendrail_login_remember'] ) );
				}
			}
		} elseif ( '' !== $state['send_error'] ) {
			$errors->add( 'send', $state['send_error'] );
		}

		self::render( $user, $state, $errors );
		exit;
	}

	/**
	 * Send the code once more.
	 *
	 * @param WP_User  $user   User logging in.
	 * @param array    $state  State, changed in place.
	 * @param WP_Error $errors Messages for the page.
	 */
	private static function resend( $user, &$state, $errors ) {
		$wait = (int) $state['sent_at'] + self::RESEND_WAIT - time();
		if ( $wait > 0 ) {
			/* translators: %d: number of seconds. */
			$errors->add( 'wait', sprintf( _n( 'A code was sent a moment ago. You can ask for another one in %d second.', 'A code was sent a moment ago. You can ask for another one in %d seconds.', $wait, 'sendrail-sms-login' ), $wait ) );
			return;
		}

		$sent = self::send_code( $user, $state, true );
		if ( is_wp_error( $sent ) ) {
			$state['send_error'] = Sendrail_Login_API::public_error( $sent );
			$errors->add( 'send', $state['send_error'] );
		} else {
			$state['send_error'] = '';
			$errors->add( 'sent', __( 'A new code is on its way.', 'sendrail-sms-login' ), 'message' );
		}
		self::save_state( $state );
	}

	/**
	 * Check what the person typed: the code from the SMS or a backup code.
	 *
	 * @param WP_User  $user   User logging in.
	 * @param array    $state  State.
	 * @param string   $typed  Text as typed.
	 * @param WP_Error $errors Messages for the page.
	 * @return bool
	 */
	private static function check( $user, $state, $typed, $errors ) {
		$code = preg_replace( '/[^0-9]/', '', $typed );

		if ( Sendrail_Login_User::looks_like_backup_code( $code ) ) {
			$locked = Sendrail_Login_User::backup_locked_for( $user->ID );
			if ( $locked <= 0 && Sendrail_Login_User::use_backup_code( $user->ID, $code ) ) {
				return true;
			}
			$locked = Sendrail_Login_User::backup_locked_for( $user->ID );
			if ( $locked > 0 ) {
				$minutes = (int) ceil( $locked / 60 );
				/* translators: %d: number of minutes. */
				$errors->add( 'locked', sprintf( _n( 'Too many wrong backup codes. Try again in %d minute.', 'Too many wrong backup codes. Try again in %d minutes.', $minutes, 'sendrail-sms-login' ), $minutes ) );
			} else {
				$errors->add( 'wrong', __( 'This backup code is not valid.', 'sendrail-sms-login' ) );
			}
			return false;
		}

		if ( strlen( $code ) !== self::CODE_LENGTH ) {
			/* translators: 1: number of digits of the code from the SMS, 2: number of digits of a backup code. */
			$errors->add( 'format', sprintf( __( 'Type the %1$d digits from the SMS, or a backup code of %2$d digits.', 'sendrail-sms-login' ), self::CODE_LENGTH, Sendrail_Login_User::BACKUP_LENGTH ) );
			return false;
		}
		if ( '' === $state['verify_id'] ) {
			$errors->add( 'nocode', __( 'No code has been sent yet. Ask for a new one, or use a backup code.', 'sendrail-sms-login' ) );
			return false;
		}

		$result = Sendrail_Login_API::check_code( $state['verify_id'], $code );
		if ( is_wp_error( $result ) ) {
			$errors->add( 'api', __( 'The code could not be checked right now. Try again in a moment, or use a backup code.', 'sendrail-sms-login' ) );
			return false;
		}
		if ( ! empty( $result['valid'] ) ) {
			return true;
		}

		$status = isset( $result['status'] ) ? (string) $result['status'] : '';
		$left   = isset( $result['attempts_left'] ) ? (int) $result['attempts_left'] : 0;
		if ( 'pending' === $status && $left > 0 ) {
			/* translators: %d: number of tries. */
			$errors->add( 'wrong', sprintf( _n( 'Wrong code. %d try left.', 'Wrong code. %d tries left.', $left, 'sendrail-sms-login' ), $left ) );
		} elseif ( 'expired' === $status ) {
			$errors->add( 'expired', __( 'The code has expired. Ask for a new one.', 'sendrail-sms-login' ) );
		} else {
			$errors->add( 'used', __( 'This code is no longer valid. Ask for a new one.', 'sendrail-sms-login' ) );
		}
		return false;
	}

	/**
	 * Finish the login.
	 *
	 * @param WP_User $user            User logging in.
	 * @param array   $state           State.
	 * @param bool    $remember_device Whether to skip the code on this device next time.
	 */
	private static function complete( $user, $state, $remember_device ) {
		self::drop_state( $state );
		delete_user_meta( $user->ID, Sendrail_Login_User::META_LAST );

		if ( $remember_device && Sendrail_Login_User::remember_days() > 0 ) {
			list( $secret, $expires ) = Sendrail_Login_User::add_device( $user->ID );
			self::set_cookie( self::device_cookie(), $user->ID . '|' . $secret, $expires );
		}

		self::$completing = true;
		wp_set_auth_cookie( $user->ID, ! empty( $state['remember'] ) );
		wp_set_current_user( $user->ID );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core hook the plugin held back at the password step.
		do_action( 'wp_login', $user->user_login, $user );
		self::$completing = false;

		if ( ! empty( $state['interim'] ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-login.php reads this global to draw the "session expired" window.
			$GLOBALS['interim_login'] = 'success';
			login_header( '', '<p class="message">' . esc_html__( 'You have logged in successfully.', 'sendrail-sms-login' ) . '</p>' );
			echo '</div>';
			/** This action is documented in wp-login.php */
			do_action( 'login_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			echo '</body></html>';
			exit;
		}

		$requested = (string) $state['redirect_to'];
		$target    = '' !== $requested ? $requested : admin_url();
		/** This filter is documented in wp-login.php */
		$target = apply_filters( 'login_redirect', $target, $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		if ( ( '' === $target || 'wp-admin/' === $target || admin_url() === $target ) && ! $user->has_cap( 'edit_posts' ) ) {
			$target = $user->has_cap( 'read' ) ? admin_url( 'profile.php' ) : home_url( '/' );
		}

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Draw the page.
	 *
	 * @param WP_User  $user   User logging in.
	 * @param array    $state  State.
	 * @param WP_Error $errors Messages for the page.
	 */
	private static function render( $user, $state, $errors ) {
		$interim = ! empty( $state['interim'] );
		if ( $interim ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-login.php reads this global to draw the "session expired" window.
			$GLOBALS['interim_login'] = true;
		}

		$test_code = time() < (int) $state['sent_at'] + self::CODE_TTL ? Sendrail_Login_API::open_test_code( $state['test_code'] ) : '';
		if ( '' !== $test_code ) {
			/* translators: %s: the verification code. */
			$errors->add( 'test', sprintf( __( 'Test key: no SMS was sent. The code is %s.', 'sendrail-sms-login' ), $test_code ), 'message' );
		}

		self::$origin = self::origin( (string) $state['redirect_to'] );
		add_filter( 'login_headerurl', array( __CLASS__, 'header_url' ) );
		add_filter( 'login_headertext', array( __CLASS__, 'header_text' ) );
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'site_logo' ) );
		add_filter( 'login_site_html_link', array( __CLASS__, 'back_link' ) );

		login_header( __( 'Verification code', 'sendrail-sms-login' ), '', $errors );
		?>
		<form name="sendrail_login_form" id="loginform" action="<?php echo esc_url( self::page_url( $interim ) ); ?>" method="post" autocomplete="off">
			<?php wp_nonce_field( 'sendrail_login_code', '_wpnonce', false ); ?>
			<p>
				<?php
				if ( '' !== $state['verify_id'] ) {
					/* translators: %s: phone number with hidden digits. */
					echo esc_html( sprintf( __( 'We sent a code by SMS to %s.', 'sendrail-sms-login' ), Sendrail_Login_User::hint( Sendrail_Login_User::phone( $user->ID ) ) ) );
				} else {
					esc_html_e( 'The code could not be sent. Ask for it again, or use a backup code.', 'sendrail-sms-login' );
				}
				?>
			</p>
			<p style="margin-top:16px">
				<label for="sendrail_login_code"><?php esc_html_e( 'Code from the SMS or a backup code', 'sendrail-sms-login' ); ?></label>
				<input type="text" name="sendrail_login_code" id="sendrail_login_code" class="input" value="" size="20" inputmode="numeric" autocomplete="one-time-code" autocapitalize="off" />
			</p>
			<?php if ( Sendrail_Login_User::remember_days() > 0 ) : ?>
				<p class="forgetmenot">
					<input name="sendrail_login_remember" type="checkbox" id="sendrail_login_remember" value="1" />
					<label for="sendrail_login_remember">
						<?php
						$days = Sendrail_Login_User::remember_days();
						/* translators: %d: number of days. */
						echo esc_html( sprintf( _n( 'Do not ask on this device for %d day', 'Do not ask on this device for %d days', $days, 'sendrail-sms-login' ), $days ) );
						?>
					</label>
				</p>
			<?php endif; ?>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Log In', 'sendrail-sms-login' ); ?>" />
			</p>
			<p style="clear:both;padding-top:16px">
				<button type="submit" name="sendrail_login_resend" value="1" class="button" formnovalidate><?php esc_html_e( 'Send the code again', 'sendrail-sms-login' ); ?></button>
			</p>
		</form>
		<?php if ( ! $interim ) : ?>
			<p id="nav">
				<a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Log in as someone else', 'sendrail-sms-login' ); ?></a>
			</p>
		<?php endif; ?>
		<?php
		login_footer( 'sendrail_login_code' );
	}

	/**
	 * Page of this site outside the administration the person came from (for example a page of the shop),
	 * or the home page.
	 *
	 * @param string $redirect_to Where the login was to go.
	 * @return string
	 */
	private static function origin( $redirect_to ) {
		$url = '' !== $redirect_to ? wp_validate_redirect( $redirect_to, '' ) : '';
		if ( '' === $url || 0 === strpos( $url, admin_url() ) ) {
			return home_url( '/' );
		}
		return $url;
	}

	/**
	 * The logo above the form leads to the site instead of wordpress.org.
	 *
	 * @return string
	 */
	public static function header_url() {
		return home_url( '/' );
	}

	/**
	 * Text of the logo above the form: the name of the site.
	 *
	 * @return string
	 */
	public static function header_text() {
		return get_bloginfo( 'name', 'display' );
	}

	/**
	 * Show the logo of the site (the theme's custom logo, or the site icon) instead of the WordPress logo, when there is one.
	 */
	public static function site_logo() {
		$logo = (int) get_theme_mod( 'custom_logo' );
		$url  = $logo ? wp_get_attachment_image_url( $logo, 'medium' ) : '';
		if ( ! $url ) {
			$url = get_site_icon_url( 84 );
		}
		if ( $url ) {
			wp_add_inline_style( 'login', '.login h1 a{background-image:url("' . esc_url( $url ) . '");background-size:contain;background-position:center;width:auto;max-width:320px;height:84px}' );
		}
	}

	/**
	 * The link under the form goes back to the page the person came from.
	 *
	 * @return string
	 */
	public static function back_link() {
		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::$origin ),
			/* translators: %s: name of the site. */
			esc_html( sprintf( __( '← Back to %s', 'sendrail-sms-login' ), get_bloginfo( 'name' ) ) )
		);
	}
}
