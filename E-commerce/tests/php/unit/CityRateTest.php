<?php
/**
 * Envío por ciudad: tarifa metropolitana, nacional y bloqueo de lo que no está en la lista (T077, T090, FR-055).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Shipping\CityRate;
use PHPUnit\Framework\TestCase;

final class CityRateTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	private const NATIONAL = array( 'Bogotá D.C.', 'Cali', 'Barranquilla', 'Bucaramanga' );

	public function test_the_ten_metropolitan_municipalities_are_metro_whatever_the_case_or_accents(): void {
		foreach ( array( 'Medellín', 'medellin', 'BELLO', 'Itagüí', 'itagui', 'Envigado', 'Sabaneta', 'La Estrella', 'la  estrella', 'Caldas', 'Copacabana', 'Girardota', 'Barbosa' ) as $city ) {
			$this->assertSame( CityRate::METRO, CityRate::zone( $city, self::NATIONAL ), $city );
		}
		$this->assertCount( 10, CityRate::METRO_CITIES );
	}

	public function test_cities_in_the_national_list_are_national_and_anything_else_is_blocked(): void {
		$this->assertSame( CityRate::NATIONAL, CityRate::zone( 'bogota d.c.', self::NATIONAL ) );
		$this->assertSame( CityRate::NATIONAL, CityRate::zone( ' CALI ', self::NATIONAL ) );
		$this->assertNull( CityRate::zone( 'Miami', self::NATIONAL ), 'Una ciudad fuera de la lista bloquea el pago' );
		$this->assertNull( CityRate::zone( '', self::NATIONAL ) );
		$this->assertNull( CityRate::zone( 'Cali; DROP TABLE', self::NATIONAL ) );
		$this->assertSame( CityRate::METRO, CityRate::zone( 'Medellín', array() ), 'Una metropolitana no depende de la lista nacional' );
	}

	public function test_the_cost_comes_from_the_configured_rates_and_an_undefined_rate_blocks(): void {
		$rates = array(
			'metro'    => 8000,
			'nacional' => '15000',
		);
		$this->assertSame( 8000.0, CityRate::cost( CityRate::METRO, $rates ) );
		$this->assertSame( 15000.0, CityRate::cost( CityRate::NATIONAL, $rates ) );
		$this->assertNull( CityRate::cost( CityRate::NATIONAL, array( 'metro' => 8000 ) ), 'Tarifa sin definir: no se inventa un costo' );
		$this->assertNull( CityRate::cost( CityRate::METRO, array( 'metro' => -1 ) ) );
		$this->assertNull( CityRate::cost( CityRate::METRO, array( 'metro' => 'gratis' ) ) );
		$this->assertNull( CityRate::cost( null, $rates ) );
		$this->assertSame( 0.0, CityRate::cost( CityRate::METRO, array( 'metro' => 0 ) ), 'Envío gratis explícito sí es válido' );
	}

	public function test_quote_combines_zone_and_cost_and_explains_why_it_blocks(): void {
		$rates = array(
			'metro'    => 8000,
			'nacional' => 15000,
		);
		$this->assertSame(
			array(
				'zone'    => 'metro',
				'cost'    => 8000.0,
				'blocked' => '',
			),
			CityRate::quote( 'Medellín', self::NATIONAL, $rates )
		);
		$this->assertSame( 'city', CityRate::quote( 'Miami', self::NATIONAL, $rates )['blocked'] );
		$this->assertSame( 'rate', CityRate::quote( 'Cali', self::NATIONAL, array( 'metro' => 8000 ) )['blocked'] );
	}

	public function test_normalise_strips_accents_case_and_extra_spaces_only(): void {
		$this->assertSame( 'la estrella', CityRate::normalise( "  La   ESTRELLA\t" ) );
		$this->assertSame( 'bogota d.c.', CityRate::normalise( 'Bogotá D.C.' ) );
		$this->assertSame( 'narino', CityRate::normalise( 'Nariño' ) );
	}
}
