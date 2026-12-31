<?php
/**
 * Uninstall: remove this plugin's own settings. Orders, donations and their notes are kept.
 *
 * @package HashNut_Crypto_For_PMPro
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'pmpro_hashnut_sandbox_key' );
delete_option( 'pmpro_hashnut_sandbox_webhook_secret' );
delete_option( 'pmpro_hashnut_production_key' );
delete_option( 'pmpro_hashnut_production_webhook_secret' );
delete_option( 'pmpro_hashnut_api_base' );
wp_clear_scheduled_hook( 'hnpmpro_daily' );
delete_transient( 'hashnut_wpc1_rate_ngn' );
delete_option( 'hnpmpro_checked_in' );
