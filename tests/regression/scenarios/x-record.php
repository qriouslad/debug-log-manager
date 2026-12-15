<?php
/**
 * X: store a fingerprint collected outside PHP (a browser probe or curl) so
 * z-diff compares it like any other result.
 *
 * DLMR_LABEL:   result name, e.g. r01-main-page.
 * DLMR_PAYLOAD: base64 of a JSON object { "checks": [{label, pass}], "data": {...} }.
 */

$payload = json_decode( base64_decode( DLMR_PAYLOAD ), true );

if ( dlmr_expect( 'Payload is valid JSON', is_array( $payload ) ) ) {
	foreach ( isset( $payload['checks'] ) ? $payload['checks'] : array() as $check ) {
		dlmr_expect( $check['label'], ! empty( $check['pass'] ), isset( $check['detail'] ) ? $check['detail'] : null );
	}
	foreach ( isset( $payload['data'] ) ? $payload['data'] : array() as $key => $value ) {
		dlmr_set( $key, $value );
	}
}

global $dlmr;
// Store under the label itself, without the x-record prefix.
$dlmr_label = preg_replace( '/[^a-z0-9-]+/', '-', strtolower( DLMR_LABEL ) );
$result     = dlmr_finish( '__record' );
rename(
	DLMR_ROOT . '/results/' . DLMR_RUN . '/x-record-__record.json',
	DLMR_ROOT . '/results/' . DLMR_RUN . '/' . $dlmr_label . '.json'
);
$result['scenario'] = $dlmr_label;

return $result;
