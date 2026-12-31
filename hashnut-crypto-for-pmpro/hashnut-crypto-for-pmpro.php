<?php
/**
 * Plugin Name:       HashNut Crypto for Paid Memberships Pro
 * Plugin URI:        https://hashnut.com/
 * Description:       Accept USDT and USDC for memberships in Paid Memberships Pro. Members pay on the HashNut payment page; renewals are invoices with a payment link (crypto can't be charged automatically).
 * Version:           0.1.2
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Author:            HashNut
 * Author URI:        https://hashnut.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hashnut-crypto-for-pmpro
 *
 * @package HashNut_Crypto_For_PMPro
 */

defined( 'ABSPATH' ) || exit;

define( 'HNPMPRO_VERSION', '0.1.2' );
define( 'HNPMPRO_FILE', __FILE__ );

require_once __DIR__ . '/includes/hashnut-common/load.php';
require_once __DIR__ . '/includes/class-hnpmpro-plugin.php';

add_action( 'plugins_loaded', array( 'HNPMPro_Plugin', 'load' ), 20 );
register_activation_hook( __FILE__, array( 'HNPMPro_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'HNPMPro_Plugin', 'deactivate' ) );
