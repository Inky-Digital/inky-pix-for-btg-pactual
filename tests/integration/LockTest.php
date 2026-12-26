<?php

/** Two processes that work on the same order at the same time. */
final class LockTest extends StoreTestCase {

	public function test_two_checkouts_create_only_one_charge(): void {
		$order = $this->newOrder();
		$this->bank( array( 'mode' => array( 'create' => 'slow' ), 'delay' => 3 ) );

		$a = $this->startCheckoutPausedAtLock( $order );
		usleep( 1100000 ); // The old lock failed when the two attempts were in different seconds.
		$b = $this->startCheckoutPausedAtLock( $order );

		$this->resume( $a );
		$this->waitFor( fn() => 1 === count( $this->chargesFor( $order ) ), 'The first checkout did not reach the bank.' );
		$this->resume( $b );
		$this->finish( $a );
		$second = $this->finish( $b );

		$this->assertCount( 1, $this->chargesFor( $order ) );
		$this->assertSame( 'inky_btg_charge_busy', $second['error'] );
	}

	/** The second checkout read the order before the first one saved the charge. */
	public function test_checkout_with_old_order_data_reuses_the_charge(): void {
		$order = $this->newOrder();
		$b     = $this->startCheckoutPausedAtLock( $order );
		$first = $this->worker( 'create-charge', array( 'order' => $order ) );

		$this->resume( $b );
		$second = $this->finish( $b );

		$this->assertCount( 1, $this->chargesFor( $order ) );
		$this->assertSame( $first['txid'], $second['txid'] );
	}

	public function test_dead_checkout_does_not_block_the_next_one(): void {
		$order = $this->newOrder();
		$dead  = $this->start( 'create-charge', array( 'order' => $order ), array( 'TEST_PAUSE_AT' => 'create_request' ) );
		$this->waitForPause( $dead );
		$this->kill( $dead );

		$next = $this->worker( 'create-charge', array( 'order' => $order ) );

		$this->assertArrayHasKey( 'txid', $next, json_encode( $next ) );
		$this->assertCount( 1, $this->chargesFor( $order ) );
	}

	public function test_webhook_and_scheduled_check_confirm_the_order_once(): void {
		$order = $this->paidOrderWithWebhookInQueue();
		$poll  = $this->start( 'poll', array( 'order' => $order ), array( 'TEST_PAUSE_AT' => 'lock:paid' ) );
		$this->waitForPause( $poll );
		usleep( 1100000 );
		$webhook = $this->start( 'run-webhook-queue', array(), array( 'TEST_PAUSE_AT' => 'payment_complete' ) );
		$this->waitForPause( $webhook );

		$this->resume( $poll );
		usleep( 1000000 ); // The scheduled check must be waiting, or already gone, at this point.
		$this->resume( $webhook );
		$this->finish( $poll );
		$this->finish( $webhook );

		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	/** The webhook is waiting for the lock when the owner of the lock dies. */
	public function test_waiting_webhook_confirms_the_order_when_the_other_process_dies(): void {
		$order = $this->paidOrderWithWebhookInQueue();
		$poll  = $this->start( 'poll', array( 'order' => $order ), array( 'TEST_PAUSE_AT' => 'payment_complete' ) );
		$this->waitForPause( $poll );
		$webhook = $this->start( 'run-webhook-queue', array(), array( 'TEST_PAUSE_AT' => 'lock:paid' ) );
		$this->waitForPause( $webhook );

		$this->resume( $webhook );
		usleep( 1000000 );
		$this->kill( $poll );
		$this->finish( $webhook );

		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	private function startCheckoutPausedAtLock( int $order ): int {
		$id = $this->start( 'create-charge', array( 'order' => $order ), array( 'TEST_PAUSE_AT' => 'lock:create' ) );
		$this->waitForPause( $id );
		return $id;
	}

	private function paidOrderWithWebhookInQueue(): int {
		[ $order, $txid ] = $this->newOrderWithCharge();
		$this->customerPays( $txid );
		$this->worker( 'webhook', array( 'txid' => $txid, 'delivery' => "race-$txid" ) );
		return $order;
	}
}
