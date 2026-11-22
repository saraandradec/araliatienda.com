<?php
/**
 * Precio tachado con historial de 14 días o más (T081, FR-061, RN-05).
 *
 * @package Aralia
 */

namespace Aralia\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Funciones puras sobre la meta `_ara_price_history` (lista de {price: COP entero, since: `Y-m-d H:i:s` UTC; la última entrada es el precio vigente; mismo formato que `ProductMeta::record_price`, que usa el importador). Un precio tachado SOLO se
 * muestra si el producto estuvo a ese precio, más alto que el actual, al menos 14 días seguidos antes de bajar: se cuenta desde que ese precio
 * empezó hasta que cambió. Si el precio cambió sin registrarse (la última entrada no es el precio actual) no se inventa nada.
 */
final class PriceHistory {

	public const META     = '_ara_price_history';
	public const MIN_DAYS = 14;
	public const MAX      = 20;

	/**
	 * Engancha el registro del historial y apaga el «en oferta» nativo de WooCommerce en la tienda: el único tachado válido es el de `strike_for`.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'woocommerce_before_product_object_save', array( self::class, 'on_save' ), 10, 1 );
		add_filter( 'woocommerce_product_is_on_sale', array( self::class, 'never_on_sale' ), 10, 1 );
		add_filter( 'woocommerce_variation_is_on_sale', array( self::class, 'never_on_sale' ), 10, 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Gancho de WooCommerce.
	}

	/**
	 * Registra el precio regular (el precio del catálogo) cuando cambia, al guardar un producto o una variación.
	 *
	 * @param mixed $product Producto que WooCommerce va a guardar.
	 * @return void
	 */
	public static function on_save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$price = (float) $product->get_regular_price( 'edit' );
		if ( 1 > $price ) {
			return;
		}
		$current = $product->get_meta( self::META, true );
		$updated = self::record( $current, $price, \Aralia\Support\Clock::now() );
		$before  = is_array( $current ) ? $current : array();
		if ( $before !== $updated ) {
			$product->update_meta_data( self::META, $updated );
		}
	}

	/**
	 * Precio tachado de un producto o variación con el precio vigente del catálogo, o null.
	 *
	 * @param \WC_Product $product Producto.
	 * @return float|null
	 */
	public static function strike_for( \WC_Product $product ): ?float {
		return self::strike_price( $product->get_meta( self::META, true ), (float) $product->get_regular_price(), \Aralia\Support\Clock::now() );
	}

	/**
	 * Fuera del panel, WooCommerce nunca marca «en oferta»: su tachado (precio de oferta) no verifica los 14 días.
	 *
	 * @param mixed $on_sale Valor de WooCommerce.
	 * @return bool
	 */
	public static function never_on_sale( $on_sale ): bool {
		return is_admin() ? (bool) $on_sale : false;
	}

	/**
	 * Precio anterior que se puede tachar, o null.
	 *
	 * @param mixed $history Meta `_ara_price_history`.
	 * @param float $current Precio vigente.
	 * @param int   $now     Hora actual (segundos Unix).
	 * @return float|null
	 */
	public static function strike_price( $history, float $current, int $now ): ?float {
		$entries = self::clean( $history );
		$count   = count( $entries );
		if ( $count < 2 || $now < 0 || abs( $entries[ $count - 1 ]['price'] - $current ) > 0.5 ) {
			return null;
		}
		// Del más reciente al más antiguo: el primer precio MÁS ALTO que el actual y que duró lo suficiente.
		for ( $i = $count - 2; $i >= 0; $i-- ) {
			$lasted = $entries[ $i + 1 ]['at'] - $entries[ $i ]['at'];
			if ( $entries[ $i ]['price'] > $current + 0.5 && $lasted >= self::MIN_DAYS * 86400 ) {
				return (float) $entries[ $i ]['price'];
			}
		}
		return null;
	}

	/**
	 * Añade un precio al historial solo si cambió, y conserva lo más reciente.
	 *
	 * @param mixed $history Meta actual.
	 * @param float $price   Precio nuevo (> 0).
	 * @param int   $now     Hora del cambio.
	 * @return array<int,array{price:int,since:string}>
	 */
	public static function record( $history, float $price, int $now ): array {
		$entries = array_map(
			static fn( array $e ): array => array(
				'price' => $e['price'],
				'since' => gmdate( 'Y-m-d H:i:s', $e['at'] ),
			),
			self::clean( $history )
		);
		if ( 1 > $price ) {
			return $entries;
		}
		$last = array() === $entries ? null : $entries[ count( $entries ) - 1 ]['price'];
		if ( null === $last || (int) round( $price ) !== $last ) {
			$entries[] = array(
				'price' => (int) round( $price ),
				'since' => gmdate( 'Y-m-d H:i:s', $now ),
			);
		}
		return array_slice( $entries, -self::MAX );
	}

	/**
	 * Entradas válidas, en orden cronológico.
	 *
	 * @param mixed $history Meta.
	 * @return array<int,array{price:int,at:int}>
	 */
	private static function clean( $history ): array {
		$out = array();
		foreach ( is_array( $history ) ? $history : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['price'], $entry['since'] ) || ! is_numeric( $entry['price'] ) || ! is_string( $entry['since'] ) ) {
				continue;
			}
			try {
				$at = ( new \DateTimeImmutable( $entry['since'], new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
			} catch ( \Exception $e ) {
				unset( $e );
				continue;
			}
			if ( (int) $entry['price'] <= 0 ) {
				continue;
			}
			$out[] = array(
				'price' => (int) $entry['price'],
				'at'    => $at,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );
		return $out;
	}
}
