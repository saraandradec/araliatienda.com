<?php
/**
 * Doble cobro (T064, data-model §3): registra una sola vez cada transacción aprobada de más sobre un pedido ya pagado y avisa a Sara.
 *
 * @package Aralia
 */

namespace Aralia\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * El guard (evento firmado o conciliación) detecta un APPROVED verificado de OTRO intento sobre un pedido ya pagado y llama a
 * `DoubleCharge::record()` CON EL CANDADO DEL PEDIDO YA TOMADO y el pedido recargado (el candado no es reentrante: aquí no se pide otro).
 * Se deja constancia en el pedido (`_ara_double_charges`, una entrada por transacción: el mismo cobro llegado por el evento y por la
 * conciliación, o repetido, no se registra ni se alerta dos veces), una nota y la alerta crítica `duplicate_charge`. El reembolso lo hace Sara en
 * el panel de Wompi (el código nunca llama a Wompi para devolver dinero, FR-058): ver `ops/runbooks/duplicate-charge.md`. Cuando Wompi avisa de
 * que esa transacción se anuló (VOIDED firmado), el guard la marca resuelta (`resolve_in`) sin tocar el estado del pedido.
 */
final class DoubleCharge {

	public const META = '_ara_double_charges';
	public const MAX  = 50;

	/**
	 * Registra el cobro de más sobre un pedido que quien llama ya tiene bloqueado (idempotente por transacción) y alerta una sola vez.
	 *
	 * @param \WC_Order $order Pedido recargado, bajo el candado de quien llama.
	 * @param string    $tx_id Transacción cobrada de más.
	 * @return bool ¿Era nueva (se registró y se alertó)?
	 */
	public static function record( \WC_Order $order, string $tx_id ): bool {
		$tx_id = substr( $tx_id, 0, 64 );
		if ( '' === $tx_id ) {
			return false;
		}
		$entries = self::entries( $order );
		$new     = ! self::has( $entries, $tx_id );
		if ( $new ) {
			$entries[] = array(
				'tx_id' => $tx_id,
				'at'    => gmdate( 'c' ),
			);
			$entries   = array_slice( $entries, -self::MAX );
			$order->update_meta_data( self::META, $entries );
			$order->add_order_note( 'Posible doble cobro: la transacción ' . $tx_id . ' fue aprobada además del pago que ya tiene el pedido. Revisar en Wompi y seguir el runbook duplicate-charge.' );
			$order->save();
		}
		foreach ( $entries as $i => $entry ) {
			if ( $entry['tx_id'] === $tx_id && empty( $entry['alerted_at'] ) ) {
				// La alerta se marca DESPUÉS de emitirla: si un canal falla y el procesamiento se reintenta, se vuelve a emitir (no se pierde).
				do_action( 'aralia_alert', 'duplicate_charge', 'pedido ' . $order->get_id() );
				$entries[ $i ]['alerted_at'] = gmdate( 'c' );
				$order->update_meta_data( self::META, $entries );
				$order->save();
				return true;
			}
		}
		return false;
	}

	/**
	 * Para quien NO tiene el candado (WP-CLI, pruebas, código externo): lo toma, recarga el pedido y registra.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $tx_id    Transacción cobrada de más.
	 * @return bool
	 */
	public static function handle( int $order_id, string $tx_id ): bool {
		if ( $order_id <= 0 || '' === $tx_id ) {
			return false;
		}
		$new = false;
		$ran = OrderLock::run(
			$order_id,
			static function () use ( $order_id, $tx_id, &$new ): void {
				$order = OrderStore::fresh( $order_id );
				if ( $order instanceof \WC_Order ) {
					$new = self::record( $order, $tx_id );
				}
			}
		);
		if ( ! $ran['ok'] ) {
			do_action( 'aralia_alert', 'duplicate_charge', 'pedido ' . $order_id . ' sin registrar transaccion ' . substr( preg_replace( '/[^A-Za-z0-9_.-]/', '', $tx_id ) ?? '', 0, 64 ) ); // Mejor un aviso repetido que ninguno.
		}
		return $new;
	}

	/**
	 * ¿Esta transacción está registrada como cobro de más (sin resolver o resuelta)?
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $tx_id Transacción.
	 * @return bool
	 */
	public static function is_extra( \WC_Order $order, string $tx_id ): bool {
		return self::has( self::entries( $order ), substr( $tx_id, 0, 64 ) );
	}

	/**
	 * Cobros de más registrados en el pedido.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<int,array{tx_id:string,at:string,alerted_at?:string,resolved_at?:string,resolution?:string}>
	 */
	public static function for_order( \WC_Order $order ): array {
		return self::entries( $order );
	}

	/**
	 * ¿Tiene cobros de más sin resolver?
	 *
	 * @param \WC_Order $order Pedido.
	 * @return bool
	 */
	public static function has_open( \WC_Order $order ): bool {
		foreach ( self::entries( $order ) as $entry ) {
			if ( empty( $entry['resolved_at'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Marca un cobro de más como resuelto sobre un pedido que quien llama ya tiene bloqueado. Solo deja constancia: no toca dinero ni estado.
	 *
	 * @param \WC_Order $order      Pedido recargado, bajo el candado de quien llama.
	 * @param string    $tx_id      Transacción.
	 * @param string    $resolution Qué se hizo (texto breve, sin datos personales).
	 * @return bool False si no existe ese cobro o ya estaba resuelto.
	 */
	public static function resolve_in( \WC_Order $order, string $tx_id, string $resolution ): bool {
		$tx_id   = substr( $tx_id, 0, 64 );
		$entries = self::entries( $order );
		foreach ( $entries as $i => $entry ) {
			if ( $entry['tx_id'] === $tx_id && empty( $entry['resolved_at'] ) ) {
				$entries[ $i ]['resolved_at'] = gmdate( 'c' );
				$entries[ $i ]['resolution']  = substr( wp_strip_all_tags( $resolution ), 0, 200 );
				$order->update_meta_data( self::META, $entries );
				$order->add_order_note( 'Doble cobro de la transacción ' . $tx_id . ' resuelto: ' . $entries[ $i ]['resolution'] );
				$order->save();
				return true;
			}
		}
		return false;
	}

	/**
	 * Igual que `resolve_in` pero tomando el candado (WP-CLI: ver el runbook).
	 *
	 * @param int    $order_id   Pedido.
	 * @param string $tx_id      Transacción.
	 * @param string $resolution Qué se hizo.
	 * @return bool False si no existe, ya estaba resuelto o no se pudo tomar el candado.
	 */
	public static function resolve( int $order_id, string $tx_id, string $resolution ): bool {
		$done = false;
		$ran  = OrderLock::run(
			$order_id,
			static function () use ( $order_id, $tx_id, $resolution, &$done ): void {
				$order = OrderStore::fresh( $order_id );
				if ( $order instanceof \WC_Order ) {
					$done = self::resolve_in( $order, $tx_id, $resolution );
				}
			}
		);
		return $ran['ok'] && $done;
	}

	/**
	 * Lista saneada.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<int,array{tx_id:string,at:string,alerted_at?:string,resolved_at?:string,resolution?:string}>
	 */
	private static function entries( \WC_Order $order ): array {
		$raw = $order->get_meta( self::META, true );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['tx_id'] ) && is_string( $entry['tx_id'] ) && '' !== $entry['tx_id'] ) {
				$out[] = $entry + array( 'at' => '' );
			}
		}
		return $out;
	}

	/**
	 * ¿Ya está esta transacción en la lista?
	 *
	 * @param array<int,array<string,mixed>> $entries Lista.
	 * @param string                         $tx_id   Transacción (ya truncada).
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
