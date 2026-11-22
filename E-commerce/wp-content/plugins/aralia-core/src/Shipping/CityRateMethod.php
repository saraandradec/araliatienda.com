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
		$this->supports           = array( 'shipping-zones', 'instance-settings' );
		$this->title              = 'Envío';
	}

	/**
	 * Engancha el método en WooCommerce.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'woocommerce_shipping_methods', array( self::class, 'add_method' ) );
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
	 * Calcula la tarifa del paquete.
	 *
	 * @param array<string,mixed> $package Paquete (`destination.city`).
	 * @return void
	 */
	public function calculate_shipping( $package = array() ): void {
		$city  = is_array( $package ) && isset( $package['destination']['city'] ) && is_string( $package['destination']['city'] ) ? $package['destination']['city'] : '';
		$rates = get_option( CityRate::OPTION, array() );
		$quote = CityRate::quote( $city, array_map( 'strval', (array) apply_filters( 'aralia_national_cities', array() ) ), is_array( $rates ) ? $rates : array() );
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
