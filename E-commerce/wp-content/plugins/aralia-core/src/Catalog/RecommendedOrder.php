<?php
/**
 * Orden «recomendado» de los listados (T080, FR-005, FR-020).
 *
 * @package Aralia
 */

namespace Aralia\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Funciones puras. Cada pieza llega con hechos ya calculados: `tone` (tiene el tono guardado o pedido con `?tono=`), `look` (es del look guardado),
 * `in_stock` y `sales` (`total_sales`). Orden: afinidad (tono y look juntos > solo tono > solo look > ninguna) → disponible → más vendida. El
 * orden es ESTABLE: ante un empate se conserva el de entrada, para que el listado no salte entre visitas.
 */
final class RecommendedOrder {

	/**
	 * Ordena las piezas.
	 *
	 * @param array<int,array<string,mixed>> $items Piezas (`id`, `tone`, `look`, `in_stock`, `sales`).
	 * @return array<int,array<string,mixed>>
	 */
	public static function sort( array $items ): array {
		$keyed = array();
		foreach ( array_values( $items ) as $position => $item ) {
			$keyed[] = array( $position, $item );
		}
		usort(
			$keyed,
			static function ( array $a, array $b ): int {
				$by_score = self::score( $b[1] ) <=> self::score( $a[1] );
				return 0 !== $by_score ? $by_score : $a[0] <=> $b[0];
			}
		);
		return array_column( $keyed, 1 );
	}

	/**
	 * Valor de `?tono=` si es una familia conocida; nunca texto libre.
	 *
	 * @param mixed    $raw   Valor recibido.
	 * @param string[] $known Familias de tono válidas (slugs).
	 * @return string|null
	 */
	public static function tone_param( $raw, array $known ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$slug = strtolower( trim( $raw ) );
		return '' !== $slug && 1 === preg_match( '/^[a-z0-9-]{1,40}$/', $slug ) && in_array( $slug, $known, true ) ? $slug : null;
	}

	/**
	 * Clave de orden de una pieza (mayor = antes): afinidad, disponibilidad y ventas.
	 *
	 * @param array<string,mixed> $item Pieza.
	 * @return array{0:int,1:int,2:int}
	 */
	private static function score( array $item ): array {
		return array(
			( ! empty( $item['tone'] ) ? 2 : 0 ) + ( ! empty( $item['look'] ) ? 1 : 0 ),
			array_key_exists( 'in_stock', $item ) && ! $item['in_stock'] ? 0 : 1,
			max( 0, (int) ( $item['sales'] ?? 0 ) ),
		);
	}
}
