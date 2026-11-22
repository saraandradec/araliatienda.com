<?php
/**
 * Regla del tono (T079, FR-019, SC-003): solo las piezas marcadas «Depende del tono» lo piden, y esas no entran al carrito sin él.
 *
 * @package Aralia
 */

namespace Aralia\Tone;

defined( 'ABSPATH' ) || exit;

/**
 * Parte pura (`evaluate`) y parte que lee WooCommerce (`facts_for`). Una pieza «depende del tono» si lo dice su meta `_ara_tone_dependent` (en la
 * variación, la del producto padre). Solo se considera elegido un tono que exista como término de `pa_tono` en la variación; un texto libre, un
 * id suelto o una variación sin tono no cuentan. Las piezas que NO dependen del tono nunca se bloquean ni se les pide nada.
 */
final class ToneRules {

	public const OK       = '';
	public const REQUIRED = 'tone_required';
	public const MESSAGE  = 'Elige tu tono para agregar esta pieza.';

	/**
	 * Decide con los hechos de la pieza.
	 *
	 * @param array{tone_dependent:bool,has_tone:bool} $facts Hechos.
	 * @return string `` (puede entrar al carrito) | `tone_required`.
	 */
	public static function evaluate( array $facts ): string {
		return ! empty( $facts['tone_dependent'] ) && empty( $facts['has_tone'] ) ? self::REQUIRED : self::OK;
	}

	/**
	 * Hechos de una pieza (un producto o una variación ya resuelta).
	 *
	 * @param \WC_Product $product Producto o variación.
	 * @return array{tone_dependent:bool,has_tone:bool}
	 */
	public static function facts_for( \WC_Product $product ): array {
		$parent_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		return array(
			'tone_dependent' => self::truthy( get_post_meta( $parent_id, '_ara_tone_dependent', true ) ),
			'has_tone'       => $product->is_type( 'variation' ) && self::variation_has_tone( $product->get_id() ),
		);
	}

	/**
	 * Hechos a partir de los ids que llegan al agregar al carrito (`product_id`, `variation_id`).
	 *
	 * @param int $product_id   Producto (puede ser el padre variable).
	 * @param int $variation_id Variación elegida (0 si ninguna).
	 * @return array{tone_dependent:bool,has_tone:bool}
	 */
	public static function facts_for_ids( int $product_id, int $variation_id ): array {
		$parent = $product_id;
		if ( $variation_id > 0 ) {
			$variation = wc_get_product( $variation_id );
			// Una variación que no es del producto indicado no sirve de «tono» (no se puede colar el tono de otra pieza).
			if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product_id ) {
				$variation_id = 0;
			}
		}
		return array(
			'tone_dependent' => self::truthy( get_post_meta( $parent, '_ara_tone_dependent', true ) ),
			'has_tone'       => $variation_id > 0 && self::variation_has_tone( $variation_id ),
		);
	}

	/**
	 * ¿La variación tiene un tono válido (un término existente de `pa_tono`)?
	 *
	 * @param int $variation_id Variación.
	 * @return bool
	 */
	private static function variation_has_tone( int $variation_id ): bool {
		$slug = (string) get_post_meta( $variation_id, 'attribute_pa_tono', true ); // El dato guardado: `get_attributes()` filtra por los atributos del padre.
		return '' !== $slug && taxonomy_exists( 'pa_tono' ) && false !== get_term_by( 'slug', $slug, 'pa_tono' );
	}

	/**
	 * Valor de meta como booleano (`1`, `true`, `yes`; `0`, vacío y cualquier otra cosa son falsos).
	 *
	 * @param mixed $value Valor.
	 * @return bool
	 */
	private static function truthy( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true', 'yes' ), true );
	}
}
