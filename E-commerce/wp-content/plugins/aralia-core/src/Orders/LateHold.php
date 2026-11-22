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
 * un solo deseo de compra. El guard NO lo revive: lo RETIENE (`_ara_late_hold`, lista de transacciones; el pedido sigue `cancelled`, sin tocar stock
 * ni correos) y alerta `late_after_reorder`. Sara decide con `wp aralia late-hold`:
 *
 * - `release`: el pago sí vale para este pedido → se VUELVE A VERIFICAR contra la API de Wompi (APPROVED, monto, COP y referencia) y pasa a
 *   `processing` / `ara-nostock` como un pago tardío normal (`PartialStock::settle_late`). Otras transacciones retenidas y aprobadas son cobros de más.
 * - `dismiss`: el pago sobra (ya compró en el otro pedido) → lo reembolsa EN WOMPI y deja constancia aquí. La transacción queda en
 *   `_ara_late_dismissed`: un APPROVED repetido (evento o conciliación) no la vuelve a retener.
 * - Un VOIDED de una transacción retenida (Sara la devolvió en Wompi sin ejecutar `dismiss`) la saca de la retención (`void_in`).
 *
 * `hold()` y `void_in()` los llama el guard CON el candado del pedido tomado y el pedido recargado; `release()` y `dismiss()` toman el candado
 * ellos (WP-CLI).
 */
final class LateHold {

	public const META      = '_ara_late_hold';
	public const DISMISSED = '_ara_late_dismissed';
	public const MAX       = 10;

	/**
	 * Retiene el pago tardío (idempotente por transacción). El que llama tiene el candado del pedido.
	 *
	 * @param \WC_Order $order Pedido recargado, bajo el candado de quien llama.
	 * @param string    $tx_id Transacción aprobada.
	 * @return string `held` (nueva) | `known` (ya retenida) | `dismissed` (Sara ya la descartó) | `invalid`.
	 */
	public static function hold( \WC_Order $order, string $tx_id ): string {
		$tx_id = DoubleCharge::clean( $tx_id );
		if ( '' === $tx_id ) {
			return 'invalid';
		}
		if ( in_array( $tx_id, self::dismissed( $order ), true ) ) {
			return 'dismissed';
		}
		$entries = self::entries( $order );
		if ( self::has( $entries, $tx_id ) ) {
			return 'known';
		}
		$second    = array() !== $entries;
		$entries[] = array(
			'tx_id' => $tx_id,
			'at'    => gmdate( 'c' ),
		);
		$order->update_meta_data( self::META, array_slice( $entries, -self::MAX ) );
		$order->add_order_note( 'Pago tardío RETENIDO (transacción ' . $tx_id . '): la clienta ya había vuelto a su carrito. El pedido sigue cancelado hasta que se decida con `wp aralia late-hold release|dismiss` (runbook duplicate-charge).' );
		$order->save();
		if ( $second ) {
			DoubleCharge::record( $order, $tx_id ); // Otro cobro aprobado sobre el mismo pedido: constancia y alerta `duplicate_charge`.
		}
		return 'held';
	}

	/**
	 * Transacciones retenidas.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<int,array{tx_id:string,at:string}>
	 */
	public static function entries( \WC_Order $order ): array {
		$raw = $order->get_meta( self::META, true );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['tx_id'] ) && is_string( $entry['tx_id'] ) && '' !== $entry['tx_id'] ) {
				$out[] = array(
					'tx_id' => $entry['tx_id'],
					'at'    => isset( $entry['at'] ) && is_string( $entry['at'] ) ? $entry['at'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * Transacciones que Sara ya descartó.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return string[]
	 */
	public static function dismissed( \WC_Order $order ): array {
		$raw = $order->get_meta( self::DISMISSED, true );
		return is_array( $raw ) ? array_values( array_filter( $raw, 'is_string' ) ) : array();
	}

	/**
	 * ¿Tiene algún pago retenido?
	 *
	 * @param \WC_Order $order Pedido.
	 * @return bool
	 */
	public static function is_held( \WC_Order $order ): bool {
		return array() !== self::entries( $order );
	}

	/**
	 * ¿La transacción está retenida o ya fue descartada? (la conciliación no la vuelve a procesar ni alerta por ella).
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $tx_id Transacción.
	 * @return bool
	 */
	public static function knows( \WC_Order $order, string $tx_id ): bool {
		$tx_id = DoubleCharge::clean( $tx_id );
		return self::has( self::entries( $order ), $tx_id ) || in_array( $tx_id, self::dismissed( $order ), true );
	}

	/**
	 * Una transacción retenida fue anulada en Wompi: sale de la retención (queda como descartada). El que llama tiene el candado.
	 *
	 * @param \WC_Order $order Pedido recargado, bajo el candado de quien llama.
	 * @param string    $tx_id Transacción anulada.
	 * @return bool ¿Estaba retenida?
	 */
	public static function void_in( \WC_Order $order, string $tx_id ): bool {
		$tx_id   = DoubleCharge::clean( $tx_id );
		$entries = self::entries( $order );
		if ( ! self::has( $entries, $tx_id ) ) {
			return false;
		}
		self::store( $order, array_values( array_filter( $entries, static fn( $e ) => $e['tx_id'] !== $tx_id ) ), array( $tx_id ) );
		$order->add_order_note( 'Pago tardío retenido ANULADO en Wompi (transacción ' . $tx_id . '): sale de la retención.' );
		$order->save();
		return true;
	}

	/**
	 * El pago vale para este pedido: se verifica de nuevo contra Wompi y pasa a `processing` o `ara-nostock`.
	 *
	 * @param int $order_id Pedido.
	 * @return string Estado final, o `not_held` | `busy` | `unverified` (la API no respondió) | `not_approved` (ninguna transacción sigue aprobada: usar `dismiss`) | `blocked`.
	 */
	public static function release( int $order_id ): string {
		$order = OrderStore::fresh( $order_id );
		if ( ! $order instanceof \WC_Order || ! self::is_held( $order ) ) {
			return 'not_held';
		}
		// La API se consulta ANTES del candado (como el guard): ninguna llamada de red con el pedido bloqueado.
		$approved = array();
		$expect   = (int) round( (float) $order->get_total() * 100 );
		foreach ( self::entries( $order ) as $entry ) {
			$api = apply_filters( 'aralia_wompi_transaction', null, $entry['tx_id'] );
			if ( ! is_array( $api ) ) {
				return 'unverified'; // Sin poder verificar no se libera nada a ciegas.
			}
			if ( 'APPROVED' === ( $api['status'] ?? '' ) && ( $api['amount_in_cents'] ?? 0 ) === $expect && 'COP' === ( $api['currency'] ?? '' ) && 0 === strpos( (string) ( $api['reference'] ?? '' ), $order_id . '-' ) ) {
				$approved[] = $entry['tx_id'];
			}
		}
		if ( array() === $approved ) {
			return 'not_approved';
		}
		$result = 'busy';
		$ran    = OrderLock::run(
			$order_id,
			static function () use ( $order_id, $approved, &$result ): void {
				$fresh   = OrderStore::fresh( $order_id );
				$entries = $fresh instanceof \WC_Order ? self::entries( $fresh ) : array();
				$payer   = '';
				foreach ( $approved as $tx ) {
					if ( self::has( $entries, $tx ) ) {
						$payer = $tx;
						break;
					}
				}
				if ( ! $fresh instanceof \WC_Order || '' === $payer || 'cancelled' !== StateMachine::stored_status( $order_id ) ) {
					$result = 'not_held';
					return;
				}
				StateMachine::run_as(
					StateMachine::PAYMENT,
					static function () use ( $fresh, $payer ): void {
						$fresh->set_transaction_id( $payer );
						$fresh->save();
					}
				);
				$final = PartialStock::settle_late( $fresh );
				if ( ! in_array( $final, Statuses::PAID, true ) ) {
					StateMachine::run_as(
						StateMachine::PAYMENT,
						static function () use ( $fresh ): void {
							$fresh->set_transaction_id( '' ); // No se deja una transacción puesta en un pedido que sigue cancelado.
							$fresh->save();
						}
					);
					$result = 'blocked';
					return;
				}
				// Las demás retenidas (aprobadas) son cobros de más; las que ya no están aprobadas quedan descartadas.
				foreach ( $entries as $entry ) {
					if ( $entry['tx_id'] !== $payer && in_array( $entry['tx_id'], $approved, true ) ) {
						DoubleCharge::record( $fresh, $entry['tx_id'] );
					}
				}
				$fresh->delete_meta_data( self::META );
				$fresh->add_order_note( 'Pago tardío retenido LIBERADO: el pedido vale con la transacción ' . $payer . '.' );
				$fresh->save();
				$result = $final;
			}
		);
		return $ran['ok'] ? $result : 'busy';
	}

	/**
	 * El pago sobra (la clienta ya compró en el otro pedido): Sara lo reembolsa en Wompi y aquí se deja constancia de TODAS las retenidas. No cambia
	 * el estado.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason   Motivo (texto breve, sin datos personales; obligatorio).
	 * @return string `dismissed` | `not_held` | `busy` | `reason_required`.
	 */
	public static function dismiss( int $order_id, string $reason ): string {
		$reason = mb_substr( trim( wp_strip_all_tags( $reason ) ), 0, 200 );
		if ( '' === $reason ) {
			return 'reason_required';
		}
		$result = 'busy';
		$ran    = OrderLock::run(
			$order_id,
			static function () use ( $order_id, $reason, &$result ): void {
				$order   = OrderStore::fresh( $order_id );
				$entries = $order instanceof \WC_Order ? self::entries( $order ) : array();
				if ( ! $order instanceof \WC_Order || array() === $entries || 'cancelled' !== StateMachine::stored_status( $order_id ) ) {
					$result = 'not_held'; // Un pedido que ya no está cancelado no se descarta: el dinero ya tiene otro destino.
					return;
				}
				$log = $order->get_meta( '_ara_refund_log', true );
				$log = is_array( $log ) ? $log : array();
				foreach ( $entries as $entry ) {
					$log[] = array(
						'tipo'      => 'refund_total',
						'monto'     => (float) $order->get_total(),
						'fecha'     => gmdate( 'c' ),
						'motivo'    => $reason,
						'ref_wompi' => $entry['tx_id'],
						'usuario'   => 'cli',
					);
				}
				$order->update_meta_data( '_ara_refund_log', $log );
				self::store( $order, array(), array_column( $entries, 'tx_id' ) );
				$order->add_order_note( 'Pago tardío retenido DESCARTADO (a reembolsar en Wompi): ' . implode( ', ', array_column( $entries, 'tx_id' ) ) . '.' );
				$order->save();
				$result = 'dismissed';
			}
		);
		return $ran['ok'] ? $result : 'busy';
	}

	/**
	 * Guarda la lista de retenidas y añade a la de descartadas (sin guardar el pedido).
	 *
	 * @param \WC_Order                       $order     Pedido.
	 * @param array<int,array<string,string>> $entries   Retenidas que quedan.
	 * @param string[]                        $dismissed Transacciones a añadir como descartadas.
	 * @return void
	 */
	private static function store( \WC_Order $order, array $entries, array $dismissed ): void {
		if ( array() === $entries ) {
			$order->delete_meta_data( self::META );
		} else {
			$order->update_meta_data( self::META, $entries );
		}
		$all = array_values( array_unique( array_merge( self::dismissed( $order ), $dismissed ) ) );
		$order->update_meta_data( self::DISMISSED, array_slice( $all, -self::MAX ) );
	}

	/**
	 * ¿Está la transacción en la lista?
	 *
	 * @param array<int,array{tx_id:string,at:string}> $entries Lista.
	 * @param string                                   $tx_id   Transacción.
	 * @return bool
	 */
	private static function has( array $entries, string $tx_id ): bool {
		foreach ( $entries as $entry ) {
			if ( $entry['tx_id'] === $tx_id ) {
				return true;
			}
		}
		return false;
	}
}
