<?php
/**
 * Pantalla que abre el enlace de reserva vencida (T091).
 *
 * @package Aralia
 */

namespace Aralia\Checkout;

defined( 'ABSPATH' ) || exit;

final class OrderAgainPage {

	/** Atiende la URL utilizada por los correos de pedido. */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
	}

	/** Entrega un documento independiente, sin scripts de terceros. */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Solo se compara la ruta, sin reflejarla en la salida.
		$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		$base = wp_parse_url( home_url( '/volver-a-mi-carrito/' ), PHP_URL_PATH );
		if ( ! is_string( $path ) || ! is_string( $base ) || untrailingslashit( $path ) !== untrailingslashit( $base ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_cart_url' ) ) {
			return;
		}
		status_header( 200 );
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante estándar de caché.
		}
		do_action( 'litespeed_control_set_nocache', 'aralia order again' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Acción de LiteSpeed Cache.
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Referrer-Policy: no-referrer', true );
		header( "Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'", true );
		$nonce = is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '';
		wp_enqueue_style( 'aralia-order-again', plugins_url( 'assets/order-again.css', ARALIA_CORE_FILE ), array(), ARALIA_CORE_VERSION );
		wp_enqueue_script( 'aralia-order-again', plugins_url( 'assets/order-again.js', ARALIA_CORE_FILE ), array(), ARALIA_CORE_VERSION, array( 'strategy' => 'defer' ) );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<meta name="robots" content="noindex, nofollow">
			<title><?php esc_html_e( 'Volver a mi carrito', 'aralia' ); ?></title>
			<?php wp_print_styles( array( 'aralia-order-again' ) ); ?>
			<?php wp_print_scripts( array( 'aralia-order-again' ) ); ?>
		</head>
		<body>
			<main data-order-again data-api="<?php echo esc_url( rest_url( 'aralia/v1/order-again' ) ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
				<h1><?php esc_html_e( 'Volver a mi carrito', 'aralia' ); ?></h1>
				<p><?php esc_html_e( 'Si continúas, reemplazaremos tu carrito actual por las piezas del pedido que sigan disponibles, con sus precios de hoy.', 'aralia' ); ?></p>
				<button type="button" data-restore-cart hidden><?php esc_html_e( 'Recuperar las piezas', 'aralia' ); ?></button>
				<p role="status" data-restore-status></p>
				<ul data-restore-items hidden></ul>
				<a href="<?php echo esc_url( wc_get_cart_url() ); ?>"><?php esc_html_e( 'Ver mi carrito', 'aralia' ); ?></a>
			</main>
		</body>
		</html>
		<?php
		exit;
	}
}
