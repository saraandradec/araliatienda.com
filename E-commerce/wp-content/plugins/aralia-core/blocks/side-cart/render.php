<?php
/**
 * HTML público del carrito lateral. El navegador consulta la sesión tras cargar.
 *
 * @package Aralia
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wc_get_cart_url' ) ) {
	return;
}
$aralia_side_cart_title = wp_unique_id( 'aralia-side-cart-' );
$aralia_coupon_site_key = is_checkout() ? '' : \Aralia\Cart\CartRules::coupon_site_key();
?>
<div class="ara-side-cart" data-side-cart data-api="<?php echo esc_url( rest_url( 'wc/store/v1/cart' ) ); ?>" data-threshold="<?php echo esc_attr( (string) max( 0, (float) get_option( 'aralia_free_shipping_threshold', 0 ) ) ); ?>">
	<a class="ara-side-cart-trigger" href="<?php echo esc_url( wc_get_cart_url() ); ?>" data-cart-open><?php esc_html_e( 'Carrito', 'aralia' ); ?> <span data-cart-count></span></a>
	<dialog aria-labelledby="<?php echo esc_attr( $aralia_side_cart_title ); ?>">
		<header class="ara-side-cart-header">
			<h2 id="<?php echo esc_attr( $aralia_side_cart_title ); ?>"><?php esc_html_e( 'Tu carrito', 'aralia' ); ?></h2>
			<button type="button" data-cart-close autofocus aria-label="<?php esc_attr_e( 'Cerrar carrito', 'aralia' ); ?>">×</button>
		</header>
		<div class="ara-side-cart-content">
			<p role="status" tabindex="-1" data-cart-status></p>
			<ul class="ara-side-cart-items" data-cart-items></ul>
			<section data-cart-suggestions hidden>
				<h3><?php esc_html_e( 'Complétala', 'aralia' ); ?></h3>
				<ul></ul>
			</section>
			<div data-cart-shipping hidden>
				<progress max="100" value="0" aria-label="<?php esc_attr_e( 'Progreso hacia el envío gratis', 'aralia' ); ?>"></progress>
				<p></p>
			</div>
			<?php if ( wc_coupons_enabled() ) : ?>
				<details data-cart-coupon data-sitekey="<?php echo esc_attr( $aralia_coupon_site_key ); ?>" hidden>
					<summary><?php esc_html_e( 'Código de descuento', 'aralia' ); ?></summary>
					<form method="post">
						<label><?php esc_html_e( 'Código', 'aralia' ); ?><input name="code" maxlength="100" required></label>
						<div data-cart-coupon-challenge hidden></div>
						<button type="submit" disabled><?php esc_html_e( 'Aplicar', 'aralia' ); ?></button>
					</form>
					<ul data-cart-coupons></ul>
				</details>
			<?php endif; ?>
		</div>
		<footer class="ara-side-cart-footer">
			<a href="<?php echo esc_url( wc_get_cart_url() ); ?>"><?php esc_html_e( 'Ver carrito', 'aralia' ); ?></a>
			<a class="wp-element-button" href="<?php echo esc_url( wc_get_checkout_url() ); ?>" data-cart-checkout hidden><?php esc_html_e( 'Pagar', 'aralia' ); ?></a>
			<?php if ( defined( 'WC_WOMPI_PLUGIN_URL' ) ) : ?>
				<img data-cart-wompi hidden src="<?php echo esc_url( WC_WOMPI_PLUGIN_URL . '/assets/img/wompi-logo.png' ); ?>" alt="Wompi" width="80">
			<?php endif; ?>
		</footer>
	</dialog>
</div>
