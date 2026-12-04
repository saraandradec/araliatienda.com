<?php
/**
 * Filtros y orden recomendado de los listados (T084).
 *
 * @package Aralia
 */

namespace Aralia\Catalog;

defined( 'ABSPATH' ) || exit;

final class CatalogListing {

	private const ORDER           = 'recomendado';
	private const CACHEABLE_TONES = 6;

	private static bool $prioritized_image = false;

	/** Indica si debe priorizarse esta primera foto del listado principal. */
	public static function should_prioritize_image(): bool {
		if ( self::$prioritized_image || ! self::is_listing() ) {
			return false;
		}
		self::$prioritized_image = true;
		return true;
	}

	/**
	 * Registra los ajustes del catálogo de WooCommerce.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_default_catalog_orderby', array( self::class, 'default_order' ) );
		add_filter( 'woocommerce_catalog_orderby', array( self::class, 'order_options' ) );
		add_action( 'woocommerce_product_query', array( self::class, 'mark_query' ) );
		add_filter( 'query_loop_block_query_vars', array( self::class, 'mark_collection' ), 20, 2 );
		add_filter( 'posts_clauses', array( self::class, 'rank' ), 30, 2 );
		add_filter( 'render_block_data', array( self::class, 'resolve_filters' ) );
		add_action( 'template_redirect', array( self::class, 'limit_cache_variants' ) );
	}

	/** ¿Estamos en la tienda o en una categoría de producto? */
	public static function is_listing(): bool {
		return function_exists( 'is_shop' ) && ( is_shop() || is_product_category() );
	}

	/** @param string $order Orden de WooCommerce. */
	public static function default_order( string $order ): string {
		return self::is_listing() ? self::ORDER : $order;
	}

	/**
	 * @param array<string,string> $options Órdenes admitidos.
	 * @return array<string,string>
	 */
	public static function order_options( array $options ): array {
		return self::is_listing() ? array( self::ORDER => __( 'Recomendado', 'aralia' ) ) + $options : $options;
	}

	/** Solo la URL base y las seis primeras familias pueden entrar en la caché compartida. */
	public static function limit_cache_variants(): void {
		if ( ! self::is_listing() ) {
			return;
		}
		$query = filter_input( INPUT_SERVER, 'QUERY_STRING', FILTER_UNSAFE_RAW );
		if ( null === $query || '' === $query ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Se inspeccionan las claves de una URL pública.
		$only_tone = array( 'tono' ) === array_keys( $_GET );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $only_tone ) {
			$tone  = self::parameter( 'tono' );
			$tones = get_terms(
				array(
					'taxonomy'   => 'pa_tono',
					'fields'     => 'slugs',
					'hide_empty' => false,
					'orderby'    => 'term_id',
					'number'     => self::CACHEABLE_TONES,
				)
			);
			if ( 'tono=' . rawurlencode( $tone ) === $query && is_array( $tones ) && in_array( $tone, $tones, true ) ) {
				return;
			}
		}
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'Aralía: variante de catálogo' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Acción de LiteSpeed Cache.
	}

	/** @param \WP_Query $query Consulta principal de WooCommerce. */
	public static function mark_query( \WP_Query $query ): void {
		if ( self::is_listing() && $query->is_main_query() ) {
			$query->set( 'has_password', false );
			$query->set( 'aralia_catalog_rank', self::uses_recommended_order() );
		}
	}

	/**
	 * @param array<string,mixed> $query Consulta de la colección.
	 * @param \WP_Block           $block Bloque.
	 * @return array<string,mixed>
	 */
	public static function mark_collection( array $query, \WP_Block $block ): array {
		if ( self::is_listing() && ! empty( $block->context['query']['isProductCollectionBlock'] ) && ! empty( $block->context['query']['inherit'] ) ) {
			$query['has_password']        = false;
			$query['aralia_catalog_rank'] = self::uses_recommended_order();
		}
		return $query;
	}

	/**
	 * Ordena el conjunto filtrado antes de aplicar el límite de página.
	 *
	 * @param array<string,string> $clauses Consulta generada por WordPress.
	 * @param \WP_Query            $query Consulta del catálogo.
	 * @return array<string,string>
	 */
	public static function rank( array $clauses, \WP_Query $query ): array {
		if ( ! $query->get( 'aralia_catalog_rank' ) ) {
			return $clauses;
		}
		global $wpdb;
		$lookup = $wpdb->prefix . 'wc_product_meta_lookup';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- La tabla de entradas es de WordPress.
		$clauses['join'] .= $wpdb->prepare( " LEFT JOIN %i AS aralia_rank_stock ON aralia_rank_stock.product_id = {$wpdb->posts}.ID", $lookup );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tone               = self::affinity( 'tono', 'pa_tono' );
		$look               = self::affinity( 'aralia_look', 'pa_look' );
		$clauses['orderby'] = "(2 * {$tone} + {$look}) DESC, (COALESCE(aralia_rank_stock.stock_status, '') IN ('instock', 'onbackorder')) DESC, COALESCE(aralia_rank_stock.total_sales, 0) DESC, {$wpdb->posts}.ID ASC";
		return $clauses;
	}

	/**
	 * Resuelve el atributo por nombre porque sus IDs varían entre instalaciones.
	 *
	 * @param array<string,mixed> $block Bloque analizado.
	 * @return array<string,mixed>
	 */
	public static function resolve_filters( array $block ): array {
		if ( 'woocommerce/product-filters' === $block['blockName'] ) {
			$block['innerBlocks'] = array_map( array( self::class, 'resolve_attribute' ), $block['innerBlocks'] );
		}
		return $block;
	}

	/**
	 * @param array<string,mixed> $block Bloque de filtro.
	 * @return array<string,mixed>
	 */
	private static function resolve_attribute( array $block ): array {
		if ( 'woocommerce/product-filter-attribute' !== $block['blockName'] || ! function_exists( 'wc_attribute_taxonomy_id_by_name' ) ) {
			return $block;
		}
		$name       = $block['attrs']['metadata']['name'] ?? '';
		$attributes = array(
			'Color' => 'pa_color',
			'Look'  => 'pa_look',
			'Tono'  => 'pa_tono',
		);
		if ( is_string( $name ) && isset( $attributes[ $name ] ) ) {
			$id = wc_attribute_taxonomy_id_by_name( $attributes[ $name ] );
			if ( ! $id ) {
				$block['blockName']    = null;
				$block['innerBlocks']  = array();
				$block['innerContent'] = array();
				$block['innerHTML']    = '';
				return $block;
			}
			$block['attrs']['attributeId'] = $id;
		}
		return $block;
	}

	private static function uses_recommended_order(): bool {
		return in_array( self::parameter( 'orderby' ), array( '', self::ORDER ), true );
	}

	private static function parameter( string $name ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filtros públicos de solo lectura.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	private static function affinity( string $parameter, string $taxonomy ): string {
		$slug = self::parameter( $parameter );
		if ( null === RecommendedOrder::tone_param( $slug, array( $slug ) ) ) {
			return '0';
		}
		$term = get_term_by( 'slug', $slug, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return '0';
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Nombres de tablas de WordPress.
		$assigned = $wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->term_relationships} AS aralia_affinity WHERE aralia_affinity.object_id = {$wpdb->posts}.ID AND aralia_affinity.term_taxonomy_id = %d)",
			$term->term_taxonomy_id
		);
		if ( 'pa_tono' !== $taxonomy ) {
			return $assigned;
		}
		$variable = get_term_by( 'slug', 'variable', 'product_type' );
		if ( ! $variable instanceof \WP_Term ) {
			return $assigned;
		}
		// Una variación agotada conserva el tono. La disponibilidad se pondera aparte.
		$matching = $wpdb->prepare(
			"NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} AS aralia_type WHERE aralia_type.object_id = {$wpdb->posts}.ID AND aralia_type.term_taxonomy_id = %d)
			OR EXISTS (SELECT 1 FROM {$wpdb->posts} AS aralia_variant INNER JOIN {$wpdb->postmeta} AS aralia_tone
				ON aralia_tone.post_id = aralia_variant.ID AND aralia_tone.meta_key = 'attribute_pa_tono' AND aralia_tone.meta_value = %s
				WHERE aralia_variant.post_parent = {$wpdb->posts}.ID AND aralia_variant.post_type = 'product_variation'
				AND aralia_variant.post_status = 'publish' AND aralia_variant.post_password = '')",
			$variable->term_taxonomy_id,
			$slug
		);
		return "({$assigned} AND ({$matching}))";
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
