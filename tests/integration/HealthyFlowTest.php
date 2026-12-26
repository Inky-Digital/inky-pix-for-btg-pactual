<?php

/** Control group: these must pass, so a failure elsewhere means a real problem. */
final class HealthyFlowTest extends StoreTestCase {

	public function test_webhook_confirms_the_order_once(): void {
		[ $order, $txid ] = $this->newOrderWithCharge();

		$response = $this->worker( 'webhook', array( 'txid' => $txid, 'delivery' => "ok-$txid" ) );
		$this->worker( 'run-webhook-queue' );

		$this->assertSame( 200, $response['status'] );
		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	public function test_repeated_webhook_does_not_confirm_twice(): void {
		[ $order, $txid ] = $this->newOrderWithCharge();

		foreach ( array( "a-$txid", "a-$txid", "b-$txid" ) as $delivery ) {
			$this->worker( 'webhook', array( 'txid' => $txid, 'delivery' => $delivery ) );
			$this->worker( 'run-webhook-queue' );
		}

		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	public function test_scheduled_check_confirms_the_order_when_the_webhook_is_lost(): void {
		[ $order, $txid ] = $this->newOrderWithCharge();
		$this->customerPays( $txid );

		$this->worker( 'poll', array( 'order' => $order ) );

		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	public function test_second_checkout_reuses_the_saved_charge(): void {
		[ $order, $txid ] = $this->newOrderWithCharge();

		$again = $this->worker( 'create-charge', array( 'order' => $order ) );

		$this->assertSame( $txid, $again['txid'] );
		$this->assertCount( 1, $this->chargesFor( $order ) );
	}

	/** @dataProvider apiErrors */
	public function test_order_is_paid_after_the_api_recovers( string $mode ): void {
		[ $order, $txid ] = $this->newOrderWithCharge();
		$this->customerPays( $txid );

		$this->bank( array( 'mode' => array( 'get' => $mode ), 'delay' => 2 ) );
		$this->worker( 'poll', array( 'order' => $order ), array( 'TEST_HTTP_TIMEOUT' => '1' ) );
		$this->assertFalse( $this->isPaid( $order ) );

		$this->bank( array( 'mode' => array() ) );
		$this->worker( 'poll', array( 'order' => $order ) );
		$this->assertTrue( $this->isPaid( $order ) );
	}

	public static function apiErrors(): array {
		return array( 'timeout' => array( 'timeout' ), 'HTTP 429' => array( 'error429' ), 'HTTP 500' => array( 'error500' ) );
	}

	public function test_concurrent_token_renewal_calls_the_bank_once(): void {
		[ $first ]  = $this->newOrderWithCharge();
		[ $second ] = $this->newOrderWithCharge();
		$this->worker( 'expire-token' );

		$a = $this->start( 'poll', array( 'order' => $first ) );
		$b = $this->start( 'poll', array( 'order' => $second ) );
		$this->finish( $a );
		$this->finish( $b );

		$this->assertSame( 1, $this->bank()['tokens'] );
	}
}
