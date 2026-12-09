<?php
/**
 * Where a user switches SMS login on and off.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * The "SMS login" box on the profile screen, in the [sendrail_login] shortcode and in the WooCommerce account.
 */
class Sendrail_Login_Profile {

	const NONCE         = 'sendrail_login_profile';
	const STARTS_USER   = 5;
	const STARTS_SITE   = 30;
	const STARTS_WINDOW = HOUR_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'show_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_exemption' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_exemption' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'wp_ajax_sendrail_login', array( __CLASS__, 'ajax' ) );
		add_filter( 'manage_users_columns', array( __CLASS__, 'users_column' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'users_column_value' ), 10, 3 );
		add_shortcode( 'sendrail_login', array( __CLASS__, 'shortcode' ) );
		add_action( 'woocommerce_after_edit_account_form', array( __CLASS__, 'woocommerce_section' ) );
	}

	/**
	 * Roles that may switch SMS login on.
	 *
	 * @return string[]
	 */
	public static function allowed_roles() {
		$roles = get_option( 'sendrail_login_allowed_roles' );
		if ( ! is_array( $roles ) ) {
			// Until the settings are saved: everyone except plain subscribers and shop customers.
			$roles = array_diff( array_keys( wp_roles()->roles ), array( 'subscriber', 'customer' ) );
		}
		return array_values( array_map( 'strval', $roles ) );
	}

	/**
	 * Whether the user may switch SMS login on.
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	public static function is_allowed( $user ) {
		if ( ! $user instanceof WP_User || ! $user->exists() ) {
			return false;
		}
		return Sendrail_Login_User::is_required( $user ) || (bool) array_intersect( self::allowed_roles(), (array) $user->roles );
	}

	/**
	 * Whether the box has anything to show to the current user about the given user.
	 *
	 * @param WP_User $user User the box is about.
	 * @return bool
	 */
	private static function is_visible( $user ) {
		if ( sendrail_login_is_off() ) {
			return false;
		}
		return Sendrail_Login_User::is_enabled( $user->ID ) || self::is_allowed( $user );
	}

	/**
	 * Load the script and the style of the box.
	 */
	public static function enqueue() {
		wp_enqueue_style( 'sendrail-login', plugins_url( 'assets/css/profile.css', SENDRAIL_LOGIN_FILE ), array(), SENDRAIL_LOGIN_VERSION );
		wp_enqueue_script( 'sendrail-login', plugins_url( 'assets/js/profile.js', SENDRAIL_LOGIN_FILE ), array(), SENDRAIL_LOGIN_VERSION, true );
		wp_localize_script(
			'sendrail-login',
			'sendrailLogin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'failed'  => __( 'The request failed. Reload the page and try again.', 'sendrail-sms-login' ),
			)
		);
	}

	/**
	 * Load the assets on the profile screens.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function admin_assets( $hook ) {
		if ( in_array( $hook, array( 'profile.php', 'user-edit.php' ), true ) ) {
			self::enqueue();
		}
	}

	/**
	 * Section on the profile screen.
	 *
	 * @param WP_User $user User being edited.
	 */
	public static function profile_section( $user ) {
		$own      = get_current_user_id() === $user->ID;
		$can_free = current_user_can( 'manage_options' ) && (bool) array_intersect( Sendrail_Login_User::required_roles(), (array) $user->roles );

		if ( sendrail_login_is_off() ) {
			if ( current_user_can( 'manage_options' ) ) {
				echo '<h2 id="sendrail-login">' . esc_html__( 'SMS login', 'sendrail-sms-login' ) . '</h2>';
				echo '<p>' . wp_kses( Sendrail_Login_Settings::off_text(), array( 'a' => array( 'href' => array() ) ) ) . '</p>';
			}
			return;
		}
		if ( ! self::is_visible( $user ) && ! $can_free ) {
			return;
		}
		?>
		<h2 id="sendrail-login"><?php esc_html_e( 'SMS login', 'sendrail-sms-login' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Code by SMS at login', 'sendrail-sms-login' ); ?></th>
				<td>
					<?php
					if ( $own ) {
						self::box( $user, 'admin' );
					} else {
						self::box_of_other( $user );
					}
					?>
				</td>
			</tr>
			<?php if ( $can_free ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Exemption', 'sendrail-sms-login' ); ?></th>
					<td>
						<label for="sendrail_login_exempt">
							<input type="checkbox" name="sendrail_login_exempt" id="sendrail_login_exempt" value="1" <?php checked( Sendrail_Login_User::is_exempt( $user->ID ) ); ?> />
							<?php esc_html_e( 'This user does not have to use SMS login, although the role requires it (for example because of a foreign phone number).', 'sendrail-sms-login' ); ?>
						</label>
						<input type="hidden" name="sendrail_login_exempt_shown" value="1" />
					</td>
				</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	/**
	 * Save the exemption ticked by an administrator.
	 *
	 * @param int $user_id User being saved.
	 */
	public static function save_exemption( $user_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The profile screen has checked its nonce before this hook.
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_user', $user_id ) || ! isset( $_POST['sendrail_login_exempt_shown'] ) ) {
			return;
		}
		if ( ! empty( $_POST['sendrail_login_exempt'] ) ) {
			update_user_meta( $user_id, Sendrail_Login_User::META_EXEMPT, 1 );
		} else {
			delete_user_meta( $user_id, Sendrail_Login_User::META_EXEMPT );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Shortcode [sendrail_login]: the box for the logged-in visitor.
	 *
	 * @return string
	 */
	public static function shortcode() {
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! self::is_visible( $user ) ) {
			return '';
		}
		self::enqueue();
		ob_start();
		self::box( $user, function_exists( 'is_account_page' ) && is_account_page() ? 'account' : 'front' );
		return (string) ob_get_clean();
	}

	/**
	 * Section under the account details form of WooCommerce.
	 */
	public static function woocommerce_section() {
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! self::is_visible( $user ) ) {
			return;
		}
		self::enqueue();
		echo '<h3 id="sendrail-login">' . esc_html__( 'SMS login', 'sendrail-sms-login' ) . '</h3>';
		// A form of its own, so that the theme and WooCommerce style its fields like those of the account details.
		// It is never sent: the buttons work through admin-ajax.php.
		echo '<form class="woocommerce-form sendrail-login-form" action="#" novalidate>';
		self::box( $user, 'account' );
		echo '</form>';
	}

	/**
	 * The box of the current user.
	 *
	 * @param WP_User $user    Current user.
	 * @param string  $context Where the box is: admin, front (shortcode) or account (WooCommerce My account).
	 */
	private static function box( $user, $context ) {
		echo '<div class="sendrail-login-box" data-user="' . esc_attr( $user->ID ) . '" data-context="' . esc_attr( $context ) . '">';
		self::box_inner( $user, array(), $context );
		echo '</div>';
	}

	/**
	 * CSS classes of a button: the administration's own, or the theme's (and WooCommerce's) on the front end.
	 *
	 * @param string $context Where the box is (see box()).
	 * @param bool   $primary Whether it is the main button.
	 * @return string
	 */
	private static function button_class( $context, $primary = false ) {
		if ( 'admin' === $context ) {
			return $primary ? 'button button-primary' : 'button';
		}
		return ( 'account' === $context ? 'woocommerce-Button ' : '' ) . 'button wp-element-button';
	}

	/**
	 * What an administrator sees about somebody else.
	 *
	 * @param WP_User $user   User being edited.
	 * @param array   $notice Message after a button; the wrapper is printed only without one.
	 */
	private static function box_of_other( $user, $notice = array() ) {
		$wrap = empty( $notice );
		if ( $wrap ) {
			echo '<div class="sendrail-login-box" data-user="' . esc_attr( $user->ID ) . '">';
		}
		self::notice( $notice );
		if ( Sendrail_Login_User::is_enabled( $user->ID ) ) {
			/* translators: %s: phone number with hidden digits. */
			echo '<p>' . esc_html( sprintf( __( 'On. Codes go to %s.', 'sendrail-sms-login' ), Sendrail_Login_User::hint( Sendrail_Login_User::phone( $user->ID ) ) ) ) . '</p>';
			echo '<p><button type="button" class="button" data-sendrail-step="reset" data-confirm="' . esc_attr__( 'Switch SMS login off for this user? They will log in with the password only until they set it up again.', 'sendrail-sms-login' ) . '">' . esc_html__( 'Switch off for this user', 'sendrail-sms-login' ) . '</button></p>';
			echo '<p class="description">' . esc_html__( 'Use this when the user has lost the phone and the backup codes.', 'sendrail-sms-login' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Off. Only the user can switch it on, because the phone number has to be confirmed with a code.', 'sendrail-sms-login' ) . '</p>';
		}
		if ( $wrap ) {
			echo '</div>';
		}
	}

	/**
	 * Print a message inside the box.
	 *
	 * @param array $notice Message: `type` (success or error), `text` and optionally `codes`.
	 */
	private static function notice( $notice ) {
		if ( empty( $notice['text'] ) ) {
			return;
		}
		$class = 'error' === $notice['type'] ? 'sendrail-login-error' : 'sendrail-login-ok';
		echo '<p class="sendrail-login-msg ' . esc_attr( $class ) . '" role="status">' . esc_html( $notice['text'] ) . '</p>';
		if ( ! empty( $notice['codes'] ) ) {
			echo '<div class="sendrail-login-codes">';
			echo '<p><strong>' . esc_html__( 'Backup codes', 'sendrail-sms-login' ) . '</strong></p>';
			echo '<pre>' . esc_html( implode( "\n", $notice['codes'] ) ) . '</pre>';
			echo '<p class="description">' . esc_html__( 'Write them down or print them now; they will not be shown again. Each code logs you in once when your phone is not at hand.', 'sendrail-sms-login' ) . '</p>';
			echo '</div>';
		}
	}

	/**
	 * Inside of the box of the current user.
	 *
	 * @param WP_User $user    Current user.
	 * @param array   $notice  Message to show.
	 * @param string  $context Where the box is (see box()).
	 */
	private static function box_inner( $user, $notice, $context ) {
		$enabled  = Sendrail_Login_User::is_enabled( $user->ID );
		$required = Sendrail_Login_User::is_required( $user );
		$pending  = self::pending( $user->ID );
		$button   = self::button_class( $context );
		$primary  = self::button_class( $context, true );
		$input    = 'account' === $context ? 'woocommerce-Input woocommerce-Input--text input-text' : ( 'admin' === $context ? 'regular-text' : '' );

		self::notice( $notice );

		if ( $enabled ) {
			$codes   = Sendrail_Login_User::backup_count( $user->ID );
			$devices = count( Sendrail_Login_User::devices( $user->ID ) );
			/* translators: %s: phone number with hidden digits. */
			echo '<p><strong>' . esc_html__( 'On.', 'sendrail-sms-login' ) . '</strong> ' . esc_html( sprintf( __( 'After the password we send a code to %s.', 'sendrail-sms-login' ), Sendrail_Login_User::hint( Sendrail_Login_User::phone( $user->ID ) ) ) ) . '</p>';
			echo '<p>';
			/* translators: %d: number of backup codes. */
			echo esc_html( sprintf( _n( '%d backup code left.', '%d backup codes left.', $codes, 'sendrail-sms-login' ), $codes ) );
			if ( $codes <= 2 ) {
				echo ' <strong>' . esc_html__( 'Make new ones before they run out.', 'sendrail-sms-login' ) . '</strong>';
			}
			if ( $devices > 0 ) {
				/* translators: %d: number of devices. */
				echo ' ' . esc_html( sprintf( _n( '%d remembered device.', '%d remembered devices.', $devices, 'sendrail-sms-login' ), $devices ) );
			}
			echo '</p><p class="sendrail-login-actions">';
			echo '<button type="button" class="' . esc_attr( $button ) . '" data-sendrail-step="toggle">' . esc_html__( 'Change the number', 'sendrail-sms-login' ) . '</button> ';
			echo '<button type="button" class="' . esc_attr( $button ) . '" data-sendrail-step="backup" data-confirm="' . esc_attr__( 'Make new backup codes? The old ones stop working.', 'sendrail-sms-login' ) . '">' . esc_html__( 'New backup codes', 'sendrail-sms-login' ) . '</button> ';
			if ( $devices > 0 ) {
				echo '<button type="button" class="' . esc_attr( $button ) . '" data-sendrail-step="forget">' . esc_html__( 'Forget remembered devices', 'sendrail-sms-login' ) . '</button> ';
			}
			if ( ! $required ) {
				echo '<button type="button" class="' . esc_attr( $button ) . '" data-sendrail-step="disable" data-confirm="' . esc_attr__( 'Switch SMS login off? Your account will be protected by the password only.', 'sendrail-sms-login' ) . '">' . esc_html__( 'Switch off', 'sendrail-sms-login' ) . '</button>';
			}
			echo '</p>';
		} else {
			echo '<p><strong>' . esc_html__( 'Off.', 'sendrail-sms-login' ) . '</strong> ' . esc_html__( 'Switch it on and nobody gets into your account with the password alone: after the password we send a code to your mobile.', 'sendrail-sms-login' ) . '</p>';
			if ( $required ) {
				echo '<p class="sendrail-login-msg sendrail-login-error">' . esc_html__( 'Your role on this site has to use SMS login. Set it up to continue.', 'sendrail-sms-login' ) . '</p>';
			}
		}

		$hidden = $enabled && ! $pending && ( empty( $notice['setup'] ) );
		echo '<div class="sendrail-login-setup"' . ( $hidden ? ' hidden' : '' ) . '>';
		self::row_start( $context, 'sendrail-login-phone', __( 'Mobile number', 'sendrail-sms-login' ) );
		echo '<input type="tel"' . ( 'account' === $context ? ' id="sendrail-login-phone"' : '' ) . ' class="' . esc_attr( $input ) . ' sendrail-login-phone" autocomplete="tel" placeholder="+420 777 123 456" value="' . esc_attr( $pending ? $pending['phone'] : '' ) . '" />';
		self::row_end( $context );
		echo '<button type="button" class="' . esc_attr( $button ) . '" data-sendrail-step="start">' . esc_html__( 'Send the code', 'sendrail-sms-login' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Mobile numbers in 41 European countries. A number without an international prefix is taken as Czech.', 'sendrail-sms-login' ) . '</p>';
		if ( $pending ) {
			if ( '' !== $pending['test_code'] ) {
				/* translators: %s: the verification code. */
				echo '<p class="sendrail-login-msg sendrail-login-ok">' . esc_html( sprintf( __( 'Test key: no SMS was sent. The code is %s.', 'sendrail-sms-login' ), $pending['test_code'] ) ) . '</p>';
			}
			self::row_start( $context, 'sendrail-login-code', __( 'Code from the SMS', 'sendrail-sms-login' ) );
			echo '<input type="text"' . ( 'account' === $context ? ' id="sendrail-login-code"' : '' ) . ' class="' . esc_attr( 'admin' === $context ? '' : $input ) . ' sendrail-login-code" size="10" inputmode="numeric" autocomplete="one-time-code" />';
			self::row_end( $context );
			echo '<button type="button" class="' . esc_attr( $primary ) . '" data-sendrail-step="confirm">' . esc_html__( 'Confirm', 'sendrail-sms-login' ) . '</button></p>';
		}
		echo '</div>';
	}

	/**
	 * Start of a labelled field. In WooCommerce My account it is a form row of the account details, elsewhere the
	 * label wraps the field (the box can appear more than once on a page, so it has no IDs there).
	 *
	 * @param string $context Where the box is (see box()).
	 * @param string $id      ID of the field in My account.
	 * @param string $label   Label.
	 */
	private static function row_start( $context, $id, $label ) {
		if ( 'account' === $context ) {
			echo '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		} else {
			echo '<p><label>' . esc_html( $label ) . '<br />';
		}
	}

	/**
	 * End of a labelled field; its button follows (in My account in a paragraph of its own).
	 *
	 * @param string $context Where the box is (see box()).
	 */
	private static function row_end( $context ) {
		echo 'account' === $context ? '</p><p>' : '</label> ';
	}

	/**
	 * Number waiting to be confirmed.
	 *
	 * @param int $user_id User ID.
	 * @return array|null Keys `id`, `phone`, `at`, `test_code`.
	 */
	private static function pending( $user_id ) {
		$pending = get_user_meta( $user_id, Sendrail_Login_User::META_PENDING, true );
		if ( ! is_array( $pending ) || empty( $pending['id'] ) || empty( $pending['phone'] ) || time() - (int) $pending['at'] > Sendrail_Login_Flow::CODE_TTL ) {
			return null;
		}
		$pending['test_code'] = isset( $pending['test_code'] ) ? Sendrail_Login_API::open_test_code( $pending['test_code'] ) : '';
		return $pending;
	}

	/**
	 * Count an SMS asked for from the box and say whether it may still be sent.
	 * Keeps a registered visitor from spending the credit of the site on other people's phones.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function may_start( $user_id ) {
		/**
		 * Filters how many numbers a user may try to confirm per hour.
		 *
		 * @since 1.0.0
		 *
		 * @param int $limit Limit per user.
		 */
		$per_user = (int) apply_filters( 'sendrail_login_setup_limit_user', self::STARTS_USER );
		/**
		 * Filters how many numbers all users together may try to confirm per hour.
		 *
		 * @since 1.0.0
		 *
		 * @param int $limit Limit for the whole site.
		 */
		$per_site = (int) apply_filters( 'sendrail_login_setup_limit_site', self::STARTS_SITE );

		$user_key = 'sendrail_login_n_' . $user_id;
		$site_key = 'sendrail_login_n_all';
		$by_user  = (int) get_transient( $user_key );
		$by_site  = (int) get_transient( $site_key );
		if ( $by_user >= $per_user || $by_site >= $per_site ) {
			return false;
		}
		set_transient( $user_key, $by_user + 1, self::STARTS_WINDOW );
		set_transient( $site_key, $by_site + 1, self::STARTS_WINDOW );
		return true;
	}

	/**
	 * Buttons of the box.
	 */
	public static function ajax() {
		check_ajax_referer( self::NONCE, 'nonce' );

		$current = wp_get_current_user();
		$step    = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		$user_id = isset( $_POST['user'] ) ? absint( wp_unslash( $_POST['user'] ) ) : 0;

		if ( 'reset' === $step ) {
			$user = get_userdata( $user_id );
			if ( ! $user || ! current_user_can( 'edit_user', $user_id ) || ! current_user_can( 'edit_users' ) ) {
				wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sendrail-sms-login' ) ), 403 );
			}
			Sendrail_Login_User::disable( $user_id );
			ob_start();
			self::box_of_other(
				$user,
				array(
					'type' => 'success',
					'text' => __( 'SMS login is switched off for this user.', 'sendrail-sms-login' ),
				)
			);
			wp_send_json_success( array( 'html' => ob_get_clean() ) );
		}

		if ( ! $current->exists() || sendrail_login_is_off() ) {
			wp_send_json_error( array( 'message' => __( 'SMS login is not available.', 'sendrail-sms-login' ) ), 403 );
		}

		$notice  = self::run_step( $current, $step );
		$context = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : '';

		ob_start();
		self::box_inner( $current, $notice, in_array( $context, array( 'front', 'account' ), true ) ? $context : 'admin' );
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	/**
	 * Carry out one button of the current user's box.
	 *
	 * @param WP_User $user Current user.
	 * @param string  $step Button.
	 * @return array Message for the box.
	 */
	private static function run_step( $user, $step ) {
		$error   = static function ( $text, $setup = true ) {
			return array(
				'type'  => 'error',
				'text'  => $text,
				'setup' => $setup,
			);
		};
		$enabled = Sendrail_Login_User::is_enabled( $user->ID );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in ajax().
		switch ( $step ) {
			case 'start':
				if ( ! self::is_allowed( $user ) && ! $enabled ) {
					return $error( __( 'SMS login is not available for your account.', 'sendrail-sms-login' ) );
				}
				$phone = Sendrail_Login_User::normalize_phone( isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '' );
				if ( '' === $phone ) {
					return $error( __( 'This is not a valid mobile number.', 'sendrail-sms-login' ) );
				}
				if ( ! self::may_start( $user->ID ) ) {
					return $error( __( 'Too many codes were asked for. Try again in an hour.', 'sendrail-sms-login' ) );
				}
				$result = Sendrail_Login_API::send_code( $phone, get_user_locale( $user ) );
				if ( is_wp_error( $result ) ) {
					return $error( Sendrail_Login_API::public_error( $result ) );
				}
				update_user_meta(
					$user->ID,
					Sendrail_Login_User::META_PENDING,
					array(
						'id'        => isset( $result['id'] ) ? (string) $result['id'] : '',
						'phone'     => $phone,
						'at'        => time(),
						'test_code' => Sendrail_Login_API::seal_test_code( $result ),
					)
				);
				return array(
					'type' => 'success',
					/* translators: %s: phone number. */
					'text' => sprintf( __( 'We sent a code to %s. Type it below.', 'sendrail-sms-login' ), $phone ),
				);

			case 'confirm':
				$pending = self::pending( $user->ID );
				if ( ! $pending ) {
					return $error( __( 'The code has expired. Send a new one.', 'sendrail-sms-login' ) );
				}
				$code   = preg_replace( '/[^0-9]/', '', isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '' );
				$result = '' === $code ? array() : Sendrail_Login_API::check_code( $pending['id'], $code );
				if ( is_wp_error( $result ) ) {
					return $error( __( 'The code could not be checked right now. Try again in a moment.', 'sendrail-sms-login' ) );
				}
				if ( empty( $result['valid'] ) ) {
					if ( isset( $result['status'] ) && 'pending' !== $result['status'] ) {
						delete_user_meta( $user->ID, Sendrail_Login_User::META_PENDING );
						return $error( __( 'This code is no longer valid. Send a new one.', 'sendrail-sms-login' ) );
					}
					return $error( __( 'Wrong code.', 'sendrail-sms-login' ) );
				}
				Sendrail_Login_User::set_phone( $user->ID, $pending['phone'] );
				$notice = array(
					'type' => 'success',
					'text' => $enabled ? __( 'The number is changed.', 'sendrail-sms-login' ) : __( 'SMS login is on.', 'sendrail-sms-login' ),
				);
				if ( Sendrail_Login_User::backup_count( $user->ID ) < 1 ) {
					$notice['codes'] = Sendrail_Login_User::generate_backup_codes( $user->ID );
				}
				return $notice;

			case 'backup':
				if ( ! $enabled ) {
					return $error( __( 'Switch SMS login on first.', 'sendrail-sms-login' ) );
				}
				return array(
					'type'  => 'success',
					'text'  => __( 'New backup codes are ready. The old ones no longer work.', 'sendrail-sms-login' ),
					'codes' => Sendrail_Login_User::generate_backup_codes( $user->ID ),
				);

			case 'forget':
				Sendrail_Login_User::forget_devices( $user->ID );
				return array(
					'type' => 'success',
					'text' => __( 'Remembered devices are forgotten. Every device will be asked for a code again.', 'sendrail-sms-login' ),
				);

			case 'disable':
				if ( Sendrail_Login_User::is_required( $user ) ) {
					return $error( __( 'Your role on this site has to use SMS login. You can only change the number.', 'sendrail-sms-login' ), false );
				}
				Sendrail_Login_User::disable( $user->ID );
				return array(
					'type' => 'success',
					'text' => __( 'SMS login is off.', 'sendrail-sms-login' ),
				);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $error( __( 'Unknown action.', 'sendrail-sms-login' ), false );
	}

	/**
	 * Column on the Users screen.
	 *
	 * @param string[] $columns Columns.
	 * @return string[]
	 */
	public static function users_column( $columns ) {
		if ( ! sendrail_login_is_off() ) {
			$columns['sendrail_login'] = __( 'SMS login', 'sendrail-sms-login' );
		}
		return $columns;
	}

	/**
	 * Value of the column on the Users screen.
	 *
	 * @param string $output  Output so far.
	 * @param string $column  Column name.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	public static function users_column_value( $output, $column, $user_id ) {
		if ( 'sendrail_login' !== $column ) {
			return $output;
		}
		if ( Sendrail_Login_User::is_enabled( $user_id ) ) {
			return esc_html__( 'On', 'sendrail-sms-login' );
		}
		$user = get_userdata( $user_id );
		if ( $user && Sendrail_Login_User::is_required( $user ) ) {
			return '<span style="color:#b32d2e">' . esc_html__( 'Required, not set up', 'sendrail-sms-login' ) . '</span>';
		}
		return '&mdash;';
	}
}
