<?php
/**
 * Registro y confirmación del acceso anticipado.
 *
 * @package Aralia
 */

namespace Aralia\Rest;

use Aralia\Notifications\EarlyAccess as Registrations;
use Aralia\Support\ClientIp;
use Aralia\Security\Turnstile;

defined( 'ABSPATH' ) || exit;

final class EarlyAccess {

	public const ROUTE = '/early-access';

	/**
	 * Registra las rutas públicas.
	 *
	 * @param Registrations|null $service Servicio, si hay llaves de privacidad.
	 */
	public static function register( ?Registrations $service ): void {
		add_action(
			'rest_api_init',
			static function () use ( $service ): void {
				register_rest_route(
					'aralia/v1',
					self::ROUTE,
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => static fn( \WP_REST_Request $request ) => self::signup( $request, $service ),
						'permission_callback' => '__return_true',
					)
				);
				register_rest_route(
					'aralia/v1',
					self::ROUTE . '/confirm',
					array(
						'methods'             => 'GET, POST',
						'callback'            => static fn( \WP_REST_Request $request ) => self::confirm( $request, $service ),
						'permission_callback' => '__return_true',
					)
				);
			}
		);
		if ( null !== $service ) {
			add_action( Registrations::SYNC_HOOK, array( $service, 'sync' ), 10, 2 );
		}
	}

	/**
	 * Valida el consentimiento, protege el formulario y registra la solicitud.
	 *
	 * @param \WP_REST_Request   $request Petición.
	 * @param Registrations|null $service Servicio.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function signup( \WP_REST_Request $request, ?Registrations $service ) {
		$limited = OrderAccess::limit( 'early-access', OrderAccess::ip(), 10 );
		if ( null !== $limited ) {
			return $limited;
		}
		$input = $request->get_json_params();
		$email = $input['email'] ?? '';
		$phone = $input['phone'] ?? '';
		$token = $input['turnstile_token'] ?? '';
		if ( ! is_string( $email ) || ! is_string( $phone ) || ! is_string( $token ) || strlen( $email ) > 254 || strlen( $phone ) > 35 || true !== ( $input['consent_marketing'] ?? false ) ) {
			return OrderAccess::error( 'aralia_early_access_invalid', 'Revisa tus datos y autoriza el tratamiento para la lista.', 400 );
		}
		$ip    = ClientIp::get();
		$check = ( new Turnstile() )->verify( $token, $ip, null, 'early-access' );
		if ( empty( $check['success'] ) ) {
			return OrderAccess::error( 'aralia_early_access_turnstile', 'No pudimos verificar que eres una persona. Inténtalo de nuevo.', 403 );
		}
		$result = null === $service ? 'unavailable' : $service->request( $email, $phone, $ip );
		if ( 'invalid' === $result ) {
			return OrderAccess::error( 'aralia_early_access_invalid', 'Revisa tu correo o celular.', 400 );
		}
		if ( 'ok' !== $result ) {
			return OrderAccess::error( 'aralia_early_access_unavailable', 'El registro no está disponible en este momento.', 503 );
		}
		$response = new \WP_REST_Response( array( 'status' => 'ok' ), 202 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Abre el formulario en GET y confirma únicamente al enviarlo por POST.
	 *
	 * @param \WP_REST_Request   $request Petición.
	 * @param Registrations|null $service Servicio.
	 * @return \WP_REST_Response
	 */
	public static function confirm( \WP_REST_Request $request, ?Registrations $service ): \WP_REST_Response {
		$limited = OrderAccess::limit( 'early-access-confirm', OrderAccess::ip(), 10 );
		if ( null !== $limited ) {
			return $limited;
		}
		$show  = 'GET' === $request->get_method();
		$input = $show ? $request->get_query_params() : $request->get_body_params();
		$token = $input['t'] ?? '';
		$ok    = is_string( $token ) && 1 === preg_match( '/^[1-9][0-9]{0,17}\.[0-9]{10}\.[a-f0-9]{64}$/D', $token );
		if ( ! $show && $ok ) {
			$ok = null !== $service && $service->confirm( $token );
		}
		$message  = $ok ? ( $show ? 'Confirma que quieres entrar a la lista de acceso anticipado.' : 'Tu correo quedó confirmado para la lista de acceso anticipado.' ) : 'Este enlace no es válido o ya venció.';
		$response = new \WP_REST_Response( array( 'message' => $message ), $ok ? 200 : 400 );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		$response->header( 'Content-Security-Policy', "default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'" );
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result, $original ) use ( $response, $message, $show, $ok, $token ) {
				if ( $result !== $response ) {
					return $served;
				}
				OrderAccess::strip_cors( $served, $result, $original );
				header( 'Content-Type: text/html; charset=utf-8' );
				echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Acceso anticipado | Aralía</title></head><body><main><h1>Acceso anticipado</h1><p>' . esc_html( $message ) . '</p>';
				if ( $ok && $show ) {
					echo '<form method="post" action="' . esc_url( rest_url( 'aralia/v1/early-access/confirm' ) ) . '"><input type="hidden" name="t" value="' . esc_attr( $token ) . '"><button type="submit">Confirmar mi correo</button></form>';
				}
				echo '</main></body></html>';
				return true;
			},
			10,
			3
		);
		return $response;
	}
}
