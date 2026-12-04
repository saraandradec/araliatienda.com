<?php
/**
 * Datos de regalo para la entrega de un pedido.
 *
 * @package Aralia
 */

namespace Aralia\Checkout;

use Aralia\Privacy\Crypto;

defined( 'ABSPATH' ) || exit;

final class GiftFields {

	private const FLAG = 'aralia/is-gift';
	private const KEYS = array( 'gift-recipient', 'gift-phone', 'gift-message', 'gift-date', 'gift-auth' );

	/** Registra los campos de pedido en el checkout de bloques. */
	public static function register(): void {
		$base = array(
			'location'                   => 'order',
			'show_in_order_confirmation' => false,
		);
		woocommerce_register_additional_checkout_field(
			$base + array(
				'id'            => self::FLAG,
				'label'         => 'Es un regalo',
				'optionalLabel' => 'Es un regalo',
				'type'          => 'checkbox',
			)
		);
		$on     = array(
			'properties' => array(
				'additional_fields' => array(
					'required'   => array( self::FLAG ),
					'properties' => array( self::FLAG => array( 'const' => true ) ),
				),
			),
			'required'   => array( 'additional_fields' ),
		);
		$labels = array( 'Nombre de quien recibe', 'Celular de quien recibe', 'Mensaje de la tarjeta', 'Fecha deseada de entrega', 'Declaro que tengo autorización de quien recibe para compartir sus datos exclusivamente para esta entrega.' );
		foreach ( self::KEYS as $index => $key ) {
			$field = $base + array(
				'id'       => 'aralia/' . $key,
				'label'    => $labels[ $index ],
				'type'     => 'text',
				'hidden'   => array( 'checkout' => array( 'not' => $on ) ),
				'required' => array( 'checkout' => $on ),
			);
			switch ( $key ) {
				case 'gift-auth':
					$field['type'] = 'checkbox';
					break;
				case 'gift-date':
					$field['type']     = 'date';
					$field['required'] = false;
					break;
				case 'gift-message':
					$field['required']          = false;
					$field['sanitize_callback'] = static fn( $value ): string => is_string( $value ) ? wp_check_invalid_utf8( $value ) : '';
					$field['validate_callback'] = array( self::class, 'validate_message' );
					break;
				case 'gift-phone':
					$field['validate_callback'] = array( self::class, 'validate_phone' );
					break;
			}
			woocommerce_register_additional_checkout_field( $field );
		}
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( self::class, 'validate_auth' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'clear_unused' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/** Añade el contador en la página de checkout. */
	public static function assets(): void {
		if ( is_checkout() && ! is_wc_endpoint_url() ) {
			wp_enqueue_script( 'aralia-gift-fields', plugins_url( 'assets/gift-fields.js', ARALIA_CORE_FILE ), array(), ARALIA_CORE_VERSION, true );
		}
	}

	/**
	 * @param mixed $value Mensaje.
	 */
	public static function validate_message( $value ): ?\WP_Error {
		return is_string( $value ) && mb_strlen( $value, 'UTF-8' ) > 90 ? new \WP_Error( 'gift_message_length', 'El mensaje admite hasta 90 caracteres.' ) : null;
	}

	/**
	 * @param mixed $value Celular.
	 */
	public static function validate_phone( $value ): ?\WP_Error {
		try {
			Crypto::normalize_phone( (string) $value );
			return null;
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'gift_phone', 'Escribe un celular colombiano válido para la entrega.' );
		}
	}

	/**
	 * @param \WP_Error           $errors Errores del checkout.
	 * @param array<string,mixed> $fields Campos del pedido.
	 */
	public static function validate_auth( $errors, array $fields ): void {
		if ( ! empty( $fields[ self::FLAG ] ) && empty( $fields['aralia/gift-auth'] ) ) {
			$errors->add( 'gift_authorization', 'Declara que tienes autorización para compartir los datos de quien recibe.' );
		}
	}

	/**
	 * Descarta datos de una selección anterior o sin autorización.
	 *
	 * @param \WC_Order $order Pedido que WooCommerce está actualizando.
	 */
	public static function clear_unused( $order ): void {
		if ( ! $order->get_meta( '_wc_other/' . self::FLAG ) || ! $order->get_meta( '_wc_other/aralia/gift-auth' ) ) {
			foreach ( self::KEYS as $key ) {
				$order->delete_meta_data( '_wc_other/aralia/' . $key );
			}
		}
	}
}
