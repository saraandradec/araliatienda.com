<?php
/**
 * Retención de pagos tardíos tras «Volver a mi carrito» (decisión M4, T065).
 *
 * @package Aralia
 */

namespace Aralia\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Cuando llega un pago aprobado a un pedido `cancelled` al que la clienta YA volvió con «Volver a mi carrito» (`_ara_order_again_at`), el pago es
 * real pero puede haber un segundo pedido suyo (pagado o por pagar) con las mismas piezas: pasar el viejo a `processing` podría dar DOS envíos por
 * un solo deseo de compra. El guard NO lo revive: lo RETIENE (`_ara_late_hold`, el pedido sigue `cancelled`, sin tocar stock ni correos) y alerta
 * `late_after_reorder`. Sara decide con `wp aralia late-hold`:
 *
 * - `release`: el pago sí vale para este pedido → pasa a `processing` / `ara-nostock` como un pago tardío normal (`PartialStock::settle_late`).
 * - `dismiss`: el pago sobra (ya compró en el otro pedido) → lo reembolsa EN WOMPI y deja constancia aquí.
 *
 * `hold()` lo llama el guard CON el candado del pedido tomado y el pedido recargado; `release()` y `dismiss()` toman el candado ellos (WP-CLI).
 */
final class LateHold {

	public const META = '_ara_late_hold';

	/**
	 * Retiene el pago tardío (idempotente por transacción). El que llama tiene el candado del pedido y lo guarda después.
	 *
	 * @param \WC_Order $order Pedido recargado, bajo el candado de quien llama.
	 * @param string    $tx_id Transacción aprobada.
	 * @return bool ¿Era nuevo?
	 */
	public static function hold( \WC_Order $order, string $tx_id ): bool {
		$tx_id = DoubleCharge::clean( $tx_id );
		if ( '' === $tx_id ) {
			return false;
		}
		$current = self::entry( $order );
		if ( null !== $current && $current['tx_id'] === $tx_id ) {
			return false;
		}
		$order->update_meta_data(
			self::META,
			array(
				'tx_id' => $tx_id,
				'at'    => gmdate( 'c' ),
			)
		);
		$order->add_order_note( 'Pago tardío RETENIDO (transacción ' . $tx_id . '): la clienta ya había vuelto a su carrito. El pedido sigue cancelado hasta que se decida con `wp aralia late-hold release|dismiss` (runbook duplicate-charge).' );
		$order->save();
		return true;
	}

	/**
	 * Retención vigente del pedido.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array{tx_id:string,at:string}|null
	 */
	public static function entry( \WC_Order $order ): ?array {
		$raw = $order->get_meta( self::META, true );
		if ( is_array( $raw ) && isset( $raw['tx_id'] ) && is_string( $raw['tx_id'] ) && '' !== $raw['tx_id'] ) {
			return array(
				'tx_id' => $raw['tx_id'],
				'at'    => isset( $raw['at'] ) && is_string( $raw['at'] ) ? $raw['at'] : '',
			);
		}
		return null;
	}

	/**
	 * ¿Tiene un pago retenido?
	 *
	 * @param \WC_Order $order Pedido.
	 * @return bool
	 */
	public static function is_held( \WC_Order $order ): bool {
		return null !== self::entry( $order );
	}

	/**
	 * El pago vale para este pedido: lo pasa a `processing` o `ara-nostock` como un pago tardío.
	 *
	 * @param int $order_id Pedido.
	 * @return string Estado final, o `not_held` / `busy` / `blocked` (la máquina de estados no lo deja pasar).
	 */
	public static function release( int $order_id ): string {
		$result = 'busy';
		$ran    = OrderLock::run(
			$order_id,
			static function () use ( $order_id, &$result ): void {
				$order = OrderStore::fresh( $order_id );
				$held  = $order instanceof \WC_Order ? self::entry( $order ) : null;
				if ( ! $order instanceof \WC_Order || null === $held || 'cancelled' !== StateMachine::stored_status( $order_id ) ) {
					$result = 'not_held';
					return;
				}
				StateMachine::run_as(
					StateMachine::PAYMENT,
					static function () use ( $order, $held ): void {
						$order->set_transaction_id( $held['tx_id'] );
						$order->save();
					}
				);
				$final = PartialStock::settle_late( $order );
				if ( ! in_array( $final, Statuses::PAID, true ) ) {
					$result = 'blocked';
					return;
				}
				$order->delete_meta_data( self::META );
				$order->add_order_note( 'Pago tardío retenido LIBERADO: el pedido vale con la transacción ' . $held['tx_id'] . '.' );
				$order->save();
				$result = $final;
			}
		);
		return $ran['ok'] ? $result : 'busy';
	}

	/**
	 * El pago sobra (la clienta ya compró en el otro pedido): Sara lo reembolsa en Wompi y aquí se deja constancia. No cambia el estado.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason   Motivo (texto breve, sin datos personales).
	 * @return string `dismissed` | `not_held` | `busy`.
	 */
	public static function dismiss( int $order_id, string $reason ): string {
		$result = 'busy';
		$ran    = OrderLock::run(
			$order_id,
			static function () use ( $order_id, $reason, &$result ): void {
				$order = OrderStore::fresh( $order_id );
				$held  = $order instanceof \WC_Order ? self::entry( $order ) : null;
				if ( ! $order instanceof \WC_Order || null === $held ) {
					$result = 'not_held';
					return;
				}
				$log   = $order->get_meta( '_ara_refund_log', true );
				$log   = is_array( $log ) ? $log : array();
				$log[] = array(
					'tipo'      => 'refund_total',
					'monto'     => (float) $order->get_total(),
					'fecha'     => gmdate( 'c' ),
					'motivo'    => substr( wp_strip_all_tags( $reason ), 0, 200 ),
					'ref_wompi' => $held['tx_id'],
					'usuario'   => 'cli',
				);
				$order->update_meta_data( '_ara_refund_log', $log );
				$order->delete_meta_data( self::META );
				$order->add_order_note( 'Pago tardío retenido DESCARTADO (reembolsado en Wompi): transacción ' . $held['tx_id'] . '.' );
				$order->save();
				$result = 'dismissed';
			}
		);
		return $ran['ok'] ? $result : 'busy';
	}
}
