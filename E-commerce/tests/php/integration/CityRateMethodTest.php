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
		delete_option( CityRate::OPTION );
		parent::tear_down();
	}

	/**
	 * @param string $city Ciudad del paquete.
	 * @return \WC_Shipping_Rate[]
	 */
	private function rates( string $city ): array {
		$method = new CityRateMethod( 0 );
		$method->calculate_shipping( array( 'destination' => array( 'city' => $city ) ) );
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
		$national = array_values( $this->rates( 'cali' ) );
		$this->assertCount( 1, $national );
		$this->assertSame( 15000.0, (float) $national[0]->get_cost() );
		$this->assertSame( 'Envío nacional', $national[0]->get_label() );
	}

	public function test_no_rate_is_offered_for_a_city_outside_the_list_or_when_the_rate_is_not_defined_so_payment_is_blocked(): void {
		update_option( CityRate::OPTION, array( 'metro' => 8000 ) );
		add_filter( 'aralia_national_cities', static fn() => array( 'Cali' ) );
		$this->assertSame( array(), $this->rates( 'Miami' ), 'Fuera de la lista' );
		$this->assertSame( array(), $this->rates( 'Cali' ), 'Tarifa nacional sin definir' );
		$this->assertSame( array(), $this->rates( '' ) );
		delete_option( CityRate::OPTION );
		$this->assertSame( array(), $this->rates( 'Medellín' ), 'Sin ninguna tarifa configurada no se inventa un costo' );
	}
}
