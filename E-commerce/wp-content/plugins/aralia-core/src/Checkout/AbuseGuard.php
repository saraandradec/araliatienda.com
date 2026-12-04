<?php
/**
 * Límites del checkout antes de guardar el pedido (T089).
 *
 * @package Aralia
 */

namespace Aralia\Checkout;

use Aralia\Security\AbuseLimits;
use Aralia\Support\ClientIp;
use Aralia\Support\Environment;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

defined( 'ABSPATH' ) || exit;

final class AbuseGuard {

	/** @param callable(): ?AbuseLimits $factory Servicio de límites. */
	public function __construct( private $factory ) {}

	/** WooCommerce proporciona el carrito y la dirección validados antes de crear el borrador. */
	public function register(): void {
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'check' ), 5, 2 );
		// Checkout clásico (?wc-ajax=checkout): sigue disponible aunque la página use bloques, así que también se valida.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'check_classic' ), 5, 2 );
	}

	/**
	 * @param \WC_Customer     $customer Clienta con los datos de la petición.
	 * @param \WP_REST_Request $request Petición de Store API.
	 * @throws RouteException Si el pedido supera un límite o falta protección.
	 */
	public function check( \WC_Customer $customer, \WP_REST_Request $request ): void {
		if ( 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return;
		}
		$rejection = $this->evaluate( $customer->get_billing_phone(), $customer->get_billing_email() );
		if ( null !== $rejection ) {
			throw new RouteException( $rejection['code'], $rejection['message'], $rejection['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Mensaje ya escapado en evaluate().
		}
	}

	/**
	 * Valida los mismos límites en el checkout clásico (`?wc-ajax=checkout`).
	 *
	 * @param array<string,mixed> $data   Datos validados del checkout clásico.
	 * @param \WP_Error           $errors Errores acumulados por WooCommerce.
	 * @return void
	 */
	public function check_classic( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}
		$phone     = is_array( $data ) && isset( $data['billing_phone'] ) ? (string) $data['billing_phone'] : '';
		$email     = is_array( $data ) && isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '';
		$rejection = $this->evaluate( $phone, $email );
		if ( null !== $rejection ) {
			$errors->add( $rejection['code'], $rejection['message'] );
		}
	}

	/**
	 * Evalúa límites de carrito, contacto e IP; devuelve el rechazo o null si puede continuar.
	 *
	 * @param string $phone Teléfono de facturación.
	 * @param string $email Correo de facturación.
	 * @return array{code:string,message:string,status:int}|null
	 */
	private function evaluate( string $phone, string $email ): ?array {
		$limits = ( $this->factory )();
		if ( ! $limits instanceof AbuseLimits ) {
			if ( Environment::allows_test_tools() ) {
				return null;
			}
			return array(
				'code'    => 'aralia_checkout_limits_unavailable',
				'message' => esc_html__( 'El checkout no está disponible por ahora.', 'aralia' ),
				'status'  => 503,
			);
		}

		$quantities = array();
		$cart       = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		foreach ( $cart ? $cart->get_cart() : array() as $line ) {
			$id                = ! empty( $line['variation_id'] ) ? $line['variation_id'] : $line['product_id'];
			$quantities[ $id ] = ( $quantities[ $id ] ?? 0 ) + (int) $line['quantity'];
		}
		$result = $limits->evaluate_checkout( ClientIp::get(), $phone, $email, $quantities );
		if ( 'block' === $result['decision'] ) {
			return array(
				'code'    => 'aralia_checkout_blocked',
				'message' => esc_html__( 'No podemos procesar este pedido. Revisa tus datos o inténtalo más tarde.', 'aralia' ),
				'status'  => 429,
			);
		}
		// El hook siguiente de Turnstile verifica el token una sola vez, también antes de guardar.
		if ( 'challenge' === $result['decision'] && ( ! defined( 'ARALIA_TURNSTILE_SECRET_KEY' ) || '' === (string) constant( 'ARALIA_TURNSTILE_SECRET_KEY' ) ) ) {
			return array(
				'code'    => 'aralia_checkout_challenge_unavailable',
				'message' => esc_html__( 'La verificación del checkout no está disponible por ahora.', 'aralia' ),
				'status'  => 503,
			);
		}
		return null;
	}
}
