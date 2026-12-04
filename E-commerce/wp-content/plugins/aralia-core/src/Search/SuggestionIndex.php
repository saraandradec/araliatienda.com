<?php
/**
 * Índice público de sugerencias del catálogo.
 *
 * @package Aralia
 */

namespace Aralia\Search;

use Aralia\Cache\CacheInvalidator;

defined( 'ABSPATH' ) || exit;

final class SuggestionIndex {

	/**
	 * Normaliza texto para comparar palabras.
	 *
	 * @param string $text Texto de entrada.
	 * @return string
	 */
	public static function normalize( string $text ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( $text ) ) ) );
	}

	/**
	 * Ordena IDs por coincidencia textual.
	 *
	 * @param array<int,string> $entries Nombres normalizados.
	 * @param string            $query Consulta normalizada.
	 * @return list<int>
	 */
	public static function rank( array $entries, string $query ): array {
		$length = strlen( $query );
		if ( $length < 2 ) {
			return array();
		}
		$trigrams = array();
		for ( $offset = 0; $offset <= $length - 3; ++$offset ) {
			$trigrams[] = substr( $query, $offset, 3 );
		}
		$scores = array();
		foreach ( $entries as $id => $name ) {
			if ( str_starts_with( $name, $query ) ) {
				$scores[ $id ] = 0;
				continue;
			}
			if ( str_contains( $name, $query ) ) {
				$scores[ $id ] = 1;
				continue;
			}
			if ( $length < 4 ) {
				continue;
			}
			foreach ( explode( ' ', $name ) as $word ) {
				$distance = levenshtein( $query, $word );
				$ratio    = $distance / max( $length, strlen( $word ) );
				$overlap  = count( array_filter( $trigrams, static fn( string $gram ): bool => str_contains( $word, $gram ) ) );
				if ( $ratio <= 0.3 && ( 1 === $distance || $overlap > 0 ) ) {
					$scores[ $id ] = min( $scores[ $id ] ?? INF, 2 + $ratio );
				}
			}
		}
		asort( $scores, SORT_NUMERIC );
		return array_keys( $scores );
	}

	/**
	 * Carga los nombres que se pueden sugerir.
	 *
	 * @return array{products:array<int,string>,categories:array<int,string>}
	 */
	public static function entries(): array {
		$key    = CacheInvalidator::transient_key( 'search_index' );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$index = array(
			'products'   => array(),
			'categories' => array(),
		);
		$posts = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$index['products'][ $post->ID ] = self::normalize( $post->post_title );
		}
		$terms = get_terms( array( 'taxonomy' => 'product_cat' ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$index['categories'][ $term->term_id ] = self::normalize( $term->name );
			}
		}
		set_transient( $key, $index, HOUR_IN_SECONDS );
		return $index;
	}
}
