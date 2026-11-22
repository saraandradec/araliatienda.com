<?php
/**
 * Método de envío `aralia_city_rate` de WooCommerce (T090, FR-055).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Shipping\CityRate;
use Aralia\Shipping\CityRateMethod;
use Aralia\Tests\Support\IsolatedTestCase;

final class CityRateMethodTest extends IsolatedTestCase {

	protected function tear_down() {
		remove_all_filters( 'aralia_national_cities' );
		delete_option( CityRate::OPTION );
		parent::tear_down();
	}

	/**
	 * @param string $city Ciudad del paquete.
	 * @return \WC_Shipping_Rate[]
	 */
	private function rates( string $city, string $state = 'CO-ANT', string $country = 'CO' ): array {
		$method = new CityRateMethod( 0 );
		$method->calculate_shipping(
			array(
				'destination' => array(
					'city'    => $city,
					'state'   => $state,
					'country' => $country,
				),
			)
		);
		return $method->rates;
	}

	public function test_the_method_is_registered_in_woocommerce(): void {
		$this->assertSame( CityRateMethod::class, WC()->shipping()->get_shipping_method_class_names()[ CityRateMethod::ID ] ?? '' );
	}

	public function test_a_metropolitan_city_gets_the_metro_rate_and_a_national_one_the_national_rate(): void {
		update_option(
			CityRate::OPTION,
			array(
				'metro'    => 8000,
				'nacional' => 15000,
			)
		);
		add_filter( 'aralia_national_cities', static fn() => array( 'Cali', 'Bogotá D.C.' ) );
		$metro = array_values( $this->rates( 'Medellín' ) );
		$this->assertCount( 1, $metro );
		$this->assertSame( 8000.0, (float) $metro[0]->get_cost() );
		$national = array_values( $this->rates( 'cali', 'CO-VAC' ) );
		$this->assertCount( 1, $national );
		$this->assertSame( 15000.0, (float) $national[0]->get_cost() );
		$this->assertSame( 'Envío nacional', $national[0]->get_label() );
	}

	public function test_homonyms_and_other_countries_do_not_get_the_metropolitan_rate_and_the_tax_status_is_none(): void {
		update_option(
			CityRate::OPTION,
			array(
				'metro'    => 8000,
				'nacional' => 15000,
			)
		);
		add_filter( 'aralia_national_cities', static fn() => array( 'Barbosa' ) );
		$santander = array_values( $this->rates( 'Barbosa', 'CO-SAN' ) );
		$this->assertSame( 15000.0, (float) $santander[0]->get_cost(), 'Barbosa de Santander paga la nacional' );
		$this->assertSame( array(), $this->rates( 'Medellín', 'CO-ANT', 'US' ) );
		$this->assertSame( array(), $this->rates( 'Medellín', '', 'CO' ), 'Sin departamento no hay zona metropolitana' );
		$this->assertSame( 'none', ( new CityRateMethod( 0 ) )->tax_status );
		$method = new CityRateMethod( 0 );
		$method->calculate_shipping( array() );
		$method->calculate_shipping( array( 'destination' => 'no-es-un-arreglo' ) );
		$this->assertSame( array(), $method->rates, 'Un paquete sin destino no tiene envío' );
	}

	public function test_changing_the_rates_invalidates_the_woocommerce_shipping_cache(): void {
		$before = \WC_Cache_Helper::get_transient_version( 'shipping' );
		update_option( CityRate::OPTION, array( 'metro' => 9000 ) );
		$after = \WC_Cache_Helper::get_transient_version( 'shipping' );
		$this->assertNotSame( $before, $after, 'Los carritos abiertos recalculan con la tarifa nueva' );
	}

	public function test_no_rate_is_offered_for_a_city_outside_the_list_or_when_the_rate_is_not_defined_so_payment_is_blocked(): void {
		update_option( CityRate::OPTION, array( 'metro' => 8000 ) );
		add_filter( 'aralia_national_cities', static fn() => array( 'Cali', array( 'x' ) ) );
		$this->assertSame( array(), $this->rates( 'Miami' ), 'Fuera de la lista' );
		$this->assertSame( array(), $this->rates( 'Cali', 'CO-VAC' ), 'Tarifa nacional sin definir' );
		$this->assertSame( array(), $this->rates( '' ) );
		delete_option( CityRate::OPTION );
		$this->assertSame( array(), $this->rates( 'Medellín' ), 'Sin ninguna tarifa configurada no se inventa un costo' );
	}
}
