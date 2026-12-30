<?php
/**
 * Uninstall cleanup for Quissly for WooCommerce.
 *
 * Runs when the plugin is DELETED (not merely deactivated). Delegates to
 * Quissly_Uninstall::run() so the same logic is exercised by integration tests.
 *
 * Full wipe by default: every `quissly_` option (including the encrypted private key),
 * the dirty-queue table, and the protected sync log. With "Preserve configuration on
 * uninstall" enabled, options + keys are KEPT (reinstall reconnects); the queue table and
 * log are removed in either case.
 *
 * @package Quissly_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'QUISSLY_PLUGIN_DIR' ) ) {
	define( 'QUISSLY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

require_once QUISSLY_PLUGIN_DIR . 'includes/class-quissly-uninstall.php';

// Quissly is told the plugin was deleted: read before the data goes, sent after.
if ( ! defined( 'QUISSLY_VERSION' ) ) {
	$quissly_header = get_file_data( QUISSLY_PLUGIN_DIR . 'quissly-for-woocommerce.php', array( 'version' => 'Version' ) );
	define( 'QUISSLY_VERSION', (string) $quissly_header['version'] );
}
require_once QUISSLY_PLUGIN_DIR . 'includes/class-quissly-install-notice.php';
$quissly_goodbye = Quissly_Install_Notice::goodbye( Quissly_Install_Notice::REMOVED );

Quissly_Uninstall::run( (bool) get_option( 'quissly_preserve_on_uninstall', false ) );
// Also when the configuration is kept: the next installation is a new one.
delete_option( 'quissly_installed_version' );
delete_option( Quissly_Install_Notice::OPTION );
delete_option( Quissly_Install_Notice::OPTION_INVOICE );

Quissly_Install_Notice::post( $quissly_goodbye );
