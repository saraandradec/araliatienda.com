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
	 * ¿La pieza depende del tono? Única definición: la usan el carrito y `PublishRule`. Verdadero con `true`, `1`, `'1'`, `'yes'`, `'true'` y `'on'`
	 * (sin distinguir mayúsculas); cualquier otra cosa, incluido el vacío, es falso.
	 *
	 * @param int $product_id Producto (el padre si es variable).
	 * @return bool
	 */
	public static function is_tone_dependent( int $product_id ): bool {
		return $product_id > 0 && self::truthy( get_post_meta( $product_id, '_ara_tone_dependent', true ) );
	}

	/**
	 * Hechos de una pieza (un producto o una variación ya resuelta).
	 *
	 * @param \WC_Product $product Producto o variación.
	 * @return array{tone_dependent:bool,has_tone:bool}
	 */
	public static function facts_for( \WC_Product $product ): array {
		$is_variation = $product->is_type( 'variation' );
		$dependent    = self::is_tone_dependent( $is_variation ? $product->get_parent_id() : $product->get_id() );
		return array(
			'tone_dependent' => $dependent,
			'has_tone'       => $dependent && $is_variation && self::variation_has_tone( $product->get_id() ), // Sin leer nada más si la pieza no depende del tono.
		);
	}

	/**
	 * Hechos a partir de los ids que llegan al agregar al carrito (`product_id`, `variation_id`).
	 *
	 * Algunas entradas de WooCommerce (`?add-to-cart=` y `wc-ajax=add_to_cart`) llaman al filtro con el id de una VARIACIÓN como `product_id` y sin
	 * `variation_id`: se resuelve a su padre y a ella misma.
	 *
	 * @param int $product_id   Producto (puede ser el padre variable o, en esas entradas, una variación).
	 * @param int $variation_id Variación elegida (0 si ninguna).
	 * @return array{tone_dependent:bool,has_tone:bool}
	 */
	public static function facts_for_ids( int $product_id, int $variation_id ): array {
		if ( $product_id > 0 && 0 === $variation_id && 'product_variation' === get_post_type( $product_id ) ) {
			$variation_id = $product_id;
			$product_id   = (int) wp_get_post_parent_id( $variation_id );
		}
		$dependent = self::is_tone_dependent( $product_id );
		if ( ! $dependent ) {
			return array(
				'tone_dependent' => false,
				'has_tone'       => false,
			);
		}
		if ( $variation_id > 0 ) {
			// Una variación que no es del producto indicado no sirve de «tono» (no se puede colar el tono de otra pieza).
			$variation_id = (int) wp_get_post_parent_id( $variation_id ) === $product_id && 'product_variation' === get_post_type( $variation_id ) ? $variation_id : 0;
		}
		return array(
			'tone_dependent' => true,
			'has_tone'       => $variation_id > 0 && self::variation_has_tone( $variation_id ),
		);
	}

	/**
	 * ¿La variación tiene un tono válido (un término existente de `pa_tono`)? «Cualquier tono» (meta vacía) NO cuenta: el diseño es una variación por
	 * tono. Lo usa también `PublishRule` para no dejar publicar una variación sin tono.
	 *
	 * @param int $variation_id Variación.
	 * @return bool
	 */
	public static function variation_has_tone( int $variation_id ): bool {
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
		return true === $value || 1 === $value || ( is_string( $value ) && in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true ) );
	}
}
