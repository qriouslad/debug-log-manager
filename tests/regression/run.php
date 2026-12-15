<?php
/**
 * Regression harness entry point, run from an MCP Toolkit conductor snippet:
 *
 *   define( 'DLMR_RUN', 'A' );              // A = 2.5.4, B = 2.6.x
 *   define( 'DLMR_SCENARIO', 'r03-parser' ); // file name in scenarios/, no .php
 *   define( 'DLMR_STEP', 'parse' );          // optional, scenario specific
 *   return require '/tmp/dlm-regression/harness/run.php';
 *
 * bundle.py builds the zip that is unpacked into /tmp/dlm-regression/harness/.
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! defined( 'DLMR_RUN' ) || ! defined( 'DLMR_SCENARIO' ) || ! preg_match( '/^[a-z0-9-]+$/', DLMR_SCENARIO ) ) {
	return array( 'error' => 'Define DLMR_RUN and DLMR_SCENARIO first.' );
}

foreach ( glob( __DIR__ . '/lib/*.php' ) as $dlmr_lib ) {
	require_once $dlmr_lib;
}

$GLOBALS['DLMR_ALLOWLIST'] = json_decode( (string) file_get_contents( __DIR__ . '/intended-differences.json' ), true );
$GLOBALS['DLMR_FIXTURES']  = array();
foreach ( glob( __DIR__ . '/fixtures/*.log' ) as $dlmr_fixture ) {
	$GLOBALS['DLMR_FIXTURES'][ basename( $dlmr_fixture ) ] = base64_encode( file_get_contents( $dlmr_fixture ) );
}

return require __DIR__ . '/scenarios/' . DLMR_SCENARIO . '.php';
