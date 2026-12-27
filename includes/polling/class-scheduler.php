<?php
/**
 * Agendamento das verificações de pagamento.
 *
 * @package Inky_BTG
 */

defined( 'ABSPATH' ) || exit;

/**
 * Agenda a consulta de cada cobrança pendente.
 *
 * O sandbox do BTG usa respostas estáticas; o polling ali testa apenas o fluxo
 * de consulta. Em produção ele é mantido como reserva, porque o webhook pode
 * falhar ou chegar depois do prazo.
 *
 * Cada pedido tem sua própria ação agendada, com intervalos crescentes. Isso
 * evita consultar a API a cada minuto para uma cobrança que ninguém vai pagar,
 * e mantém o número de chamadas proporcional à chance de pagamento.
 */
class Inky_BTG_Scheduler {

	/**
	 * Ação executada para consultar um pedido.
	 */
	const HOOK_POLL_ORDER = 'inky_btg_poll_order';

	/**
	 * Ação executada para varrer os pedidos pendentes.
	 */
	const HOOK_SWEEP = 'inky_btg_poll_payments';

	/**
	 * How long to check a charge after its due date.
	 *
	 * The customer may have paid in time while the API was down. See
	 * docs/decisions/0002-late-payment-checks.md.
	 */
	const LATE_CHECK_WINDOW = 7 * DAY_IN_SECONDS;

	/**
	 * Order meta that marks an order that is not checked anymore.
	 */
	const META_CHECKS_ENDED = '_inky_btg_checks_ended';

	/**
	 * Intervalos entre as consultas, em segundos.
	 *
	 * A sequência cobre os primeiros minutos, quando a maioria dos PIX é paga,
	 * e depois espaça as consultas até o vencimento da cobrança. Depois do
	 * vencimento vale o intervalo de `get_late_interval()`.
	 *
	 * @var array<int, int>
	 */
	private static $backoff = array( 60, 120, 300, 600, 900, 1800 );

	/**
	 * Registra os ganchos do módulo.
	 *
	 * @return void
	 */
	public function init() {
		add_action( self::HOOK_SWEEP, array( $this, 'sweep' ) );
	}

	/**
	 * Retorna a sequência de intervalos, permitindo ajuste pelo lojista.
	 *
	 * @return array<int, int>
	 */
	public static function get_backoff() {
		/**
		 * Permite alterar os intervalos entre as consultas.
		 *
		 * @param array<int, int> $backoff Intervalos em segundos.
		 */
		$backoff = apply_filters( 'inky_btg_poll_backoff', self::$backoff );

		if ( ! is_array( $backoff ) || empty( $backoff ) ) {
			return self::$backoff;
		}

		return array_values( array_filter( array_map( 'absint', $backoff ) ) );
	}

	/**
	 * Agenda a primeira consulta de um pedido.
	 *
	 * @param int $order_id Identificador do pedido.
	 * @return void
	 */
	public static function schedule_order( $order_id ) {
		$order_id = (int) $order_id;

		if ( $order_id <= 0 || ! Inky_BTG_Settings::is_polling_enabled() ) {
			return;
		}

		$backoff = self::get_backoff();

		if ( empty( $backoff ) ) {
			return;
		}

		self::schedule_attempt( $order_id, 0, $backoff[0] );
	}

	/**
	 * Agenda uma tentativa específica.
	 *
	 * @param int $order_id Identificador do pedido.
	 * @param int $attempt  Número da tentativa, começando em zero.
	 * @param int $delay    Atraso em segundos.
	 * @return void
	 */
	private static function schedule_attempt( $order_id, $attempt, $delay ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->update_meta_data( '_inky_btg_next_poll_at', (string) ( time() + max( 1, (int) $delay ) ) );
			$order->save();
		}
		$args = array(
			'order_id' => (int) $order_id,
			'attempt'  => (int) $attempt,
		);

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + max( 1, (int) $delay ),
				self::HOOK_POLL_ORDER,
				array( $args ),
				'inky-pix-for-btg-pactual'
			);

			return;
		}

		wp_schedule_single_event( time() + max( 1, (int) $delay ), self::HOOK_POLL_ORDER, array( $args ) );
	}

	/**
	 * Agenda a próxima tentativa de um pedido, se ainda houver.
	 *
	 * @param int $order_id Identificador do pedido.
	 * @param int $attempt  Tentativa que acabou de rodar.
	 * @param int $expires_at Charge due date (Unix time), or zero.
	 * @return void
	 */
	public static function schedule_next( $order_id, $attempt, $expires_at = 0 ) {
		$backoff = self::get_backoff();
		$next    = min( (int) $attempt + 1, count( $backoff ) - 1 );

		if ( ! isset( $backoff[ $next ] ) ) {
			return;
		}

		self::schedule_attempt( $order_id, $next, max( $backoff[ $next ], self::get_late_interval( $expires_at ) ) );
	}

	/**
	 * Shortest interval between checks after the due date: one hour on the
	 * first day, then six hours.
	 *
	 * @param int $expires_at Charge due date (Unix time), or zero.
	 * @return int Seconds. Zero before the due date.
	 */
	private static function get_late_interval( $expires_at ) {
		$late = $expires_at > 0 ? time() - $expires_at : 0;

		if ( $late <= 0 ) {
			return 0;
		}

		return $late < DAY_IN_SECONDS ? HOUR_IN_SECONDS : 6 * HOUR_IN_SECONDS;
	}

	/**
	 * Tells if the time to check a charge is over.
	 *
	 * @param int $expires_at Charge due date (Unix time), or zero.
	 * @return bool
	 */
	public static function is_window_over( $expires_at ) {
		return $expires_at > 0 && time() > $expires_at + self::LATE_CHECK_WINDOW;
	}

	/**
	 * Stops the checks of an unpaid order. The sweep does not select it again.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function end_checks( $order_id ) {
		self::cancel_order( $order_id );

		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->update_meta_data( self::META_CHECKS_ENDED, (string) time() );
			$order->save();
		}
	}

	/**
	 * Cancela as consultas agendadas de um pedido.
	 *
	 * @param int $order_id Identificador do pedido.
	 * @return void
	 */
	public static function cancel_order( $order_id ) {
		$order_id = (int) $order_id;

		if ( $order_id <= 0 ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->delete_meta_data( '_inky_btg_next_poll_at' );
			$order->save();
		}
		foreach ( array_keys( self::get_backoff() ) as $attempt ) {
			$args = array( array( 'order_id' => $order_id, 'attempt' => $attempt ) );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK_POLL_ORDER, $args, 'inky-pix-for-btg-pactual' );
			}
			wp_clear_scheduled_hook( self::HOOK_POLL_ORDER, $args );
		}
	}

	/**
	 * Varre os pedidos pendentes e reagenda quem ficou sem consulta.
	 *
	 * Esta é a rede de segurança: se o agendamento individual for perdido, por
	 * exemplo em uma migração ou em um erro de banco, a varredura encontra o
	 * pedido e agenda a consulta de novo.
	 *
	 * @return void
	 */
	public function sweep() {
		if ( ! Inky_BTG_Settings::is_polling_enabled() ) {
			return;
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$meta_query = array(
			array(
				'key'     => Inky_BTG_Gateway::ORDER_META_TXID,
				'compare' => 'EXISTS',
			),
			array(
				'key'     => self::META_CHECKS_ENDED,
				'compare' => 'NOT EXISTS',
			),
			// Orders with a check on time do not use the limit of 50.
			array(
				'relation' => 'OR',
				array(
					'key'     => '_inky_btg_next_poll_at',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_inky_btg_next_poll_at',
					'value'   => time() - 300,
					'compare' => '<',
					'type'    => 'NUMERIC',
				),
			),
		);

		// The old order storage ignores "meta_query" in wc_get_orders(). HPOS does not run this filter.
		$add_meta_query = function ( $query ) use ( $meta_query ) {
			$query['meta_query'][] = $meta_query;
			return $query;
		};
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add_meta_query );

		$orders = wc_get_orders(
			array(
				'limit'      => 50,
				'return'     => 'objects',
				'status'     => array( 'pending', 'on-hold' ),
				'meta_query' => $meta_query,
			)
		);

		remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add_meta_query );

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || $order->is_paid() ) {
				continue;
			}

			if ( Inky_BTG_Gateway::ID !== $order->get_payment_method() ) {
				continue;
			}
			$data = $order->get_meta( Inky_BTG_Gateway::ORDER_META_COLLECTION, true );
			if ( is_array( $data ) && self::is_window_over( (int) ( $data['expires_at'] ?? 0 ) ) ) {
				self::end_checks( $order->get_id() );
				continue;
			}

			if ( $this->has_pending_attempt( $order->get_id() ) ) {
				continue;
			}

			self::schedule_order( $order->get_id() );
		}
	}

	/**
	 * Verifica se o pedido já tem uma consulta agendada.
	 *
	 * @param int $order_id Identificador do pedido.
	 * @return bool
	 */
	private function has_pending_attempt( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && (int) $order->get_meta( '_inky_btg_next_poll_at', true ) > time() - 300 ) {
			return true;
		}
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action(
				self::HOOK_POLL_ORDER,
				array( array( 'order_id' => (int) $order_id ) ),
				'inky-pix-for-btg-pactual'
			);

			if ( false !== $next ) {
				return true;
			}
		}

		return false !== wp_next_scheduled( self::HOOK_POLL_ORDER, array( array( 'order_id' => (int) $order_id ) ) );
	}
}
