<?php
/**
 * Reglas del carrito (T086, FR-045, R-12, data-model §2): precio siempre del catálogo, tope de unidades iguales y sesión de 30 días.
 *
 * @package Aralia
 */

namespace Aralia\Cart;

use Aralia\Security\AbuseLimits;
use Aralia\Support\ClientIp;

defined( 'ABSPATH' ) || exit;

/**
 * Cuatro reglas que no dependen del navegador:
 *
 * 1. **Precio del catálogo**: antes de calcular totales, cada línea recupera el precio vigente de su producto o variación. Nada que traiga la línea
 *    (código ajeno, datos del carrito, un plugin) cambia lo que se cobra.
 * 2. **Tope de unidades iguales** (`AbuseLimits::MAX_UNITS_PER_LINE`, 3): se aplica al agregar, al cambiar la cantidad, en el límite que ve la Store API
 *    y al revisar el carrito y el checkout. Es el mismo valor con el que `AbuseLimits::evaluate_checkout` bloquea al crear el pedido.
 * 3. **Sesión de 30 días** para invitadas (FR-45): `wc_session_expiration` y `wc_session_expiring`.
 * 4. **Intentos de código de descuento** (`AbuseLimits::coupon_attempt`): cada aplicación de un cupón por la Store API o por `wc-ajax` cuenta, y al pasar
 *    el tope se rechaza con 429. El desafío de Turnstile del intento llega con el carrito lateral (T088).
 */
final class CartRules {

	public const SESSION_DAYS      = 30;
	public const MESSAGE_MAX_UNITS = 'Puedes llevar hasta %d unidades iguales por pedido.';
	public const MESSAGE_COUPONS   = 'Demasiados intentos con códigos de descuento. Inténtalo de nuevo en un rato.';

	/**
	 * Fábrica de AbuseLimits (null si faltan las llaves de privacidad).
	 *
	 * @var callable|null
	 */
	private static $abuse_factory = null;

	/**
	 * Engancha las reglas.
	 *
	 * @param callable|null $abuse_factory Devuelve AbuseLimits o null.
	 * @return void
	 */
	public static function register( ?callable $abuse_factory = null ): void {
		self::$abuse_factory = $abuse_factory;
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'catalog_prices' ), 99, 1 );
		add_filter( 'woocommerce_quantity_input_max', array( self::class, 'quantity_max' ), 99, 1 ); // También lo lee la Store API (límites de cantidad).
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'validate_add' ), 20, 4 );
		add_filter( 'woocommerce_update_cart_validation', array( self::class, 'validate_update' ), 20, 4 );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check_cart' ), 20, 0 );
		add_action( 'woocommerce_store_api_cart_errors', array( self::class, 'cart_errors' ), 20, 2 );
		add_filter( 'wc_session_expiration', array( self::class, 'session_expiration' ), 99, 1 );
		add_filter( 'wc_session_expiring', array( self::class, 'session_expiring' ), 99, 1 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'limit_coupon_requests' ), 10, 3 );
		add_action( 'wc_ajax_apply_coupon', array( self::class, 'limit_coupon_ajax' ), 1, 0 );
	}

	/**
	 * Fábrica actual de AbuseLimits (para que las pruebas la cambien y la restauren).
	 *
	 * @param callable|null|false $replace Si se pasa (callable o null), reemplaza la fábrica; `false` solo la consulta.
	 * @return callable|null La fábrica anterior.
	 */
	public static function abuse_factory( $replace = false ): ?callable {
		$previous = self::$abuse_factory;
		if ( false !== $replace ) {
			self::$abuse_factory = $replace;
		}
		return $previous;
	}

	/**
	 * Función pura: ¿esta cantidad supera el tope de unidades iguales?
	 *
	 * @param int $quantity Cantidad de la línea.
	 * @return bool
	 */
	public static function exceeds_limit( int $quantity ): bool {
		return $quantity > AbuseLimits::MAX_UNITS_PER_LINE;
	}

	/**
	 * Función pura: cuántas unidades se pueden añadir a una línea que ya tiene `$in_cart`.
	 *
	 * @param int $in_cart Unidades ya en el carrito.
	 * @return int
	 */
	public static function remaining( int $in_cart ): int {
		return max( 0, AbuseLimits::MAX_UNITS_PER_LINE - max( 0, $in_cart ) );
	}

	/**
	 * Cada línea recupera el precio del catálogo.
	 *
	 * @param mixed $cart Carrito.
	 * @return void
	 */
	public static function catalog_prices( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( ! isset( $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
				continue;
			}
			$id      = (int) ( $item['variation_id'] ?? 0 ) > 0 ? (int) $item['variation_id'] : (int) ( $item['product_id'] ?? 0 );
			$catalog = $id > 0 ? wc_get_product( $id ) : null;
			if ( $catalog instanceof \WC_Product && '' !== (string) $catalog->get_price( 'edit' ) ) {
				$item['data']->set_price( $catalog->get_price( 'edit' ) ); // El de la base de datos, no el que traiga el objeto de la línea.
			}
		}
	}

	/**
	 * Límite de cantidad de la ficha y de la Store API.
	 *
	 * @param mixed $max Máximo calculado por WooCommerce (stock...).
	 * @return int|float
	 */
	public static function quantity_max( $max ) {
		$cap = AbuseLimits::MAX_UNITS_PER_LINE;
		return is_numeric( $max ) && (float) $max >= 0 && (float) $max < $cap ? $max : $cap; // -1 (sin límite) y los valores mayores pasan a 3.
	}

	/**
	 * Agregar: la suma con lo que ya hay en la línea no pasa del tope.
	 *
	 * @param mixed $passed       Resultado de las validaciones previas.
	 * @param mixed $product_id   Producto.
	 * @param mixed $quantity     Cantidad que se agrega.
	 * @param mixed $variation_id Variación.
	 * @return bool
	 */
	public static function validate_add( $passed, $product_id = 0, $quantity = 1, $variation_id = 0 ): bool {
		if ( ! $passed ) {
			return false;
		}
		$in_cart = 0;
		$cart    = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		foreach ( $cart ? $cart->get_cart() : array() as $item ) {
			if ( (int) ( $item['product_id'] ?? 0 ) === (int) $product_id && (int) ( $item['variation_id'] ?? 0 ) === (int) $variation_id ) {
				$in_cart += (int) ( $item['quantity'] ?? 0 );
			}
		}
		if ( self::exceeds_limit( $in_cart + max( 0, (int) $quantity ) ) ) {
			if ( ! ( function_exists( 'WC' ) && WC()->is_rest_api_request() ) ) {
				wc_add_notice( sprintf( self::MESSAGE_MAX_UNITS, AbuseLimits::MAX_UNITS_PER_LINE ), 'error' );
			}
			return false;
		}
		return true;
	}

	/**
	 * Cambiar la cantidad de una línea.
	 *
	 * @param mixed $passed   Resultado previo.
	 * @param mixed $key      Clave de la línea.
	 * @param mixed $values   Línea.
	 * @param mixed $quantity Cantidad nueva.
	 * @return bool
	 */
	public static function validate_update( $passed, $key = '', $values = array(), $quantity = 1 ): bool {
		unset( $key, $values );
		if ( ! $passed ) {
			return false;
		}
		if ( self::exceeds_limit( (int) $quantity ) ) {
			wc_add_notice( sprintf( self::MESSAGE_MAX_UNITS, AbuseLimits::MAX_UNITS_PER_LINE ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Revisión del carrito y del checkout clásicos.
	 *
	 * @return void
	 */
	public static function check_cart(): void {
		$cart    = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		$message = sprintf( self::MESSAGE_MAX_UNITS, AbuseLimits::MAX_UNITS_PER_LINE );
		foreach ( $cart ? $cart->get_cart() : array() as $item ) {
			if ( self::exceeds_limit( (int) ( $item['quantity'] ?? 0 ) ) && ! wc_has_notice( $message, 'error' ) ) {
				wc_add_notice( $message, 'error' );
			}
		}
	}

	/**
	 * Revisión del carrito y del checkout de bloques.
	 *
	 * @param mixed $errors Errores acumulados.
	 * @param mixed $cart   Carrito.
	 * @return void
	 */
	public static function cart_errors( $errors, $cart = null ): void {
		$cart = $cart instanceof \WC_Cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );
		if ( ! $errors instanceof \WP_Error || ! $cart instanceof \WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( self::exceeds_limit( (int) ( $item['quantity'] ?? 0 ) ) ) {
				$errors->add( 'aralia_max_units', sprintf( self::MESSAGE_MAX_UNITS, AbuseLimits::MAX_UNITS_PER_LINE ), array( 'cart_item_key' => (string) $key ) );
			}
		}
	}

	/**
	 * Duración de la sesión (30 días).
	 *
	 * @param mixed $seconds Valor de WooCommerce.
	 * @return int
	 */
	public static function session_expiration( $seconds ): int {
		unset( $seconds );
		return self::SESSION_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Cuándo se renueva la sesión: un día antes de vencer (menos que la duración, como exige WooCommerce).
	 *
	 * @param mixed $seconds Valor de WooCommerce.
	 * @return int
	 */
	public static function session_expiring( $seconds ): int {
		unset( $seconds );
		return ( self::SESSION_DAYS - 1 ) * DAY_IN_SECONDS;
	}

	/**
	 * Store API: cada aplicación de un cupón cuenta como un intento.
	 *
	 * @param mixed $response Respuesta previa.
	 * @param mixed $handler  Manejador de la ruta.
	 * @param mixed $request  Petición.
	 * @return mixed `WP_Error` 429 si se pasó el tope; el valor recibido si no.
	 */
	public static function limit_coupon_requests( $response, $handler = null, $request = null ) {
		unset( $handler );
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || 1 !== preg_match( '#^/wc/store/v\d+/cart/apply-coupon/?$#', $request->get_route() ) ) {
			return $response;
		}
		return self::coupon_allowed() ? $response : new \WP_Error( 'aralia_coupon_rate_limited', self::MESSAGE_COUPONS, array( 'status' => 429 ) );
	}

	/**
	 * `wc-ajax=apply_coupon` (carrito clásico): el mismo límite, antes de que WooCommerce procese el código.
	 *
	 * @return void
	 */
	public static function limit_coupon_ajax(): void {
		if ( ! self::coupon_allowed() ) {
			wc_add_notice( self::MESSAGE_COUPONS, 'error' );
			echo wp_kses_post( wc_print_notices( true ) );
			wp_die( '', '', array( 'response' => 429 ) );
		}
	}

	/**
	 * Cuenta un intento y dice si cabe en el tope (falla cerrado: sin llaves de privacidad no se aplican cupones).
	 *
	 * @return bool
	 */
	private static function coupon_allowed(): bool {
		$abuse = self::$abuse_factory ? ( self::$abuse_factory )() : null;
		if ( ! $abuse instanceof AbuseLimits ) {
			return false;
		}
		$session = function_exists( 'WC' ) && WC()->session ? (string) WC()->session->get_customer_id() : '';
		$result  = $abuse->coupon_attempt( $session, ClientIp::get() );
		return (bool) $result['allowed'];
	}
}
