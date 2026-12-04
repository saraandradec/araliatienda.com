<?php
/**
 * Cálculo y reparto del precio de un set de piezas sueltas.
 *
 * @package Aralia
 */

namespace Aralia\Sets;

defined( 'ABSPATH' ) || exit;

final class Pricing {

	/**
	 * Cotización en COP de las piezas principales guardadas en el panel.
	 *
	 * @param array<string,mixed> $definition Composición del set.
	 * @return array{subtotal:int,total:int,show_value:bool,lines:array<array-key,int>}|null
	 */
	public static function catalog_quote( array $definition ): ?array {
		$fixed = 'fixed' === ( $definition['kind'] ?? '' );
		$ids   = $fixed ? array( $definition['fixed_product_id'] ?? 0 ) : array_column( $definition['steps'] ?? array(), 'default_product_id' );
		$lines = array();
		foreach ( $ids as $id ) {
			$product = $id ? wc_get_product( $id ) : false;
			if ( ! $product || '' === $product->get_price() ) {
				return null;
			}
			// Un set con tonos de distinto precio requiere una selección para cotizarse.
			if ( $product instanceof \WC_Product_Variable && $product->get_variation_price( 'min' ) !== $product->get_variation_price( 'max' ) ) {
				return null;
			}
			$lines[] = (int) round( (float) $product->get_price() );
		}
		try {
			$quote = self::quote( $lines, $fixed ? 0 : (int) ( $definition['price_adjustment'] ?? 0 ) );
			if ( $fixed ) {
				$components = get_post_meta( $ids[0], '_ara_components', true );
				if ( is_array( $components ) && FixedSets::valid( $components, $ids[0] ) ) {
					$steps    = array_map( static fn( $id ) => array( 'default_product_id' => $id ), $components );
					$separate = self::catalog_quote( array( 'steps' => $steps ) );
					if ( $separate ) {
						$quote['subtotal']   = $separate['total'];
						$quote['show_value'] = $quote['total'] < $quote['subtotal'];
					}
				}
			}
			return $quote;
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Marca los sets que usan la pieza cuyo precio efectivo cambió.
	 *
	 * @param int    $meta_id ID del metadato.
	 * @param int    $product_id Producto o variación.
	 * @param string $key Clave modificada.
	 */
	public static function price_updated( $meta_id, int $product_id, string $key ): void {
		if ( '_price' !== $key ) {
			return;
		}
		$changed = array( $product_id );
		if ( 'product_variation' === get_post_type( $product_id ) ) {
			$changed[] = wp_get_post_parent_id( $product_id );
		}
		$sets = get_posts(
			array(
				'post_type'      => SetPostType::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $sets as $id ) {
			$definition = get_post_meta( $id, SetPostType::META, true );
			if ( ! is_array( $definition ) ) {
				continue;
			}
			$pieces = array();
			if ( ! empty( $definition['fixed_product_id'] ) ) {
				$fixed    = $definition['fixed_product_id'];
				$pieces   = (array) get_post_meta( $fixed, '_ara_components', true );
				$pieces[] = $fixed;
			}
			foreach ( $definition['steps'] ?? array() as $step ) {
				$pieces[] = $step['default_product_id'];
				$pieces   = array_merge( $pieces, $step['alternatives'] );
			}
			if ( array_intersect( $changed, $pieces ) ) {
				update_post_meta( $id, '_ara_review_price', '1' );
			}
		}
	}

	/**
	 * Consulta las existencias actuales de la composición guardada.
	 *
	 * @param array<string,mixed> $definition Composición del set.
	 */
	public static function availability( array $definition ): string {
		if ( 'fixed' === ( $definition['kind'] ?? '' ) ) {
			return self::in_stock( (int) ( $definition['fixed_product_id'] ?? 0 ) ) ? 'available' : 'soldout';
		}
		$steps = $definition['steps'] ?? array();
		if ( ! $steps ) {
			return 'soldout';
		}
		$status = 'available';
		foreach ( $steps as $step ) {
			if ( self::in_stock( (int) $step['default_product_id'] ) ) {
				continue;
			}
			foreach ( $step['alternatives'] as $alternative ) {
				if ( self::in_stock( (int) $alternative ) ) {
					$status = 'available_with_change';
					continue 2;
				}
			}
			return 'soldout';
		}
		return $status;
	}

	/**
	 * Comprueba también las variaciones comprables de productos con tono.
	 *
	 * @param int $id Producto o variación.
	 */
	private static function in_stock( int $id ): bool {
		$product = $id > 0 ? wc_get_product( $id ) : false;
		if ( ! $product || 'publish' !== $product->get_status() || 'instock' !== $product->get_stock_status() || ! $product->is_purchasable() ) {
			return false;
		}
		if ( $product instanceof \WC_Product_Variable ) {
			foreach ( $product->get_visible_children() as $child ) {
				if ( self::in_stock( $child ) ) {
					return true;
				}
			}
			return false;
		}
		return true;
	}

	/**
	 * Suma los precios y reparte el ajuste en unidades monetarias menores.
	 *
	 * @param array<array-key,int> $line_prices Subtotal de cada línea antes del ajuste.
	 * @param int                 $adjustment Ajuste manual del set.
	 * @return array{subtotal:int,total:int,show_value:bool,lines:array<array-key,int>}
	 * @throws \InvalidArgumentException Si la composición o el ajuste no son válidos.
	 */
	public static function quote( array $line_prices, int $adjustment = 0 ): array {
		if ( ! $line_prices || min( $line_prices ) < 0 ) {
			throw new \InvalidArgumentException( 'El set requiere precios de línea no negativos.' );
		}
		$subtotal = array_sum( $line_prices );
		$total    = $subtotal + $adjustment;
		$largest  = max( $line_prices );
		if ( ! is_int( $subtotal ) || ! is_int( $total ) || $total < 0
			|| ( $largest > 0 && abs( $adjustment ) > intdiv( PHP_INT_MAX, $largest ) ) ) {
			throw new \InvalidArgumentException( 'El ajuste del set queda fuera del rango permitido.' );
		}

		$lines     = $line_prices;
		$remaining = $adjustment;
		if ( $subtotal > 0 ) {
			foreach ( $line_prices as $key => $price ) {
				$share          = intdiv( $adjustment * $price, $subtotal );
				$lines[ $key ] += $share;
				$remaining     -= $share;
			}
		}
		// Prioriza las líneas más caras y sigue con la siguiente si la primera quedaría negativa.
		arsort( $line_prices, SORT_NUMERIC );
		foreach ( array_keys( $line_prices ) as $key ) {
			if ( 0 === $remaining ) {
				break;
			}
			$share          = max( -$lines[ $key ], $remaining );
			$lines[ $key ] += $share;
			$remaining     -= $share;
		}

		return array(
			'subtotal'   => $subtotal,
			'total'      => $total,
			'show_value' => $total < $subtotal,
			'lines'      => $lines,
		);
	}
}
