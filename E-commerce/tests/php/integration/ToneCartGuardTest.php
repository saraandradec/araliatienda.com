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
		$this->publish( $parent );
		\WC_Product_Variable::sync( $parent );
		wc_delete_product_transients( $parent );
		return array( $parent, $vars );
	}

	/**
	 * `PublishRule` devuelve a borrador un producto sin foto ni swatch: aquí interesa el carrito, no el catálogo completo.
	 *
	 * @param int $id Producto.
	 * @return void
	 */
	private function publish( int $id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
	}

	private function simple( bool $tone_dependent ): int {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Simple ' . wp_rand() );
		$p->set_regular_price( '20000' );
		$p->update_meta_data( '_ara_tone_dependent', $tone_dependent ? '1' : '0' );
		$p->save();
		$this->products[] = $p->get_id();
		$this->publish( $p->get_id() );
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

	public function test_the_store_api_rejects_a_tone_piece_without_a_tone_with_a_400(): void {
		[ $parent ] = $this->tone_product( true );
		$this->expectException( RouteException::class );
		$this->expectExceptionCode( 400 );
		do_action( 'woocommerce_store_api_validate_add_to_cart', wc_get_product( $parent ), array() );
	}

	public function test_the_store_api_lets_a_normal_piece_and_a_tone_variation_through(): void {
		[ , $vars ] = $this->tone_product( true );
		try {
			do_action( 'woocommerce_store_api_validate_add_to_cart', wc_get_product( $vars[1] ), array() );
			do_action( 'woocommerce_store_api_validate_add_to_cart', wc_get_product( $this->simple( false ) ), array() );
		} catch ( RouteException $e ) {
			$this->fail( 'Con tono, o sin depender de él, no se rechaza: ' . $e->getMessage() );
		}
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

	public function test_add_to_cart_with_a_variation_id_as_product_id_is_resolved_to_its_parent(): void {
		[ $parent, $vars ] = $this->tone_product( true );
		// `?add-to-cart=<variación>` y `wc-ajax=add_to_cart` llaman al filtro así: product_id = variación y variation_id = 0.
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $vars[0], 1, 0, array() ), 'Con tono: pasa' );
		delete_post_meta( $vars[1], 'attribute_pa_tono' );
		wc_clear_notices();
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $vars[1], 1, 0, array() ), 'Variación sin tono: no entra al carrito' );
		$this->assertNotEmpty( wc_get_notices( 'error' ) );
		$this->assertSame( $parent, (int) wp_get_post_parent_id( $vars[1] ) );
	}

	public function test_an_any_tone_variation_and_an_unknown_tone_slug_never_count_as_a_chosen_tone(): void {
		[ $parent, $vars ] = $this->tone_product( true );
		update_post_meta( $vars[0], 'attribute_pa_tono', '' );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent, 1, $vars[0], array( 'attribute_pa_tono' => 'beige' ) ), '«Cualquier tono» no es un tono elegido' );
		update_post_meta( $vars[0], 'attribute_pa_tono', 'no-existe-' . wp_rand() );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent, 1, $vars[0], array() ), 'Un slug que no es un término de pa_tono tampoco' );
	}

	public function test_the_tone_dependent_flag_is_read_in_one_place_with_a_closed_list_of_true_values(): void {
		global $wpdb;
		$cases = array(
			'1'     => true,
			'yes'   => true,
			'TRUE'  => true,
			'On'    => true,
			'0'     => false,
			''      => false,
			'false' => false,
			'no'    => false,
			'2'     => false,
		);
		foreach ( $cases as $value => $expected ) {
			$id = $this->simple( false );
			// Valor CRUDO en la base de datos (lo que escriba una migración o un SQL): el sanitizador registrado de la meta no interviene.
			$wpdb->update(
				$wpdb->postmeta,
				array( 'meta_value' => (string) $value ),
				array(
					'post_id'  => $id,
					'meta_key' => '_ara_tone_dependent',
				)
			); // phpcs:ignore WordPress.DB
			wp_cache_delete( $id, 'post_meta' );
			$this->assertSame( $expected, \Aralia\Tone\ToneRules::is_tone_dependent( $id ), "Valor «{$value}»" );
		}
		$this->assertFalse( \Aralia\Tone\ToneRules::is_tone_dependent( 0 ) );
	}

	public function test_a_draft_product_does_not_reveal_whether_it_depends_on_tone(): void {
		$id              = $this->simple( true );
		$GLOBALS['post'] = get_post( $this->simple( false ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Un `$post` global publicado, como el que deja otra prueba: no debe contar.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
		wc_clear_notices();
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $id, 1, 0, array() ), 'Deja que WooCommerce dé su error normal' );
		$this->assertSame( array(), wc_get_notices( 'error' ) );
	}

	public function test_the_cart_review_names_the_piece_marks_the_line_and_does_not_repeat_the_notice(): void {
		[ $parent, $vars ] = $this->tone_product( true );
		$cart              = WC()->cart;
		$cart->empty_cart();
		$key = $cart->add_to_cart( $parent, 1, $vars[0], array( 'attribute_pa_tono' => get_post_meta( $vars[0], 'attribute_pa_tono', true ) ) );
		$this->assertNotFalse( $key );
		delete_post_meta( $vars[0], 'attribute_pa_tono' );
		wc_clear_notices();
		\Aralia\Tone\CartGuard::check_cart();
		\Aralia\Tone\CartGuard::check_cart(); // Corre dos veces por petición en el checkout clásico.
		$notices = wc_get_notices( 'error' );
		$this->assertCount( 1, $notices, 'Sin avisos duplicados' );
		$this->assertStringContainsString( 'Base', $notices[0]['notice'], 'Nombra la pieza' );
		$errors = new \WP_Error();
		\Aralia\Tone\CartGuard::cart_errors( $errors, $cart );
		$this->assertSame( array( 'cart_item_key' => (string) $key ), $errors->get_error_data( 'aralia_tone_required' ), 'El carrito lateral puede marcar la línea' );
		$this->assertSame( 2, ( new \ReflectionClass( \Aralia\Tone\CartGuard::class ) )->hasMethod( 'cart_errors' ) ? 2 : 0 );
		global $wp_filter;
		$this->assertSame( 2, array_values( $wp_filter['woocommerce_store_api_cart_errors']->callbacks[10] )[0]['accepted_args'] ?? 2 );
	}

	public function test_order_again_skips_a_line_whose_variation_lost_its_tone_with_its_own_reason(): void {
		[ , $vars ] = $this->tone_product( true );
		$order      = wc_create_order();
		$order->add_product( wc_get_product( $vars[0] ), 1 );
		$order->calculate_totals();
		$order->save();
		delete_post_meta( $vars[0], 'attribute_pa_tono' );
		$data = \Aralia\Rest\OrderAgain::rebuild_cart( wc_get_order( $order->get_id() ) );
		$order->delete( true );
		$this->assertSame( array(), $data['cart'] );
		$this->assertSame( 'tone_required', $data['skipped'][0]['reason'] );
	}

	public function test_a_variation_without_a_tone_is_not_publishable_with_the_same_definition(): void {
		$this->assertContains(
			'variacion_sin_tono',
			\Aralia\Catalog\PublishRule::evaluate(
				array(
					'has_image'      => true,
					'tone_dependent' => true,
					'variations'     => array(
						array(
							'has_swatch'    => true,
							'has_tone'      => false,
							'manages_stock' => true,
							'stock'         => 3,
						),
					),
				)
			)
		);
	}
}
