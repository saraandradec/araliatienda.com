<?php
/**
 * `wp aralia late-hold`: decidir los pagos tardíos retenidos (M4).
 *
 * @package Aralia
 */

namespace Aralia\Cli;

use Aralia\Orders\LateHold;

defined( 'ABSPATH' ) || exit;

/**
 * Pagos aprobados que llegaron a un pedido cancelado al que la clienta ya había vuelto con «Volver a mi carrito».
 */
class LateHoldCommand {

	/**
	 * Lista los pedidos con un pago tardío retenido.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aralia late-hold list
	 *
	 * @param array<int,string>   $args       Argumentos.
	 * @param array<string,mixed> $assoc_args Opciones.
	 * @return void
	 */
	public function list( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		$orders = wc_get_orders(
			array(
				'limit'        => 101,
				'orderby'      => 'date',
				'order'        => 'ASC', // Las más antiguas primero: son las que llevan más tiempo esperando.
				'status'       => 'any',
				'meta_key'     => LateHold::META, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'EXISTS',
			)
		);
		if ( count( $orders ) > 100 ) {
			\WP_CLI::warning( 'Hay más de 100 pedidos con un pago retenido: se muestran 100.' );
			$orders = array_slice( $orders, 0, 100 );
		}
		$rows = array();
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			foreach ( LateHold::entries( $order ) as $entry ) {
				$rows[] = array(
					'pedido'      => $order->get_id(),
					'estado'      => $order->get_status(),
					'transaccion' => $entry['tx_id'],
					'desde'       => $entry['at'],
				);
			}
		}
		if ( array() === $rows ) {
			\WP_CLI::success( 'No hay pagos tardíos retenidos.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'pedido', 'estado', 'transaccion', 'desde' ) );
	}

	/**
	 * El pago vale para este pedido: pasa a processing (o ara-nostock si falta stock).
	 *
	 * ## OPTIONS
	 *
	 * <pedido>
	 * : Número de pedido.
	 *
	 * ## EXAMPLES
	 *
	 *     wp aralia late-hold release 123
	 *
	 * @param array<int,string>   $args       Argumentos.
	 * @param array<string,mixed> $assoc_args Opciones.
	 * @return void
	 */
	public function release( $args, $assoc_args ): void {
		unset( $assoc_args );
		$state = LateHold::release( absint( $args[0] ?? 0 ) );
		if ( in_array( $state, array( 'processing', 'ara-nostock' ), true ) ) {
			\WP_CLI::success( 'Pedido liberado: ' . $state . '.' );
			return;
		}
		$hints = array(
			'unverified'   => 'Wompi no respondió: no se libera a ciegas. Inténtalo de nuevo.',
			'not_approved' => 'Ninguna transacción sigue APROBADA en Wompi: usa `late-hold dismiss`.',
		);
		\WP_CLI::error( 'No se pudo liberar: ' . $state . ( isset( $hints[ $state ] ) ? ' — ' . $hints[ $state ] : '.' ) );
	}

	/**
	 * El pago sobra: se deja constancia de que Sara lo reembolsó en Wompi.
	 *
	 * ## OPTIONS
	 *
	 * <pedido>
	 * : Número de pedido.
	 *
	 * --reason=<texto>
	 * : Motivo (por ejemplo, «ya compró en el pedido 456»).
	 *
	 * ## EXAMPLES
	 *
	 *     wp aralia late-hold dismiss 123 --reason="ya compro en el pedido 456"
	 *
	 * @param array<int,string>   $args       Argumentos.
	 * @param array<string,mixed> $assoc_args Opciones.
	 * @return void
	 */
	public function dismiss( $args, $assoc_args ): void {
		$reason = isset( $assoc_args['reason'] ) && is_string( $assoc_args['reason'] ) ? $assoc_args['reason'] : '';
		$state  = LateHold::dismiss( absint( $args[0] ?? 0 ), $reason );
		if ( 'dismissed' === $state ) {
			\WP_CLI::success( 'Pago descartado. Recuerda reembolsarlo en el panel de Wompi.' );
			return;
		}
		\WP_CLI::error( 'No se pudo descartar: ' . $state . ( 'reason_required' === $state ? ' — indica --reason="..." (mínimo 5 caracteres)' : '.' ) );
	}
}
