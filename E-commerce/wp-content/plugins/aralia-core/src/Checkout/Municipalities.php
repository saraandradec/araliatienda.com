<?php
/**
 * Catálogo DIVIPOLA de municipios de Colombia (T089).
 *
 * @package Aralia
 */

namespace Aralia\Checkout;

use Aralia\Shipping\CityRate;

defined( 'ABSPATH' ) || exit;

final class Municipalities {

	/** Añade sugerencias al checkout de bloques y valida la dirección antes de procesar su POST. */
	public static function register(): void {
		add_filter( 'render_block_woocommerce/checkout', array( self::class, 'render' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'validate_checkout' ), 10, 3 );
	}

	/**
	 * @param string $content Contenido del checkout.
	 */
	public static function render( string $content ): string {
		if ( ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return $content;
		}

		wp_enqueue_script(
			'aralia-checkout-municipalities',
			plugins_url( 'assets/checkout-municipalities.js', ARALIA_CORE_FILE ),
			array(),
			ARALIA_CORE_VERSION,
			true
		);
		return '<span hidden data-aralia-municipalities="' . esc_url( plugins_url( 'assets/dane-municipios.json', ARALIA_CORE_FILE ) ) . '"></span>' . $content;
	}

	/**
	 * Encuentra el código de una ciudad dentro de su departamento.
	 *
	 * @param string $city Nombre de la ciudad del checkout.
	 * @param string $state Departamento de WooCommerce.
	 */
	public static function code( string $city, string $state ): ?string {
		static $states = null;
		if ( null === $states ) {
			$path   = ARALIA_CORE_DIR . 'assets/dane-municipios.json';
			$json   = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo local versionado.
			$data   = is_string( $json ) ? json_decode( $json, true ) : null;
			$states = is_array( $data['states'] ?? null ) ? $data['states'] : array();
		}

		$key     = str_replace( '.', '', CityRate::normalise( $city ) );
		$aliases = array(
			'CO-DC'  => array(
				'bogota'     => 'bogota dc',
				'bogota d c' => 'bogota dc',
			),
			'CO-VAC' => array( 'cali' => 'santiago de cali' ),
			'CO-BOL' => array( 'cartagena' => 'cartagena de indias' ),
		);
		$key     = $aliases[ $state ][ $key ] ?? $key;
		foreach ( $states[ $state ] ?? array() as $code => $name ) {
			$canonical = str_replace( '.', '', CityRate::normalise( $name ) );
			if ( $key === $canonical ) {
				return (string) $code;
			}
		}
		return null;
	}

	/**
	 * Rechaza combinaciones de ciudad y departamento ajenas a DIVIPOLA.
	 *
	 * @param mixed            $response Resultado previo.
	 * @param mixed            $handler  Controlador REST.
	 * @param \WP_REST_Request $request  Petición de WooCommerce.
	 * @return mixed
	 */
	public static function validate_checkout( $response, $handler, \WP_REST_Request $request ) {
		unset( $handler );
		if ( null !== $response || 'POST' !== $request->get_method() || ! preg_match( '#^/wc/store(?:/v[0-9]+)?/checkout/?$#', $request->get_route() ) ) {
			return $response;
		}

		foreach ( array( 'shipping_address', 'billing_address' ) as $field ) {
			$address = $request->get_param( $field );
			if ( ! is_array( $address ) || 'CO' !== ( $address['country'] ?? '' ) || empty( $address['city'] ) || empty( $address['state'] ) ) {
				continue; // WooCommerce hace su validación normal de campos obligatorios.
			}
			if ( ! is_string( $address['city'] ) || ! is_string( $address['state'] ) || null === self::code( $address['city'], $address['state'] ) ) {
				return new \WP_Error( 'aralia_checkout_municipality', __( 'Selecciona un municipio que corresponda al departamento de la dirección.', 'aralia' ), array( 'status' => 400 ) );
			}
		}
		return $response;
	}
}
