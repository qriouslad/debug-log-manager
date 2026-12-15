<?php
/**
 * S00 (one-off): return a site that was upgraded to 2.6.x back to its 2.5.4
 * state, so snapshot S0 is a true 2.5.4 baseline.
 *
 * Needs 2.5.4 installed first. Uses the backups taken before the first 2.6.x
 * deployment: DLMR_PREDEPLOY_CONFIG (wp-config.php copy). The live log keeps
 * all of its current contents; only its name goes back to the 2.5.4 name.
 *
 * Steps: plan (default, read-only) | apply
 */

$step     = defined( 'DLMR_STEP' ) ? DLMR_STEP : 'plan';
$backup   = DLMR_PREDEPLOY_CONFIG;
$live_cfg = file_get_contents( dlmr_config_path() );
$old_cfg  = is_file( $backup ) ? file_get_contents( $backup ) : '';

dlmr_expect( '2.5.4 is installed', '2.5.4' === dlmr_plugin_version(), dlmr_plugin_version() );
dlmr_expect( 'Pre-deployment wp-config backup exists', '' !== $old_cfg, $backup );

$old_log = '';
if ( preg_match( '/^\s*define\(\s*[\'"]WP_DEBUG_LOG[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)\s*;/m', $old_cfg, $m ) ) {
	$old_log = $m[1];
}
$new_log = dlmr_db_option( 'debug_log_manager_file_path' );

dlmr_expect( 'Backup names a 2.5.4 (legacy) log file', 'legacy-digits' === dlmr_log_name_kind( $old_log ), $old_log );
dlmr_expect( 'Only the managed constants differ from the backup', dlmr_config_rest_md5( $live_cfg ) === dlmr_config_rest_md5( $old_cfg ) );
dlmr_expect( 'Live log is the migrated 2.6 file', 'random32' === dlmr_log_name_kind( $new_log ) && is_file( $new_log ), $new_log );
dlmr_expect( 'Old log name is free', '' !== $old_log && ! file_exists( $old_log ), $old_log );

$extra = array();
foreach ( array( '.htaccess', 'web.config' ) as $file ) {
	if ( is_file( dlmr_log_dir() . '/' . $file ) ) {
		$extra[] = $file;
	}
}

dlmr_set( 'plan', array(
	'rename_log'      => basename( (string) $new_log ) . ' -> ' . basename( $old_log ),
	'restore_config'  => dlmr_managed_constants( $live_cfg ) !== dlmr_managed_constants( $old_cfg ) ? 'managed constants change' : 'no change',
	'remove_files'    => $extra,
	'delete_options'  => array_values( array_filter( array( 'dlm_version', 'dlm_js_log_rate', 'dlm_upgrade_lock' ), function ( $n ) {
		return null !== dlmr_db_option( $n );
	} ) ),
	'constants_now'   => dlmr_managed_constants( $live_cfg ),
	'constants_after' => dlmr_managed_constants( $old_cfg ),
) );

global $dlmr;
$ready = ! in_array( false, array_column( $dlmr['checks'], 'pass' ), true );

if ( 'apply' === $step && $ready ) {
	dlmr_expect( 'Log renamed back', rename( $new_log, $old_log ) );
	chmod( $old_log, 0644 );
	dlmr_write_config( $old_cfg );
	foreach ( $extra as $file ) {
		unlink( dlmr_log_dir() . '/' . $file );
	}
	update_option( 'debug_log_manager_file_path', $old_log, false );
	foreach ( array( 'dlm_version', 'dlm_js_log_rate', 'dlm_upgrade_lock' ) as $name ) {
		delete_option( $name );
	}
	dlmr_flush_option_cache( array( 'debug_log_manager_file_path', 'dlm_version', 'dlm_js_log_rate', 'dlm_upgrade_lock' ) );
	clearstatcache();
	dlmr_expect( 'wp-config.php matches the pre-deployment backup', md5_file( dlmr_config_path() ) === md5( $old_cfg ) );
	dlmr_set( 'state_after', dlmr_state_fingerprint() );
}

return dlmr_finish( $step );
