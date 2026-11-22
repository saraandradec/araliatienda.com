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

	public const COUNTRY     = 'CO';
	public const METRO_STATE = 'CO-ANT'; // Antioquia en WooCommerce 11 (`i18n/states.php`).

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
	 * @param string      $city     Ciudad tal como la escribió o eligió la clienta.
	 * @param string[]    $national Municipios con envío nacional (nombres del catálogo).
	 * @param string|null $country  País del destino; con uno distinto de CO no hay envío. Null = no se comprueba (pruebas de la lista).
	 * @param string|null $state    Departamento (`CO-ANT`...). La zona metropolitana EXIGE Antioquia: hay homónimos de Barbosa, Caldas y La
	 *                              Estrella en otros departamentos. Null = no se comprueba (pruebas de la lista).
	 * @return string|null `metro` | `nacional` | null.
	 */
	public static function zone( string $city, array $national, ?string $country = null, ?string $state = null ): ?string {
		if ( null !== $country && self::COUNTRY !== strtoupper( $country ) ) {
			return null;
		}
		$key = self::normalise( $city );
		if ( '' === $key || 1 !== preg_match( '/^[a-z0-9 .\-]{2,80}$/', $key ) ) {
			return null;
		}
		if ( in_array( $key, self::METRO_CITIES, true ) && ( null === $state || self::METRO_STATE === strtoupper( $state ) ) ) {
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
		if ( null === $zone || ! array_key_exists( $zone, $rates ) || ! is_numeric( $rates[ $zone ] ) || ! is_finite( (float) $rates[ $zone ] ) || (float) $rates[ $zone ] < 0 || (float) $rates[ $zone ] > 1000000 ) {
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
	 * @param string|null          $country  País del destino.
	 * @param string|null          $state    Departamento del destino.
	 * @return array{zone:?string,cost:?float,blocked:string} `blocked`: `` (se puede enviar) | `city` (fuera de la lista) | `rate` (tarifa sin definir).
	 */
	public static function quote( string $city, array $national, array $rates, ?string $country = null, ?string $state = null ): array {
		$zone = self::zone( $city, $national, $country, $state );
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
	 * Minúsculas, sin tildes ni signos de agrupación (`,` `(` `)` `'` `/`) y con espacios simples: así «Bogotá, D.C.» y «Bogotá D.C.» son la misma ciudad.
	 * No se «corrige» la ciudad. Admite texto con tildes descompuestas (NFD: teclados de macOS e iOS).
	 *
	 * @param string $city Ciudad.
	 * @return string
	 */
	public static function normalise( string $city ): string {
		$city = mb_substr( $city, 0, 100 ); // Tope antes de procesar: la entrada es de la clienta.
		if ( class_exists( '\\Normalizer' ) ) {
			$city = (string) \Normalizer::normalize( $city, \Normalizer::FORM_C );
		}
		$city = strtr(
			mb_strtolower( $city, 'UTF-8' ),
			array(
				'á' => 'a',
				'à' => 'a',
				'â' => 'a',
				'ä' => 'a',
				'é' => 'e',
				'è' => 'e',
				'ê' => 'e',
				'ë' => 'e',
				'í' => 'i',
				'ì' => 'i',
				'î' => 'i',
				'ï' => 'i',
				'ó' => 'o',
				'ò' => 'o',
				'ô' => 'o',
				'ö' => 'o',
				'ú' => 'u',
				'ù' => 'u',
				'û' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
				'ç' => 'c',
			)
		);
		$city = preg_replace( '/\p{Mn}/u', '', $city ) ?? ''; // Tildes combinantes sueltas (NFD).
		$city = preg_replace( '/[,()\'’\/]/u', ' ', $city ) ?? '';
		return trim( preg_replace( '/\s+/u', ' ', $city ) ?? '' );
	}
}
