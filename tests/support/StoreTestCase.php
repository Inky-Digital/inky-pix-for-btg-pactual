<?php

use PHPUnit\Framework\TestCase;

/** Drives the store from the outside. Each worker is a separate PHP process. */
abstract class StoreTestCase extends TestCase {

	private const WORKER = __DIR__ . '/worker.php';

	/** @var array<int, array{process: resource, pipes: array, name: string}> */
	private array $running = array();

	protected function setUp(): void {
		array_map( 'unlink', glob( '/state/*' ) );
		$this->worker( 'reset' );
		$this->worker( 'configure' );
	}

	protected function tearDown(): void {
		foreach ( $this->running as $item ) {
			proc_terminate( $item['process'], 9 );
			proc_close( $item['process'] );
		}
		$this->running = array();
	}

	/** Runs a step and waits for it. */
	protected function worker( string $command, array $input = array(), array $env = array() ) {
		return $this->finish( $this->start( $command, $input, $env ) );
	}

	/** Starts a step and returns without waiting. */
	protected function start( string $command, array $input = array(), array $env = array() ): int {
		static $count = 0;
		$name    = 'w' . ++$count;
		$process = proc_open(
			array( PHP_BINARY, self::WORKER, $command, json_encode( (object) $input ) ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes,
			null,
			array_merge( getenv(), $env, array( 'TEST_WORKER' => $name ) )
		);
		$this->running[ $count ] = compact( 'process', 'pipes', 'name' );
		return $count;
	}

	/** Waits for a step. Returns null when the process was killed. */
	protected function finish( int $id ) {
		$item   = $this->running[ $id ];
		$output = stream_get_contents( $item['pipes'][1] );
		$errors = stream_get_contents( $item['pipes'][2] );
		unset( $this->running[ $id ] );
		$code = proc_close( $item['process'] );
		if ( ! preg_match( '/\n@@(.*)\n$/', $output, $match ) ) {
			if ( file_exists( '/state/expect-kill' ) ) {
				return null;
			}
			$this->fail( "Worker failed ($code): $output $errors" );
		}
		return json_decode( $match[1], true );
	}

	/** Kills a running step, like a server crash or an out-of-memory error. */
	protected function kill( int $id ): void {
		$item = $this->running[ $id ];
		unset( $this->running[ $id ] );
		proc_terminate( $item['process'], 9 );
		proc_close( $item['process'] );
	}

	/** Waits until a step stops at its TEST_PAUSE_AT point. */
	protected function waitForPause( int $id ): void {
		$file = '/state/' . $this->running[ $id ]['name'] . '.paused';
		$this->waitFor( fn() => file_exists( $file ), 'The process did not reach the pause point.' );
	}

	protected function resume( int $id ): void {
		touch( '/state/' . $this->running[ $id ]['name'] . '.go' );
	}

	protected function waitFor( callable $check, string $message ): void {
		for ( $i = 0; $i < 300; $i++ ) {
			clearstatcache();
			if ( $check() ) {
				return;
			}
			usleep( 50000 );
		}
		$this->fail( $message );
	}

	protected function bank( ?array $change = null ): array {
		$options = array();
		if ( null !== $change ) {
			$options = array( 'http' => array( 'method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode( $change ) ) );
		}
		$path = null === $change ? '__state' : '__control';
		return json_decode( file_get_contents( "http://btg:8080/$path", false, stream_context_create( $options ) ), true );
	}

	/** @return array<int, array> Charges that exist at the bank for an order. */
	protected function chargesFor( int $order ): array {
		return array_values( array_filter( $this->bank()['charges'], fn( $charge ) => (string) $order === (string) $charge['order'] ) );
	}

	protected function customerPays( string $txid ): void {
		$charges = $this->bank()['charges'];
		foreach ( $charges as &$charge ) {
			if ( $charge['txId'] === $txid ) {
				$charge['status'] = 'PAID';
			}
		}
		$this->bank( array( 'charges' => $charges ) );
	}

	protected function newOrder(): int {
		return $this->worker( 'new-order' )['id'];
	}

	/** @return array{0: int, 1: string} Order ID and txid. */
	protected function newOrderWithCharge(): array {
		$order  = $this->newOrder();
		$charge = $this->worker( 'create-charge', array( 'order' => $order ) );
		$this->assertArrayHasKey( 'txid', $charge, json_encode( $charge ) );
		return array( $order, $charge['txid'] );
	}

	protected function isPaid( int $order ): bool {
		return $this->worker( 'order', array( 'order' => $order ) )['paid'];
	}

	/** How many times WooCommerce ran the "payment complete" step. */
	protected function confirmations( int $order ): int {
		$log = @file( '/state/confirmations.log', FILE_IGNORE_NEW_LINES ) ?: array();
		return count( array_keys( $log, (string) $order, true ) );
	}
}
