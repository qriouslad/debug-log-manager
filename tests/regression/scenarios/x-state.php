<?php
/**
 * X: helper used between UI steps.
 *
 * Steps:
 *   state    – record the state fingerprint under a label (DLMR_LABEL).
 *   log-line – append a marker line through PHP's error_log(), so it lands
 *              wherever WP_DEBUG_LOG points (used by the auto-refresh check).
 */

$step  = defined( 'DLMR_STEP' ) ? DLMR_STEP : 'state';
$label = defined( 'DLMR_LABEL' ) ? DLMR_LABEL : 'now';

if ( 'log-line' === $step ) {
	$marker = 'DLMR auto-refresh marker ' . $label;
	error_log( 'PHP Notice:  ' . $marker );
	$live = dlmr_db_option( 'debug_log_manager_file_path' );
	clearstatcache();
	dlmr_expect( 'Marker reached the DLM log', is_file( $live ) && false !== strpos( file_get_contents( $live, false, null, max( 0, filesize( $live ) - 4096 ) ), $marker ) );
	dlmr_set( 'marker', $marker );
}

dlmr_set( 'state', dlmr_state_fingerprint() );

return dlmr_finish( $step . '-' . $label );
