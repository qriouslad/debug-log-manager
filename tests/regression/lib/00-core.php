<?php
/**
 * Regression harness: shared helpers.
 *
 * run-snippet.py concatenates lib/*.php and one scenario into a snippet for the
 * MCP Toolkit "conductor" ability, which evaluates it inside a live WordPress
 * request. Everything here must work with both DLM 2.5.4 and 2.6.x installed.
 *
 * run-snippet.py defines DLMR_RUN (A or B) and DLMR_SCENARIO before this file.
 */

if ( ! defined( 'DLMR_ROOT' ) ) {
	define( 'DLMR_ROOT', '/tmp/dlm-regression' );
}

if ( ! defined( 'DLMR_MANAGED_CONSTANTS' ) ) {
	define( 'DLMR_MANAGED_CONSTANTS', array( 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'SCRIPT_DEBUG', 'DISALLOW_FILE_EDIT' ) );
}

global $dlmr;
$dlmr = array(
	'checks' => array(),
	'data'   => array(),
);

/**
 * Record a pass/fail check.
 */
function dlmr_expect( $label, $cond, $detail = null ) {
	global $dlmr;
	$row = array(
		'label' => $label,
		'pass'  => (bool) $cond,
	);
	if ( ! $cond && null !== $detail ) {
		$row['detail'] = is_scalar( $detail ) ? (string) $detail : wp_json_encode( $detail );
	}
	$dlmr['checks'][] = $row;
	return (bool) $cond;
}

/**
 * Store a value in the scenario fingerprint (compared between run A and run B).
 */
function dlmr_set( $key, $value ) {
	global $dlmr;
	$dlmr['data'][ $key ] = $value;
}

function dlmr_mkdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0700, true );
	}
	return $dir;
}

/**
 * Write the scenario result to the server-side results folder and return it.
 */
function dlmr_finish( $step = '' ) {
	global $dlmr;
	$name   = DLMR_SCENARIO . ( '' !== $step ? '-' . $step : '' );
	$failed = array_values( array_filter( $dlmr['checks'], function ( $c ) {
		return ! $c['pass'];
	} ) );
	$result = array(
		'scenario' => $name,
		'run'      => DLMR_RUN,
		'version'  => dlmr_plugin_version(),
		'passed'   => count( $dlmr['checks'] ) - count( $failed ),
		'failed'   => count( $failed ),
		'checks'   => $dlmr['checks'],
		'data'     => $dlmr['data'],
	);
	$dir = dlmr_mkdir( DLMR_ROOT . '/results/' . DLMR_RUN );
	file_put_contents( $dir . '/' . $name . '.json', wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	chmod( $dir . '/' . $name . '.json', 0600 );
	return $result;
}

function dlmr_plugin_version() {
	return defined( 'DLM__VERSION' ) ? DLM__VERSION : null;
}

function dlmr_is_v26() {
	return class_exists( '\DLM\Classes\Debug_Log' ) && method_exists( '\DLM\Classes\Debug_Log', 'get_processed_entries_array' );
}

function dlmr_log_dir() {
	$uploads = wp_upload_dir( null, false );
	return $uploads['basedir'] . '/debug-log-manager';
}

function dlmr_config_path() {
	return ABSPATH . 'wp-config.php';
}

function dlmr_flush_option_cache( $names = array() ) {
	foreach ( $names as $name ) {
		wp_cache_delete( $name, 'options' );
	}
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	if ( wp_using_ext_object_cache() ) {
		wp_cache_flush();
	}
}

/**
 * Read an option straight from the database, bypassing every cache.
 */
function dlmr_db_option( $name ) {
	global $wpdb;
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	return null === $raw ? null : maybe_unserialize( $raw );
}

/**
 * Classify a log file name so A and B fingerprints can be compared.
 */
function dlmr_log_name_kind( $path ) {
	$base = basename( (string) $path );
	if ( preg_match( '/_[0-9a-f]{32}_debug\.log$/', $base ) ) {
		return 'random32';
	}
	if ( preg_match( '/_\d{14,}_debug\.log$/', $base ) ) {
		return 'legacy-digits';
	}
	return 'other:' . $base;
}

/**
 * Managed define() lines in wp-config.php, with the log path normalised.
 */
function dlmr_managed_constants( $src = null ) {
	if ( null === $src ) {
		$src = file_get_contents( dlmr_config_path() );
	}
	$out = array();
	if ( preg_match_all( '/^\s*define\(\s*[\'"](' . implode( '|', DLMR_MANAGED_CONSTANTS ) . ')[\'"]\s*,\s*(.+?)\s*\)\s*;/m', $src, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$value = $row[2];
			if ( 'WP_DEBUG_LOG' === $row[1] && preg_match( '/^[\'"](.*)[\'"]$/', $value, $q ) ) {
				$value = 'path:' . dlmr_log_name_kind( $q[1] ) . ( 0 === strpos( $q[1], dlmr_log_dir() . '/' ) ? '@logdir' : '@elsewhere' );
			}
			$out[ $row[1] ] = isset( $out[ $row[1] ] ) ? $out[ $row[1] ] . ' | DUPLICATE ' . $value : $value;
		}
	}
	ksort( $out );
	return $out;
}

/**
 * md5 of wp-config.php without the managed define() lines and blank lines, to
 * prove nothing else in the file changes.
 */
function dlmr_config_rest_md5( $src = null ) {
	if ( null === $src ) {
		$src = file_get_contents( dlmr_config_path() );
	}
	$src = preg_replace( '/^\s*define\(\s*[\'"](' . implode( '|', DLMR_MANAGED_CONSTANTS ) . ')[\'"].*$/m', '', $src );
	$src = preg_replace( "/^[ \t]*\r?\n/m", '', $src );
	return md5( $src );
}

/**
 * Point DLM at another log file for the duration of $fn.
 */
function dlmr_with_log_file( $path, $fn ) {
	$filter = function () use ( $path ) {
		return $path;
	};
	add_filter( 'pre_option_debug_log_manager_file_path', $filter, 9999 );
	try {
		return $fn();
	} finally {
		remove_filter( 'pre_option_debug_log_manager_file_path', $filter, 9999 );
	}
}

/**
 * Parse a log file with the installed DLM version. Returns the decoded entries.
 */
function dlmr_parse_entries( $path ) {
	return dlmr_with_log_file( $path, function () {
		$dl   = new \DLM\Classes\Debug_Log();
		$json = $dl->get_processed_entries();
		$out  = json_decode( (string) $json, true );
		return is_array( $out ) ? $out : array();
	} );
}

/**
 * Plain-text form of an entry's details HTML, for comparing versions.
 */
function dlmr_entry_text( $details ) {
	$text = str_replace( array( '<br />', '<br>', '<hr />', '<hr>' ), "\n", (string) $details );
	$text = html_entity_decode( wp_strip_all_tags( $text, false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = preg_replace( '/[ \t]+/', ' ', $text );
	$text = preg_replace( '/\s*\n\s*/', "\n", trim( $text ) );
	return $text;
}

/**
 * href values in an entry's details HTML.
 */
function dlmr_entry_links( $details ) {
	$links = array();
	if ( preg_match_all( '/<a\s[^>]*href="([^"]*)"[^>]*>/i', (string) $details, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$links[] = array(
				'href' => html_entity_decode( $row[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'rel'  => preg_match( '/rel="([^"]*)"/i', $row[0], $r ) ? $r[1] : '',
			);
		}
	}
	return $links;
}

/**
 * Users to act as, by role, without creating accounts.
 */
function dlmr_user_by_role( $role ) {
	$users = get_users( array( 'role' => $role, 'number' => 1, 'fields' => 'ID' ) );
	return $users ? (int) $users[0] : 0;
}
