<?php
/**
 * R7: importing an existing debug log when error logging is enabled.
 *
 * Needs error logging DISABLED in DLM (toggle it off in the UI first).
 *
 * Steps:
 *   seed-default – WP_DEBUG_LOG = true + wp-content/debug.log with 3 entries.
 *   seed-custom  – WP_DEBUG_LOG = '<wp-content>/dlmr-custom.log' with 3 entries.
 *   (then enable error logging in the UI)
 *   check        – what was copied, kept and deleted.
 *   cleanup      – remove the seed files if they are still there.
 */

$step    = defined( 'DLMR_STEP' ) ? DLMR_STEP : 'check';
$default = WP_CONTENT_DIR . '/debug.log';
$custom  = WP_CONTENT_DIR . '/dlmr-custom.log';
$marker  = 'DLMR prior-content marker';

function dlmr_r07_lines( $variant ) {
	$out = '';
	for ( $i = 1; $i <= 3; $i++ ) {
		$out .= '[15-Dec-2026 08:0' . $i . ':00 UTC] PHP Notice:  DLMR import ' . $variant . ' entry ' . $i . PHP_EOL;
	}
	return $out;
}

// A site may already have wp-content/debug.log: keep a copy before the first
// seed (never overwritten later) and put it back on cleanup.
$keep = DLMR_ROOT . '/wp-content-debug.log.orig';

if ( 0 === strpos( $step, 'seed-' ) ) {
	$variant = substr( $step, 5 );
	if ( is_file( $default ) && ! is_file( $keep ) && false === strpos( (string) file_get_contents( $default, false, null, 0, 4096 ), 'DLMR import' ) ) {
		copy( $default, $keep );
		chmod( $keep, 0600 );
	}
	$status  = dlmr_db_option( 'debug_log_manager' );
	if ( dlmr_expect( 'Error logging is disabled before seeding', is_array( $status ) && 'disabled' === $status['status'] ) ) {
		$live = dlmr_db_option( 'debug_log_manager_file_path' );
		file_put_contents( $live, '[15-Dec-2026 08:00:00 UTC] ' . $marker . PHP_EOL, FILE_APPEND | LOCK_EX );

		$t = new \DLM\Classes\WP_Config_Transformer();
		if ( 'default' === $variant ) {
			file_put_contents( $default, dlmr_r07_lines( 'default' ) );
			$t->update( 'constant', 'WP_DEBUG_LOG', 'true', array( 'add' => true, 'raw' => true, 'normalize' => false ) );
		} else {
			file_put_contents( $custom, dlmr_r07_lines( 'custom' ) );
			$t->update( 'constant', 'WP_DEBUG_LOG', $custom, array( 'add' => true, 'raw' => false, 'normalize' => false ) );
		}
		dlmr_expect( 'WP_DEBUG_LOG seeded', isset( dlmr_managed_constants()['WP_DEBUG_LOG'] ) );
	}
	dlmr_set( 'constants_after_seed', dlmr_managed_constants() );
}

if ( 'check' === $step ) {
	$live    = dlmr_db_option( 'debug_log_manager_file_path' );
	$content = is_file( $live ) ? file_get_contents( $live ) : '';
	$result  = array();
	foreach ( array( 'default', 'custom' ) as $variant ) {
		$result[ $variant ] = array(
			'entries_copied' => substr_count( $content, 'DLMR import ' . $variant . ' entry' ),
		);
	}
	$result['prior_content_kept']    = false !== strpos( $content, $marker );
	$result['default_source_exists'] = is_file( $default );
	$result['custom_source_exists']  = is_file( $custom );
	$result['logging_status']        = dlmr_db_option( 'debug_log_manager' )['status'];
	$result['constants']             = dlmr_managed_constants();
	dlmr_set( 'import', $result );
}

if ( 'cleanup' === $step ) {
	foreach ( array( $default, $custom ) as $file ) {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}
	dlmr_expect( 'Seed files removed', ! is_file( $default ) && ! is_file( $custom ) );
	if ( is_file( $keep ) ) {
		dlmr_expect( 'Original wp-content/debug.log restored', copy( $keep, $default ) && unlink( $keep ) );
	}
}

return dlmr_finish( $step );
