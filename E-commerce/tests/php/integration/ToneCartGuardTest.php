<?php
/**
 * El servidor rechaza una pieza que depende del tono sin tono, en el carrito clásico, la Store API y la revisión del carrito (T079, SC-003).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Integration;

use Aralia\Tests\Support\IsolatedTestCase;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

final class ToneCartGuardTest extends IsolatedTestCase {

	/**
	 * @var int[]
	 */
	private array $products = array();

	protected function tear_down() {
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		$this->products = array();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		wc_clear_notices();
		parent::tear_down();
	}

	/**
	 * Producto variable por tono con dos variaciones.
	 *
	 * @param bool $tone_dependent ¿Marcado «Depende del tono»?
	 * @return array{0:int,1:int[]} Padre y variaciones.
	 */
	private function tone_product( bool $tone_dependent ): array {
		if ( ! wc_attribute_taxonomy_id_by_name( 'tono' ) ) {
			wc_create_attribute(
				array(
					'name'         => 'Tono',
					'slug'         => 'tono',
					'type'         => 'select',
					'order_by'     => 'menu_order',
					'has_archives' => false,
				)
			);
			register_taxonomy( 'pa_tono', 'product', array( 'hierarchical' => false ) );
		}
		$slugs = array( 'beige-' . wp_rand(), 'canela-' . wp_rand() );
		$ids   = array();
		foreach ( $slugs as $slug ) {
			$t     = wp_insert_term( $slug, 'pa_tono', array( 'slug' => $slug ) );
			$ids[] = is_wp_error( $t ) ? (int) get_term_by( 'slug', $slug, 'pa_tono' )->term_id : (int) $t['term_id'];
		}
		$p = new \WC_Product_Variable();
		$p->set_name( 'Base ' . wp_rand() );
		$p->set_status( 'publish' );
		$attr = new \WC_Product_Attribute();
		$attr->set_id( wc_attribute_taxonomy_id_by_name( 'tono' ) );
		$attr->set_name( 'pa_tono' );
		$attr->set_options( $ids );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$p->set_attributes( array( $attr ) );
		$p->update_meta_data( '_ara_tone_dependent', $tone_dependent ? '1' : '0' );
		$parent           = $p->save();
		$this->products[] = $parent;
		$vars             = array();
		foreach ( $slugs as $slug ) {
			$v = new \WC_Product_Variation();
			$v->set_parent_id( $parent );
			$v->set_attributes( array( 'pa_tono' => $slug ) );
			$v->set_status( 'publish' );
			$v->set_regular_price( '40000' );
			$v->save();
			$vars[] = $v->get_id();
		}
		// `PublishRule` devuelve a borrador un producto sin foto ni swatch: aquí interesa el carrito, no el catálogo completo.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $parent ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $parent );
		\WC_Product_Variable::sync( $parent );
		wc_delete_product_transients( $parent );
		return array( $parent, $vars );
	}

	private function simple( bool $tone_dependent ): int {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Simple ' . wp_rand() );
		$p->set_regular_price( '20000' );
		$p->update_meta_data( '_ara_tone_dependent', $tone_dependent ? '1' : '0' );
		$p->save();
		$this->products[] = $p->get_id();
		return $p->get_id();
	}

	public function test_classic_add_to_cart_rejects_a_tone_piece_without_a_tone_and_accepts_it_with_one(): void {
		[ $parent, $vars ] = $this->tone_product( true );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent, 1, 0, array() ), 'Sin variación' );
		$this->assertNotEmpty( wc_get_notices( 'error' ) );
		wc_clear_notices();
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent, 1, $vars[0], array() ) );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', false, $parent, 1, $vars[0], array() ), 'No levanta una validación ajena que ya falló' );
	}

	public function test_a_variation_of_another_product_does_not_count_as_this_pieces_tone(): void {
		[ $tone_parent ]  = $this->tone_product( true );
		[ , $other_vars ] = $this->tone_product( false );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $tone_parent, 1, $other_vars[0], array() ), 'No se cuela el tono de otra pieza' );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $tone_parent, 1, 999999, array() ), 'Ni una variación que no existe' );
	}

	public function test_a_flagged_simple_product_with_no_way_to_choose_a_tone_is_rejected_and_unflagged_pieces_are_never_blocked(): void {
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $this->simple( true ), 1, 0, array() ) );
		wc_clear_notices();
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $this->simple( false ), 1, 0, array() ), 'Labios, Ojos y Pestañas nunca piden tono' );
		[ $parent, $vars ] = $this->tone_product( false );
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent, 1, $vars[0], array() ) );
		$this->assertSame( array(), wc_get_notices( 'error' ) );
	}

	public function test_the_store_api_rejects_a_tone_piece_without_a_tone(): void {
		[ $parent, $vars ] = $this->tone_product( true );
		$this->expectException( RouteException::class );
		try {
			do_action( 'woocommerce_store_api_validate_add_to_cart', wc_get_product( $parent ), array() );
		} finally {
			$this->assertNull( do_action( 'woocommerce_store_api_validate_add_to_cart', wc_get_product( $vars[0] ), array() ), 'Con tono pasa' );
		}
	}

	public function test_the_store_api_lets_a_normal_piece_and_a_tone_variation_through(): void {
		[ , $vars ] = $this->tone_product( true );
		do_action( 'woocommerce_store_api_validate_add_to_cart', wc_get_product( $vars[1] ), array() );
		do_action( 'woocommerce_store_api_validate_add_to_cart', wc_get_product( $this->simple( false ) ), array() );
		$this->addToAssertionCount( 1 );
	}

	public function test_a_cart_line_that_lost_its_tone_blocks_the_cart_and_checkout_reviews(): void {
		[ $parent, $vars ] = $this->tone_product( true );
		$cart              = WC()->cart ?? null;
		$this->assertNotNull( $cart );
		$cart->empty_cart();
		$key = $cart->add_to_cart( $parent, 1, $vars[0], array( 'attribute_pa_tono' => get_post_meta( $vars[0], 'attribute_pa_tono', true ) ) );
		$this->assertNotFalse( $key, wp_json_encode( wc_get_notices() ) );
		$errors = new \WP_Error();
		\Aralia\Tone\CartGuard::cart_errors( $errors, $cart );
		$this->assertSame( array(), $errors->get_error_codes(), 'Con tono no hay error' );

		// La variación pierde su tono (dato corrupto o catálogo editado con el carrito abierto).
		delete_post_meta( $vars[0], 'attribute_pa_tono' );
		\Aralia\Tone\CartGuard::cart_errors( $errors, $cart );
		$this->assertContains( 'aralia_tone_required', $errors->get_error_codes() );
		wc_clear_notices();
		\Aralia\Tone\CartGuard::check_cart();
		$this->assertNotEmpty( wc_get_notices( 'error' ) );
	}
}
