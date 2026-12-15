<?php
/**
 * R14: log trimmer through the cron hook, on an oversized copy (never the live log).
 */

$trimmer = new \DLM\Classes\Log_Trimmer();
$max     = (int) $trimmer->get_max_log_size_bytes();
$path    = dlmr_log_dir() . '/dlmr-trim.log';

// Build a file 1 MB over the cap, one entry per line, plus a multi-line entry
// every 50 lines so the cut can land inside one.
$fh   = fopen( $path, 'wb' );
$i    = 0;
$size = 0;
while ( $size < $max + 1048576 ) {
	$line = '[15-Dec-2026 07:' . sprintf( '%02d', intdiv( $i, 60 ) % 60 ) . ':' . sprintf( '%02d', $i % 60 ) . ' UTC] PHP Warning:  DLMR trim line ' . $i . ' in ' . ABSPATH . "wp-includes/plugin.php on line 1\n";
	if ( 0 === $i % 50 ) {
		$line .= "Stack trace:\n#0 " . ABSPATH . "wp-settings.php(1): x()\n#1 {main}\n";
	}
	fwrite( $fh, $line );
	$size += strlen( $line );
	$i++;
}
fclose( $fh );
$before = filesize( $path );

$cron_before = (bool) wp_next_scheduled( 'dlm_trim_debug_log' );
dlmr_with_log_file( $path, function () {
	// Exactly how WP-Cron fires the event: no arguments. (do_action() would pass '' as the path.)
	do_action_ref_array( 'dlm_trim_debug_log', array() );
} );
clearstatcache();

$after = filesize( $path );
$fh    = fopen( $path, 'rb' );
$line1 = rtrim( (string) fgets( $fh ) );
$line2 = rtrim( (string) fgets( $fh ) );
fclose( $fh );
$last_full_line = 'DLMR trim line ' . ( $i - 1 ) . ' ';
$tail           = file_get_contents( $path, false, null, max( 0, $after - 4096 ) );
$leftovers      = glob( dlmr_log_dir() . '/{.dlm-trim-*,dlm-trim-temp*,*.tmp}', GLOB_BRACE );
unlink( $path );

dlmr_expect( 'File was over the cap before', $before > $max );
dlmr_expect( 'File is within the cap after (plus the notice line)', $after <= $max + strlen( $line1 ) + 1, "$after > $max" );
dlmr_expect( 'First line is the trim notice', false !== strpos( $line1, 'Debug Log Manager' ), $line1 );
dlmr_expect( 'Second line starts a whole entry', 1 === preg_match( '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} UTC\] PHP Warning:/', $line2 ), $line2 );
dlmr_expect( 'Newest entry kept', false !== strpos( $tail, $last_full_line ) );
dlmr_expect( 'No temp files left', empty( $leftovers ), $leftovers );
dlmr_expect( 'Cron still scheduled', $cron_before && (bool) wp_next_scheduled( 'dlm_trim_debug_log' ) );

dlmr_set( 'trim', array(
	'cap_bytes'         => $max,
	'over_cap_bytes'    => $after - $max,
	'notice_timezone'   => preg_match( '/^\[[^\]]* ([A-Za-z_\/+-]+)\]/', $line1, $m ) ? $m[1] : $line1,
	'second_line_shape' => preg_replace( '/\d+/', 'N', substr( $line2, 0, 60 ) ),
) );

return dlmr_finish();
