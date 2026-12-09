<?php
/**
 * Settings page and notices in the administration.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Sendrail SMS Login.
 */
class Sendrail_Login_Settings {

	const PAGE  = 'sendrail-sms-login';
	const GROUP = 'sendrail_login';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'wp_ajax_sendrail_login_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// A new key starts with a clean slate: the warning about failed sends belonged to the old one.
		add_action( 'add_option_sendrail_login_api_key', array( __CLASS__, 'clear_problem' ) );
		add_action( 'update_option_sendrail_login_api_key', array( __CLASS__, 'clear_problem' ) );
	}

	/**
	 * Forget the remembered problem with sending codes.
	 */
	public static function clear_problem() {
		delete_option( 'sendrail_login_problem' );
	}

	/**
	 * Why SMS login is off for the whole site, for administrators (may contain a link).
	 *
	 * @return string Empty when it is on.
	 */
	public static function off_text() {
		switch ( sendrail_login_off_reason() ) {
			case 'disabled':
				return __( 'SMS login is switched off for the whole site by SENDRAIL_LOGIN_DISABLE in wp-config.php. Everybody logs in with the password only until the line is removed.', 'sendrail-sms-login' );
			case 'no_key':
				return sprintf(
					/* translators: %s: address of the settings page. */
					__( 'SMS login is switched off for the whole site. Save a Sendrail API key in the <a href="%s">settings</a> first.', 'sendrail-sms-login' ),
					esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) )
				);
		}
		return '';
	}

	/**
	 * An amount of money as plain text in the format of the site's language.
	 * number_format_i18n() gives HTML (a Czech thousands separator is `&nbsp;`); text and JSON need the character itself.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function money( $amount ) {
		return html_entity_decode( number_format_i18n( $amount, 2 ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Add the page to the Settings menu.
	 */
	public static function menu() {
		add_options_page( __( 'Sendrail SMS Login', 'sendrail-sms-login' ), __( 'Sendrail SMS Login', 'sendrail-sms-login' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
	}

	/**
	 * Register the settings.
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			'sendrail_login_api_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_key_field' ),
				'default'           => '',
			)
		);
		register_setting(
			self::GROUP,
			'sendrail_login_allowed_roles',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_roles' ),
			)
		);
		register_setting(
			self::GROUP,
			'sendrail_login_roles',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_roles' ),
				'default'           => array(),
			)
		);
		register_setting(
			self::GROUP,
			'sendrail_login_remember_days',
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( __CLASS__, 'sanitize_days' ),
				'default'           => 30,
			)
		);
	}

	/**
	 * Load the script of the settings page.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_script( 'sendrail-login-settings', plugins_url( 'assets/js/settings.js', SENDRAIL_LOGIN_FILE ), array(), SENDRAIL_LOGIN_VERSION, true );
		wp_localize_script(
			'sendrail-login-settings',
			'sendrailLoginSettings',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'sendrail_login_test' ),
				'failed'  => __( 'The request failed.', 'sendrail-sms-login' ),
				'details' => __( 'Technical details', 'sendrail-sms-login' ),
			)
		);
	}

	/**
	 * Clean the API key. The field never shows the saved key: left empty it keeps it, "Remove" deletes it.
	 * A new key is checked with Sendrail right away; it is saved even when the check fails (see check_new_key()).
	 *
	 * @param mixed $value Typed value.
	 * @return string
	 */
	public static function sanitize_key_field( $value ) {
		static $checked = array();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php has checked the nonce of the settings form.
		if ( ! empty( $_POST['sendrail_login_api_key_remove'] ) ) {
			return '';
		}
		$old = (string) get_option( 'sendrail_login_api_key', '' );
		$key = preg_replace( '/\s+/', '', sanitize_text_field( (string) $value ) );
		if ( '' === $key ) {
			return $old;
		}
		// WordPress runs this twice when the option is created; ask Sendrail once.
		if ( $key !== $old && ! isset( $checked[ $key ] ) ) {
			$checked[ $key ] = true;
			self::check_new_key( $key );
		}
		return $key;
	}

	/**
	 * Ask Sendrail whether a new key works and say so on the settings page.
	 *
	 * The key is saved even when Sendrail refuses it: the check cannot tell a wrong key from a moment when the API
	 * cannot be reached for sure, and refusing to save would hide what was typed. The administrator gets a clear
	 * error instead, and the notice about failed sends keeps reminding them.
	 *
	 * @param string $key New key.
	 */
	private static function check_new_key( $key ) {
		$account = Sendrail_Login_API::account( $key, 5 );
		if ( ! is_wp_error( $account ) ) {
			$credit = ( isset( $account['credit'] ) ? (float) $account['credit'] : 0.0 ) + ( isset( $account['bonus_credit'] ) ? (float) $account['bonus_credit'] : 0.0 );
			/* translators: 1: amount, 2: currency. */
			add_settings_error( self::GROUP, 'sendrail_login_key_ok', sprintf( __( 'Sendrail accepted the new key. Credit: %1$s %2$s.', 'sendrail-sms-login' ), self::money( $credit ), self::currency( $account ) ), 'success' );
			return;
		}
		$status = Sendrail_Login_API::error_status( $account );
		if ( 0 === $status || $status >= 500 ) {
			/* translators: %s: what went wrong. */
			add_settings_error( self::GROUP, 'sendrail_login_key_unchecked', sprintf( __( 'The key is saved, but it could not be checked now. %s', 'sendrail-sms-login' ), Sendrail_Login_API::admin_error( $account ) ), 'warning' );
			return;
		}
		/* translators: %s: what Sendrail said, explained. */
		add_settings_error( self::GROUP, 'sendrail_login_key_refused', sprintf( __( 'The key is saved, but Sendrail refused it. %s Until a working key is saved, users with SMS login get in only with a backup code.', 'sendrail-sms-login' ), Sendrail_Login_API::admin_error( $account ) ), 'error' );
	}

	/**
	 * Currency of an account answer.
	 *
	 * @param array $account Answer of Sendrail_Login_API::account().
	 * @return string
	 */
	private static function currency( $account ) {
		return isset( $account['currency'] ) ? sanitize_text_field( $account['currency'] ) : 'CZK';
	}

	/**
	 * A moment in the date and time format of the site.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	public static function date_time( $timestamp ) {
		$date = get_option( 'date_format' );
		$time = get_option( 'time_format' );
		/* translators: 1: date, 2: time. */
		return sprintf( __( '%1$s at %2$s', 'sendrail-sms-login' ), wp_date( $date ? $date : 'Y-m-d', $timestamp ), wp_date( $time ? $time : 'H:i', $timestamp ) );
	}

	/**
	 * Keep only existing roles.
	 *
	 * @param mixed $value Ticked roles.
	 * @return string[]
	 */
	public static function sanitize_roles( $value ) {
		$roles = array_keys( wp_roles()->roles );
		return array_values( array_intersect( $roles, array_map( 'sanitize_key', (array) $value ) ) );
	}

	/**
	 * Days between 0 and 365.
	 *
	 * @param mixed $value Typed value.
	 * @return int
	 */
	public static function sanitize_days( $value ) {
		return max( 0, min( 365, absint( $value ) ) );
	}

	/**
	 * Warnings for administrators.
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( 'disabled' === sendrail_login_off_reason() ) {
			// An emergency switch that is easy to forget.
			echo '<div class="notice notice-warning"><p>' . esc_html( self::off_text() ) . '</p></div>';
			return;
		}
		if ( sendrail_login_is_off() ) {
			return;
		}

		if ( Sendrail_Login_API::is_test_key() ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Sendrail SMS Login runs with a test key.', 'sendrail-sms-login' ) . '</strong> ';
			echo esc_html__( 'No SMS is sent and the code is shown on the screen, so logins are not protected. Use a live key on a real site.', 'sendrail-sms-login' ) . '</p></div>';
		}

		$problem = get_option( 'sendrail_login_problem', array() );
		if ( is_array( $problem ) && ! empty( $problem['code'] ) ) {
			$count = (int) $problem['count'];
			$error = new WP_Error( $problem['code'], $problem['message'], array( 'status' => isset( $problem['status'] ) ? (int) $problem['status'] : 0 ) );
			echo '<div class="notice notice-error" id="sendrail-login-problem"><p><strong>' . esc_html__( 'Sendrail SMS Login cannot send codes.', 'sendrail-sms-login' ) . '</strong> ';
			/* translators: 1: date and time, 2: number of failed attempts. */
			echo esc_html( sprintf( _n( 'Since %1$s, %2$d attempt to send a code has failed.', 'Since %1$s, %2$d attempts to send a code have failed.', $count, 'sendrail-sms-login' ), self::date_time( (int) $problem['since'] ), $count ) );
			echo ' ' . esc_html( Sendrail_Login_API::admin_error( $error ) );
			echo ' ' . esc_html__( 'Until it is fixed, users with SMS login get in only with a backup code.', 'sendrail-sms-login' );
			if ( 402 === self::problem_status( $problem['code'] ) ) {
				echo ' <a href="https://sendrail.cz/app">' . esc_html__( 'Top up the credit', 'sendrail-sms-login' ) . '</a>';
			}
			echo '</p>';
			$detail = Sendrail_Login_API::technical_detail( $error );
			if ( '' !== $detail ) {
				echo '<details><summary>' . esc_html__( 'Technical details', 'sendrail-sms-login' ) . '</summary><p><code>' . esc_html( $detail ) . '</code></p></details>';
			}
			echo '</div>';
		}
	}

	/**
	 * HTTP status that belongs to a remembered error code.
	 *
	 * @param string $code Error code.
	 * @return int
	 */
	private static function problem_status( $code ) {
		return in_array( $code, array( 'insufficient_credit', 'trial_exhausted', 'plan_requires_credit' ), true ) ? 402 : 0;
	}

	/**
	 * "Test connection" button.
	 */
	public static function ajax_test() {
		check_ajax_referer( 'sendrail_login_test', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sendrail-sms-login' ) ), 403 );
		}

		$account = Sendrail_Login_API::account();
		if ( is_wp_error( $account ) ) {
			wp_send_json_error(
				array(
					'message' => Sendrail_Login_API::admin_error( $account ),
					'detail'  => Sendrail_Login_API::technical_detail( $account ),
				)
			);
		}
		// The key works: an old warning about failed sends would only mislead now.
		self::clear_problem();

		$credit  = isset( $account['credit'] ) ? (float) $account['credit'] : 0.0;
		$credit += isset( $account['bonus_credit'] ) ? (float) $account['bonus_credit'] : 0.0;
		/* translators: 1: amount, 2: currency. */
		$message = sprintf( __( 'Connected. Credit: %1$s %2$s.', 'sendrail-sms-login' ), self::money( $credit ), self::currency( $account ) );
		if ( ! empty( $account['trial_mode'] ) ) {
			$message .= ' ' . __( 'The Sendrail account is in trial mode: codes reach only the phone number verified in that account. Top up the credit to send to other numbers.', 'sendrail-sms-login' );
		}
		if ( Sendrail_Login_API::is_test_key() ) {
			$message .= ' ' . __( 'This is a test key: no SMS is sent.', 'sendrail-sms-login' );
		}
		wp_send_json_success( array( 'message' => $message ) );
	}

	/**
	 * The settings page.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$roles    = wp_roles()->roles;
		$allowed  = Sendrail_Login_Profile::allowed_roles();
		$required = Sendrail_Login_User::required_roles();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Sendrail SMS Login', 'sendrail-sms-login' ); ?></h1>
			<p>
				<?php esc_html_e( 'After the password, users who switched SMS login on get a code by SMS and type it to finish the login. Every code is one SMS charged from your Sendrail credit.', 'sendrail-sms-login' ); ?>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="sendrail_login_api_key"><?php esc_html_e( 'API key', 'sendrail-sms-login' ); ?></label></th>
						<td>
							<?php if ( Sendrail_Login_API::key_is_constant() ) : ?>
								<p><?php esc_html_e( 'The key is set by SENDRAIL_LOGIN_API_KEY in wp-config.php.', 'sendrail-sms-login' ); ?></p>
							<?php else : ?>
								<?php $saved = '' !== (string) get_option( 'sendrail_login_api_key', '' ); ?>
								<input type="password" class="regular-text" name="sendrail_login_api_key" id="sendrail_login_api_key" value="" placeholder="<?php echo esc_attr( $saved ? __( '•••• saved – type a new key to replace it', 'sendrail-sms-login' ) : 'sr_live_…' ); ?>" autocomplete="new-password" spellcheck="false" />
								<?php if ( $saved ) : ?>
									<label style="margin-left:8px"><input type="checkbox" name="sendrail_login_api_key_remove" value="1" /> <?php esc_html_e( 'Remove the saved key', 'sendrail-sms-login' ); ?></label>
								<?php endif; ?>
							<?php endif; ?>
							<p class="description">
								<?php
								echo wp_kses(
									__( 'Create the key in your account at <a href="https://sendrail.cz">sendrail.cz</a>. A test key (sr_test_…) lets you try everything without sending or paying: the code is then shown on the screen. Without a key the plugin does nothing.', 'sendrail-sms-login' ),
									array( 'a' => array( 'href' => array() ) )
								);
								?>
							</p>
							<p>
								<button type="button" class="button" id="sendrail-login-test"><?php esc_html_e( 'Test connection', 'sendrail-sms-login' ); ?></button>
								<span id="sendrail-login-test-result" role="status"></span>
							</p>
							<div id="sendrail-login-test-details"></div>
							<p class="description"><?php esc_html_e( 'The test uses the saved key. Save the changes first.', 'sendrail-sms-login' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Roles', 'sendrail-sms-login' ); ?></th>
						<td>
							<table class="widefat striped" style="max-width:520px">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Role', 'sendrail-sms-login' ); ?></th>
										<th><?php esc_html_e( 'May switch it on', 'sendrail-sms-login' ); ?></th>
										<th><?php esc_html_e( 'Must use it', 'sendrail-sms-login' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $roles as $slug => $role ) : ?>
										<tr>
											<td><?php echo esc_html( translate_user_role( $role['name'] ) ); ?></td>
											<td><input type="checkbox" name="sendrail_login_allowed_roles[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $allowed, true ) ); ?> aria-label="<?php esc_attr_e( 'May switch it on', 'sendrail-sms-login' ); ?>" /></td>
											<td><input type="checkbox" name="sendrail_login_roles[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $required, true ) ); ?> aria-label="<?php esc_attr_e( 'Must use it', 'sendrail-sms-login' ); ?>" /></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
							<p class="description">
								<?php esc_html_e( 'A user whose role must use it can do nothing but set it up (on the profile, or in My account of the shop) until they confirm a mobile number; until then their application passwords do not work either. Codes go to mobile numbers in 41 European countries, as far as the API key allows the country; a user whose number cannot get codes can be exempted on their profile by an administrator.', 'sendrail-sms-login' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sendrail_login_remember_days"><?php esc_html_e( 'Remembered devices', 'sendrail-sms-login' ); ?></label></th>
						<td>
							<input type="number" class="small-text" min="0" max="365" name="sendrail_login_remember_days" id="sendrail_login_remember_days" value="<?php echo esc_attr( Sendrail_Login_User::remember_days() ); ?>" />
							<?php esc_html_e( 'days', 'sendrail-sms-login' ); ?>
							<p class="description"><?php esc_html_e( 'How long a device skips the code when the user ticks "Do not ask on this device for … days" at login. 0 asks for a code at every login.', 'sendrail-sms-login' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'State', 'sendrail-sms-login' ); ?></h2>
			<p>
				<?php
				$count = Sendrail_Login_User::count_enabled();
				/* translators: %d: number of users. */
				echo esc_html( sprintf( _n( '%d user has SMS login switched on.', '%d users have SMS login switched on.', $count, 'sendrail-sms-login' ), $count ) );
				?>
				<?php esc_html_e( 'Each user switches it on in their profile; the Users screen shows who has it.', 'sendrail-sms-login' ); ?>
			</p>

			<h2><?php esc_html_e( 'When somebody cannot log in', 'sendrail-sms-login' ); ?></h2>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'A lost phone: the user types one of the backup codes instead of the SMS code, or an administrator switches SMS login off on the user’s profile.', 'sendrail-sms-login' ); ?></li>
				<li><?php esc_html_e( 'Nobody gets in (for example the credit ran out and no backup code is at hand): add define( \'SENDRAIL_LOGIN_DISABLE\', true ); to wp-config.php, log in with the password, fix the cause and remove the line.', 'sendrail-sms-login' ); ?></li>
				<li><?php esc_html_e( 'With WP-CLI: wp sendrail-login disable <user>.', 'sendrail-sms-login' ); ?></li>
			</ul>
		</div>
		<?php
	}
}
