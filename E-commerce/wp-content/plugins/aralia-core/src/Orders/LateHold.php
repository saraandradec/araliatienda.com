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
			// Reintento: si falló la alerta o el proceso cayó entre guardar y registrar el cobro de más, se completa (`record` es idempotente).
			if ( $entries[0]['tx_id'] !== $tx_id ) {
				DoubleCharge::record( $order, $tx_id, self::second_note( $tx_id ) );
			}
			return 'known';
		}
		$second    = array() !== $entries;
		$entries[] = array(
			'tx_id' => $tx_id,
			'at'    => gmdate( 'c' ),
		); // Sin tope: cada una exige un pago real aprobado y verificado; no se descarta ninguna en silencio.
		$order->update_meta_data( self::META, $entries );
		$order->add_order_note( 'Pago tardío RETENIDO (transacción ' . $tx_id . '): la clienta ya había vuelto a su carrito. El pedido sigue cancelado hasta que se decida con `wp aralia late-hold release|dismiss` (runbook duplicate-charge).' );
		$order->save();
		if ( $second ) {
			DoubleCharge::record( $order, $tx_id, self::second_note( $tx_id ) ); // Otro cobro aprobado sobre el mismo pedido: constancia y alerta `duplicate_charge`.
		}
		return 'held';
	}

	/**
	 * Nota de un segundo pago retenido (el pedido sigue cancelado: no hay «pago que ya tiene el pedido»).
	 *
	 * @param string $tx_id Transacción.
	 * @return string
	 */
	private static function second_note( string $tx_id ): string {
		return 'Posible doble cobro: la transacción ' . $tx_id . ' es OTRO pago aprobado retenido en este pedido cancelado. Decidir con `wp aralia late-hold` y devolver en Wompi el que sobre (runbook duplicate-charge).';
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
		if ( DoubleCharge::is_extra( $order, $tx_id ) ) {
			DoubleCharge::resolve_in( $order, $tx_id, 'Anulada en Wompi (estaba retenida)' );
		}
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
		$approved     = array();
		$not_approved = array();
		$expect       = (int) round( (float) $order->get_total() * 100 );
		foreach ( self::entries( $order ) as $entry ) {
			$api = self::lookup( $entry['tx_id'] );
			if ( ! is_array( $api ) ) {
				return 'unverified'; // Sin poder verificar no se libera nada a ciegas.
			}
			$ok = 'APPROVED' === ( $api['status'] ?? '' ) && ( $api['amount_in_cents'] ?? 0 ) === $expect && $order->get_currency() === ( $api['currency'] ?? '' ) && 'COP' === ( $api['currency'] ?? '' )
				&& ( $api['id'] ?? '' ) === $entry['tx_id'] && 1 === preg_match( '/^' . $order_id . '-\d{1,3}$/', (string) ( $api['reference'] ?? '' ) );
			if ( $ok ) {
				$approved[] = $entry['tx_id'];
			} else {
				$not_approved[] = $entry['tx_id'];
			}
		}
		if ( array() === $approved ) {
			return 'not_approved';
		}
		$result = 'busy';
		$ran    = OrderLock::run(
			$order_id,
			static function () use ( $order_id, $approved, $not_approved, &$result ): void {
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
				// El pagador no es un cobro de más (aunque `hold()` lo hubiera registrado como segunda retenida). Las demás: si siguen aprobadas, son cobros
				// de más que Sara devuelve; si ya no lo están (anuladas o rechazadas) o llegaron después de la verificación (sin verificar), se descartan
				// o se registran como cobro de más para que nada quede sin constancia.
				if ( DoubleCharge::is_extra( $fresh, $payer ) ) {
					DoubleCharge::resolve_in( $fresh, $payer, 'Liberada como el pago del pedido (late-hold release)' );
				}
				$to_dismiss = array( $payer );
				foreach ( $entries as $entry ) {
					$tx = $entry['tx_id'];
					if ( $tx === $payer ) {
						continue;
					}
					if ( in_array( $tx, $not_approved, true ) ) {
						$to_dismiss[] = $tx;
						if ( DoubleCharge::is_extra( $fresh, $tx ) ) {
							DoubleCharge::resolve_in( $fresh, $tx, 'Ya no figura aprobada en Wompi (late-hold release)' );
						}
					} else {
						DoubleCharge::record( $fresh, $tx, self::second_note( $tx ) );
					}
				}
				self::store( $fresh, array(), $to_dismiss );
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
		if ( mb_strlen( $reason ) < 5 ) {
			return 'reason_required';
		}
		if ( $order_id <= 0 ) {
			return 'not_held';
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
						'pendiente' => true, // Es la decisión de Sara: pasa a confirmado cuando llega el VOIDED de Wompi (`confirm_refund`).
					);
					if ( DoubleCharge::is_extra( $order, $entry['tx_id'] ) ) {
						DoubleCharge::resolve_in( $order, $entry['tx_id'], 'Descartada (late-hold dismiss): se devuelve en Wompi' );
					}
				}
				$order->update_meta_data( '_ara_refund_log', $log );
				self::store( $order, array(), array_column( $entries, 'tx_id' ) );
				$order->add_order_note( 'Pago tardío retenido DESCARTADO (a reembolsar en Wompi; queda PENDIENTE hasta que llegue el aviso de anulación): ' . implode( ', ', array_column( $entries, 'tx_id' ) ) . '.' );
				$order->save();
				$result = 'dismissed';
			}
		);
		return $ran['ok'] ? $result : 'busy';
	}

	/**
	 * Llegó el VOIDED de una transacción que Sara descartó: el reembolso anotado como pendiente pasa a confirmado. El que llama tiene el candado.
	 *
	 * @param \WC_Order $order Pedido recargado, bajo el candado de quien llama.
	 * @param string    $tx_id Transacción anulada.
	 * @return bool ¿Había un reembolso pendiente de esa transacción?
	 */
	public static function confirm_refund( \WC_Order $order, string $tx_id ): bool {
		$tx_id = DoubleCharge::clean( $tx_id );
		$log   = $order->get_meta( '_ara_refund_log', true );
		$log   = is_array( $log ) ? $log : array();
		$hit   = false;
		foreach ( $log as $i => $row ) {
			if ( is_array( $row ) && ! empty( $row['pendiente'] ) && ( $row['ref_wompi'] ?? '' ) === $tx_id ) {
				$log[ $i ]['pendiente']  = false;
				$log[ $i ]['confirmado'] = gmdate( 'c' );
				$hit                     = true;
			}
		}
		if ( $hit ) {
			$order->update_meta_data( '_ara_refund_log', $log );
			$order->add_order_note( 'Reembolso del pago descartado CONFIRMADO por Wompi (transacción ' . $tx_id . ').' );
			$order->save();
		}
		return $hit;
	}

	/**
	 * Consulta una transacción al cliente de Wompi del guard (llamada directa: no se deja a un filtro que otro plugin pueda suplantar).
	 *
	 * @param string $tx_id Transacción.
	 * @return array<string,mixed>|null Null si el guard no está o la API no respondió.
	 */
	private static function lookup( string $tx_id ): ?array {
		return is_callable( array( '\\Aralia\\Guard\\Lookup', 'transaction' ) ) ? \Aralia\Guard\Lookup::transaction( null, $tx_id ) : null;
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
		if ( count( $all ) > self::MAX ) {
			error_log( '[aralia] late-hold: se superó el tope de transacciones descartadas del pedido ' . $order->get_id() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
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
