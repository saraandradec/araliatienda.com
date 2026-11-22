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
	 * Atiende la baja. TODA respuesta (también los errores) va sin caché: una baja o un 503 en caché dejaría la baja sin hacerse (FR-063, Ley 1581).
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( \WP_REST_Request $request ) {
		self::no_cache();
		$limited = OrderAccess::limit( 'sms-unsubscribe', OrderAccess::ip(), self::MAX_PER_MIN );
		if ( null !== $limited ) {
			return self::respond( $request, $limited->get_status(), 'Demasiados intentos. Inténtalo de nuevo en un minuto.', $limited );
		}
		$order_id = absint( $request->get_param( 'o' ) );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! hash_equals( self::token( $order_id ), (string) $request->get_param( 't' ) ) ) {
			return self::respond( $request, 403, 'Este enlace no es válido.' );
		}
		$phone = (string) $order->get_billing_phone();
		try {
			$consents = null !== self::$consents_factory ? ( self::$consents_factory )() : new Consents();
			$consents->revoke( 'phone', $phone, 'sms' );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e ); // Celular vacío o inválido: no hay nada que revocar, y reintentar no lo arreglará.
		} catch ( \Throwable $e ) {
			unset( $e );
			return self::respond( $request, 503, 'No pudimos procesar la baja. Inténtalo de nuevo en un momento.' );
		}
		return self::respond( $request, 200, 'Listo: no te enviaremos más mensajes de texto.' );
	}

	/**
	 * Respuesta sin caché; en GET (enlace abierto desde el celular) se sirve como una página mínima de marca en lugar de JSON.
	 *
	 * @param \WP_REST_Request           $request  Petición.
	 * @param int                        $status   Estado HTTP.
	 * @param string                     $message  Mensaje para la clienta.
	 * @param \WP_REST_Response|null     $response Respuesta ya armada (p. ej. 429).
	 * @return \WP_REST_Response
	 */
	private static function respond( \WP_REST_Request $request, int $status, string $message, ?\WP_REST_Response $response = null ): \WP_REST_Response {
		$response = $response ?? new \WP_REST_Response(
			array(
				'code'    => 200 === $status ? 'aralia_unsubscribed' : 'aralia_unsubscribe_error',
				'message' => $message,
			),
			$status
		);
		$response->header( 'Cache-Control', 'no-store' );
		if ( 'GET' === $request->get_method() ) {
			add_filter(
				'rest_pre_serve_request',
				static function ( $served, $result ) use ( $response, $message ) {
					if ( $result !== $response ) {
						return $served;
					}
					header( 'Content-Type: text/html; charset=utf-8' );
					header( 'X-Robots-Tag: noindex' );
					echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Aralía Beauty Store</title></head>'
						. '<body style="margin:0;background:#F3F7EF;color:#3A0F28;font-family:Georgia,serif"><main style="max-width:480px;margin:15vh auto;padding:0 20px;text-align:center">'
						. '<p style="font-size:22px;letter-spacing:1px;color:#5D2044">Aralía Beauty Store</p><p style="font-size:18px">' . esc_html( $message ) . '</p></main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput
					return true;
				},
				10,
				2
			);
		}
		return $response;
	}

	/**
	 * Pide a la caché de página (LiteSpeed) y a la CDN que no guarden esta respuesta.
	 *
	 * @return void
	 */
	private static function no_cache(): void {
		do_action( 'litespeed_control_set_nocache', 'aralia sms-unsubscribe' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Gancho de LiteSpeed Cache.
	}
}
