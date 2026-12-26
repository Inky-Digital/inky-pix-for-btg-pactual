<?php
/**
 * Runs one step in its own PHP process and prints the result as JSON.
 * Usage: php worker.php <command> [json arguments]
 */

$_SERVER['HTTP_HOST']   = 'store.test';
$_SERVER['REQUEST_URI'] = '/';
require '/var/www/html/wp-load.php';

$command = $argv[1];
$input   = json_decode( $argv[2] ?? '{}', true );
$charges = Inky_BTG_Plugin::instance()->get_module( 'charges' );

function inky_test_result( $value ) {
	return is_wp_error( $value ) ? array( 'error' => $value->get_error_code(), 'message' => $value->get_error_message() ) : $value;
}

switch ( $command ) {
	case 'configure':
		Inky_BTG_Settings::set( 'environment', 'production' );
		Inky_BTG_Settings::save_credentials( 'production', array( 'client_id' => 'test', 'client_secret' => 'test', 'pix_key' => 'test@example.com' ) );
		Inky_BTG_Settings::save_webhook_secret( 'production', 'test-webhook-secret' );
		Inky_BTG_Token_Store::save( 'production', array( 'access_token' => 'access-0', 'refresh_token' => 'refresh-0', 'expires_in' => 86400, 'company_id' => '30306294000145' ) );
		$result = array(
			'environment' => Inky_BTG_Settings::get_environment(),
			'pix_key'     => Inky_BTG_Settings::has_pix_key( 'production' ),
			'secret'      => '' !== Inky_BTG_Settings::get_webhook_secret( 'production' ),
		);
		break;

	case 'new-order':
		$order = wc_create_order();
		$fee   = new WC_Order_Item_Fee();
		$fee->set_name( 'Item' );
		$fee->set_total( '10.00' );
		$order->add_item( $fee );
		$order->set_payment_method( 'inky_btg_pix' );
		$order->calculate_totals( false );
		$order->update_status( 'on-hold' );
		$result = array( 'id' => $order->get_id() );
		break;

	case 'create-charge':
		$result = inky_test_result( $charges->create_for_order( wc_get_order( $input['order'] ) ) );
		break;

	case 'order':
		$order  = wc_get_order( $input['order'] );
		$result = array(
			'paid'   => $order->is_paid(),
			'status' => $order->get_status(),
			'txid'   => $order->get_meta( '_inky_btg_txid' ),
		);
		break;

	case 'poll':
		do_action( Inky_BTG_Scheduler::HOOK_POLL_ORDER, array( 'order_id' => $input['order'], 'attempt' => 0 ) );
		$result = true;
		break;

	case 'webhook':
		$request = new WP_REST_Request( 'POST', '/' . INKY_BTG_REST_NAMESPACE . '/' . ltrim( Inky_BTG_Webhook::ROUTE, '/' ) );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'authorization', 'Bearer test-webhook-secret' );
		$request->set_header( 'x-correlation-id', $input['delivery'] );
		$request->set_body( wp_json_encode( array( 'event' => 'instant-collection.paid', 'data' => array( 'txId' => $input['txid'], 'status' => 'PAID' ) ) ) );
		$response = rest_do_request( $request );
		$result   = array( 'status' => $response->get_status(), 'data' => $response->get_data() );
		break;

	case 'run-webhook-queue':
		$ids = as_get_scheduled_actions( array( 'hook' => Inky_BTG_Webhook::ASYNC_HOOK, 'status' => 'pending', 'per_page' => 100 ), 'ids' );
		foreach ( $ids as $id ) {
			ActionScheduler::runner()->process_action( $id );
		}
		$result = array( 'processed' => count( $ids ) );
		break;

	case 'expire-token':
		$tokens                             = get_option( INKY_BTG_OPTION_TOKENS );
		$tokens['production']['expires_at']  = time() - 10;
		$tokens['production']['obtained_at'] = time() - DAY_IN_SECONDS;
		update_option( INKY_BTG_OPTION_TOKENS, $tokens, false );
		$result = true;
		break;

	case 'reset':
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'inky\\_btg\\_%lock%' OR option_name LIKE 'inky\\_btg\\_create\\_%'" );
		foreach ( array( Inky_BTG_Scheduler::HOOK_POLL_ORDER, Inky_BTG_Webhook::ASYNC_HOOK ) as $hook ) {
			as_unschedule_all_actions( $hook );
		}
		$result = true;
		break;

	default:
		fwrite( STDERR, "Unknown command: $command\n" );
		exit( 1 );
}

echo "\n@@" . wp_json_encode( $result ) . "\n";
