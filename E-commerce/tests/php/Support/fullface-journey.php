<?php
/**
 * Looks temporales de dos marcas para la prueba de navegador.
 *
 * @package Aralia
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! wp_is_uuid( $args[1] ?? '' ) ) {
	return;
}
$key = 'ara_test_ff_' . $args[1];
if ( 'clean' === $args[0] ) {
	$data = get_option( $key, array() );
	foreach ( array_reverse( $data['products'] ?? array() ) as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $data['terms'] ?? array() as $term ) {
		wp_delete_term( $term[0], $term[1] );
	}
	delete_option( $key );
	return;
}
if ( 'deplete' === $args[0] ) {
	$data = get_option( $key );
	wc_update_product_stock_status( end( $data['products'] ), 'outofstock' );
	return;
}
$data = array( 'terms' => array(), 'products' => array() );
foreach ( array( 'A', 'B' ) as $letter ) {
	$name = $letter . '-' . $args[1];
	$term = wp_insert_term( $name, 'product_brand' );
	$brand = $term['term_id'];
	if ( 'B' === $letter ) {
		update_term_meta( $brand, '_ara_ff_featured', '1' );
	}
	$data['terms'][] = array( $brand, 'product_brand' );
	update_option( $key, $data, false );
	foreach ( array( 'labios', 'labios', 'piel-corrector', 'cejas', 'ojos' ) as $index => $step ) {
		if ( ! term_exists( $step, 'aralia_paso' ) ) {
			$t = wp_insert_term( $step, 'aralia_paso' );
			$data['terms'][] = array( $t['term_id'], 'aralia_paso' );
		}
		$variable = 'piel-corrector' === $step;
		$p = $variable ? new WC_Product_Variable() : new WC_Product_Simple();
		$p->set_name( $name . ' ' . $step . ' ' . $index );
		$p->set_total_sales( 10 - $index );
		if ( $variable ) {
			$tone = get_term_by( 'slug', 'claro', 'pa_tono' );
			if ( ! $tone ) {
				WP_CLI::error( 'Falta el tono Claro del catálogo de prueba.' );
			}
			$attr = new WC_Product_Attribute();
			$attr->set_id( wc_attribute_taxonomy_id_by_name( 'pa_tono' ) );
			$attr->set_name( 'pa_tono' );
			$attr->set_options( array( $tone->term_id ) );
			$attr->set_variation( true );
			$p->set_attributes( array( $attr ) );
			$p->update_meta_data( '_ara_tone_dependent', true );
		} else {
			$p->set_regular_price( '10000' );
		}
		$id = $p->save();
		$data['products'][] = $id;
		update_option( $key, $data, false );
		if ( $variable ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $id );
			$v->set_attributes( array( 'pa_tono' => 'claro' ) );
			$v->set_regular_price( '12000' );
			$data['products'][] = $v->save();
			update_option( $key, $data, false );
			WC_Product_Variable::sync( $id );
		}
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		wc_delete_product_transients( $id );
		wp_set_object_terms( $id, array( (int) $brand ), 'product_brand' );
		wp_set_object_terms( $id, array( $step ), 'aralia_paso' );
	}
}
