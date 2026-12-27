<?php

/** The bank creates the charge, but the store does not get the answer. */
final class LostChargeTest extends StoreTestCase {

	private const WARNING = 'Confira no BTG se existem duas cobranças';

	public function test_new_try_after_a_timeout_reuses_the_charge(): void {
		$order = $this->orderWithLostCharge();

		$this->assertReuses( $order );
	}

	public function test_new_try_after_an_answer_without_txid_reuses_the_charge(): void {
		$order = $this->newOrder();
		$this->bank( array( 'mode' => array( 'create' => 'incomplete' ) ) );
		$this->assertArrayHasKey( 'error', $this->checkout( $order ) );
		$this->bank( array( 'mode' => array() ) );

		$this->assertReuses( $order );
	}

	public function test_new_try_after_the_process_died_reuses_the_charge(): void {
		$order = $this->newOrder();
		$this->bank( array( 'mode' => array( 'create' => 'slow' ), 'delay' => 3 ) );
		$dead = $this->start( 'create-charge', array( 'order' => $order ) );
		$this->waitFor( fn() => 1 === count( $this->chargesFor( $order ) ), 'The checkout did not reach the bank.' );
		$this->kill( $dead );
		$this->bank( array( 'mode' => array() ) );

		$this->assertReuses( $order );
	}

	public function test_pix_code_is_read_from_the_charge_when_the_list_does_not_have_it(): void {
		$order = $this->orderWithLostCharge();
		$this->bank( array( 'mode' => array( 'list' => 'short' ) ) );

		$this->assertReuses( $order );
	}

	/** The search is not possible, so the sale continues and the store owner gets a note. */
	public function test_failed_search_creates_a_new_charge_and_a_note(): void {
		$order = $this->orderWithLostCharge();
		$this->bank( array( 'mode' => array( 'list' => 'error500' ) ) );

		$this->assertArrayHasKey( 'txid', $this->checkout( $order ) );
		$this->assertCount( 2, $this->chargesFor( $order ) );
		$this->assertTrue( $this->hasWarning( $order ) );
	}

	public function test_charge_with_another_amount_is_not_reused(): void {
		$order = $this->orderWithLostCharge();
		$this->worker( 'set-total', array( 'order' => $order, 'total' => '25.00' ) );

		$this->assertArrayHasKey( 'txid', $this->checkout( $order ) );
		$this->assertCount( 2, $this->chargesFor( $order ) );
		$this->assertTrue( $this->hasWarning( $order ) );
	}

	public function test_expired_charge_is_not_reused(): void {
		$order = $this->orderWithLostCharge();
		$lost  = $this->chargesFor( $order )[0]['txId'];
		$this->worker( 'expire-attempt', array( 'order' => $order ) );

		$this->assertNotSame( $lost, $this->checkout( $order )['txid'] );
	}

	public function test_charge_of_another_order_is_not_reused(): void {
		$other = $this->orderWithLostCharge();
		$order = $this->orderWithLostCharge();

		$this->assertSame( $this->chargesFor( $order )[0]['txId'], $this->checkout( $order )['txid'] );
		$this->assertSame( $this->chargesFor( $other )[0]['txId'], $this->checkout( $other )['txid'] );
	}

	/** The bank refused the request, so there is no lost charge. */
	public function test_refused_charge_does_not_create_a_warning(): void {
		$order = $this->newOrder();
		$this->bank( array( 'mode' => array( 'create' => 'error400' ) ) );
		$this->assertArrayHasKey( 'error', $this->checkout( $order ) );
		$this->bank( array( 'mode' => array() ) );

		$this->assertArrayHasKey( 'txid', $this->checkout( $order ) );
		$this->assertCount( 1, $this->chargesFor( $order ) );
		$this->assertFalse( $this->hasWarning( $order ) );
	}

	private function checkout( int $order, array $env = array() ): array {
		return $this->worker( 'create-charge', array( 'order' => $order ), $env );
	}

	private function orderWithLostCharge(): int {
		$order = $this->newOrder();
		$this->bank( array( 'mode' => array( 'create' => 'timeout' ), 'delay' => 2 ) );
		$this->assertArrayHasKey( 'error', $this->checkout( $order, array( 'TEST_HTTP_TIMEOUT' => '1' ) ) );
		$this->assertCount( 1, $this->chargesFor( $order ) );
		$this->bank( array( 'mode' => array() ) );
		return $order;
	}

	private function assertReuses( int $order ): void {
		$result = $this->checkout( $order );
		$this->assertCount( 1, $this->chargesFor( $order ) );
		$this->assertSame( $this->chargesFor( $order )[0]['txId'], $result['txid'] );
		$this->assertNotEmpty( $result['emv'] );
		$this->assertFalse( $this->hasWarning( $order ) );

		// The reused charge works like any other one.
		$this->customerPays( $result['txid'] );
		$this->worker( 'poll', array( 'order' => $order ) );
		$this->assertTrue( $this->isPaid( $order ) );
	}

	private function hasWarning( int $order ): bool {
		return str_contains( implode( "\n", $this->worker( 'notes', array( 'order' => $order ) ) ), self::WARNING );
	}
}
