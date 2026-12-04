<?php
/**
 * Alternativas «del mismo tipo» con WooCommerce real (T087, FR-046, contrato de T079: una pieza de tono se ofrece como variación).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Cart\SideCart;
use Aralia\Catalog\Alternatives;
use Aralia\Tests\Support\IsolatedTestCase;

final class AlternativesTest extends IsolatedTestCase {

	/**
	 * @var int[]
	 */
	private array $products = array();

	/**
	 * @var int[]
	 */
	private array $terms = array();

	protected function tear_down() {
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->products = array();
		parent::tear_down();
	}

	private function ensure_attribute( string $slug ): void {
		if ( ! wc_attribute_taxonomy_id_by_name( $slug ) ) {
			wc_create_attribute(
				array(
					'name'         => ucfirst( $slug ),
					'slug'         => $slug,
					'type'         => 'select',
					'order_by'     => 'menu_order',
					'has_archives' => false,
				)
			);
		}
		if ( ! taxonomy_exists( 'pa_' . $slug ) ) {
			register_taxonomy( 'pa_' . $slug, 'product', array( 'hierarchical' => false ) );
		}
	}

	private function term( string $name, string $taxonomy, int $parent = 0 ): int {
		$slug = sanitize_title( $name ) . '-' . wp_rand( 1000, 9999 );
		$t    = wp_insert_term(
			$name,
			$taxonomy,
			array(
				'slug'   => $slug,
				'parent' => $parent,
			)
		);
		return (int) $t['term_id'];
	}

	private function publish( int $id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
		wc_delete_product_transients( $id );
		$this->products[] = $id;
	}

	private function simple( int $cat, string $color_slug, int $sales, string $price = '40000', bool $in_stock = true ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Pieza ' . wp_rand() );
		$p->set_regular_price( $price );
		$p->set_category_ids( array( $cat ) );
		$p->set_manage_stock( false );
		$p->set_stock_status( $in_stock ? 'instock' : 'outofstock' );
		$p->set_total_sales( $sales );
		$p->save();
		wp_set_object_terms( $p->get_id(), array( $color_slug ), 'pa_color' );
		$this->publish( $p->get_id() );
		return wc_get_product( $p->get_id() );
	}

	/**
	 * Producto variable por tono (marcado «Depende del tono»).
	 *
	 * @param int      $cat    Categoría.
	 * @param string   $color  Color (slug).
	 * @param string[] $tones  Slugs de tono.
	 * @param int      $sales  Ventas.
	 * @return array{0:int,1:array<string,int>} Padre y variaciones por tono.
	 */
	private function tone_piece( int $cat, string $color, array $tones, int $sales ): array {
		$ids = array();
		foreach ( $tones as $slug ) {
			$t     = term_exists( $slug, 'pa_tono' ) ?: wp_insert_term( $slug, 'pa_tono', array( 'slug' => $slug ) );
			$ids[] = (int) ( is_array( $t ) ? $t['term_id'] : $t );
		}
		$p = new \WC_Product_Variable();
		$p->set_name( 'Base ' . wp_rand() );
		$p->set_category_ids( array( $cat ) );
		$p->set_total_sales( $sales );
		$attr = new \WC_Product_Attribute();
		$attr->set_id( wc_attribute_taxonomy_id_by_name( 'tono' ) );
		$attr->set_name( 'pa_tono' );
		$attr->set_options( $ids );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$p->set_attributes( array( $attr ) );
		$p->update_meta_data( '_ara_tone_dependent', '1' );
		$parent = $p->save();
		wp_set_object_terms( $parent, array( $color ), 'pa_color' );
		$vars = array();
		foreach ( $tones as $slug ) {
			$v = new \WC_Product_Variation();
			$v->set_parent_id( $parent );
			$v->set_attributes( array( 'pa_tono' => $slug ) );
			$v->set_regular_price( '40000' );
			$v->set_manage_stock( false );
			$v->set_stock_status( 'instock' );
			$v->save();
			$vars[ $slug ] = $v->get_id();
		}
		$this->publish( $parent );
		\WC_Product_Variable::sync( $parent );
		return array( $parent, $vars );
	}

	public function test_cart_line_offers_a_public_alternative_only_when_stock_is_missing(): void {
		$this->ensure_attribute( 'color' );
		$cat       = $this->term( 'Labiales carrito', 'product_cat' );
		$color     = 'color-carrito-' . wp_rand( 1000, 9999 );
		$subject   = $this->simple( $cat, $color, 0, '40000', false );
		$protected = $this->simple( $cat, $color, 20 );
		$public    = $this->simple( $cat, $color, 10 );
		wp_update_post( array( 'ID' => $protected->get_id(), 'post_password' => 'fixture' ) );

		$this->assertSame( array( 'unavailable' => false ), SideCart::line( array( 'data' => $public, 'quantity' => 1 ) ) );
		$this->assertSame(
			array(
				'unavailable' => true,
				'alternative' => array(
					'name' => $public->get_name(),
					'url'  => $public->get_permalink(),
				),
			),
			SideCart::line( array( 'data' => $subject, 'quantity' => 1 ) )
		);
	}

	public function test_it_offers_pieces_of_the_same_subcategory_and_color_with_stock_ordered_by_sales(): void {
		$this->ensure_attribute( 'color' );
		$parent = $this->term( 'Labios', 'product_cat' );
		$cat    = $this->term( 'Labial', 'product_cat', $parent );
		$other  = $this->term( 'Gloss', 'product_cat', $parent );
		$rosa   = 'rosa-' . wp_rand( 1000, 9999 );
		$azul   = 'azul-' . wp_rand( 1000, 9999 );
		foreach ( array( $rosa, $azul ) as $c ) {
			wp_insert_term( $c, 'pa_color', array( 'slug' => $c ) );
		}
		$subject = $this->simple( $cat, $rosa, 1, '40000', false ); // La agotada.
		$best    = $this->simple( $cat, $rosa, 50 );
		$second  = $this->simple( $cat, $rosa, 5 );
		$this->simple( $cat, $azul, 99 );                           // Otro color.
		$this->simple( $other, $rosa, 99 );                         // Otra subcategoría.
		$this->simple( $cat, $rosa, 99, '40000', false );           // Agotada.

		$result = Alternatives::for_product( $subject );
		$this->assertSame( array( $best->get_id(), $second->get_id() ), array_column( $result, 'product_id' ) );
		$this->assertSame( array( 0, 0 ), array_column( $result, 'variation_id' ), 'Las piezas sin tono no llevan variación' );
	}

	public function test_a_nostock_resolution_only_offers_the_same_price_or_less(): void {
		$this->ensure_attribute( 'color' );
		$cat  = $this->term( 'Rubor', 'product_cat' );
		$rosa = 'rosa-' . wp_rand( 1000, 9999 );
		wp_insert_term( $rosa, 'pa_color', array( 'slug' => $rosa ) );
		$subject = $this->simple( $cat, $rosa, 1, '40000', false );
		$cheap   = $this->simple( $cat, $rosa, 3, '35000' );
		$this->simple( $cat, $rosa, 90, '55000' );
		$this->assertSame( array( $cheap->get_id() ), array_column( Alternatives::for_product( $subject, 3, true ), 'product_id' ) );
		$this->assertCount( 2, Alternatives::for_product( $subject, 3, false ) );
	}

	public function test_a_tone_piece_is_offered_as_the_variation_of_the_same_tone_and_never_as_the_parent(): void {
		$this->ensure_attribute( 'color' );
		$this->ensure_attribute( 'tono' );
		$cat  = $this->term( 'Base', 'product_cat' );
		$rosa = 'rosa-' . wp_rand( 1000, 9999 );
		wp_insert_term( $rosa, 'pa_color', array( 'slug' => $rosa ) );
		$beige                     = 'beige-t';
		$canela                    = 'canela-t';
		[ , $subject_vars ]        = $this->tone_piece( $cat, $rosa, array( $beige, $canela ), 1 );
		[ $with_tone, $with_vars ] = $this->tone_piece( $cat, $rosa, array( $beige, $canela ), 40 );
		[ $without_tone ]          = $this->tone_piece( $cat, $rosa, array( $canela ), 90 ); // No tiene el tono agotado.

		$result = Alternatives::for_product( wc_get_product( $subject_vars[ $beige ] ) );
		$this->assertSame( array( $with_tone ), array_column( $result, 'product_id' ), 'La que no tiene el mismo tono no se ofrece' );
		$this->assertSame( $with_vars[ $beige ], $result[0]['variation_id'], 'Se ofrece la variación del mismo tono, no el padre' );
		$this->assertNotContains( $without_tone, array_column( $result, 'product_id' ) );
	}

	public function test_a_tone_piece_is_not_offered_for_a_subject_without_a_known_tone_and_a_piece_without_category_offers_nothing(): void {
		$this->ensure_attribute( 'color' );
		$this->ensure_attribute( 'tono' );
		$cat  = $this->term( 'Polvo', 'product_cat' );
		$rosa = 'rosa-' . wp_rand( 1000, 9999 );
		wp_insert_term( $rosa, 'pa_color', array( 'slug' => $rosa ) );
		$subject = $this->simple( $cat, $rosa, 1, '40000', false );
		$this->tone_piece( $cat, $rosa, array( 'beige-u' ), 80 );
		$this->assertSame( array(), Alternatives::for_product( $subject ), 'Sin un tono que igualar no se ofrece una pieza de tono' );

		$no_cat = new \WC_Product_Simple();
		$no_cat->set_name( 'Sin categoría' );
		$no_cat->set_regular_price( '1000' );
		$no_cat->save();
		$this->products[] = $no_cat->get_id();
		$this->assertSame( array(), Alternatives::for_product( wc_get_product( $no_cat->get_id() ) ) );
	}
}
