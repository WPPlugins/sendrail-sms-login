<?php
/**
 * WP-CLI commands.
 *
 * Output is deliberately English and not translatable, like WP-CLI itself, so that scripts can rely on it.
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

/**
 * Looks at and switches off the SMS login of users.
 */
class Sendrail_Login_CLI {

	const FIELDS = array( 'user', 'roles', 'state', 'phone', 'backup_codes', 'devices' );

	/**
	 * Find a user by ID, login or e-mail.
	 *
	 * @param string $who ID, login or e-mail.
	 * @return WP_User
	 */
	private function user( $who ) {
		$user = is_numeric( $who ) ? get_userdata( (int) $who ) : false;
		if ( ! $user ) {
			$user = get_user_by( 'login', $who );
		}
		if ( ! $user ) {
			$user = get_user_by( 'email', $who );
		}
		if ( ! $user ) {
			WP_CLI::error( "No such user: $who" );
		}
		return $user;
	}

	/**
	 * One row of the status table.
	 *
	 * @param WP_User $user User.
	 * @return array
	 */
	private function row( $user ) {
		$enabled = Sendrail_Login_User::is_enabled( $user->ID );
		if ( $enabled ) {
			$state = 'on';
		} elseif ( Sendrail_Login_User::is_required( $user ) ) {
			$state = 'required, not set up';
		} elseif ( Sendrail_Login_User::is_exempt( $user->ID ) ) {
			$state = 'exempt';
		} else {
			$state = 'off';
		}
		return array(
			'user'         => $user->user_login,
			'roles'        => implode( ',', (array) $user->roles ),
			'state'        => $state,
			'phone'        => $enabled ? Sendrail_Login_User::hint( Sendrail_Login_User::phone( $user->ID ) ) : '',
			'backup_codes' => $enabled ? Sendrail_Login_User::backup_count( $user->ID ) : '',
			'devices'      => $enabled ? count( Sendrail_Login_User::devices( $user->ID ) ) : '',
		);
	}

	/**
	 * Users the overview is about: SMS login on, exempted, or in a role that requires it.
	 *
	 * @return WP_User[]
	 */
	private function concerned_users() {
		$ids      = get_users(
			array(
				'fields'     => 'ID',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- WP-CLI only.
					'relation' => 'OR',
					array(
						'key'     => Sendrail_Login_User::META_PHONE,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => Sendrail_Login_User::META_EXEMPT,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$required = Sendrail_Login_User::required_roles();
		if ( $required ) {
			$ids = array_merge(
				$ids,
				get_users(
					array(
						'fields'   => 'ID',
						'role__in' => $required,
					)
				)
			);
		}
		$users = array_map( 'get_userdata', array_unique( array_map( 'intval', $ids ) ) );
		usort(
			$users,
			static function ( $a, $b ) {
				return strcmp( $a->user_login, $b->user_login );
			}
		);
		return $users;
	}

	/**
	 * Shows who logs in with an SMS code.
	 *
	 * Without a user: everybody with SMS login on, everybody whose role requires it and who has not set it up,
	 * and everybody exempted from the duty.
	 *
	 * ## OPTIONS
	 *
	 * [<user>]
	 * : ID, login or e-mail of one user.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sendrail-login status
	 *     wp sendrail-login status admin --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ) {
		$reason = sendrail_login_off_reason();
		if ( 'disabled' === $reason ) {
			WP_CLI::warning( 'SMS login is switched off for the whole site by SENDRAIL_LOGIN_DISABLE in wp-config.php.' );
		} elseif ( 'no_key' === $reason ) {
			WP_CLI::warning( 'SMS login is switched off for the whole site: no Sendrail API key is saved.' );
		}

		if ( ! empty( $args[0] ) ) {
			$rows = array( $this->row( $this->user( $args[0] ) ) );
		} else {
			$rows = array();
			foreach ( $this->concerned_users() as $user ) {
				$row = $this->row( $user );
				if ( 'off' !== $row['state'] ) {
					$rows[] = $row;
				}
			}
		}
		WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, self::FIELDS );
	}

	/**
	 * Switches SMS login off for a user (lost phone and backup codes).
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : ID, login or e-mail.
	 *
	 * @param array $args Positional arguments.
	 */
	public function disable( $args ) {
		$user = $this->user( $args[0] );
		Sendrail_Login_User::disable( $user->ID );
		WP_CLI::success( "SMS login is off for {$user->user_login}." );
	}
}
