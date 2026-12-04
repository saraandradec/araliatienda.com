<?php
/**
 * Identificadores de analítica opcionales en un pedido.
 *
 * @package Aralia
 */

namespace Aralia\Analytics;

defined( 'ABSPATH' ) || exit;

final class OrderAttribution {

	public const META = '_ara_analytics_attribution';

	/** Registra la captura en el checkout de bloques. */
	public static function register(): void {
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'capture' ), 20 );
	}

	/**
	 * Guarda identificadores válidos si hay permiso. WooCommerce persiste el pedido.
	 *
	 * @param \WC_Order $order Pedido del checkout.
	 */
	public static function capture( \WC_Order $order ): void {
		$attribution = self::current();
		if ( $attribution ) {
			$order->update_meta_data( self::META, $attribution );
		} else {
			$order->delete_meta_data( self::META );
		}
	}

	/**
	 * Identificadores consentidos de esta petición.
	 *
	 * @return array<string,string>
	 */
	public static function current(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cookies de atribución validadas abajo por formato; WooCommerce autentica la petición.
		$choice = wp_unslash( $_COOKIE[ Browser::COOKIE ] ?? '' );
		$ga     = wp_unslash( $_COOKIE['_ga'] ?? '' );
		$fbp    = wp_unslash( $_COOKIE['_fbp'] ?? '' );
		$fbc    = wp_unslash( $_COOKIE['_fbc'] ?? '' );
		// phpcs:enable
		$attribution = array();
		if ( 'allow' === $choice ) {
			if ( is_string( $ga ) && preg_match( '/^GA[0-9]+\.[0-9]+\.([0-9]{1,20}\.[0-9]{1,20})$/D', $ga, $matches ) ) {
				$attribution['client_id'] = $matches[1];
			}
			if ( is_string( $fbp ) && preg_match( '/^fb\.[0-9]{1,3}\.[0-9]{13}\.[0-9]{1,32}$/D', $fbp ) ) {
				$attribution['fbp'] = $fbp;
			}
			if ( is_string( $fbc ) && preg_match( '/^fb\.[0-9]{1,3}\.[0-9]{13}\.[A-Za-z0-9_-]{1,220}$/D', $fbc ) ) {
				$attribution['fbc'] = $fbc;
			}
		}
		return $attribution;
	}

	/** Elimina identificadores de pedidos anteriores a 90 días en el almacenamiento HPOS. */
	public static function purge(): int {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) || ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return 0;
		}
		$orders = wc_get_orders(
			array(
				'limit'        => 500,
				'date_created' => '<' . ( time() - 90 * DAY_IN_SECONDS ),
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Purga diaria y limitada.
					array(
						'key'     => self::META,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		foreach ( $orders as $order ) {
			if ( $order instanceof \WC_Order ) {
				$order->delete_meta_data( self::META );
				$order->save_meta_data();
			}
		}
		return count( $orders );
	}
}
