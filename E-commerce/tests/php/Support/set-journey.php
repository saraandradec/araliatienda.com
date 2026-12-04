<?php
/**
 * Catálogo efímero para el recorrido de sets en wp-env.
 *
 * @package Aralia
 */

use Aralia\Sets\SetPostType;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! isset( $args[1] ) || ! wp_is_uuid( $args[1] ) ) {
	return;
}
$run = $args[1];
$key = 'aralia_test_set_' . $run;
if ( 'clean' === $args[0] ) {
	$fixture = get_option( $key, array() );
	foreach ( $fixture['posts'] ?? array() as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $fixture['terms'] ?? array() as $taxonomy => $id ) {
		$objects = get_objects_in_term( $id, $taxonomy );
		if ( array() === $objects ) {
			wp_delete_term( $id, $taxonomy );
		}
	}
	delete_option( $key );
	return;
}
$base = wc_get_product_id_by_sku( 'SAMPLE-PIE-1' );
if ( ! $base ) {
	WP_CLI::error( 'Falta la Base de ejemplo del catálogo de pruebas.' );
}
$fixture = array( 'posts' => array(), 'terms' => array() );
$terms   = array();
foreach ( array( 'aralia_seccion' => 'principiantes', 'aralia_paso' => 'labios' ) as $taxonomy => $slug ) {
	$term = get_term_by( 'slug', $slug, $taxonomy );
	if ( $term ) {
		$terms[ $taxonomy ] = $term->term_id;
		continue;
	}
	$new = wp_insert_term( ucfirst( $slug ), $taxonomy, array( 'slug' => $slug ) );
	if ( is_wp_error( $new ) ) {
		WP_CLI::error( $new->get_error_message() );
	}
	$terms[ $taxonomy ]            = $new['term_id'];
	$fixture['terms'][ $taxonomy ] = $new['term_id'];
	update_option( $key, $fixture, false );
}
$pieces = array();
foreach ( array( 'Gloss agotado' => 0, 'Gloss de cambio' => 5 ) as $name => $stock ) {
	$product = new WC_Product_Simple();
	$product->set_name( $name . ' ' . $run );
	$product->set_regular_price( '20000' );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( $stock );
	$id                 = $product->save();
	$fixture['posts'][] = $id;
	update_option( $key, $fixture, false );
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	wc_delete_product_transients( $id );
	wp_set_object_terms( $id, array( (int) $terms['aralia_paso'] ), 'aralia_paso' );
	$pieces[] = $id;
}
foreach ( array( false, true ) as $needs_change ) {
	$id = wp_insert_post( array( 'post_type' => SetPostType::TYPE, 'post_status' => 'publish', 'post_title' => ( $needs_change ? 'Con cambio ' : 'Dos toques ' ) . $run ) );
	$fixture['posts'][] = $id;
	update_option( $key, $fixture, false );
	$steps = array( array( 'step_key' => 'labios', 'default_product_id' => $needs_change ? $pieces[0] : $pieces[1], 'alternatives' => $needs_change ? array( $pieces[1] ) : array() ) );
	if ( $needs_change ) {
		$steps[] = array( 'step_key' => 'piel-corrector', 'default_product_id' => $base, 'alternatives' => array() );
	}
	update_post_meta( $id, SetPostType::META, array( 'kind' => 'loose', 'steps' => $steps, 'price_adjustment' => -1000 ) );
	wp_set_object_terms( $id, array( (int) $terms['aralia_seccion'] ), 'aralia_seccion' );
}
