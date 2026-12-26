<?php
/**
 * Consulta periódica do status das cobranças.
 *
 * @package Inky_BTG
 */

defined( 'ABSPATH' ) || exit;

/**
 * Consulta a API e confirma o pedido quando o PIX é pago.
 *
 * O poller não decide o que é "pago": ele apenas chama o método unificado do
 * serviço de cobranças, o mesmo usado pelo webhook. Assim a regra de
 * confirmação existe em um só lugar.
 */
class Inky_BTG_Poller {

	/**
	 * Serviço de cobranças.
	 *
	 * @var Inky_BTG_Charge_Service
	 */
	private $charges;

	/**
	 * Construtor.
	 *
	 * @param Inky_BTG_Charge_Service $charges Serviço de cobranças.
	 */
	public function __construct( $charges ) {
		$this->charges = $charges;
	}

	/**
	 * Registra os ganchos do módulo.
	 *
	 * @return void
	 */
	public function init() {
		add_action( Inky_BTG_Scheduler::HOOK_POLL_ORDER, array( $this, 'poll_order' ), 10, 1 );
	}

	/**
	 * Consulta um pedido e reagenda a próxima tentativa quando necessário.
	 *
	 * @param array<string, mixed> $args Argumentos agendados.
	 * @return void
	 */
	public function poll_order( $args ) {
		$order_id = isset( $args['order_id'] ) ? (int) $args['order_id'] : 0;
		$attempt  = isset( $args['attempt'] ) ? (int) $args['attempt'] : 0;

		if ( $order_id <= 0 ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order || $order->is_paid() ) {
			Inky_BTG_Scheduler::cancel_order( $order_id );
			return;
		}

		if ( Inky_BTG_Gateway::ID !== $order->get_payment_method() ) {
			return;
		}

		$data = $this->charges->get_from_order( $order );

		if ( empty( $data['txid'] ) ) {
			return;
		}

		$expires_at = (int) ( $data['expires_at'] ?? 0 );

		$lock = 'poll_' . $order_id;
		if ( ! Inky_BTG_Lock::acquire( $lock ) ) {
			/*
			 * Outra execução já está consultando este pedido. Reagendar evita
			 * duas chamadas simultâneas à API para a mesma cobrança.
			 */
			Inky_BTG_Scheduler::schedule_next( $order_id, $attempt, $expires_at );
			return;
		}

		try {
			$result = $this->charges->refresh_status( $order );
		} finally {
			Inky_BTG_Lock::release( $lock );
		}

		if ( is_wp_error( $result ) ) {
			Inky_BTG_Logger::warning(
				'Falha ao consultar o status da cobrança PIX.',
				array(
					'source'   => 'poller',
					'order_id' => $order_id,
					'error'    => $result->get_error_message(),
				)
			);
		} elseif ( ! empty( $result['paid'] ) ) {
			Inky_BTG_Scheduler::cancel_order( $order_id );
			return;
		}

		// The bank was asked first, so a check that runs too late can still find the payment.
		if ( Inky_BTG_Scheduler::is_window_over( $expires_at ) ) {
			Inky_BTG_Logger::info(
				'Consulta encerrada: a cobrança PIX venceu há mais de 7 dias.',
				array(
					'source'   => 'poller',
					'order_id' => $order_id,
				)
			);

			Inky_BTG_Scheduler::end_checks( $order_id );
			return;
		}

		Inky_BTG_Scheduler::schedule_next( $order_id, $attempt, $expires_at );
	}
}
