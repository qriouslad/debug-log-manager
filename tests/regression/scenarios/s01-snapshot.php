<?php
/**
 * S01: snapshot S0 and restore it.
 *
 * Steps:
 *   take    – take S0 and freeze a copy of the live log as the parser corpus.
 *   restore – put S0 back (wp-config.php, log directory, options, cron).
 *   verify  – list differences from S0 (read-only).
 *   state   – the version-neutral state fingerprint (read-only).
 */

$step = defined( 'DLMR_STEP' ) ? DLMR_STEP : 'state';
$name = defined( 'DLMR_SNAPSHOT' ) ? DLMR_SNAPSHOT : 's0';

if ( 'take' === $step ) {
	$meta = dlmr_snapshot_take( $name, defined( 'DLMR_OVERWRITE' ) && DLMR_OVERWRITE );
	dlmr_expect( 'Snapshot written', is_file( DLMR_ROOT . "/$name/meta.json" ) );

	$live = dlmr_db_option( 'debug_log_manager_file_path' );
	dlmr_mkdir( DLMR_ROOT . '/corpus' );
	$copied = $live && is_file( $live ) && copy( $live, DLMR_ROOT . '/corpus/real.log' );
	if ( $copied ) {
		chmod( DLMR_ROOT . '/corpus/real.log', 0600 );
	}
	dlmr_expect( 'Real log frozen as corpus', $copied );

	dlmr_set( 'snapshot', array(
		'plugin_version' => $meta['plugin_version'],
		'files'          => array_map( function ( $f ) {
			return isset( $f['size'] ) ? $f['perm'] . ' ' . $f['size'] . ' bytes' : $f['type'];
		}, $meta['files'] ),
		'options'        => array_column( $meta['options'], 'option_name' ),
		'cron'           => $meta['cron'],
		'corpus_bytes'   => $copied ? filesize( DLMR_ROOT . '/corpus/real.log' ) : 0,
	) );
} elseif ( 'restore' === $step ) {
	$diff = dlmr_snapshot_restore( $name );
	dlmr_expect( "State matches $name after restore", empty( $diff ), $diff );
} elseif ( 'verify' === $step ) {
	$diff = dlmr_snapshot_verify( $name );
	dlmr_expect( "State matches $name", empty( $diff ), $diff );
	dlmr_set( 'differences', $diff );
}

dlmr_set( 'state', dlmr_state_fingerprint() );

return dlmr_finish( $step );
