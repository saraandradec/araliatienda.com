<?php
/**
 * Campos adicionales del checkout de bloques (T089).
 *
 * @package Aralia
 */

namespace Aralia\Checkout;

defined( 'ABSPATH' ) || exit;

final class Fields {

	public const INSTRUCTIONS = 'aralia/delivery-instructions';
	public const TERMS        = 'aralia/terms-acceptance';
	public const NEWS         = 'aralia/news-opt-in';
	private const MAX_LENGTH  = 250;

	/** Registra campos del pedido sin copiar sus valores al perfil de la clienta. */
	public static function register(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		add_filter( 'render_block_woocommerce/checkout', array( self::class, 'render_turnstile' ) );

		woocommerce_register_additional_checkout_field(
			array(
				'id'                         => self::INSTRUCTIONS,
				'label'                      => __( 'Indicaciones de entrega', 'aralia' ),
				'optionalLabel'              => __( 'Indicaciones de entrega (opcional)', 'aralia' ),
				'location'                   => 'order',
				'type'                       => 'text',
				'attributes'                 => array( 'maxLength' => self::MAX_LENGTH ),
				'sanitize_callback'          => array( self::class, 'plain_text' ),
				'validate_callback'          => array( self::class, 'validate_instructions' ),
				'show_in_order_confirmation' => false,
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'                         => self::TERMS,
				'label'                      => __( 'Acepto los términos y la política de privacidad. Declaro que soy mayor de edad o cuento con autorización de mi representante legal.', 'aralia' ),
				'location'                   => 'order',
				'type'                       => 'checkbox',
				'required'                   => true,
				'show_in_order_confirmation' => false,
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'                         => self::NEWS,
				'label'                      => __( 'Quiero recibir novedades de Aralía por correo', 'aralia' ),
				'optionalLabel'              => __( 'Quiero recibir novedades de Aralía por correo (opcional)', 'aralia' ),
				'location'                   => 'order',
				'type'                       => 'checkbox',
				'required'                   => false,
				'show_in_order_confirmation' => false,
			)
		);
	}

	/**
	 * Normaliza las indicaciones a texto simple, sin etiquetas HTML.
	 *
	 * @param mixed $value Valor recibido.
	 */
	public static function plain_text( $value ): string {
		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * Acota el campo en el servidor.
	 *
	 * @param mixed $value Valor normalizado por WooCommerce.
	 * @return \WP_Error|null
	 */
	public static function validate_instructions( $value ): ?\WP_Error {
		if ( is_string( $value ) && mb_strlen( $value, 'UTF-8' ) > self::MAX_LENGTH ) {
			return new \WP_Error( 'aralia_delivery_instructions_length', __( 'Escribe hasta 250 caracteres en las indicaciones de entrega.', 'aralia' ) );
		}
		return null;
	}
	/**
	 * Añade la verificación antes del formulario de pago asincrónico.
	 *
	 * @param string $content Contenido del checkout.
	 */
	public static function render_turnstile( string $content ): string {
		if ( ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return $content;
		}
		$key = defined( 'ARALIA_TURNSTILE_SITE_KEY' ) ? (string) constant( 'ARALIA_TURNSTILE_SITE_KEY' ) : '';
		if ( '' === $key ) {
			return $content;
		}

		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare publica el widget en una URL sin versión.
		wp_enqueue_script( 'aralia-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', array(), null, true );
		wp_enqueue_script(
			'aralia-checkout-turnstile',
			plugins_url( 'assets/checkout-turnstile.js', ARALIA_CORE_FILE ),
			array( 'wp-api-fetch', 'aralia-turnstile' ),
			ARALIA_CORE_VERSION,
			true
		);
		return '<section data-aralia-checkout-turnstile data-sitekey="' . esc_attr( $key ) . '"><h2>' . esc_html__( 'Verificación de seguridad', 'aralia' )
			. '</h2><div data-widget></div><p role="status"></p></section>' . $content;
	}
}
