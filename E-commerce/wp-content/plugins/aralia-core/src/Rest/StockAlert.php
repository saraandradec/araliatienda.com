<?php
/**
 * `POST /aralia/v1/stock-alert` y su confirmación (T094, FR-008, contracts/rest-api.md §6).
 *
 * @package Aralia
 */

namespace Aralia\Rest;

use Aralia\Notifications\StockAlerts;
use Aralia\Security\Turnstile;
use Aralia\Support\ClientIp;

defined( 'ABSPATH' ) || exit;

/**
 * Tres entradas públicas, todas con límite de frecuencia por IP:
 *
 * - `POST /stock-alert`: pide el aviso (Turnstile con su propia acción, consentimiento expreso). Responde `202 {status: ok}` SIEMPRE que la forma sea
 *   válida, exista o no el aviso, para no revelar a quién se le avisa.
 * - `GET /stock-alert/confirm?t=`: el enlace del correo muestra el formulario sin confirmar el aviso.
 * - `POST /stock-alert/confirm`: consume el enlace del correo o valida el código del SMS.
 */
final class StockAlert {

	public const ROUTE         = '/stock-alert';
	public const ACTION        = 'stock-alert';
	public const MAX_PER_MIN   = 10;
	public const CONSENT_FIELD = 'consent';

	/**
	 * Fábrica del servicio (null si faltan las llaves de privacidad).
	 *
	 * @var callable|null
	 */
	private static $service_factory = null;

	/**
	 * Verificador de Turnstile (pruebas).
	 *
	 * @var callable|null
	 */
	private static $turnstile_factory = null;

	/**
	 * Engancha las rutas.
	 *
	 * @param callable|null $service_factory Devuelve `StockAlerts` o null.
	 * @return void
	 */
	public static function register( ?callable $service_factory = null ): void {
		self::$service_factory = $service_factory;
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Cambia las fábricas (pruebas). Devuelve las anteriores.
	 *
	 * @param callable|null|false $service   Fábrica del servicio (`false`: no cambia).
	 * @param callable|null|false $turnstile Fábrica de `Turnstile` (`false`: no cambia).
	 * @return array{0:?callable,1:?callable}
	 */
	public static function factories( $service = false, $turnstile = false ): array {
		$previous = array( self::$service_factory, self::$turnstile_factory );
		if ( false !== $service ) {
			self::$service_factory = $service;
		}
		if ( false !== $turnstile ) {
			self::$turnstile_factory = $turnstile;
		}
		return $previous;
	}

	/**
	 * Registra las rutas.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			'aralia/v1',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'aralia/v1',
			self::ROUTE . '/confirm',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'confirm_link' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'confirm' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Pide el aviso.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( \WP_REST_Request $request ) {
		$limited = OrderAccess::limit( 'stock-alert', OrderAccess::ip(), self::MAX_PER_MIN );
		if ( null !== $limited ) {
			return $limited;
		}
		$channel = (string) $request->get_param( 'channel' );
		$contact = (string) $request->get_param( 'contact' );
		if ( true !== $request->get_param( self::CONSENT_FIELD ) || ! in_array( $channel, array( 'email', 'sms' ), true ) || '' === $contact || strlen( $contact ) > 254 ) {
			return OrderAccess::error( 'aralia_alert_invalid', 'Revisa tus datos y acepta recibir el aviso.', 400 );
		}
		$turnstile = self::$turnstile_factory ? ( self::$turnstile_factory )() : new Turnstile();
		$check     = $turnstile->verify( (string) $request->get_param( 'turnstile_token' ), ClientIp::get(), null, self::ACTION );
		if ( empty( $check['success'] ) ) {
			return OrderAccess::error( 'aralia_alert_turnstile', 'No pudimos verificar que eres una persona. Inténtalo de nuevo.', 403 );
		}
		$service = self::$service_factory ? ( self::$service_factory )() : null;
		if ( ! $service instanceof StockAlerts ) {
			return OrderAccess::error( 'aralia_alert_unavailable', 'Este servicio no está disponible por ahora.', 503 );
		}
		$result = $service->request( absint( $request->get_param( 'product_id' ) ), absint( $request->get_param( 'variation_id' ) ), $channel, $contact, ClientIp::get() );
		$errors = array(
			'invalid_contact' => array( 'aralia_alert_invalid', 'Revisa tu correo o tu celular.', 400 ),
			'invalid_product' => array( 'aralia_alert_product', 'No encontramos esa pieza.', 404 ),
			'in_stock'        => array( 'aralia_alert_in_stock', 'Esta pieza ya está disponible.', 409 ),
			'rate_limited'    => array( 'aralia_rate_limited', OrderAccess::MESSAGE_LIMITED, 429 ),
			'unavailable'     => array( 'aralia_alert_unavailable', 'Este servicio no está disponible por ahora.', 503 ),
		);
		if ( isset( $errors[ $result ] ) ) {
			return OrderAccess::error( $errors[ $result ][0], $errors[ $result ][1], $errors[ $result ][2] );
		}
		$response = new \WP_REST_Response( array( 'status' => 'ok' ), 202 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Enlace del correo.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function confirm_link( \WP_REST_Request $request ) {
		$limited = OrderAccess::limit( 'stock-alert-confirm', OrderAccess::ip(), self::MAX_PER_MIN );
		if ( null !== $limited ) {
			return $limited;
		}
		$query = $request->get_query_params();
		if ( isset( $query['u'] ) ) {
			if ( ! is_string( $query['u'] ) || 1 !== preg_match( '/^[1-9][0-9]{0,17}\.[a-f0-9]{64}$/D', $query['u'] ) ) {
				return self::confirmation_page( 'Este enlace de baja no es válido.', 400 );
			}
			return self::confirmation_page( 'Confirma que quieres cancelar este aviso.', 200, $query['u'], true );
		}
		$token = $query['t'] ?? null;
		if ( ! is_string( $token ) || 1 !== preg_match( '/^[a-f0-9]{48}$/D', $token ) ) {
			return self::confirmation_page( 'Este enlace no es válido o ya venció.', 400 );
		}
		return self::confirmation_page( 'Confirma que quieres recibir el aviso.', 200, $token );
	}

	/**
	 * Muestra la confirmación de correo sin cargar recursos de terceros.
	 *
	 * @param string $message Mensaje.
	 * @param int    $status  Estado HTTP.
	 * @param string $token   Credencial para el formulario, cuando corresponde.
	 * @param bool   $unsubscribe Si el formulario cancela el aviso.
	 * @return \WP_REST_Response
	 */
	private static function confirmation_page( string $message, int $status, string $token = '', bool $unsubscribe = false ): \WP_REST_Response {
		$resp = new \WP_REST_Response(
			array(
				'code'    => 200 === $status ? 'aralia_alert_confirmation' : 'aralia_alert_confirm_failed',
				'message' => $message,
			),
			$status
		);
		$resp->header( 'Cache-Control', 'no-store' );
		$resp->header( 'Referrer-Policy', 'no-referrer' );
		$resp->header( 'X-Robots-Tag', 'noindex' );
		$resp->header( 'Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'" );
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result, $original ) use ( $resp, $message, $token, $unsubscribe ) {
				if ( $result !== $resp ) {
					return $served;
				}
				OrderAccess::strip_cors( $served, $result, $original );
				header( 'Content-Type: text/html; charset=utf-8' );
				echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Aralía Beauty Store</title></head>'
					. '<body style="margin:0;background:#F3F7EF;color:#3A0F28;font-family:Georgia,serif"><main style="max-width:480px;margin:15vh auto;padding:0 20px;text-align:center">'
					. '<p style="font-size:22px;letter-spacing:1px;color:#5D2044">Aralía Beauty Store</p><p style="font-size:18px">' . esc_html( $message ) . '</p>';
				if ( '' !== $token ) {
					echo '<form method="post" action="' . esc_url( rest_url( 'aralia/v1/stock-alert/confirm' ) ) . '"><input type="hidden" name="' . ( $unsubscribe ? 'u' : 't' ) . '" value="' . esc_attr( $token ) . '"><button type="submit">' . ( $unsubscribe ? 'Cancelar este aviso' : 'Confirmar aviso' ) . '</button></form>';
				}
				echo '</main></body></html>';
				return true;
			},
			10,
			3
		);
		return $resp;
	}

	/**
	 * Confirma el aviso con el formulario de correo o el código SMS.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function confirm( \WP_REST_Request $request ) {
		$body        = $request->get_body_params();
		$unsubscribe = array_key_exists( 'u', $body );
		if ( $unsubscribe || array_key_exists( 't', $body ) ) {
			$limited = OrderAccess::limit( 'stock-alert-confirm', OrderAccess::ip(), self::MAX_PER_MIN );
			if ( null !== $limited ) {
				return $limited;
			}
			$service = self::$service_factory ? ( self::$service_factory )() : null;
			if ( $unsubscribe ) {
				$ok = $service instanceof StockAlerts && is_string( $body['u'] ) && $service->unsubscribe_sms( $body['u'] );
				return self::confirmation_page( $ok ? 'Este aviso quedó cancelado.' : 'No pudimos cancelar este aviso.', $ok ? 200 : 400 );
			}
			$ok = $service instanceof StockAlerts && is_string( $body['t'] ) && $service->confirm_email( $body['t'] );
			return self::confirmation_page( $ok ? 'Listo: te avisaremos cuando la pieza vuelva.' : 'Este enlace no es válido o ya venció.', $ok ? 200 : 400 );
		}
		$limited = OrderAccess::limit( 'stock-alert-code', OrderAccess::ip(), self::MAX_PER_MIN );
		if ( null !== $limited ) {
			return $limited;
		}
		$service = self::$service_factory ? ( self::$service_factory )() : null;
		$ok      = $service instanceof StockAlerts
			&& $service->confirm_sms( absint( $request->get_param( 'product_id' ) ), absint( $request->get_param( 'variation_id' ) ), (string) $request->get_param( 'contact' ), (string) $request->get_param( 'code' ) );
		if ( ! $ok ) {
			return OrderAccess::error( 'aralia_alert_code', 'El código no es válido o ya venció.', 400 );
		}
		$response = new \WP_REST_Response( array( 'status' => 'confirmed' ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
