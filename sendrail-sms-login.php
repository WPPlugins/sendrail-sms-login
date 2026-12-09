<?php
/**
 * Plugin Name:       Sendrail SMS Login
 * Plugin URI:        https://sendrail.cz/docs
 * Description:       Two-factor login for WordPress with a code sent by SMS through the Sendrail SMS API.
 * Version:           1.0.4
 * Requires at least: 6.8
 * Requires PHP:      7.4
 * Author:            Sendrail
 * Author URI:        https://sendrail.cz
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sendrail-sms-login
 *
 * @package Sendrail_Login
 */

defined( 'ABSPATH' ) || exit;

define( 'SENDRAIL_LOGIN_VERSION', '1.0.4' );
define( 'SENDRAIL_LOGIN_FILE', __FILE__ );
define( 'SENDRAIL_LOGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-api.php';
require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-user.php';
require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-flow.php';
require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-profile.php';
require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-settings.php';
require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-guard.php';
require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-privacy.php';

/**
 * Why the second step is switched off as a whole.
 *
 * @return string 'disabled' for the emergency switch `define( 'SENDRAIL_LOGIN_DISABLE', true );` in wp-config.php,
 *                'no_key' until an API key is saved, an empty string when it is on.
 */
function sendrail_login_off_reason() {
	if ( defined( 'SENDRAIL_LOGIN_DISABLE' ) && SENDRAIL_LOGIN_DISABLE ) {
		return 'disabled';
	}
	return '' === Sendrail_Login_API::api_key() ? 'no_key' : '';
}

/**
 * Whether the second step is switched off as a whole (see sendrail_login_off_reason()).
 *
 * @return bool
 */
function sendrail_login_is_off() {
	return '' !== sendrail_login_off_reason();
}

/**
 * Start the plugin.
 */
function sendrail_login_init() {
	Sendrail_Login_Flow::init();
	Sendrail_Login_Profile::init();
	Sendrail_Login_Settings::init();
	Sendrail_Login_Guard::init();
	Sendrail_Login_Privacy::init();

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once SENDRAIL_LOGIN_DIR . 'includes/class-sendrail-login-cli.php';
		WP_CLI::add_command( 'sendrail-login', 'Sendrail_Login_CLI' );
	}
}
add_action( 'plugins_loaded', 'sendrail_login_init' );

/**
 * Add a "Settings" link on the Plugins screen.
 *
 * @param string[] $links Existing action links.
 * @return string[]
 */
function sendrail_login_action_links( $links ) {
	$url = admin_url( 'options-general.php?page=sendrail-sms-login' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'sendrail-sms-login' ) . '</a>' );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'sendrail_login_action_links' );
