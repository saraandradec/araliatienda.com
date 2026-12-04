<?php
/**
 * Reglas del carrito (T086, FR-045, R-12, data-model §2): precio del catálogo, tope de unidades iguales, sesión de 30 días y límite de cupones.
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
 * 1. **Precio fijado por el servidor**: antes de calcular totales, el PRECIO DE CADA LÍNEA vuelve al vigente de su producto o variación en la base de datos
 *    (nada que traiga la línea, un plugin o la Store API lo cambia). Hoy es el precio de catálogo; con los sets (T105, ADR-001) será el de catálogo más su
 *    parte del ajuste del grupo, calculada también aquí en el servidor (nunca un cargo aparte). Los cupones se calculan después y no chocan.
 * 2. **Tope de unidades iguales** (`AbuseLimits::MAX_UNITS_PER_LINE`, 3): se cuenta por PIEZA (producto + variación) sumando todas sus líneas, al
 *    agregar, al cambiar la cantidad, en el límite que ve la Store API y al revisar el carrito y el checkout.
 * 3. **Sesión de invitada de 30 días** (FR-045), renovada con el uso (una vez al día como mucho); las clientas con cuenta conservan la de WooCommerce.
 * 4. **Intentos de código de descuento** (`AbuseLimits::coupon_attempt`): cada POST que aplica un cupón cuenta —Store API (`apply-coupon` y `coupons`, con o
 *    sin versión, también en batch), `wc-ajax`, `admin-ajax` y el formulario clásico del carrito— y al pasar el tope se rechaza. El desafío de Turnstile
 *    del intento llega con el carrito lateral (T088).
 */
final class CartRules {

	public const SESSION_DAYS      = 30;
	public const MESSAGE_MAX_UNITS = 'Puedes llevar hasta %d unidades iguales por pedido.';
	public const MESSAGE_COUPONS   = 'Demasiados intentos con códigos de descuento. Inténtalo de nuevo en un rato.';
	public const COUPON_ACTION     = 'cart-coupon';
	public const COUPON_ROUTES     = '#^/wc/store(?:/v\d+)?/cart/(?:apply-coupon|coupons)/?$#';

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
		// Todas las entradas que aplican un cupón.
		add_filter( 'rest_request_before_callbacks', array( self::class, 'limit_coupon_requests' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'add_retry_after' ), 10, 1 );
		add_action( 'wc_ajax_apply_coupon', array( self::class, 'limit_coupon_ajax' ), 1, 0 );
		add_action( 'wp_ajax_nopriv_woocommerce_apply_coupon', array( self::class, 'limit_coupon_ajax' ), 1, 0 );
		add_action( 'wp_ajax_woocommerce_apply_coupon', array( self::class, 'limit_coupon_ajax' ), 1, 0 );
		add_action( 'wp_loaded', array( self::class, 'limit_coupon_form' ), 10, 0 ); // WooCommerce lo procesa en `wp_loaded` con prioridad 20.
	}

	/**
	 * Filtros de la SESIÓN de invitada y de su cookie. Se enganchan al arrancar el plugin (`plugins_loaded`), NO en `init`: WooCommerce inicia la sesión y
	 * calcula su caducidad en `init` con prioridad 0, antes de que `register()` (`init` 1) exista; si no, la cookie saldría con los 48 h por defecto.
	 *
	 * @return void
	 */
	public static function register_session_filters(): void {
		add_filter( 'wc_session_expiration', array( self::class, 'session_expiration' ), 99, 1 );
		add_filter( 'wc_session_expiring', array( self::class, 'session_expiring' ), 99, 1 );
		add_filter( 'woocommerce_set_cookie_options', array( self::class, 'cookie_options' ), 99, 2 );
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
	 * @param int $quantity Cantidad de la pieza.
	 * @return bool
	 */
	public static function exceeds_limit( int $quantity ): bool {
		return $quantity > AbuseLimits::MAX_UNITS_PER_LINE;
	}

	/**
	 * Cantidad total de cada pieza (producto + variación) sumando todas sus líneas.
	 *
	 * @param array<int|string,mixed> $lines Líneas del carrito.
	 * @return array<string,int> Clave `producto:variación` => unidades.
	 */
	public static function piece_quantities( array $lines ): array {
		$totals = array();
		foreach ( $lines as $line ) {
			if ( is_array( $line ) ) {
				$key            = self::piece_key( $line );
				$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + max( 0, (int) ( $line['quantity'] ?? 0 ) );
			}
		}
		return $totals;
	}

	/**
	 * Clave de la pieza de una línea (la variación cuenta como pieza propia: cada tono es otra pieza).
	 *
	 * @param array<string,mixed> $line Línea.
	 * @return string
	 */
	private static function piece_key( array $line ): string {
		return (int) ( $line['product_id'] ?? 0 ) . ':' . (int) ( $line['variation_id'] ?? 0 );
	}

	/**
	 * Cada línea recupera el precio del catálogo (el de la base de datos). Un producto sin precio queda sin precio: no es comprable.
	 *
	 * @param mixed $cart Carrito.
	 * @return void
	 */
	public static function catalog_prices( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$groups = array();
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( ! isset( $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
				continue;
			}
			$id      = (int) ( $item['variation_id'] ?? 0 ) > 0 ? (int) $item['variation_id'] : (int) ( $item['product_id'] ?? 0 );
			$catalog = $id > 0 ? wc_get_product( $id ) : null;
			if ( $catalog instanceof \WC_Product ) {
				$item['data']->set_price( $catalog->get_price( 'edit' ) ); // '' si no tiene precio: la línea deja de ser comprable en vez de conservar uno ajeno.
			}
			if ( ! empty( $item['_ara_group_id'] ) && ! empty( $item['_ara_group_adjustment'] ) && ! empty( $item['_ara_group_pieces'] ) ) {
				$groups[ $item['_ara_group_id'] ][ $key ] = $item;
			}
		}
		foreach ( $groups as $items ) {
			self::price_group( $items );
		}
	}

	/**
	 * Reparte el ajuste guardado al agregar, según la composición que aún queda.
	 *
	 * @param array<string,array<string,mixed>> $items Líneas pertenecientes al grupo.
	 */
	private static function price_group( array $items ): void {
		$first    = reset( $items );
		$original = 0;
		foreach ( $first['_ara_group_pieces'] as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || '' === $product->get_price() ) {
				return;
			}
			$original += (int) round( (float) $product->get_price() );
		}
		$prices        = array();
		$remaining_set = 0;
		foreach ( $items as $key => $line ) {
			$unit           = (int) round( (float) $line['data']->get_price() );
			$remaining_set += $unit;
			$prices[ $key ] = $unit * (int) $line['quantity'];
		}
		$remaining  = array_sum( $prices );
		$adjustment = (int) $first['_ara_group_adjustment'];
		if ( $original > 0 && $remaining_set < $original ) {
			$adjustment = (int) ( $adjustment * $remaining_set / $original );
		}
		$quote = \Aralia\Sets\Pricing::quote( $prices, max( -$remaining, $adjustment ) );
		foreach ( $items as $key => $line ) {
			$line['data']->set_price( $quote['lines'][ $key ] / max( 1, (int) $line['quantity'] ) );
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
	 * Agregar: la suma con lo que ya hay de esa pieza no pasa del tope. El aviso se deja SIEMPRE: la Store API lo convierte en su error legible.
	 *
	 * @param mixed $passed       Resultado de las validaciones previas.
	 * @param mixed $product_id   Producto (o una variación, en `?add-to-cart=` y `wc-ajax=add_to_cart`).
	 * @param mixed $quantity     Cantidad que se agrega.
	 * @param mixed $variation_id Variación.
	 * @return bool
	 */
	public static function validate_add( $passed, $product_id = 0, $quantity = 1, $variation_id = 0 ): bool {
		if ( ! $passed ) {
			return false;
		}
		$product_id   = (int) $product_id;
		$variation_id = (int) $variation_id;
		if ( $product_id > 0 && 0 === $variation_id && 'product_variation' === get_post_type( $product_id ) ) {
			$variation_id = $product_id; // Esas entradas mandan el id de la variación como producto.
			$product_id   = (int) wp_get_post_parent_id( $variation_id );
		}
		$cart     = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		$existing = self::piece_quantities( $cart ? $cart->get_cart() : array() )[ $product_id . ':' . $variation_id ] ?? 0;
		if ( self::exceeds_limit( $existing + max( 0, (int) $quantity ) ) ) {
			wc_add_notice( sprintf( self::MESSAGE_MAX_UNITS, AbuseLimits::MAX_UNITS_PER_LINE ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Cambiar la cantidad de una línea: con las otras líneas de la misma pieza no pasa del tope.
	 *
	 * @param mixed $passed   Resultado previo.
	 * @param mixed $key      Clave de la línea.
	 * @param mixed $values   Línea.
	 * @param mixed $quantity Cantidad nueva.
	 * @return bool
	 */
	public static function validate_update( $passed, $key = '', $values = array(), $quantity = 1 ): bool {
		if ( ! $passed ) {
			return false;
		}
		$others = 0;
		$cart   = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		if ( $cart && is_array( $values ) && isset( $values['product_id'] ) ) {
			$mine = self::piece_key( $values );
			foreach ( $cart->get_cart() as $line_key => $line ) {
				if ( (string) $line_key !== (string) $key && self::piece_key( $line ) === $mine ) {
					$others += (int) ( $line['quantity'] ?? 0 );
				}
			}
		}
		if ( self::exceeds_limit( $others + (int) $quantity ) ) {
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
		if ( $cart && array() !== self::lines_over_limit( $cart->get_cart() ) && ! wc_has_notice( $message, 'error' ) ) {
			wc_add_notice( $message, 'error' );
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
		foreach ( self::lines_over_limit( $cart->get_cart() ) as $key ) {
			$errors->add( 'aralia_max_units', sprintf( self::MESSAGE_MAX_UNITS, AbuseLimits::MAX_UNITS_PER_LINE ), array( 'cart_item_key' => (string) $key ) );
		}
	}

	/**
	 * Claves de las líneas cuya pieza (suma de todas sus líneas) pasa del tope.
	 *
	 * @param array<int|string,mixed> $lines Líneas.
	 * @return string[]
	 */
	private static function lines_over_limit( array $lines ): array {
		$totals = self::piece_quantities( $lines );
		$over   = array();
		foreach ( $lines as $key => $line ) {
			if ( is_array( $line ) && self::exceeds_limit( $totals[ self::piece_key( $line ) ] ?? 0 ) ) {
				$over[] = (string) $key;
			}
		}
		return $over;
	}

	/**
	 * Duración de la sesión: 30 días para invitadas. Las clientas con cuenta conservan la de WooCommerce (menos datos guardados por más tiempo).
	 *
	 * @param mixed $seconds Valor de WooCommerce.
	 * @return int
	 */
	public static function session_expiration( $seconds ): int {
		return is_user_logged_in() ? (int) $seconds : self::SESSION_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Desde cuándo se renueva la sesión con el uso: pasado un día se extiende otros 30 (la visita más reciente cuenta, no la primera).
	 *
	 * @param mixed $seconds Valor de WooCommerce.
	 * @return int
	 */
	public static function session_expiring( $seconds ): int {
		return is_user_logged_in() ? (int) $seconds : DAY_IN_SECONDS;
	}

	/**
	 * Las cookies de WooCommerce (sesión incluida, que ahora dura 30 días) llevan `SameSite=Lax` explícito.
	 *
	 * @param mixed $options Opciones de `setcookie`.
	 * @param mixed $name    Nombre.
	 * @return array<string,mixed>
	 */
	public static function cookie_options( $options, $name = '' ): array {
		$options = is_array( $options ) ? $options : array();
		if ( is_string( $name ) && 0 === strpos( $name, 'wp_woocommerce_session_' ) ) {
			$options['samesite'] = 'Lax';
		}
		return $options;
	}

	/**
	 * Store API: cada POST que aplica un cupón cuenta como un intento (`apply-coupon` y `coupons`, con o sin versión, sin distinguir mayúsculas).
	 *
	 * @param mixed $response Respuesta previa.
	 * @param mixed $handler  Manejador de la ruta.
	 * @param mixed $request  Petición.
	 * @return mixed `WP_Error` 429 si se pasó el tope; el valor recibido si no.
	 */
	public static function limit_coupon_requests( $response, $handler = null, $request = null ) {
		unset( $handler );
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || 1 !== preg_match( self::COUPON_ROUTES, strtolower( $request->get_route() ) ) ) {
			return $response;
		}
		$abuse   = self::$abuse_factory ? ( self::$abuse_factory )() : null;
		$session = self::valid_session_id();
		$key     = self::coupon_site_key();
		$ip      = ClientIp::get();
		$token   = $request->get_header( 'X-Aralia-Coupon-Challenge' ) ?? '';
		$result  = $abuse instanceof AbuseLimits ? $abuse->coupon_attempt(
			$session,
			$ip,
			static fn(): bool => '' !== $key && '' !== $token && strlen( $token ) <= 2048
				&& false !== wp_verify_nonce( (string) $request->get_header( 'Nonce' ), 'wc_store_api' )
				&& ! empty( ( new \Aralia\Security\Turnstile() )->verify( $token, $ip, null, self::COUPON_ACTION )['success'] )
		) : array();
		if ( ! empty( $result['allowed'] ) ) {
			return $response;
		}
		if ( '' !== $key && '' !== $session && ! empty( $result['ip_limited'] ) ) {
			return new \WP_Error( 'aralia_coupon_challenge', 'Completa la verificación para volver a intentar el código.', array( 'status' => 403 ) );
		}
		return new \WP_Error( 'aralia_coupon_rate_limited', self::MESSAGE_COUPONS, array( 'status' => 429 ) );
	}

	/** Clave pública si Turnstile está configurado en el servidor. */
	public static function coupon_site_key(): string {
		$site   = defined( 'ARALIA_TURNSTILE_SITE_KEY' ) ? (string) constant( 'ARALIA_TURNSTILE_SITE_KEY' ) : '';
		$secret = defined( 'ARALIA_TURNSTILE_SECRET_KEY' ) ? (string) constant( 'ARALIA_TURNSTILE_SECRET_KEY' ) : '';
		return '' !== $secret ? $site : '';
	}

	/**
	 * Añade `Retry-After` al 429 de los cupones (contracts/rest-api.md).
	 *
	 * @param mixed $result Respuesta.
	 * @return mixed
	 */
	public static function add_retry_after( $result ) {
		if ( $result instanceof \WP_REST_Response && is_array( $result->get_data() ) ) {
			$code = $result->get_data()['code'] ?? '';
			if ( 'aralia_coupon_rate_limited' === $code || 'aralia_coupon_challenge' === $code ) {
				$result->header( 'Cache-Control', 'no-store' );
			}
			if ( 429 === $result->get_status() && 'aralia_coupon_rate_limited' === $code ) {
				$result->header( 'Retry-After', (string) AbuseLimits::WINDOW );
			}
		}
		return $result;
	}

	/**
	 * `wc-ajax=apply_coupon` y `admin-ajax` (carrito clásico): el mismo límite antes de que WooCommerce procese el código. Solo los POST.
	 *
	 * @return void
	 */
	public static function limit_coupon_ajax(): void {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || self::coupon_allowed() ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Solo se compara con una lista fija.
			return;
		}
		// Estas dos entradas las usa el JS del carrito clásico, que solo pinta la respuesta cuando es un éxito: se contesta 200 con el aviso (como hace
		// WooCommerce con un código inválido) y el cupón NO se procesa. El 429 queda para la Store API.
		wc_add_notice( self::MESSAGE_COUPONS, 'error' );
		if ( ! headers_sent() ) {
			header( 'Retry-After: ' . AbuseLimits::WINDOW );
		}
		echo wc_print_notices( true ); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML de avisos de WooCommerce, ya escapado.
		wp_die();
	}

	/**
	 * Formulario clásico del carrito: WooCommerce aplica `coupon_code` con cualquier POST que traiga `apply_coupon`, en cualquier URL y sin nonce. Si
	 * el tope ya pasó, se quita el código del POST para que no se procese.
	 *
	 * @return void
	 */
	public static function limit_coupon_form(): void {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || empty( $_POST['apply_coupon'] ) || empty( $_POST['coupon_code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
			return;
		}
		if ( ! self::coupon_allowed() ) {
			unset( $_POST['apply_coupon'], $_POST['coupon_code'] ); // phpcs:ignore WordPress.Security.NonceVerification
			wc_add_notice( self::MESSAGE_COUPONS, 'error' );
		}
	}

	/**
	 * Cuenta un intento y dice si cabe en el tope (falla cerrado: sin llaves de privacidad no se aplican cupones). Sin cookie de sesión solo cuenta la IP.
	 *
	 * @return bool
	 */
	private static function coupon_allowed(): bool {
		$abuse = self::$abuse_factory ? ( self::$abuse_factory )() : null;
		if ( ! $abuse instanceof AbuseLimits ) {
			return false;
		}
		$result = $abuse->coupon_attempt( self::valid_session_id(), ClientIp::get() );
		return (bool) $result['allowed'];
	}

	/**
	 * Identificador de la sesión de WooCommerce de ESTA petición, solo si es válido: la cookie con su firma verificada (la misma comprobación que hace
	 * WooCommerce) o el `Cart-Token` de la Store API con su firma válida. `WC()->session` no sirve aquí: en REST el carrito se carga DESPUÉS de este
	 * filtro y `has_session()` da verdadero con una cookie falsa. '' si no hay una sesión válida.
	 *
	 * @return string
	 */
	public static function valid_session_id(): string {
		$customer = \Aralia\Rest\OrderAccess::session_customer_id();
		if ( null !== $customer && '' !== $customer ) {
			return $customer;
		}
		$token = class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Utilities\\CartTokenUtils' ) ? \Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils::get_request_cart_token() : '';
		if ( '' !== $token ) {
			$user = (string) ( \Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils::get_cart_token_payload( $token )['user_id'] ?? '' );
			if ( '' !== $user ) {
				return $user;
			}
		}
		return '';
	}
}
