<?php

/** The customer paid, but the store finds out after the charge expired. */
final class LatePaymentTest extends StoreTestCase {

	private const DAY = 86400;

	public function test_paid_order_is_confirmed_after_a_long_outage(): void {
		[ $order, $txid ] = $this->newOrderWithCharge();
		$this->customerPays( $txid );
		$this->expire( $order, 3700 );
		$this->bank( array( 'mode' => array( 'get' => 'error500' ) ) );
		$this->worker( 'poll', array( 'order' => $order ) );
		$this->assertFalse( $this->isPaid( $order ) );
		$this->assertNotNull( $this->nextCheck( $order ), 'The store stopped checking.' );

		$this->bank( array( 'mode' => array() ) );
		$this->worker( 'poll', array( 'order' => $order ) );

		$this->assertTrue( $this->isPaid( $order ) );
		$this->assertSame( 1, $this->confirmations( $order ) );
	}

	public function test_sweep_finds_an_order_without_a_scheduled_check(): void {
		[ $order ] = $this->newOrderWithCharge();
		$this->expire( $order, 6 * self::DAY );

		$this->worker( 'sweep' );

		$this->assertNotNull( $this->nextCheck( $order ) );
	}

	public function test_old_unpaid_orders_do_not_hide_a_lost_check(): void {
		[ $order ] = $this->newOrderWithCharge();
		$this->expire( $order, 3700 );
		$this->worker( 'old-unpaid-orders', array( 'count' => 60 ) );

		$this->worker( 'sweep' );
		$this->worker( 'sweep' );

		$this->assertNotNull( $this->nextCheck( $order ) );
	}

	/** @dataProvider intervals */
	public function test_checks_are_less_frequent_after_the_due_date( int $expired, int $interval ): void {
		[ $order ] = $this->newOrderWithCharge();
		$this->expire( $order, $expired );

		$this->worker( 'poll', array( 'order' => $order ) );

		$this->assertEqualsWithDelta( $interval, $this->nextCheck( $order ), 30 );
	}

	public static function intervals(): array {
		return array( 'first day' => array( 7200, 3600 ), 'after one day' => array( 2 * self::DAY, 6 * 3600 ) );
	}

	/** For example, the site was offline for more than a week. */
	public function test_late_check_asks_the_bank_one_last_time(): void {
		[ $order, $txid ] = $this->newOrderWithCharge();
		$this->customerPays( $txid );
		$this->expire( $order, 8 * self::DAY );

		$this->worker( 'poll', array( 'order' => $order ) );

		$this->assertTrue( $this->isPaid( $order ) );
	}

	public function test_checks_stop_after_seven_days(): void {
		[ $order ] = $this->newOrderWithCharge();
		$this->expire( $order, 7 * self::DAY + 60 );

		$this->worker( 'poll', array( 'order' => $order ) );
		$this->worker( 'sweep' );

		$this->assertFalse( $this->isPaid( $order ) );
		$this->assertNull( $this->nextCheck( $order ) );
	}

	private function expire( int $order, int $seconds ): void {
		$this->worker( 'expire-charge', array( 'order' => $order, 'seconds' => $seconds ) );
	}

	private function nextCheck( int $order ): ?int {
		return $this->worker( 'next-check', array( 'order' => $order ) );
	}
}
