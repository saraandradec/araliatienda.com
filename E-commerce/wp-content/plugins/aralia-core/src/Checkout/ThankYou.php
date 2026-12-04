<?php
/**
 * Confirmación de pedido consultada desde la misma sesión (T091).
 *
 * @package Aralia
 */

namespace Aralia\Checkout;

defined( 'ABSPATH' ) || exit;

final class ThankYou {

	/** Registra el contenido y protege la URL de regreso. */
	public static function register(): void {
		add_shortcode( 'aralia_thank_you', array( self::class, 'render' ) );
		add_action( 'template_redirect', array( self::class, 'headers' ) );
	}

	/** La clave del pedido no debe salir en el encabezado Referer. */
	public static function headers(): void {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() && ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer', true );
		}
	}

	/** Renderiza una confirmación sin datos de contacto ni detalles privados. */
	public static function render(): string {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return '';
		}
		$order = absint( get_query_var( 'order-received' ) );
		wp_enqueue_script( 'aralia-thank-you', plugins_url( 'assets/thank-you.js', ARALIA_CORE_FILE ), array(), ARALIA_CORE_VERSION, true );
		return '<section data-order-confirmation data-order="' . esc_attr( (string) $order ) . '" data-status-url="' . esc_url( rest_url( 'aralia/v1/order-status' ) ) . '">'
			. '<h1>' . esc_html__( 'Gracias por tu pedido', 'aralia' ) . '</h1>'
			. '<p role="status" aria-live="polite">' . esc_html__( 'Revisa tu correo para conocer el estado del pedido.', 'aralia' ) . '</p>'
			. '<button type="button" class="wp-element-button" data-refresh-order hidden>' . esc_html__( 'Consultar estado', 'aralia' ) . '</button>'
			. '</section>';
	}
}
