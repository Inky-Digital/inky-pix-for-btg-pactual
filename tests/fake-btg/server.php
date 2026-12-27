<?php
/**
 * Fake BTG API. It runs as a separate HTTP server, so timeouts are real.
 *
 * Modes for "create", "get" and "list": ok, slow, timeout, error400, error500, error429.
 * Only for "create": incomplete (no txId). Only for "list": short (no Pix code).
 */

const STATE = '/state/btg.json';

function state( ?callable $change = null ) {
	$file = fopen( STATE, 'c+' );
	flock( $file, LOCK_EX );
	$data = json_decode( stream_get_contents( $file ), true ) ?: array(
		'mode'    => array(),
		'delay'   => 3,
		'charges' => array(),
		'tokens'  => 0,
	);
	if ( $change ) {
		$data = $change( $data );
		ftruncate( $file, 0 );
		rewind( $file );
		fwrite( $file, json_encode( $data ) );
	}
	fclose( $file );
	return $data;
}

function reply( $status, $body ) {
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	echo json_encode( $body );
	exit;
}

ignore_user_abort( true );
$path   = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$method = $_SERVER['REQUEST_METHOD'];
$input  = json_decode( file_get_contents( 'php://input' ), true ) ?: array();

if ( '/__control' === $path ) {
	reply( 200, state( fn( $data ) => array_replace( $data, $input ) ) );
}
if ( '/__state' === $path ) {
	reply( 200, state() );
}

if ( '/oauth2/token' === $path ) {
	$data = state( function ( $data ) {
		++$data['tokens'];
		return $data;
	} );
	usleep( 500000 );
	reply( 200, array( 'access_token' => 'access-' . $data['tokens'], 'refresh_token' => 'refresh-' . $data['tokens'], 'expires_in' => 86400 ) );
}

if ( 'POST' === $method && str_ends_with( $path, '/pix-cash-in/locations' ) ) {
	reply( 201, array( 'id' => 'loc' . bin2hex( random_bytes( 6 ) ), 'locationId' => 'loc1', 'emv' => '000201-fake-pix-code' ) );
}

if ( ! preg_match( '#/instant-collections(?:/([^/]+))?$#', $path, $match ) ) {
	reply( 404, array( 'message' => 'not found' ) );
}

$action = 'POST' === $method ? 'create' : ( isset( $match[1] ) ? 'get' : 'list' );
$data   = state();
$mode   = $data['mode'][ $action ] ?? 'ok';

if ( 'error400' === $mode ) {
	reply( 400, array( 'message' => 'invalid request' ) );
}
if ( 'error500' === $mode ) {
	reply( 500, array( 'message' => 'internal error' ) );
}
if ( 'error429' === $mode ) {
	header( 'Retry-After: 1' );
	reply( 429, array( 'message' => 'too many requests' ) );
}

if ( 'create' === $action ) {
	// The bank creates the charge first. The answer can still be lost.
	$charge = array(
		'txId'   => 'tx' . bin2hex( random_bytes( 12 ) ),
		'status' => 'ACTIVE',
		'emv'    => '000201-fake-pix-code',
		'amount' => $input['amount'] ?? null,
		'tags'   => $input['tags'] ?? null,
		'order'  => $input['tags']['order'] ?? null, // Used by the tests only.
	);
	state( function ( $data ) use ( $charge ) {
		$data['charges'][] = $charge;
		return $data;
	} );
	if ( in_array( $mode, array( 'slow', 'timeout' ), true ) ) {
		sleep( (int) $data['delay'] );
	}
	if ( 'incomplete' === $mode ) {
		reply( 201, array( 'status' => 'ACTIVE' ) );
	}
	reply( 201, $charge );
}

if ( 'list' === $action ) {
	$items = array();
	foreach ( $data['charges'] as $charge ) {
		unset( $charge['order'] );
		if ( 'short' === $mode ) {
			unset( $charge['emv'] );
		}
		$items[] = $charge;
	}
	reply( 200, array( 'items' => $items ) );
}

foreach ( $data['charges'] as $charge ) {
	if ( isset( $match[1] ) && $charge['txId'] === $match[1] ) {
		if ( in_array( $mode, array( 'slow', 'timeout' ), true ) ) {
			sleep( (int) $data['delay'] );
		}
		reply( 200, $charge );
	}
}
reply( 404, array( 'message' => 'charge not found' ) );
