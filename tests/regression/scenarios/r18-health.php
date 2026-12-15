<?php
/**
 * R18: PHP errors raised by DLM itself since a point in time.
 *
 * DLMR_SINCE: UTC time, e.g. "15-Dec-2026 12:30:00" or "2026-12-15 12:30:00".
 * DLMR_LABEL: optional result suffix (run it before and after the steps that
 *             overwrite or clear the log, so their lines are not lost).
 *
 * Scans every *.log in the DLM log folder and wp-content/debug.log for PHP
 * errors whose message mentions a DLM file.
 */

$since   = strtotime( DLMR_SINCE . ' UTC' );
$sources = glob( dlmr_log_dir() . '/*.log' );
$sources = is_array( $sources ) ? $sources : array();
if ( is_file( WP_CONTENT_DIR . '/debug.log' ) ) {
	$sources[] = WP_CONTENT_DIR . '/debug.log';
}

$hits  = array();
$lines = 0;

foreach ( $sources as $source ) {
	$fh = fopen( $source, 'rb' );
	if ( ! $fh ) {
		continue;
	}
	fseek( $fh, max( 0, filesize( $source ) - 8 * 1048576 ) );
	while ( false !== ( $line = fgets( $fh ) ) ) {
		if ( ! preg_match( '/^\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}) ([^\]]+)\] (.*)$/', $line, $m ) ) {
			continue;
		}
		$time = strtotime( $m[1] . ' ' . $m[2] );
		if ( false === $time || $time < $since ) {
			continue;
		}
		$lines++;
		if ( preg_match( '/PHP (Fatal|Warning|Notice|Deprecated|Parse)/', $m[3] ) && false !== strpos( $m[3], '/plugins/debug-log-manager/' ) ) {
			// Same error from several requests counts once.
			$hits[ preg_replace( '/^\[[^\]]+\] /', '', trim( $line ) ) ] = true;
		}
	}
	fclose( $fh );
}

$hits = array_map( function ( $h ) {
	return mb_substr( $h, 0, 300 );
}, array_keys( $hits ) );

dlmr_expect( 'No PHP errors from DLM files', empty( $hits ), array_slice( $hits, 0, 10 ) );
dlmr_set( 'sources_scanned', count( $sources ) );
dlmr_set( 'lines_scanned', $lines );
dlmr_set( 'dlm_php_errors', array_slice( $hits, 0, 20 ) );

return dlmr_finish( defined( 'DLMR_LABEL' ) ? DLMR_LABEL : '' );
