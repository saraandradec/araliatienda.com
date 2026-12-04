<?php
/**
 * Construcción de looks a partir de las piezas candidatas de cada marca.
 *
 * @package Aralia
 */

namespace Aralia\FullFace;

use Aralia\Catalog\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class Builder {

	/**
	 * Lee el catálogo publicado de una marca y reutiliza el look hasta la siguiente purga.
	 *
	 * @param int $brand ID de product_brand.
	 * @return array<string,mixed>
	 */
	public static function for_brand( int $brand ): array {
		$key    = \Aralia\Cache\CacheInvalidator::transient_key( 'ff_priced_' . $brand );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$ids        = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'has_password'   => false,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'tax_query'      => array(
					array(
						'taxonomy' => 'product_brand',
						'terms'    => $brand,
					),
				), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			)
		);
		$candidates = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->is_purchasable() || 'instock' !== $product->get_stock_status() || ! in_array( $product->get_catalog_visibility(), array( 'visible', 'catalog' ), true ) ) {
				continue;
			}
			$steps = wp_get_post_terms( $id, 'aralia_paso', array( 'fields' => 'slugs' ) );
			if ( ! is_array( $steps ) || ! $steps ) {
				continue;
			}
			$requires = \Aralia\Tone\ToneRules::is_tone_dependent( $id );
			$tones    = array();
			$price    = (int) round( (float) $product->get_price() );
			if ( $product instanceof \WC_Product_Variable ) {
				$prices = array();
				foreach ( $product->get_visible_children() as $child ) {
					$variant = wc_get_product( $child );
					if ( ! $variant || 'publish' !== $variant->get_status() || '' !== get_post_field( 'post_password', $child ) || 'instock' !== $variant->get_stock_status() || ! $variant->is_purchasable() || ( $requires && ! \Aralia\Tone\ToneRules::variation_has_tone( $child ) ) ) {
						continue;
					}
					$tones[]  = get_post_meta( $child, 'attribute_pa_tono', true );
					$prices[] = (int) round( (float) $variant->get_price() );
				}
				if ( ! $prices ) {
					continue;
				}
				$price = min( $prices );
			} elseif ( ! $product instanceof \WC_Product_Simple ) {
				continue;
			}
			foreach ( $steps as $step ) {
				$candidates[ $step ][] = array(
					'id'            => $id,
					'sales'         => $product->get_total_sales(),
					'price'         => $price,
					'requires_tone' => $requires,
					'in_stock'      => true,
					'tones'         => $tones,
				);
			}
		}
		$pins                = get_term_meta( $brand, '_ara_ff_pins', true );
		$look                = self::look( $brand, $candidates, is_array( $pins ) ? array_map( 'intval', $pins ) : array(), (int) get_option( 'aralia_ff_min_steps', 4 ) );
		$look['composition'] = array();
		foreach ( $look['steps'] as $step => $line ) {
			if ( $line['product_id'] ) {
				$look['composition'][] = array(
					'step_key'           => $step,
					'default_product_id' => $line['product_id'],
					'alternatives'       => array_values( array_diff( array_column( $candidates[ $step ], 'id' ), array( $line['product_id'] ) ) ),
				);
			}
		}
		set_transient( $key, $look, HOUR_IN_SECONDS );
		return $look;
	}

	/**
	 * Selecciona la pieza de cada paso, priorizando la fijada si tiene stock.
	 *
	 * @param int                              $brand Marca de las candidatas.
	 * @param array<string,list<array<string,mixed>>> $candidates Piezas de esa marca por paso.
	 * @param array<string,int>                $pins Productos fijados por paso.
	 * @param int                              $minimum Número mínimo de pasos.
	 * @return array{brand_id:int,steps:array<string,array{product_id:int|null,price:int,variation_required:bool}>,total:int,eligible:bool}
	 */
	public static function look( int $brand, array $candidates, array $pins = array(), int $minimum = 4 ): array {
		$steps   = array();
		$total   = 0;
		$covered = 0;
		foreach ( array_keys( Taxonomies::STEPS ) as $step ) {
			$best = null;
			foreach ( $candidates[ $step ] ?? array() as $piece ) {
				if ( ! $piece['in_stock'] || ( $piece['requires_tone'] && ! $piece['tones'] ) ) {
					continue;
				}
				if ( isset( $pins[ $step ] ) && $piece['id'] === $pins[ $step ] ) {
					$best = $piece;
					break;
				}
				if ( null === $best || $piece['sales'] > $best['sales'] || ( $piece['sales'] === $best['sales'] && $piece['id'] < $best['id'] ) ) {
					$best = $piece;
				}
			}
			$steps[ $step ] = array(
				'product_id'         => $best['id'] ?? null,
				'price'              => $best['price'] ?? 0,
				'variation_required' => $best['requires_tone'] ?? false,
			);
			if ( null !== $best ) {
				++$covered;
				$total += $best['price'];
			}
		}
		return array(
			'brand_id' => $brand,
			'steps'    => $steps,
			'total'    => $total,
			'eligible' => $covered >= max( 1, min( count( $steps ), $minimum ) ),
		);
	}

	/**
	 * Determina si hay suficientes marcas distintas para mostrar la sección.
	 *
	 * @param array<array{brand_id:int,eligible:bool}> $looks Looks.
	 */
	public static function section_visible( array $looks ): bool {
		$brands = array();
		foreach ( $looks as $look ) {
			if ( $look['eligible'] ) {
				$brands[ $look['brand_id'] ] = true;
			}
		}
		return count( $brands ) >= 2;
	}
}
