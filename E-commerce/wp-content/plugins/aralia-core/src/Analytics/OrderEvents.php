<?php
/**
 * Conversiones del checkout emitidas desde Action Scheduler.
 *
 * @package Aralia
 */

namespace Aralia\Analytics;

defined( 'ABSPATH' ) || exit;

final class OrderEvents {

	public const HOOK = 'aralia_send_order_analytics';

	private const META_EVENTS = array(
		'begin_checkout'   => 'InitiateCheckout',
		'gift_mode_on'     => 'gift_mode_on',
		'add_payment_info' => 'AddPaymentInfo',
		'purchase'         => 'Purchase',
	);

	/** Registra puntos de entrada y el trabajador asíncrono. */
	public static function register(): void {
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'checkout' ) );
		add_action( 'aralia_payment_attempt_verified_hint', array( self::class, 'payment_info' ) );
		add_action( 'woocommerce_payment_complete', array( self::class, 'paid' ) );
		add_action( self::HOOK, array( self::class, 'send' ), 10, 2 );
	}

	/**
	 * Registra el paso de checkout procesado por WooCommerce.
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function checkout( \WC_Order $order ): void {
		self::enqueue( $order, 'begin_checkout' );
		if ( self::is_gift( $order ) ) {
			self::enqueue( $order, 'gift_mode_on' );
		}
	}

	/**
	 * @param \WC_Order $order Pedido.
	 */
	private static function is_gift( \WC_Order $order ): bool {
		return (bool) $order->get_meta( '_wc_other/aralia/is-gift' ) && (bool) $order->get_meta( '_wc_other/aralia/gift-auth' );
	}

	/**
	 * Registra un intento vinculado al pedido por Wompi.
	 *
	 * @param int $order_id Pedido.
	 */
	public static function payment_info( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			self::enqueue( $order, 'add_payment_info' );
		}
	}

	/**
	 * Registra una compra al completarse el pago autorizado por la máquina de estados.
	 *
	 * @param int $order_id Pedido.
	 */
	public static function paid( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && $order->get_date_paid() ) {
			if ( (float) $order->get_total() > 0 ) {
				self::enqueue( $order, 'add_payment_info' );
			}
			self::enqueue( $order, 'purchase' );
		}
	}

	/**
	 * Encola solo pedidos con atribución consentida.
	 *
	 * @param \WC_Order $order Pedido.
	 * @param string    $event Evento.
	 */
	private static function enqueue( \WC_Order $order, string $event ): void {
		if ( function_exists( 'as_enqueue_async_action' ) && $order->get_meta( OrderAttribution::META, true ) ) {
			as_enqueue_async_action( self::HOOK, array( $order->get_id(), $event ), 'aralia', true );
		}
	}

	/**
	 * Arma y entrega los eventos sin datos de facturación ni enlaces privados.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $event Evento de la lista permitida.
	 */
	public static function send( int $order_id, string $event ): void {
		if ( ! isset( self::META_EVENTS[ $event ] ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ( 'purchase' === $event && ! $order->get_date_paid() ) ) {
			return;
		}
		$attribution = $order->get_meta( OrderAttribution::META, true );
		if ( ! is_array( $attribution ) || ! $attribution ) {
			return;
		}
		$gift = 'gift_mode_on' === $event;
		if ( $gift && ! self::is_gift( $order ) ) {
			return;
		}
		$event_id = $gift ? 'ara-' . $order_id . '-gift' : substr( hash_hmac( 'sha256', $event . '|' . $order_id, wp_salt( 'auth' ) ), 0, 32 );
		$items    = array();
		foreach ( $gift ? array() : $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$items[] = array(
					'item_id'  => (string) ( $item->get_variation_id() > 0 ? $item->get_variation_id() : $item->get_product_id() ),
					'quantity' => $item->get_quantity(),
					'price'    => (float) $order->get_item_total( $item ),
				);
			}
		}
		$values = array(
			'currency' => $order->get_currency(),
			'value'    => (float) $order->get_total(),
		);
		$ga_id  = self::setting( 'ARALIA_GA4_MEASUREMENT_ID' );
		$secret = self::setting( 'ARALIA_GA4_MP_API_SECRET' );
		if ( ! empty( $attribution['client_id'] ) && '' !== $ga_id && '' !== $secret ) {
			$params = array(
				'currency' => $values['currency'],
				'value'    => array_sum( array_map( static fn( array $item ): float => $item['price'] * $item['quantity'], $items ) ),
				'event_id' => $event_id,
				'items'    => $items,
			);
			if ( 'purchase' === $event ) {
				$params['transaction_id'] = $event_id;
				$params['tax']            = (float) $order->get_total_tax();
				$params['shipping']       = (float) $order->get_shipping_total();
			}
			self::deliver(
				$order,
				'ga4_' . $event,
				add_query_arg(
					array(
						'measurement_id' => $ga_id,
						'api_secret'     => $secret,
					),
					'https://www.google-analytics.com/mp/collect'
				),
				array(
					'client_id' => $attribution['client_id'],
					'events'    => array(
						array(
							'name'   => $event,
							'params' => $gift ? array( 'event_id' => $event_id ) : $params,
						),
					),
				)
			);
		}
		$pixel = self::setting( 'ARALIA_META_PIXEL_ID' );
		$token = self::setting( 'ARALIA_META_CAPI_TOKEN' );
		$user  = array_intersect_key( $attribution, array_flip( array( 'fbp', 'fbc' ) ) );
		if ( $user && '' !== $token && preg_match( '/^[0-9]{5,24}$/D', $pixel ) && '' !== $order->get_customer_user_agent() ) {
			$user['client_user_agent'] = substr( $order->get_customer_user_agent(), 0, 512 );
			self::deliver(
				$order,
				'meta_' . $event,
				'https://graph.facebook.com/v25.0/' . $pixel . '/events',
				array(
					'data' => array(
						array(
							'event_name'       => self::META_EVENTS[ $event ],
							'event_time'       => time(),
							'event_id'         => $event_id,
							'action_source'    => 'website',
							'event_source_url' => strtok( wc_get_checkout_url(), '?#' ),
							'user_data'        => $user,
						) + ( $gift ? array() : array( 'custom_data' => $values + array( 'content_ids' => array_column( $items, 'item_id' ) ) ) ),
					),
				),
				array( 'Authorization' => 'Bearer ' . $token )
			);
		}
	}

	/**
	 * Hace un solo intento por proveedor y evento. Un timeout puede representar entrega.
	 *
	 * @param \WC_Order          $order Pedido.
	 * @param string             $key Proveedor y evento.
	 * @param string             $url Destino fijo.
	 * @param array<string,mixed> $payload Datos permitidos.
	 * @param array<string,string> $headers Encabezados.
	 */
	private static function deliver( \WC_Order $order, string $key, string $url, array $payload, array $headers = array() ): void {
		$meta  = '_ara_analytics_attempt_' . $key;
		$claim = 'aralia_analytics_claim_' . $order->get_id() . '_' . $key;
		if ( $order->get_meta( $meta, true ) || ! add_option( $claim, '1', '', false ) ) {
			return;
		}
		try {
			$fresh = wc_get_order( $order->get_id() );
			if ( ! $fresh instanceof \WC_Order || $fresh->get_meta( $meta, true ) || ! $fresh->get_meta( OrderAttribution::META, true ) ) {
				return;
			}
			$fresh->update_meta_data( $meta, 'started' );
			$fresh->save_meta_data();
			$response = wp_remote_post(
				$url,
				array(
					'redirection' => 0,
					'timeout'     => 5,
					'headers'     => $headers + array( 'Content-Type' => 'application/json' ),
					'body'        => wp_json_encode( $payload ),
				)
			);
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$fresh->update_meta_data( $meta, $code >= 200 && $code < 300 ? 'accepted' : 'failed' );
			$fresh->save_meta_data();
		} finally {
			delete_option( $claim );
		}
	}

	/**
	 * Lee una constante de configuración.
	 *
	 * @param string $name Constante.
	 * @return string
	 */
	private static function setting( string $name ): string {
		return defined( $name ) ? (string) constant( $name ) : '';
	}
}
