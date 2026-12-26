<?php

/** The bank sends the same event again after the first delivery failed. */
final class WebhookRecoveryTest extends StoreTestCase {

	public function test_new_delivery_works_after_the_first_one_died(): void {
		[ $order, $txid ] = $this->newOrderWithCharge();
		$event            = array( 'txid' => $txid, 'delivery' => "died-$txid" );
		$this->worker( 'webhook', $event );
		$first = $this->start( 'run-webhook-queue', array(), array( 'TEST_PAUSE_AT' => 'payment_complete' ) );
		$this->waitForPause( $first );
		$this->kill( $first );
		$this->assertFalse( $this->isPaid( $order ) );

		$this->worker( 'webhook', $event );
		$this->worker( 'run-webhook-queue' );

		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	/** The webhook arrives before the store saves the charge on the order. */
	public function test_new_delivery_works_when_the_first_one_came_too_early(): void {
		$order = $this->newOrder();
		$this->bank( array( 'mode' => array( 'create' => 'slow' ), 'delay' => 5 ) );
		$checkout = $this->start( 'create-charge', array( 'order' => $order ) );
		$this->waitFor( fn() => 1 === count( $this->chargesFor( $order ) ), 'The checkout did not reach the bank.' );
		$txid  = $this->chargesFor( $order )[0]['txId'];
		$event = array( 'txid' => $txid, 'delivery' => "early-$txid" );
		$this->worker( 'webhook', $event );
		$this->worker( 'run-webhook-queue' );
		$this->finish( $checkout );
		$this->assertFalse( $this->isPaid( $order ) );

		$this->worker( 'webhook', $event );
		$this->worker( 'run-webhook-queue' );

		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	public function test_event_that_worked_is_not_processed_again(): void {
		[ , $txid ] = $this->newOrderWithCharge();
		$event      = array( 'txid' => $txid, 'delivery' => "done-$txid" );
		$this->worker( 'webhook', $event );
		$this->worker( 'run-webhook-queue' );

		$again = $this->worker( 'webhook', $event );

		$this->assertTrue( $again['data']['duplicate'] );
		$this->assertSame( 0, $this->worker( 'run-webhook-queue' )['processed'] );
	}
}
