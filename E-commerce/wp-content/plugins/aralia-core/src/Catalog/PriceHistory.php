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
 * muestra si el precio INMEDIATAMENTE ANTERIOR es más alto que el actual y duró al menos 14 días seguidos antes de bajar (regla conservadora:
 * un precio más viejo no se «rescata» por encima de uno intermedio más bajo, que sería publicidad engañosa). Si el precio cambió sin registrarse (la última entrada no es el precio actual) no se inventa nada.
 */
final class PriceHistory {

	public const META     = '_ara_price_history';
	public const MIN_DAYS = 14;
	public const MAX      = 20;

	/**
	 * Engancha el registro del historial. El precio de oferta nativo se elimina en el origen (`on_save`): el único tachado válido es el de `strike_for`.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'woocommerce_before_product_object_save', array( self::class, 'on_save' ), 10, 1 );
	}

	/**
	 * Al guardar un producto o variación: (1) elimina el precio de oferta nativo y sus fechas (el precio es siempre el del catálogo: T086; el
	 * tachado de WooCommerce, también el de los bloques y la Store API, no verifica los 14 días) y (2) registra el precio regular vigente.
	 * El historial se parte SIEMPRE del valor guardado en la base de datos, nunca del que traiga el objeto: un guardado solo puede AÑADIR el
	 * precio vigente (no se puede falsificar por importación CSV ni por código que escriba la meta).
	 *
	 * @param mixed $product Producto que WooCommerce va a guardar.
	 * @return void
	 */
	public static function on_save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		if ( '' !== (string) $product->get_sale_price( 'edit' ) || null !== $product->get_date_on_sale_from( 'edit' ) || null !== $product->get_date_on_sale_to( 'edit' ) ) {
			$product->set_sale_price( '' );
			$product->set_date_on_sale_from( null );
			$product->set_date_on_sale_to( null );
		}
		$price = (float) $product->get_regular_price( 'edit' );
		if ( 1 > $price ) {
			return;
		}
		$stored  = $product->get_id() > 0 ? get_post_meta( $product->get_id(), self::META, true ) : array();
		$updated = self::record( $stored, $price, \Aralia\Support\Clock::now() );
		$current = $product->get_meta( self::META, true );
		if ( ( is_array( $current ) ? $current : array() ) !== $updated ) {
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
		return self::strike_price( $product->get_meta( self::META, true ), (float) $product->get_regular_price( 'edit' ), \Aralia\Support\Clock::now() );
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
		// Solo el precio INMEDIATAMENTE anterior: tiene que ser más alto que el actual y haber durado el mínimo antes de bajar.
		$previous = $entries[ $count - 2 ];
		$lasted   = $entries[ $count - 1 ]['at'] - $previous['at'];
		if ( $previous['price'] > $current + 0.5 && $lasted >= self::MIN_DAYS * 86400 ) {
			return (float) $previous['price'];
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
			if ( 1 > (int) round( (float) $entry['price'] ) ) {
				continue;
			}
			$out[] = array(
				'price' => (int) round( (float) $entry['price'] ),
				'at'    => $at,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );
		return $out;
	}
}
