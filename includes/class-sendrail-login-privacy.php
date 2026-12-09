<?php
/**
 * Personal data: export, erasure and the suggested text for the privacy policy.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into Tools → Export Personal Data / Erase Personal Data and the privacy policy guide.
 */
class Sendrail_Login_Privacy {

	const ID = 'sendrail-sms-login';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Sendrail SMS Login', 'sendrail-sms-login' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Sendrail SMS Login', 'sendrail-sms-login' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * What the plugin keeps about the user with the e-mail address. The hashes of backup codes and of remembered
	 * devices are not exported: they mean nothing to the person and only help somebody who wants to guess them.
	 *
	 * @param string $email_address E-mail address of the request (one page holds everything).
	 * @return array
	 */
	public static function export( $email_address ) {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user || ! self::has_data( $user->ID ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$id    = $user->ID;
		$phone = Sendrail_Login_User::phone( $id );
		$data  = array(
			array(
				'name'  => __( 'SMS login', 'sendrail-sms-login' ),
				'value' => '' !== $phone ? __( 'On', 'sendrail-sms-login' ) : __( 'Off', 'sendrail-sms-login' ),
			),
		);
		if ( '' !== $phone ) {
			$data[] = array(
				'name'  => __( 'Mobile number for the codes', 'sendrail-sms-login' ),
				'value' => $phone,
			);
		}
		$pending = get_user_meta( $id, Sendrail_Login_User::META_PENDING, true );
		if ( is_array( $pending ) && ! empty( $pending['phone'] ) ) {
			$data[] = array(
				'name'  => __( 'Mobile number waiting for confirmation', 'sendrail-sms-login' ),
				'value' => (string) $pending['phone'],
			);
		}
		if ( '' !== $phone || Sendrail_Login_User::backup_count( $id ) > 0 ) {
			$data[] = array(
				'name'  => __( 'Unused backup codes', 'sendrail-sms-login' ),
				'value' => (string) Sendrail_Login_User::backup_count( $id ),
			);
		}
		$locked = Sendrail_Login_User::backup_locked_for( $id );
		if ( $locked > 0 ) {
			$data[] = array(
				'name'  => __( 'Backup codes locked until', 'sendrail-sms-login' ),
				'value' => Sendrail_Login_Settings::date_time( time() + $locked ),
			);
		}
		$devices = Sendrail_Login_User::devices( $id );
		$data[]  = array(
			'name'  => __( 'Remembered devices', 'sendrail-sms-login' ),
			'value' => (string) count( $devices ),
		);
		if ( $devices ) {
			$data[] = array(
				'name'  => __( 'Remembered devices are valid until', 'sendrail-sms-login' ),
				'value' => implode( ', ', array_map( array( 'Sendrail_Login_Settings', 'date_time' ), array_values( $devices ) ) ),
			);
		}
		if ( Sendrail_Login_User::is_exempt( $id ) ) {
			$data[] = array(
				'name'  => __( 'Exempted by an administrator from the duty to use SMS login', 'sendrail-sms-login' ),
				'value' => __( 'Yes', 'sendrail-sms-login' ),
			);
		}

		return array(
			'data' => array(
				array(
					'group_id'          => self::ID,
					'group_label'       => __( 'SMS login', 'sendrail-sms-login' ),
					'group_description' => __( 'Two-factor login with a code sent by SMS (Sendrail SMS Login).', 'sendrail-sms-login' ),
					'item_id'           => 'sendrail-login-' . $id,
					'data'              => $data,
				),
			),
			'done' => true,
		);
	}

	/**
	 * Whether the plugin keeps anything about the user.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function has_data( $user_id ) {
		foreach ( Sendrail_Login_User::meta_keys() as $key ) {
			if ( metadata_exists( 'user', $user_id, $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove what the plugin keeps about the user: number, backup codes, remembered devices and the rest of its
	 * user meta. A user whose role must use SMS login will have to set it up again at the next login.
	 * The exemption an administrator gave is kept (see the message).
	 *
	 * @param string $email_address E-mail address of the request (one page holds everything).
	 * @return array
	 */
	public static function erase( $email_address ) {
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		$user   = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return $result;
		}

		foreach ( Sendrail_Login_User::meta_keys() as $key ) {
			if ( Sendrail_Login_User::META_EXEMPT !== $key && metadata_exists( 'user', $user->ID, $key ) ) {
				delete_user_meta( $user->ID, $key );
				$result['items_removed'] = true;
			}
		}
		delete_transient( 'sendrail_login_n_' . $user->ID );

		if ( Sendrail_Login_User::is_exempt( $user->ID ) ) {
			$result['items_retained'] = true;
			$result['messages'][]     = __( 'Sendrail SMS Login kept the administrator’s exemption from the duty to use SMS login. It is an access setting of the site, not data given by the person; removing it would lock the account until SMS login is set up.', 'sendrail-sms-login' );
		}
		return $result;
	}

	/**
	 * Suggested text for the privacy policy of the site (Settings → Privacy → Policy guide).
	 */
	public static function policy_text() {
		$paragraphs = array(
			__( 'When you switch on SMS login, we store your mobile number with your account and send it to Sendrail (operated by Martin Myška, Czech business ID 07705581, Czech Republic), which sends you the verification codes by SMS when you confirm the number and when you log in.', 'sendrail-sms-login' ),
			__( 'We also store hashes of your backup codes and, for each device you choose to remember, a hash of the secret in its cookie and the date until which it skips the code. That cookie is set only when you tick the option at login; another cookie holds the login for the few minutes between the password and the code.', 'sendrail-sms-login' ),
			__( 'You can switch SMS login off on your profile (unless your role must use it) and ask us to export or erase these data. After an erasure you log in with the password only, or set SMS login up again if your role must use it.', 'sendrail-sms-login' ),
		);
		$text       = '';
		foreach ( $paragraphs as $paragraph ) {
			$text .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		wp_add_privacy_policy_content( __( 'Sendrail SMS Login', 'sendrail-sms-login' ), wp_kses_post( $text ) );
	}
}
