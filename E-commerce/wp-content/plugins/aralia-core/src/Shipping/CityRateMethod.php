<?php
/**
 * Método de envío `aralia_city_rate` de WooCommerce (T090, FR-055).
 *
 * @package Aralia
 */

namespace Aralia\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Pone la tarifa por ciudad (`CityRate`) en el carrito y el checkout. Si la ciudad no está en la lista de envíos, o la tarifa de su zona aún no está
 * definida (`aralia_rates`), NO ofrece ningún envío: WooCommerce no deja pagar sin un método de envío, así que el pago queda bloqueado.
 *
 * La lista de municipios nacionales sale del filtro `aralia_national_cities` (el catálogo DANE llega con los campos del checkout, T089); mientras
 * esté vacía solo se puede enviar a los diez municipios metropolitanos.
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
		$dest    = is_array( $package ) && isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		$city    = isset( $dest['city'] ) && is_string( $dest['city'] ) ? $dest['city'] : '';
		$country = isset( $dest['country'] ) && is_string( $dest['country'] ) ? $dest['country'] : '';
		$state   = isset( $dest['state'] ) && is_string( $dest['state'] ) ? $dest['state'] : '';
		$rates   = get_option( CityRate::OPTION, array() );
		$cities  = array_values( array_filter( (array) apply_filters( 'aralia_national_cities', array() ), 'is_string' ) );
		// País y departamento vacíos NO se toleran: sin ellos no se puede garantizar la zona metropolitana (homónimos fuera de Antioquia).
		$quote = CityRate::quote( $city, $cities, is_array( $rates ) ? $rates : array(), $country, $state );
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
}
