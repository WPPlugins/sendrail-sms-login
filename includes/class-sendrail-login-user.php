<?php
/**
 * What the plugin remembers about a user.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * Phone number, backup codes and remembered devices of a user.
 */
class Sendrail_Login_User {

	const META_PHONE   = 'sendrail_login_phone';
	const META_BACKUP  = 'sendrail_login_backup';
	const META_DEVICES = 'sendrail_login_devices';
	const META_PENDING = 'sendrail_login_pending';
	const META_EXEMPT  = 'sendrail_login_exempt';
	const META_LAST    = 'sendrail_login_last';
	const META_LOCK    = 'sendrail_login_backup_lock';

	const BACKUP_CODES  = 10;
	const BACKUP_LENGTH = 10;
	const BACKUP_TRIES  = 5;
	const BACKUP_LOCK   = 900;
	const MAX_DEVICES   = 20;

	/**
	 * All meta keys of the plugin.
	 *
	 * @return string[]
	 */
	public static function meta_keys() {
		return array( self::META_PHONE, self::META_BACKUP, self::META_DEVICES, self::META_PENDING, self::META_EXEMPT, self::META_LAST, self::META_LOCK );
	}

	/**
	 * Turn a typed phone number into the international format.
	 * A nine digit number without a prefix is taken as Czech.
	 *
	 * @param string $phone Number as typed.
	 * @return string Number such as +420777123456, or an empty string.
	 */
	public static function normalize_phone( $phone ) {
		$number = preg_replace( '/[^0-9+]/', '', (string) $phone );
		if ( 0 === strpos( $number, '00' ) ) {
			$number = '+' . substr( $number, 2 );
		}
		if ( 0 !== strpos( $number, '+' ) ) {
			if ( 9 === strlen( $number ) ) {
				$number = '+420' . $number;
			} elseif ( 12 === strlen( $number ) && 0 === strpos( $number, '420' ) ) {
				$number = '+' . $number;
			}
		}
		$number = '+' . str_replace( '+', '', $number );

		return preg_match( '/^\+[1-9][0-9]{7,14}$/', $number ) ? $number : '';
	}

	/**
	 * Phone number with the middle hidden, e.g. +420 *** *** 456.
	 *
	 * @param string $phone Number in the international format.
	 * @return string
	 */
	public static function hint( $phone ) {
		$phone = (string) $phone;
		if ( strlen( $phone ) < 8 ) {
			return $phone;
		}
		return substr( $phone, 0, 4 ) . ' *** *** ' . substr( $phone, -3 );
	}

	/**
	 * Verified phone number of the user.
	 *
	 * @param int $user_id User ID.
	 * @return string Empty when SMS login is not set up.
	 */
	public static function phone( $user_id ) {
		return (string) get_user_meta( $user_id, self::META_PHONE, true );
	}

	/**
	 * Whether the user logs in with a code.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_enabled( $user_id ) {
		return '' !== self::phone( $user_id );
	}

	/**
	 * Roles that must use SMS login.
	 *
	 * @return string[]
	 */
	public static function required_roles() {
		$roles = get_option( 'sendrail_login_roles', array() );
		return is_array( $roles ) ? array_values( array_filter( array_map( 'strval', $roles ) ) ) : array();
	}

	/**
	 * Whether an administrator released the user from the duty.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_exempt( $user_id ) {
		return (bool) get_user_meta( $user_id, self::META_EXEMPT, true );
	}

	/**
	 * Whether the user has to use SMS login because of a role.
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	public static function is_required( $user ) {
		if ( ! $user instanceof WP_User || ! $user->exists() || self::is_exempt( $user->ID ) ) {
			return false;
		}
		return (bool) array_intersect( self::required_roles(), (array) $user->roles );
	}

	/**
	 * Whether the user has to set SMS login up before doing anything else on the site.
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	public static function must_set_up( $user ) {
		return ! sendrail_login_is_off() && self::is_required( $user ) && ! self::is_enabled( $user->ID );
	}

	/**
	 * Save a verified number. Remembered devices belong to the old number and are forgotten.
	 *
	 * @param int    $user_id User ID.
	 * @param string $phone   Number in the international format.
	 */
	public static function set_phone( $user_id, $phone ) {
		update_user_meta( $user_id, self::META_PHONE, $phone );
		delete_user_meta( $user_id, self::META_PENDING );
		delete_user_meta( $user_id, self::META_LAST );
		delete_user_meta( $user_id, self::META_DEVICES );
	}

	/**
	 * Switch SMS login off for the user and forget everything except the exemption.
	 *
	 * @param int $user_id User ID.
	 */
	public static function disable( $user_id ) {
		foreach ( self::meta_keys() as $key ) {
			if ( self::META_EXEMPT !== $key ) {
				delete_user_meta( $user_id, $key );
			}
		}
	}

	/**
	 * Make a new set of backup codes; the old ones stop working.
	 *
	 * @param int $user_id User ID.
	 * @return string[] The codes in plain text. They cannot be read again later.
	 */
	public static function generate_backup_codes( $user_id ) {
		$plain  = array();
		$hashes = array();
		for ( $i = 0; $i < self::BACKUP_CODES; $i++ ) {
			$code = '';
			for ( $j = 0; $j < self::BACKUP_LENGTH; $j++ ) {
				$code .= (string) wp_rand( 0, 9 );
			}
			$plain[]  = substr( $code, 0, 5 ) . '-' . substr( $code, 5 );
			$hashes[] = wp_hash_password( $code );
		}
		update_user_meta( $user_id, self::META_BACKUP, $hashes );
		delete_user_meta( $user_id, self::META_LOCK );

		return $plain;
	}

	/**
	 * Number of unused backup codes.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public static function backup_count( $user_id ) {
		$hashes = get_user_meta( $user_id, self::META_BACKUP, true );
		return is_array( $hashes ) ? count( $hashes ) : 0;
	}

	/**
	 * Whether typed text has the shape of a backup code.
	 *
	 * @param string $code Digits only.
	 * @return bool
	 */
	public static function looks_like_backup_code( $code ) {
		return (bool) preg_match( '/^[0-9]{' . self::BACKUP_LENGTH . '}$/', $code );
	}

	/**
	 * Seconds until backup codes may be tried again, 0 when they are not locked.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public static function backup_locked_for( $user_id ) {
		$lock = get_user_meta( $user_id, self::META_LOCK, true );
		if ( ! is_array( $lock ) || empty( $lock['until'] ) ) {
			return 0;
		}
		return max( 0, (int) $lock['until'] - time() );
	}

	/**
	 * Use a backup code. Each code works once; after several wrong codes they are locked for a while.
	 *
	 * @param int    $user_id User ID.
	 * @param string $code    Digits only.
	 * @return bool
	 */
	public static function use_backup_code( $user_id, $code ) {
		if ( self::backup_locked_for( $user_id ) > 0 || ! self::looks_like_backup_code( $code ) ) {
			return false;
		}

		$hashes = get_user_meta( $user_id, self::META_BACKUP, true );
		$hashes = is_array( $hashes ) ? $hashes : array();
		foreach ( $hashes as $index => $hash ) {
			if ( wp_check_password( $code, $hash ) ) {
				unset( $hashes[ $index ] );
				update_user_meta( $user_id, self::META_BACKUP, array_values( $hashes ) );
				delete_user_meta( $user_id, self::META_LOCK );
				return true;
			}
		}

		$lock  = get_user_meta( $user_id, self::META_LOCK, true );
		$tries = ( is_array( $lock ) && isset( $lock['tries'] ) ? (int) $lock['tries'] : 0 ) + 1;
		$lock  = array( 'tries' => $tries );
		if ( $tries >= self::BACKUP_TRIES ) {
			$lock = array(
				'tries' => 0,
				'until' => time() + self::BACKUP_LOCK,
			);
		}
		update_user_meta( $user_id, self::META_LOCK, $lock );

		return false;
	}

	/**
	 * Days a remembered device skips the code, 0 when remembering is off.
	 *
	 * @return int
	 */
	public static function remember_days() {
		return max( 0, min( 365, (int) get_option( 'sendrail_login_remember_days', 30 ) ) );
	}

	/**
	 * Remembered devices that are still valid, as hash => expiry.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,int>
	 */
	public static function devices( $user_id ) {
		$devices = get_user_meta( $user_id, self::META_DEVICES, true );
		$valid   = array();
		if ( is_array( $devices ) ) {
			foreach ( $devices as $hash => $expires ) {
				if ( (int) $expires > time() ) {
					$valid[ (string) $hash ] = (int) $expires;
				}
			}
		}
		return $valid;
	}

	/**
	 * Remember a device.
	 *
	 * @param int $user_id User ID.
	 * @return array{0:string,1:int} Secret for the cookie and its expiry.
	 */
	public static function add_device( $user_id ) {
		$secret  = wp_generate_password( 40, false );
		$expires = time() + self::remember_days() * DAY_IN_SECONDS;
		$devices = self::devices( $user_id );

		$devices[ self::device_hash( $user_id, $secret ) ] = $expires;
		asort( $devices );
		$devices = array_slice( $devices, -self::MAX_DEVICES, null, true );
		update_user_meta( $user_id, self::META_DEVICES, $devices );

		return array( $secret, $expires );
	}

	/**
	 * Whether the secret from the cookie belongs to a remembered device of the user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $secret  Secret from the cookie.
	 * @return bool
	 */
	public static function is_known_device( $user_id, $secret ) {
		if ( '' === $secret || self::remember_days() < 1 ) {
			return false;
		}
		return isset( self::devices( $user_id )[ self::device_hash( $user_id, $secret ) ] );
	}

	/**
	 * Forget all remembered devices of the user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function forget_devices( $user_id ) {
		delete_user_meta( $user_id, self::META_DEVICES );
	}

	/**
	 * Hash under which a device is stored.
	 *
	 * @param int    $user_id User ID.
	 * @param string $secret  Secret from the cookie.
	 * @return string
	 */
	private static function device_hash( $user_id, $secret ) {
		return hash_hmac( 'sha256', $user_id . '|' . $secret, wp_salt( 'auth' ) );
	}

	/**
	 * Number of users with SMS login switched on.
	 *
	 * @return int
	 */
	public static function count_enabled() {
		$query = new WP_User_Query(
			array(
				'meta_key'     => self::META_PHONE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Shown only on the settings page.
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
				'number'       => 1,
				'count_total'  => true,
			)
		);
		return (int) $query->get_total();
	}
}
