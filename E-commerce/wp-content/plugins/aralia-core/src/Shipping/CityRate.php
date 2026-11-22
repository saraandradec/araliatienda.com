<?php
/**
 * Envío por ciudad: tarifa metropolitana y nacional (T090, FR-055, R-10).
 *
 * @package Aralia
 */

namespace Aralia\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Funciones puras. La zona sale de la ciudad: los diez municipios del Valle de Aburrá son `metro`; las del catálogo de municipios (lista que recibe
 * quien llama) son `nacional`; cualquier otra NO tiene zona y bloquea el pago. El costo sale de la opción `aralia_rates` (`metro`, `nacional`);
 * una tarifa sin definir (hasta que Sara la fije) también bloquea: nunca se inventa un costo.
 */
final class CityRate {

	public const METRO    = 'metro';
	public const NATIONAL = 'nacional';
	public const OPTION   = 'aralia_rates';

	public const METRO_CITIES = array(
		'medellin',
		'bello',
		'itagui',
		'envigado',
		'sabaneta',
		'la estrella',
		'caldas',
		'copacabana',
		'girardota',
		'barbosa',
	);

	/**
	 * Zona de una ciudad, o null si no se envía allí.
	 *
	 * @param string   $city     Ciudad tal como la escribió o eligió la clienta.
	 * @param string[] $national Municipios con envío nacional (nombres del catálogo).
	 * @return string|null `metro` | `nacional` | null.
	 */
	public static function zone( string $city, array $national ): ?string {
		$key = self::normalise( $city );
		if ( '' === $key || 1 !== preg_match( '/^[a-z0-9 .\-]{2,60}$/', $key ) ) {
			return null;
		}
		if ( in_array( $key, self::METRO_CITIES, true ) ) {
			return self::METRO;
		}
		foreach ( $national as $name ) {
			if ( is_string( $name ) && self::normalise( $name ) === $key ) {
				return self::NATIONAL;
			}
		}
		return null;
	}

	/**
	 * Costo de una zona con las tarifas configuradas.
	 *
	 * @param string|null          $zone  Zona.
	 * @param array<string,mixed>  $rates Opción `aralia_rates`.
	 * @return float|null Null si no hay zona o la tarifa no está definida o no es válida.
	 */
	public static function cost( ?string $zone, array $rates ): ?float {
		if ( null === $zone || ! array_key_exists( $zone, $rates ) || ! is_numeric( $rates[ $zone ] ) || (float) $rates[ $zone ] < 0 ) {
			return null;
		}
		return (float) $rates[ $zone ];
	}

	/**
	 * Cotización completa.
	 *
	 * @param string               $city     Ciudad.
	 * @param string[]             $national Municipios nacionales.
	 * @param array<string,mixed>  $rates    Tarifas.
	 * @return array{zone:?string,cost:?float,blocked:string} `blocked`: `` (se puede enviar) | `city` (fuera de la lista) | `rate` (tarifa sin definir).
	 */
	public static function quote( string $city, array $national, array $rates ): array {
		$zone = self::zone( $city, $national );
		if ( null === $zone ) {
			return array(
				'zone'    => null,
				'cost'    => null,
				'blocked' => 'city',
			);
		}
		$cost = self::cost( $zone, $rates );
		return array(
			'zone'    => $zone,
			'cost'    => $cost,
			'blocked' => null === $cost ? 'rate' : '',
		);
	}

	/**
	 * Minúsculas, sin tildes y con espacios simples (solo eso: no se «corrige» la ciudad).
	 *
	 * @param string $city Ciudad.
	 * @return string
	 */
	public static function normalise( string $city ): string {
		$city = trim( preg_replace( '/\s+/u', ' ', $city ) ?? '' );
		$city = strtr(
			mb_strtolower( $city, 'UTF-8' ),
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
		return $city;
	}
}
