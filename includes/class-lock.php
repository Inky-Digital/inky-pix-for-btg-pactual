<?php
/**
 * Named locks between PHP processes.
 *
 * @package Inky_BTG
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses GET_LOCK from MySQL and MariaDB. The lock belongs to the database
 * connection, so the database releases it when the process ends or dies.
 *
 * It needs MySQL 5.7 or MariaDB 10.0.2. In older versions, a second lock
 * releases the first one. See docs/decisions/0001-lock-strategy.md.
 */
class Inky_BTG_Lock {

	/**
	 * Takes a lock.
	 *
	 * @param string $name    Lock name inside this store, for example "create_123".
	 * @param int    $timeout Seconds to wait for another process.
	 * @return bool False when another process has the lock or the database refused it.
	 */
	public static function acquire( $name, $timeout = 0 ) {
		global $wpdb;

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::full_name( $name ), $timeout ) );

		if ( null === $result ) {
			Inky_BTG_Logger::error(
				'O banco de dados não aceitou a trava GET_LOCK.',
				array(
					'source' => 'lock',
					'lock'   => $name,
					'error'  => $wpdb->last_error,
				)
			);
		}

		return '1' === (string) $result;
	}

	/**
	 * Releases a lock taken by this process.
	 *
	 * @param string $name Same name used in acquire().
	 * @return void
	 */
	public static function release( $name ) {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::full_name( $name ) ) );
	}

	/**
	 * GET_LOCK names are shared by the whole database server. The hash keeps
	 * two stores on the same server from blocking each other.
	 *
	 * @param string $name Lock name inside this store.
	 * @return string
	 */
	private static function full_name( $name ) {
		global $wpdb;

		return 'inky_btg_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 12 ) . '_' . $name;
	}
}
