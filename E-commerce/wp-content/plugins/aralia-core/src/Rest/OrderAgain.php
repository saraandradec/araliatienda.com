<?php
/**
 * POST /aralia/v1/order-again: «Volver a mi carrito» (contracts/rest-api.md §8c, T065).
 *
 * @package Aralia
 */

namespace Aralia\Rest;

use Aralia\Orders\Attempts;
use Aralia\Orders\Expiry;
use Aralia\Orders\OrderLock;
use Aralia\Orders\OrderStore;
use Aralia\Orders\StateMachine;

defined( 'ABSPATH' ) || exit;

/**
 * Para pedidos PROPIOS (clave del pedido + la sesión de WooCommerce que lo creó).
 * - `pending`: solo si TODOS los intentos están cerrados (DECLINED/ERROR/VOIDED; un `OPENED` sin resultado solo si lleva más de 2 h abandonado)
 *   y el último fue rechazado. Lista de inclusión: ante la duda (un intento sin estado, un id sin estado, pistas, PENDING, APPROVED) falla cerrado
 *   porque puede haber un pago en curso. Entonces se cancela primero (la reserva de stock se restaura por la máquina de estados).
 * - `cancelled`: se permite (es el caso normal de un checkout abandonado o vencido), salvo con un pago que puede llegar (PENDING, APPROVED, un id sin
 *   estado final o pistas). Con un widget abierto hace poco se avisa (`payment_may_arrive`) y se anota `_ara_order_again_at`: si el pago llega
 *   tarde, el guard NO revive el pedido: lo retiene (`LateHold`) y alerta `late_after_reorder` (puede haber DOS pedidos pagados).
 * Después se reconstruye el carrito con precios y stock ACTUALES (se REEMPLAZA el contenido del carrito por el del pedido).
 */
final class OrderAgain {

	public const ROUTE       = '/order-again';
	public const MAX_PER_MIN = 10;

	/**
	 * Engancha la ruta.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * Registra la ruta.
	 *
	 * @return void
	 */
	public static function register_route(): void {
		register_rest_route(
			'aralia/v1',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'order_id'  => array(
						'type'              => 'integer',
						'minimum'           => 1,
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'order_key' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Atiende la petición: límite por IP, clave, sesión, límite por pedido, y solo entonces cancela y reconstruye.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( \WP_REST_Request $request ) {
		$limited = OrderAccess::limit( 'order-again-ip', OrderAccess::ip(), 30 );
		if ( null !== $limited ) {
			return $limited;
		}
		$order = OrderAccess::order_with_key( absint( $request->get_param( 'order_id' ) ), (string) $request->get_param( 'order_key' ) );
		if ( $order instanceof \WP_Error ) {
			return $order;
		}
		if ( ! OrderAccess::same_session( $order ) ) {
			return OrderAccess::error( 'aralia_order_denied', OrderAccess::MESSAGE_DENIED, 403 );
		}
		$limited = OrderAccess::limit( 'order-again', $order->get_id() . '|' . OrderAccess::ip(), self::MAX_PER_MIN );
		if ( null !== $limited ) {
			return $limited;
		}
		// Una clienta registrada necesita el nonce de REST: sin él WooCommerce no la reconoce y cargar su carrito destruiría su sesión. Se
		// comprueba ANTES de cancelar nada.
		$customer = OrderAccess::session_customer_id();
		if ( null !== $customer && ctype_digit( $customer ) && get_current_user_id() !== (int) $customer ) {
			return OrderAccess::error( 'aralia_nonce_required', 'Vuelve a iniciar sesión e inténtalo de nuevo.', 401 );
		}
		if ( ! self::cart_ready() ) {
			return OrderAccess::error( 'aralia_cart_unavailable', 'No pudimos preparar tu carrito. Inténtalo de nuevo en un momento.', 503 );
		}
		$state = self::release( $order->get_id() );
		if ( 'busy' === $state ) {
			return OrderAccess::error( 'aralia_order_busy', 'Estamos procesando tu pedido. Inténtalo de nuevo en un momento.', 503 );
		}
		if ( 'not_allowed' === $state ) {
			return OrderAccess::error( 'aralia_order_again_not_allowed', 'Este pedido no se puede volver a armar en este momento.', 409 );
		}
		$data                       = self::rebuild_cart( $order );
		$data['payment_may_arrive'] = 'ok_may_arrive' === $state;
		$response                   = new \WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Deja el pedido listo para volver al carrito: si estaba `cancelled` no hace nada; si estaba `pending` tras un rechazo, lo cancela.
	 * Todo bajo el candado del pedido y con el pedido recargado de la base de datos.
	 *
	 * @param int $order_id Pedido.
	 * @return string `ok` | `not_allowed` | `busy`.
	 */
	public static function release( int $order_id ): string {
		$state = 'busy';
		$ran   = OrderLock::run(
			$order_id,
			static function () use ( $order_id, &$state ): void {
				$order = OrderStore::fresh( $order_id );
				if ( ! $order instanceof \WC_Order ) {
					$state = 'not_allowed';
					return;
				}
				$stored = StateMachine::stored_status( $order_id );
				if ( 'cancelled' === $stored ) {
					if ( self::payment_may_exist( $order ) ) {
						$state = 'not_allowed'; // Un pago que puede llegar (PENDING, APPROVED, id sin estado final, pistas): no se reabre.
						return;
					}
					$state = self::recent_attempt( $order ) ? 'ok_may_arrive' : 'ok';
					self::mark_again( $order );
					return;
				}
				if ( 'pending' !== $stored || ! self::retry_allowed( $order ) ) {
					$state = 'not_allowed'; // Pagado, en proceso, o con un pago que puede estar en curso: no se cancela.
					return;
				}
				$may_arrive = self::recent_attempt( $order ); // Otra transacción con la misma referencia puede seguir en curso (widget aún abierto).
				// El motivo va en memoria ANTES de la transición (se guarda con ella): un manejador síncrono de `woocommerce_order_status_cancelled`
				// (el correo «Reserva vencida», T070) ya lo ve. Si la cancelación no se confirma, se borra.
				$order->update_meta_data( '_ara_cancel_reason', 'order_again' );
				StateMachine::run_as(
					StateMachine::SYSTEM,
					static function () use ( $order ): void {
						$order->update_status( 'cancelled', 'La clienta volvió a su carrito tras un pago rechazado.' );
					}
				);
				$state = 'cancelled' === StateMachine::stored_status( $order_id ) ? ( $may_arrive ? 'ok_may_arrive' : 'ok' ) : 'not_allowed';
				if ( in_array( $state, array( 'ok', 'ok_may_arrive' ), true ) ) {
					self::mark_again( $order );
				} else {
					$order->delete_meta_data( '_ara_cancel_reason' ); // No se canceló: el motivo no vale.
					$order->save();
				}
			}
		);
		return $ran['ok'] ? $state : 'busy';
	}

	/**
	 * Anota que la clienta volvió a su carrito con este pedido (si el pago llega tarde, el guard alerta).
	 *
	 * @param \WC_Order $order Pedido recargado, bajo el candado.
	 * @return void
	 */
	private static function mark_again( \WC_Order $order ): void {
		$order->update_meta_data( '_ara_order_again_at', gmdate( 'c' ) );
		$order->save();
	}

	/**
	 * ¿El pedido `pending` se puede soltar? Lista de inclusión (falla cerrado): todos los intentos cerrados y el último rechazado.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return bool
	 */
	private static function retry_allowed( \WC_Order $order ): bool {
		$attempts = $order->get_meta( '_ara_attempts', true );
		$attempts = is_array( $attempts ) ? array_values( $attempts ) : array();
		if ( array() === $attempts ) {
			return false;
		}
		foreach ( $attempts as $attempt ) {
			if ( ! is_array( $attempt ) ) {
				return false;
			}
			$status = (string) ( $attempt['status'] ?? '' );
			if ( array() !== Attempts::hints( $attempt ) ) {
				return false; // Una pista sin verificar puede ser un pago real.
			}
			if ( in_array( $status, array( 'DECLINED', 'ERROR', 'VOIDED' ), true ) ) {
				continue;
			}
			// Sin resultado final: solo un `OPENED` sin id ni pistas y abandonado hace más de 2 h (más que la vida del widget y del PSE).
			$bare = 'OPENED' === $status && isset( $attempt['at'] ) && empty( $attempt['transaction_id'] ) && array() === Attempts::hints( $attempt ) && self::age( $attempt ) > Expiry::MAX_AGE;
			if ( ! $bare ) {
				return false;
			}
		}
		$last = $attempts[ count( $attempts ) - 1 ];
		return is_array( $last ) && in_array( $last['status'] ?? '', array( 'DECLINED', 'ERROR', 'VOIDED' ), true );
	}

	/**
	 * ¿Un pedido cancelado puede tener un pago en camino? (PENDING, APPROVED, un id sin estado final o pistas sin verificar).
	 *
	 * @param \WC_Order $order Pedido.
	 * @return bool
	 */
	private static function payment_may_exist( \WC_Order $order ): bool {
		$attempts = $order->get_meta( '_ara_attempts', true );
		foreach ( is_array( $attempts ) ? $attempts : array() as $attempt ) {
			if ( ! is_array( $attempt ) ) {
				continue;
			}
			$status = (string) ( $attempt['status'] ?? '' );
			if ( in_array( $status, array( 'PENDING', 'APPROVED' ), true ) || array() !== Attempts::hints( $attempt ) ) {
				return true;
			}
			if ( ! empty( $attempt['transaction_id'] ) && ! in_array( $status, array( 'DECLINED', 'ERROR', 'VOIDED' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * ¿Hay un intento de hace menos de 2 h? El widget pudo quedarse abierto (o reintentarse con la misma referencia) y el pago llegar tarde.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return bool
	 */
	private static function recent_attempt( \WC_Order $order ): bool {
		$attempts = $order->get_meta( '_ara_attempts', true );
		foreach ( is_array( $attempts ) ? $attempts : array() as $attempt ) {
			if ( is_array( $attempt ) && self::age( $attempt ) <= Expiry::MAX_AGE ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Segundos desde que se abrió el intento.
	 *
	 * @param array<string,mixed> $attempt Intento.
	 * @return int
	 */
	private static function age( array $attempt ): int {
		$at = isset( $attempt['at'] ) && is_string( $attempt['at'] ) ? strtotime( $attempt['at'] ) : false;
		return false === $at ? PHP_INT_MAX : max( 0, time() - $at );
	}

	/**
	 * ¿Se puede usar el carrito de WooCommerce en esta petición?
	 *
	 * @return bool
	 */
	private static function cart_ready(): bool {
		if ( function_exists( 'wc_load_cart' ) && null === WC()->cart ) {
			wc_load_cart();
		}
		return WC()->cart instanceof \WC_Cart;
	}

	/**
	 * Vacía el carrito y vuelve a poner las piezas del pedido, con precio y stock de ahora. Lo que ya no se puede comprar se informa.
	 *
	 * Se carga el carrito de WooCommerce con la sesión de la petición: para una clienta registrada el front debe enviar el nonce de REST
	 * (si no, WooCommerce no la reconoce).
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array{cart:array<int,array<string,mixed>>,count:int,skipped:array<int,array<string,mixed>>,adjusted:array<int,array<string,mixed>>,cart_url:string}
	 */
	public static function rebuild_cart( \WC_Order $order ): array {
		self::cart_ready();
		$cart     = WC()->cart;
		$items    = array();
		$skipped  = array();
		$adjusted = array();
		if ( $cart instanceof \WC_Cart ) {
			$cart->empty_cart(); // Se REEMPLAZA el carrito por el del pedido: sin vaciarlo las piezas del pedido se duplicarían (documentado en §8c).
			foreach ( $order->get_items() as $line ) {
				if ( ! $line instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$product = $line->get_product();
				$qty     = (int) $line->get_quantity();
				if ( ! $product instanceof \WC_Product || $qty <= 0 || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
					$skipped[] = array(
						'product_id' => (int) $line->get_product_id(),
						'reason'     => 'unavailable',
					);
					continue;
				}
				if ( \Aralia\Tone\ToneRules::REQUIRED === \Aralia\Tone\ToneRules::evaluate( \Aralia\Tone\ToneRules::facts_for( $product ) ) ) {
					// `WC_Cart::add_to_cart` NO dispara la validación de agregar: la regla del tono se aplica aquí (la variación perdió su tono o es «cualquiera»).
					$skipped[] = array(
						'product_id' => (int) $line->get_product_id(),
						'reason'     => 'tone_required',
					);
					continue;
				}
				$wanted = $qty;
				if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
					$qty = min( $qty, max( 0, (int) $product->get_stock_quantity() ) );
				}
				$key = $qty > 0 ? $cart->add_to_cart( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(), $qty, (int) $line->get_variation_id() ) : false;
				if ( false === $key ) {
					$skipped[] = array(
						'product_id' => (int) $line->get_product_id(),
						'reason'     => 'unavailable',
					);
					continue;
				}
				if ( $qty < $wanted ) {
					$adjusted[] = array(
						'product_id' => (int) $line->get_product_id(),
						'requested'  => $wanted,
						'quantity'   => $qty,
					);
				}
				$items[] = array(
					'product_id' => (int) $line->get_product_id(),
					'name'       => wp_strip_all_tags( $product->get_name() ),
					'quantity'   => $qty,
				);
			}
		}
		if ( $cart instanceof \WC_Cart ) {
			$cart->calculate_totals();
			// Las cookies del carrito las pone WooCommerce en `woocommerce_add_to_cart` (antes de enviar cabeceras): se verifica en T069.
		}
		wc_clear_notices(); // Los avisos de add_to_cart no deben aparecer después en otra pantalla.
		return array(
			'cart'     => $items,
			'count'    => count( $items ),
			'skipped'  => $skipped,
			'adjusted' => $adjusted,
			'cart_url' => wc_get_cart_url(),
		);
	}
}
