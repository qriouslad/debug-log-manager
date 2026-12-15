<?php
/**
 * R19 (2.6+ only): upgrades from the states 2.5.4 leaves behind.
 *
 * 2.5.4 kept WP_DEBUG, WP_DEBUG_LOG etc. in wp-config.php on deactivation,
 * deleted its options, and on reactivation reported logging as disabled
 * while PHP kept writing to the log WP_DEBUG_LOG names. 2.6 must point
 * WP_DEBUG_LOG at its protected log, protect and merge the old files, and
 * report the real logging status.
 *
 * Each step starts from S0 (2.5.4 data, logging enabled), builds one
 * leftover state, triggers the 2.6 upgrade, then forces the stray merge.
 *
 * Steps:
 *   deactivated  – 2.5.4 deactivated with logging on (options gone), then 2.6 activated.
 *   reactivated  – 2.5.4 deactivated and reactivated (new legacy log, status
 *                  disabled), then 2.6 installed over it while active.
 *   inactive     – S0 data with the plugin inactive, then 2.6 activated.
 *   foreign-options – after a normal upgrade, 2.6 runs against options that are
 *                  not this site's (no dlm_version, no stored path), as in Plugin
 *                  Check's runtime tables or after a database-only restore. It
 *                  must leave the shared wp-config.php and the real log alone.
 */

require_once ABSPATH . 'wp-admin/includes/plugin.php';

$step   = defined( 'DLMR_STEP' ) ? DLMR_STEP : 'deactivated';
$plugin = 'debug-log-manager/debug-log-manager.php';
$dir    = dlmr_log_dir();

dlmr_expect( 'Runs on 2.6+', dlmr_is_v26() );

$diff = dlmr_snapshot_restore( 's0' );
dlmr_expect( 'Started from S0', empty( $diff ), $diff );

$configured_log = function () {
	$src = (string) file_get_contents( dlmr_config_path() );
	if ( preg_match( "/define\\(\\s*['\"]WP_DEBUG_LOG['\"]\\s*,\\s*['\"]([^'\"]+)['\"]/", $src, $m ) ) {
		return wp_normalize_path( $m[1] );
	}
	return null;
};

$s0_log  = dlmr_db_option( 'debug_log_manager_file_path' );
$s0_size = ( $s0_log && is_file( $s0_log ) ) ? filesize( $s0_log ) : 0;
dlmr_expect( 'S0 WP_DEBUG_LOG names the S0 log', $configured_log() === wp_normalize_path( (string) $s0_log ) );

$dlm_options = array(
	'debug_log_manager',
	'debug_log_manager_file_path',
	'debug_log_manager_autorefresh',
	'debug_log_manager_js_error_logging',
	'debug_log_manager_modify_script_debug',
	'debug_log_manager_process_non_utc_timezones',
);

// Leave the plugin inactive without running 2.6's deactivation hook.
deactivate_plugins( $plugin, true );
wp_clear_scheduled_hook( 'dlm_trim_debug_log' );

if ( 'foreign-options' === $step ) {
	$all_options = array_merge( $dlm_options, array( 'dlm_version', 'dlm_stray_log_path' ) );

	$result = activate_plugin( $plugin );
	dlmr_expect( 'Activated without error', null === $result, is_wp_error( $result ) ? $result->get_error_message() : $result );
	( new \DLM\Classes\Debug_Log() )->merge_stray_log( true );
	dlmr_flush_option_cache( $all_options );
	clearstatcache();

	$live = (string) dlmr_db_option( 'debug_log_manager_file_path' );
	dlmr_expect( 'Upgraded: WP_DEBUG_LOG names the random-named live log', 'random32' === dlmr_log_name_kind( $live ) && $configured_log() === wp_normalize_path( $live ), dlmr_log_name_kind( $live ) );

	$config_md5 = md5_file( dlmr_config_path() );
	$live_size  = filesize( $live );
	$before     = glob( $dir . '/*.log' );
	$saved      = array();
	foreach ( array_merge( $dlm_options, array( 'dlm_version' ) ) as $name ) {
		$saved[ $name ] = dlmr_db_option( $name );
		delete_option( $name );
	}
	dlmr_flush_option_cache( $all_options );

	( new \DLM\Classes\Debug_Log() )->maybe_upgrade(); // What init does with foreign options.

	dlmr_flush_option_cache( $all_options );
	clearstatcache();
	$created = array_values( array_diff( glob( $dir . '/*.log' ), $before ) );
	$stray   = dlmr_db_option( 'dlm_stray_log_path' );
	$stray   = is_string( $stray ) ? array( $stray ) : (array) $stray;

	dlmr_expect( 'wp-config.php unchanged', md5_file( dlmr_config_path() ) === $config_md5 );
	dlmr_expect( 'WP_DEBUG_LOG still names the real live log', $configured_log() === wp_normalize_path( $live ) );
	dlmr_expect( 'Real live log not queued for merging', ! in_array( $live, $stray, true ), count( $stray ) );
	dlmr_expect( 'Real live log kept', is_file( $live ) && filesize( $live ) >= $live_size );

	// Put the real options back and remove what the foreign run created.
	foreach ( $created as $f ) {
		unlink( $f );
	}
	delete_option( 'dlm_stray_log_path' );
	wp_clear_scheduled_hook( 'dlm_merge_stray_log' );
	foreach ( $saved as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value, false );
		}
	}
	dlmr_flush_option_cache( $all_options );

	dlmr_set( 'r19', array(
		'step'          => $step,
		'files_created' => count( $created ),
		'stray_queued'  => count( $stray ),
	) );

	return dlmr_finish( $step );
}

$marker = 'DLMR r19 ' . $step . ' ' . wp_generate_password( 8, false );
$extra  = null;

if ( 'deactivated' === $step || 'reactivated' === $step ) {
	// What 2.5.4's deactivation did: delete the options, keep the constants.
	foreach ( $dlm_options as $name ) {
		delete_option( $name );
	}
}

if ( 'reactivated' === $step ) {
	// What 2.5.4's activation did: a new legacy-named log, status disabled.
	$extra = $dir . '/' . preg_replace( '/[^a-z0-9]/', '', strtolower( wp_parse_url( home_url(), PHP_URL_HOST ) ) ) . '_' . gmdate( 'YmdHis' ) . '123456_debug.log';
	file_put_contents( $extra, '' );
	chmod( $extra, 0644 );
	update_option( 'debug_log_manager', array( 'status' => 'disabled', 'on' => gmdate( 'Y-m-d H:i:s' ) ), false );
	update_option( 'debug_log_manager_file_path', $extra, false );
	update_option( 'debug_log_manager_autorefresh', 'disabled', false );
	update_option( 'debug_log_manager_js_error_logging', 'enabled', false );
	update_option( 'debug_log_manager_modify_script_debug', 'enabled', false );
	update_option( 'debug_log_manager_process_non_utc_timezones', 'enabled', false );
	delete_option( 'dlm_version' );
	activate_plugin( $plugin, '', false, true ); // Silent: the 2.5.4 code ran here.
}

// A line PHP wrote to the old file after the deactivation.
file_put_contents( $s0_log, '[' . gmdate( 'd-M-Y H:i:s' ) . ' UTC] PHP Notice:  ' . $marker . PHP_EOL, FILE_APPEND );
touch( $s0_log, time() - 600 );

dlmr_flush_option_cache( array_merge( $dlm_options, array( 'dlm_version', 'dlm_stray_log_path' ) ) );

if ( 'reactivated' === $step ) {
	( new \DLM\Classes\Debug_Log() )->maybe_upgrade(); // What init does on the next request.
} else {
	$result = activate_plugin( $plugin );
	dlmr_expect( 'Activated without error', null === $result, is_wp_error( $result ) ? $result->get_error_message() : $result );
}

dlmr_flush_option_cache( array_merge( $dlm_options, array( 'dlm_version', 'dlm_stray_log_path' ) ) );
clearstatcache();

$live   = (string) dlmr_db_option( 'debug_log_manager_file_path' );
$status = dlmr_db_option( 'debug_log_manager' );
$stray  = dlmr_db_option( 'dlm_stray_log_path' );
$stray  = is_string( $stray ) ? array( $stray ) : (array) $stray;

$perm = function ( $f ) {
	clearstatcache();
	return is_file( $f ) ? substr( sprintf( '%o', fileperms( $f ) ), -4 ) : 'missing';
};

dlmr_expect( 'Live log uses a random name', 'random32' === dlmr_log_name_kind( $live ), dlmr_log_name_kind( $live ) );
dlmr_expect( 'Live log is 0640', '0640' === $perm( $live ), $perm( $live ) );
dlmr_expect( 'WP_DEBUG_LOG names the live log', $configured_log() === wp_normalize_path( $live ), dlmr_log_name_kind( (string) $configured_log() ) );
dlmr_expect( 'Status reports logging as enabled', is_array( $status ) && 'enabled' === $status['status'], $status );
dlmr_expect( 'Old S0 log queued for merging', in_array( $s0_log, $stray, true ) || ! is_file( $s0_log ), array_map( 'basename', $stray ) );
if ( $extra ) {
	dlmr_expect( 'Old 2.5.4 log queued for merging', in_array( $extra, $stray, true ) || ! is_file( $extra ), array_map( 'basename', $stray ) );
}
foreach ( $stray as $f ) {
	dlmr_expect( 'Queued file ' . basename( $f ) . ' is 0640 or gone', in_array( $perm( $f ), array( '0640', 'missing' ), true ), $perm( $f ) );
}
dlmr_expect( 'Merge event scheduled', (bool) wp_next_scheduled( 'dlm_merge_stray_log' ) || empty( $stray ) );

$readable = array();
foreach ( glob( $dir . '/*.log' ) as $f ) {
	if ( '0640' !== $perm( $f ) ) {
		$readable[ basename( $f ) ] = $perm( $f );
	}
}
dlmr_expect( 'No log in the log directory is world-readable', empty( $readable ), $readable );

( new \DLM\Classes\Debug_Log() )->merge_stray_log( true );
dlmr_flush_option_cache( array( 'dlm_stray_log_path' ) );
clearstatcache();

$left = array_values( array_map( 'dlmr_log_name_kind', array_diff( glob( $dir . '/*.log' ), array( $live ) ) ) );
dlmr_expect( 'Only the live log is left after the merge', empty( $left ), $left );
dlmr_expect( 'Stray option deleted', null === dlmr_db_option( 'dlm_stray_log_path' ) );

$fh   = fopen( $live, 'rb' );
fseek( $fh, max( 0, filesize( $live ) - 65536 ) );
$tail = (string) fread( $fh, 65536 );
fclose( $fh );
dlmr_expect( 'Line written to the old file reached the live log', false !== strpos( $tail, $marker ) );
dlmr_expect( 'Live log holds at least the S0 content', filesize( $live ) >= $s0_size, array( filesize( $live ), $s0_size ) );

dlmr_set( 'r19', array(
	'step'       => $step,
	'live_kind'  => dlmr_log_name_kind( $live ),
	'status'     => is_array( $status ) ? $status['status'] : $status,
	'queued'     => count( $stray ),
	'dir_after'  => array_map( function ( $f ) { return '.log' === substr( $f, -4 ) ? dlmr_log_name_kind( $f ) : basename( $f ); }, glob( $dir . '/*' ) ),
) );

return dlmr_finish( $step );
