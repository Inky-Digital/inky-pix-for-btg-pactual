<?php
/**
 * Test-only code. It sends BTG requests to the fake server and lets a test
 * stop or kill a real process at an exact point. It does not change the plugin.
 */

add_filter( 'pre_http_request', function ( $result, $args, $url ) {
	$fake = preg_replace( '#^https://[a-z0-9.]*btgpactual\.com#', 'http://btg:8080', $url );
	if ( $fake === $url ) {
		return str_starts_with( $url, 'http://btg:8080' ) ? $result : new WP_Error( 'blocked', 'External requests are blocked in tests.' );
	}
	$args['timeout'] = (float) ( getenv( 'TEST_HTTP_TIMEOUT' ) ?: 10 );
	return wp_remote_request( $fake, $args );
}, 10, 3 );
add_filter( 'pre_wp_mail', '__return_true' );

/** Stops at a named point until the test creates the "go" file. */
function inky_test_point( $name ) {
	if ( getenv( 'TEST_DIE_AT' ) === $name ) {
		posix_kill( getmypid(), 9 ); // SIGKILL. The constant needs the pcntl extension.
	}
	if ( getenv( 'TEST_PAUSE_AT' ) !== $name ) {
		return;
	}
	putenv( 'TEST_PAUSE_AT' );
	$base = '/state/' . getenv( 'TEST_WORKER' );
	touch( "$base.paused" );
	for ( $i = 0; $i < 600 && ! file_exists( "$base.go" ); $i++ ) {
		usleep( 50000 );
		clearstatcache();
	}
}

add_action( 'woocommerce_pre_payment_complete', fn() => inky_test_point( 'payment_complete' ) );
add_action( 'woocommerce_payment_complete', function ( $order_id ) {
	file_put_contents( '/state/confirmations.log', $order_id . "\n", FILE_APPEND | LOCK_EX );
} );
