<?php
/**
 * Baja de SMS por enlace firmado (T070, FR-063): cada SMS lleva un enlace que revoca el consentimiento `sms` del celular del pedido.
 *
 * @package Aralia
 */

namespace Aralia\Notifications;

use Aralia\Privacy\Consents;
use Aralia\Rest\OrderAccess;

defined( 'ABSPATH' ) || exit;

/**
 * El enlace no lleva el celular: lleva el pedido y una firma HMAC; el celular se lee del pedido al atender la baja. Revocar solo detiene SMS,
 * por eso se acepta por GET (los visores de enlaces de los móviles precargan: en el peor caso se da de baja a quien no lo pidió, nunca al revés).
 */
final class SmsUnsubscribe {

	public const ROUTE       = '/sms-unsubscribe';
	public const MAX_PER_MIN = 20;

	/**
	 * Fábrica de Consents (costura de pruebas; por defecto, con las llaves de las constantes).
	 *
	 * @var callable|null
	 */
	private static $consents_factory = null;

	/**
	 * Cambia la fábrica de Consents (solo pruebas).
	 *
	 * @param callable|null $factory Devuelve Consents; null restablece.
	 * @return void
	 */
	public static function use_consents( ?callable $factory ): void {
		self::$consents_factory = $factory;
	}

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
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'o' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					't' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Enlace de baja de un pedido.
	 *
	 * @param int $order_id Pedido.
	 * @return string
	 */
	public static function url( int $order_id ): string {
		return add_query_arg(
			array(
				'o' => $order_id,
				't' => self::token( $order_id ),
			),
			rest_url( 'aralia/v1' . self::ROUTE )
		);
	}

	/**
	 * Firma del pedido.
	 *
	 * @param int $order_id Pedido.
	 * @return string
	 */
	public static function token( int $order_id ): string {
		return substr( hash_hmac( 'sha256', 'sms-unsub|' . $order_id, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Atiende la baja.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( \WP_REST_Request $request ) {
		$limited = OrderAccess::limit( 'sms-unsubscribe', OrderAccess::ip(), self::MAX_PER_MIN );
		if ( null !== $limited ) {
			return $limited;
		}
		$order_id = absint( $request->get_param( 'o' ) );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! hash_equals( self::token( $order_id ), (string) $request->get_param( 't' ) ) ) {
			return OrderAccess::error( 'aralia_unsubscribe_invalid', 'Este enlace no es válido.', 403 );
		}
		try {
			( null !== self::$consents_factory ? ( self::$consents_factory )() : new Consents() )->revoke( 'phone', (string) $order->get_billing_phone(), 'sms' );
		} catch ( \Throwable $e ) {
			unset( $e );
			return OrderAccess::error( 'aralia_unsubscribe_failed', 'No pudimos procesar la baja. Inténtalo de nuevo en un momento.', 503 );
		}
		$response = new \WP_REST_Response(
			array(
				'code'    => 'aralia_unsubscribed',
				'message' => 'Listo: no te enviaremos más mensajes de texto.',
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
