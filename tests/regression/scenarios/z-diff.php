<?php
/**
 * Z: compare run A (2.5.4) with run B (2.6.x).
 *
 * For every result file present in both runs, flatten "data" and the pass/fail
 * of each check, and list each difference. A difference is allowed when a
 * "state" rule in intended-differences.json matches its path and values.
 * B-side failing checks always fail the comparison. R3 parser results are
 * compared by r03-parser step "diff", whose result is included here.
 */

function dlmr_flatten( $value, $prefix, &$out ) {
	if ( is_array( $value ) && ! empty( $value ) ) {
		foreach ( $value as $k => $v ) {
			dlmr_flatten( $v, '' === $prefix ? (string) $k : $prefix . '.' . $k, $out );
		}
		return;
	}
	if ( is_array( $value ) ) {
		$out[ $prefix ] = '[]';
	} elseif ( is_bool( $value ) ) {
		$out[ $prefix ] = $value ? 'true' : 'false';
	} elseif ( null === $value ) {
		$out[ $prefix ] = 'null';
	} else {
		$out[ $prefix ] = (string) $value;
	}
}

function dlmr_result_map( $file ) {
	$json = json_decode( file_get_contents( $file ), true );
	$out  = array();
	dlmr_flatten( isset( $json['data'] ) ? $json['data'] : array(), 'data', $out );
	foreach ( isset( $json['checks'] ) ? $json['checks'] : array() as $check ) {
		$out[ 'check.' . $check['label'] ] = $check['pass'] ? 'pass' : 'FAIL';
	}
	// Results recorded before dlmr_log_dir_key() existed list other log files
	// by their real name: rename them by kind, as new results do.
	$named = array();
	foreach ( $out as $path => $value ) {
		if ( preg_match( '/^(.*\.log_dir_files\.)([^.]+\.log)$/', $path, $m ) ) {
			$path = $m[1] . dlmr_log_dir_key( $m[2] );
			$base = $path;
			for ( $n = 2; isset( $named[ $path ] ); $n++ ) {
				$path = "$base#$n";
			}
		}
		$named[ $path ] = $value;
	}
	return $named;
}

$rules   = isset( $GLOBALS['DLMR_ALLOWLIST']['state'] ) ? $GLOBALS['DLMR_ALLOWLIST']['state'] : array();
$ignore  = '/(\.seconds|\.duration_ms|_ms|\.taken_gmt|\.corpus_bytes|\.lines_scanned|\.files\..*bytes.*)$/';
$a_files = array();
$b_files = array();
foreach ( glob( DLMR_ROOT . '/results/A/*.json' ) as $f ) {
	if ( false === strpos( $f, '.entries.json' ) ) {
		$a_files[ basename( $f, '.json' ) ] = $f;
	}
}
foreach ( glob( DLMR_ROOT . '/results/B/*.json' ) as $f ) {
	// Skip parser entry dumps and this comparison's own earlier result.
	if ( false === strpos( $f, '.entries.json' ) && 'z-diff' !== basename( $f, '.json' ) ) {
		$b_files[ basename( $f, '.json' ) ] = $f;
	}
}

$allowed    = array();
$unexpected = array();
$b_failures = array();

foreach ( $b_files as $name => $file ) {
	foreach ( dlmr_result_map( $file ) as $path => $value ) {
		if ( 0 === strpos( $path, 'check.' ) && 'FAIL' === $value ) {
			$b_failures[] = "$name: " . substr( $path, 6 );
		}
	}
}

foreach ( array_intersect_key( $a_files, $b_files ) as $name => $a_file ) {
	$a = dlmr_result_map( $a_file );
	$b = dlmr_result_map( $b_files[ $name ] );
	foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $path ) {
		if ( preg_match( $ignore, $path ) ) {
			continue;
		}
		$av = isset( $a[ $path ] ) ? $a[ $path ] : '<absent>';
		$bv = isset( $b[ $path ] ) ? $b[ $path ] : '<absent>';
		if ( $av === $bv ) {
			continue;
		}
		$full = $name . ':' . $path;
		$hit  = null;
		foreach ( $rules as $rule ) {
			if ( isset( $rule['path_regex'] ) && ! preg_match( '~' . $rule['path_regex'] . '~', $full ) ) {
				continue;
			}
			if ( isset( $rule['a_regex'] ) && ! preg_match( '~' . $rule['a_regex'] . '~', $av ) ) {
				continue;
			}
			if ( isset( $rule['b_regex'] ) && ! preg_match( '~' . $rule['b_regex'] . '~', $bv ) ) {
				continue;
			}
			$hit = $rule['id'];
			break;
		}
		$row = array( 'path' => $full, 'a' => mb_substr( $av, 0, 160 ), 'b' => mb_substr( $bv, 0, 160 ) );
		if ( $hit ) {
			$allowed[ $hit ][] = $row;
		} else {
			$unexpected[] = $row;
		}
	}
}

dlmr_expect( 'No B-side check failures', empty( $b_failures ), $b_failures );
dlmr_expect( 'No unexpected A/B differences', empty( $unexpected ), count( $unexpected ) . ' unexpected' );

dlmr_set( 'compared', array_keys( array_intersect_key( $a_files, $b_files ) ) );
dlmr_set( 'only_in_a', array_keys( array_diff_key( $a_files, $b_files ) ) );
dlmr_set( 'only_in_b', array_keys( array_diff_key( $b_files, $a_files ) ) );
dlmr_set( 'b_failures', $b_failures );
dlmr_set( 'unexpected', $unexpected );
dlmr_set( 'allowed', array_map( 'count', $allowed ) );
dlmr_set( 'allowed_examples', array_map( function ( $rows ) {
	return array_slice( $rows, 0, 2 );
}, $allowed ) );

return dlmr_finish();
