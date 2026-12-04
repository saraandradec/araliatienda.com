<?php
/**
 * Oferta de cuenta opcional tras la compra de una invitada (T092).
 *
 * @package Aralia
 */

namespace Aralia\Checkout;

use Aralia\Orders\Statuses;
use Aralia\Rest\OrderAccess;

defined( 'ABSPATH' ) || exit;

final class PostPurchaseAccount {

	/** Usa el formulario de WooCommerce y su carrito persistente para usuarias registradas. */
	public static function register(): void {
		add_shortcode( 'aralia_post_purchase_account', array( self::class, 'render' ) );
	}

	/** Solo la sesión de una invitada con compra pagada puede ver el formulario. */
	public static function render(): string {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() || is_user_logged_in() ) {
			return '';
		}
		$id = absint( get_query_var( 'order-received' ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Clave de la URL de confirmación de WooCommerce; su formulario comprueba su propio nonce.
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! $id || '' === $key ) {
			return '';
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order || ! self::eligible( $order, $key ) ) {
			return '';
		}

		$enable = static fn(): string => 'yes';
		add_filter( 'pre_option_woocommerce_enable_delayed_account_creation', $enable );
		try {
			return do_blocks(
				'<!-- wp:woocommerce/order-confirmation-create-account -->'
				. '<div class="wp-block-woocommerce-order-confirmation-create-account"><h2>' . esc_html__( 'Crea una cuenta si quieres guardar tus compras', 'aralia' ) . '</h2>'
				. '<p>' . esc_html__( 'Con tu cuenta podrás consultar tus pedidos y recuperar tu carrito al iniciar sesión.', 'aralia' ) . '</p></div>'
				. '<!-- /wp:woocommerce/order-confirmation-create-account -->'
			);
		} finally {
			remove_filter( 'pre_option_woocommerce_enable_delayed_account_creation', $enable );
		}
	}

	/**
	 * @param \WC_Order $order Pedido.
	 * @param string    $key Clave recibida.
	 */
	public static function eligible( \WC_Order $order, string $key ): bool {
		return '' !== $key && ! $order->get_customer_id() && in_array( $order->get_status(), Statuses::PAID, true )
			&& hash_equals( $order->get_order_key(), $key ) && OrderAccess::same_session( $order );
	}
}
