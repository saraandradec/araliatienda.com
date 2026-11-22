<?php
/**
 * Rechazo en el servidor de una pieza que depende del tono sin tono (T079, FR-019, SC-003).
 *
 * @package Aralia
 */

namespace Aralia\Tone;

defined( 'ABSPATH' ) || exit;

/**
 * El selector del navegador es una ayuda; la regla vive aquí. Se aplica en las tres entradas: agregar con el carrito clásico, agregar con la Store
 * API (carrito lateral y bloques) y la revisión del carrito y del checkout (una línea que ya estuviera en una sesión vieja, o una variación que perdió
 * su tono, no puede pagarse). No toca las piezas que no dependen del tono.
 */
final class CartGuard {

	/**
	 * Engancha las tres entradas.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'validate_add' ), 10, 4 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', array( self::class, 'validate_store_api_add' ), 10, 1 );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check_cart' ), 10, 0 );
		add_action( 'woocommerce_store_api_cart_errors', array( self::class, 'cart_errors' ), 10, 2 );
	}

	/**
	 * Carrito clásico: agregar.
	 *
	 * @param mixed $passed       Resultado de las validaciones previas.
	 * @param mixed $product_id   Producto.
	 * @param mixed $quantity     Cantidad.
	 * @param mixed $variation_id Variación.
	 * @return bool
	 */
	public static function validate_add( $passed, $product_id = 0, $quantity = 1, $variation_id = 0 ): bool {
		unset( $quantity );
		if ( ! $passed ) {
			return false;
		}
		// Un producto que no se puede comprar (borrador, privado) recibe el error normal de WooCommerce: esta regla no revela de él nada más.
		$parent_id = (int) wp_get_post_parent_id( (int) $product_id ); // 0 si no es una variación: `get_post_status( 0 )` caería al `$post` global.
		if ( 'publish' !== get_post_status( (int) $product_id ) && ( $parent_id <= 0 || 'publish' !== get_post_status( $parent_id ) ) ) {
			return true;
		}
		if ( ToneRules::REQUIRED === ToneRules::evaluate( ToneRules::facts_for_ids( (int) $product_id, (int) $variation_id ) ) ) {
			// La Store API repite la validación con su propia excepción: aquí no se deja un aviso en la sesión de quien la llama por REST.
			if ( ! ( function_exists( 'WC' ) && WC()->is_rest_api_request() ) ) {
				wc_add_notice( ToneRules::MESSAGE, 'error' );
			}
			return false;
		}
		return true;
	}

	/**
	 * Store API: agregar. `$product` es la variación ya resuelta, o el producto si no se eligió ninguna.
	 *
	 * @param mixed $product Producto o variación.
	 * @return void
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException Si la pieza depende del tono y no lo trae.
	 */
	public static function validate_store_api_add( $product ): void {
		if ( $product instanceof \WC_Product && ToneRules::REQUIRED === ToneRules::evaluate( ToneRules::facts_for( $product ) ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'aralia_tone_required', esc_html( ToneRules::MESSAGE ), 400 );
		}
	}

	/**
	 * Carrito clásico y checkout clásico: revisión de las líneas. Un aviso por pieza (con su nombre) y sin duplicarse si la revisión corre dos veces.
	 *
	 * @return void
	 */
	public static function check_cart(): void {
		$cart = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		foreach ( $cart ? $cart->get_cart() : array() as $item ) {
			if ( self::line_lacks_tone( $item ) ) {
				$message = self::review_message( $item );
				if ( ! wc_has_notice( $message, 'error' ) ) {
					wc_add_notice( $message, 'error' );
				}
			}
		}
	}

	/**
	 * Store API: carrito y checkout de bloques. El error lleva la clave de la línea para que el carrito lateral la marque.
	 *
	 * @param mixed $errors Errores acumulados (`WP_Error`).
	 * @param mixed $cart   Carrito (`WC_Cart`).
	 * @return void
	 */
	public static function cart_errors( $errors, $cart = null ): void {
		$cart = $cart instanceof \WC_Cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );
		if ( ! $errors instanceof \WP_Error || ! $cart instanceof \WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( self::line_lacks_tone( $item ) ) {
				$errors->add( 'aralia_tone_required', self::review_message( $item ), array( 'cart_item_key' => (string) $key ) );
			}
		}
	}

	/**
	 * Mensaje de revisión con el nombre de la pieza (escapado).
	 *
	 * @param mixed $item Línea del carrito.
	 * @return string
	 */
	private static function review_message( $item ): string {
		$product = is_array( $item ) && isset( $item['data'] ) && $item['data'] instanceof \WC_Product ? $item['data'] : null;
		$name    = $product ? wp_strip_all_tags( $product->get_name() ) : '';
		return '' !== $name ? sprintf( 'Elige el tono de «%s» para continuar.', esc_html( $name ) ) : 'Elige el tono de tu pieza para continuar.';
	}

	/**
	 * ¿Esta línea del carrito depende del tono y no lo trae?
	 *
	 * @param mixed $item Línea del carrito.
	 * @return bool
	 */
	private static function line_lacks_tone( $item ): bool {
		if ( ! is_array( $item ) ) {
			return false;
		}
		return ToneRules::REQUIRED === ToneRules::evaluate( ToneRules::facts_for_ids( (int) ( $item['product_id'] ?? 0 ), (int) ( $item['variation_id'] ?? 0 ) ) );
	}
}
