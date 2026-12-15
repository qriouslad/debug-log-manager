<?php
/**
 * R15: deactivate, activate and (2.6+ only) uninstall, through the same core
 * functions the Plugins screen uses.
 *
 * Steps: deactivate | activate | uninstall
 */

require_once ABSPATH . 'wp-admin/includes/plugin.php';

$step   = defined( 'DLMR_STEP' ) ? DLMR_STEP : 'deactivate';
$plugin = 'debug-log-manager/debug-log-manager.php';

if ( 'deactivate' === $step ) {
	dlmr_expect( 'Active before', is_plugin_active( $plugin ) );
	$network_wide = is_multisite() && is_plugin_active_for_network( $plugin );
	update_site_option( 'dlmr_network_wide', $network_wide ? 1 : 0 );
	deactivate_plugins( $plugin, false, $network_wide );
	dlmr_expect( 'Inactive after', ! is_plugin_active( $plugin ) );
}

if ( 'activate' === $step ) {
	dlmr_expect( 'Inactive before', ! is_plugin_active( $plugin ) );
	$network_wide = is_multisite() && (bool) get_site_option( 'dlmr_network_wide' );
	delete_site_option( 'dlmr_network_wide' );
	$result = activate_plugin( $plugin, '', $network_wide );
	dlmr_expect( 'Activated without error', null === $result, is_wp_error( $result ) ? $result->get_error_message() : $result );
	dlmr_expect( 'Active after', is_plugin_active( $plugin ) );
}

if ( 'uninstall' === $step ) {
	dlmr_expect( 'Inactive before', ! is_plugin_active( $plugin ) );
	dlmr_expect( 'uninstall.php present', is_uninstallable_plugin( $plugin ) );
	uninstall_plugin( $plugin );
	dlmr_expect( 'All DLM options removed', empty( dlmr_option_rows() ), array_column( dlmr_option_rows(), 'option_name' ) );
	dlmr_expect( 'Log directory removed', ! is_dir( dlmr_log_dir() ) );
	dlmr_expect( 'Plugin files kept (uninstall only runs the cleanup)', is_file( WP_PLUGIN_DIR . '/' . $plugin ) );
}

clearstatcache();
dlmr_set( 'state', dlmr_state_fingerprint() );
dlmr_set( 'options_present', array_column( dlmr_option_rows(), 'option_name' ) );

return dlmr_finish( $step );
