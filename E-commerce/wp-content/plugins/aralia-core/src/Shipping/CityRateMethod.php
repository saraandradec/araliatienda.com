<?php
/**
 * Método de envío `aralia_city_rate` de WooCommerce (T090, FR-055).
 *
 * @package Aralia
 */

namespace Aralia\Shipping;

use Aralia\Checkout\Municipalities;

defined( 'ABSPATH' ) || exit;

/**
 * Pone la tarifa por ciudad (`CityRate`) en el carrito y el checkout. Si la ciudad no está en la lista de envíos, o la tarifa de su zona aún no está
 * definida (`aralia_rates`), NO ofrece ningún envío: WooCommerce no deja pagar sin un método de envío, así que el pago queda bloqueado.
 *
 * Los destinos se comprueban contra el catálogo local DIVIPOLA, incluidas ciudades homónimas.
 */
class CityRateMethod extends \WC_Shipping_Method {

	public const ID = 'aralia_city_rate';

	/**
	 * Constructor.
	 *
	 * @param int $instance_id Instancia en una zona.
	 */
	public function __construct( $instance_id = 0 ) {
		parent::__construct( $instance_id );
		$this->id                 = self::ID;
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = 'Envío por ciudad (Aralía)';
		$this->method_description = 'Tarifa metropolitana y nacional por ciudad; bloquea las ciudades fuera de la lista.';
		$this->supports           = array( 'shipping-zones' );
		$this->title              = 'Envío';
		$this->tax_status         = 'none'; // El costo publicado es el que se cobra (FR-055): si se activa el IVA (T146) no se le suma al envío sin decidirlo.
	}

	/**
	 * Engancha el método en WooCommerce.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'woocommerce_shipping_methods', array( self::class, 'add_method' ) );
		// Al fijar o cambiar las tarifas, los carritos abiertos recalculan (WooCommerce guarda las tarifas por paquete en la sesión).
		add_action( 'add_option_' . CityRate::OPTION, array( self::class, 'flush_rates_cache' ) );
		add_action( 'update_option_' . CityRate::OPTION, array( self::class, 'flush_rates_cache' ) );
	}

	/**
	 * Añade el método a la lista de WooCommerce.
	 *
	 * @param mixed $methods Métodos (id => clase).
	 * @return array<string,string>
	 */
	public static function add_method( $methods ): array {
		$methods             = is_array( $methods ) ? $methods : array();
		$methods[ self::ID ] = self::class;
		return $methods;
	}

	/**
	 * Invalida las tarifas de envío en caché.
	 *
	 * @return void
	 */
	public static function flush_rates_cache(): void {
		if ( class_exists( '\\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
	}

	/**
	 * Calcula la tarifa del paquete.
	 *
	 * @param array<string,mixed> $package Paquete (`destination.city`).
	 * @return void
	 */
	public function calculate_shipping( $package = array() ): void {
		$destination = is_array( $package ) ? ( $package['destination'] ?? array() ) : array();
		$quote       = self::quote_destination( is_array( $destination ) ? $destination : array() );
		if ( '' !== $quote['blocked'] || null === $quote['cost'] ) {
			return; // Sin método de envío no hay pago: ciudad fuera de la lista o tarifa sin definir.
		}
		$this->add_rate(
			array(
				'id'    => $this->get_rate_id(),
				'label' => CityRate::METRO === $quote['zone'] ? 'Envío a Medellín y área metropolitana' : 'Envío nacional',
				'cost'  => $quote['cost'],
			)
		);
	}

	/**
	 * Cotiza una dirección solo si municipio y departamento coinciden en DIVIPOLA.
	 *
	 * @param array<string,mixed> $destination Destino de WooCommerce.
	 * @return array{zone:?string,cost:?float,blocked:string}
	 */
	public static function quote_destination( array $destination ): array {
		$city    = is_string( $destination['city'] ?? null ) ? $destination['city'] : '';
		$state   = is_string( $destination['state'] ?? null ) ? $destination['state'] : '';
		$country = $destination['country'] ?? '';
		if ( CityRate::COUNTRY !== $country || null === Municipalities::code( $city, $state ) ) {
			return array(
				'zone'    => null,
				'cost'    => null,
				'blocked' => 'city',
			);
		}
		$zone  = CityRate::zone( $city, array(), $country, $state ) ?? CityRate::NATIONAL;
		$rates = get_option( CityRate::OPTION, array() );
		$cost  = CityRate::cost( $zone, is_array( $rates ) ? $rates : array() );
		return array(
			'zone'    => $zone,
			'cost'    => $cost,
			'blocked' => null === $cost ? 'rate' : '',
		);
	}
}
