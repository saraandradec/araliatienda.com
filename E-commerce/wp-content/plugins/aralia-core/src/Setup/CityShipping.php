<?php
/**
 * Activación del método de envío por ciudad.
 *
 * @package Aralia
 */

namespace Aralia\Setup;

use Aralia\Shipping\CityRate;
use Aralia\Shipping\CityRateMethod;

defined( 'ABSPATH' ) || exit;

final class CityShipping {

	public const OPTION = 'aralia_city_shipping_zone';

	/** Registra el reemplazo de las tarifas de prueba y el aviso de checkout. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_rates' ) );
		add_filter( 'woocommerce_shipping_zone_shipping_methods', array( self::class, 'without_provisional' ), 10, 4 );
		add_action( 'woocommerce_store_api_cart_errors', array( self::class, 'add_checkout_error' ), 10, 2 );
	}

	/** Registra la opción sin imponer montos comerciales. */
	public static function register_rates(): void {
		register_setting( 'aralia', CityRate::OPTION, array( 'sanitize_callback' => array( self::class, 'sanitize_rates' ) ) );
	}

	/**
	 * @param mixed $rates Montos enviados.
	 * @return array<string,float>
	 */
	public static function sanitize_rates( $rates ): array {
		$result = array();
		foreach ( array( CityRate::METRO, CityRate::NATIONAL ) as $zone ) {
			$cost = CityRate::cost( $zone, is_array( $rates ) ? $rates : array() );
			if ( null !== $cost ) {
				$result[ $zone ] = $cost;
			}
		}
		return $result;
	}

	/**
	 * Instala el método en una zona dedicada. Reutiliza la provisional si existe.
	 *
	 * @throws \RuntimeException Si otra zona coincide o no se pudo instalar el método.
	 */
	public static function apply(): int {
		$zone_id = (int) get_option( self::OPTION );
		$zone    = $zone_id ? new \WC_Shipping_Zone( $zone_id ) : ProvisionalShipping::find_zone();
		if ( $zone_id && $zone_id !== $zone->get_id() ) {
			throw new \RuntimeException( 'La zona de envío de Aralía ya no existe.' );
		}
		foreach ( \WC_Shipping_Zones::get_zones() as $data ) {
			if ( $zone && $zone->get_id() === (int) $data['id'] ) {
				continue;
			}
			foreach ( $data['zone_locations'] as $location ) {
				if ( 'CO' === $location->code || str_starts_with( $location->code, 'CO:' ) || ( 'continent' === $location->type && 'SA' === $location->code ) ) {
					throw new \RuntimeException( 'Otra zona de envío cubre Colombia. Revisa las zonas en WooCommerce antes de activar el envío por ciudad.' );
				}
			}
		}

		if ( ! $zone ) {
			$zone = new \WC_Shipping_Zone();
			$zone->add_location( 'CO', 'country' );
			$zone->set_zone_name( 'Colombia (Aralía)' );
			$zone->save();
		}
		$has_city_rate = false;
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			$has_city_rate = $has_city_rate || CityRateMethod::ID === $method->id;
		}
		if ( ! $has_city_rate && ! $zone->add_shipping_method( CityRateMethod::ID ) ) {
			throw new \RuntimeException( 'No se pudo instalar el método de envío por ciudad.' );
		}
		$zone->set_zone_name( 'Colombia (Aralía)' );
		$zone->save();
		update_option( self::OPTION, (int) $zone->get_id(), false );
		delete_option( ProvisionalShipping::OPTION );
		CityRateMethod::flush_rates_cache();
		return (int) $zone->get_id();
	}

	/**
	 * Excluye la tarifa plana de prueba solamente en la zona administrada.
	 *
	 * @param array<int,object>  $methods Métodos de la zona.
	 * @param mixed             $raw Métodos de base de datos.
	 * @param mixed             $classes Clases instaladas.
	 * @param \WC_Shipping_Zone $zone Zona consultada.
	 * @return array<int,object>
	 */
	public static function without_provisional( array $methods, $raw, $classes, \WC_Shipping_Zone $zone ): array {
		unset( $raw, $classes );
		$id = (int) get_option( self::OPTION );
		return $id && $id === $zone->get_id()
			? array_filter( $methods, static fn( object $method ): bool => 'flat_rate' !== $method->id )
			: $methods;
	}

	/**
	 * Distingue una ciudad inválida de una tarifa aún sin configurar.
	 *
	 * @param \WP_Error $errors Errores del carrito.
	 * @param \WC_Cart  $cart Carrito actual.
	 */
	public static function add_checkout_error( \WP_Error $errors, \WC_Cart $cart ): void {
		$zone_id = (int) get_option( self::OPTION );
		if ( ! $zone_id ) {
			return;
		}
		foreach ( $cart->get_shipping_packages() as $package ) {
			$destination  = $package['destination'] ?? array();
			$matched_zone = \WC_Shipping_Zones::get_zone_matching_package( $package );
			$id           = $matched_zone->get_id();
			if ( empty( $destination['city'] ) || empty( $destination['state'] ) || $zone_id !== $id ) {
				continue;
			}
			$quote = CityRateMethod::quote_destination( $destination );
			if ( 'rate' === $quote['blocked'] ) {
				$errors->add( 'aralia_shipping_rate', __( 'El envío a este municipio todavía no tiene tarifa.', 'aralia' ) );
			} elseif ( 'city' === $quote['blocked'] ) {
				$errors->add( 'aralia_shipping_city', __( 'Selecciona un municipio válido para el departamento de entrega.', 'aralia' ) );
			}
		}
	}
}
