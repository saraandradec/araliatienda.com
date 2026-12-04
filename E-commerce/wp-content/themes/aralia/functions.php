<?php
/**
 * Tema Aralía: funciones.
 *
 * @package Aralia
 */

defined( 'ABSPATH' ) || exit;

/**
 * ¿Puede cargarse GSAP y el movimiento en esta página? (R-04)
 *
 * Nunca en checkout, order-pay ni Gracias (no se carga código de terceros ni animaciones en el pago), ni en el panel.
 *
 * @param array<string,bool>|null $context Contexto (pruebas); por defecto, el de la petición actual.
 * @return bool
 */
function aralia_theme_motion_allowed( ?array $context = null ): bool {
	if ( null === $context ) {
		$context = array(
			'admin'          => is_admin(),
			'checkout'       => function_exists( 'is_checkout' ) && is_checkout(),
			'order_pay'      => ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ),
			'order_received' => ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ),
			'account'        => function_exists( 'is_account_page' ) && is_account_page(),
		);
	}
	foreach ( array( 'admin', 'checkout', 'order_pay', 'order_received', 'account' ) as $blocked ) {
		if ( ! empty( $context[ $blocked ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Hoja de estilos del tema: en TODAS las páginas (también checkout), porque un tema de bloques no carga `style.css` por sí solo.
 *
 * @return void
 */
function aralia_theme_enqueue_style(): void {
	wp_enqueue_style( 'aralia-style', get_stylesheet_uri(), array(), (string) wp_get_theme()->get( 'Version' ) );
	wp_style_add_data( 'aralia-style', 'path', get_stylesheet_directory() . '/style.css' );
}
add_action( 'wp_enqueue_scripts', 'aralia_theme_enqueue_style' );

/**
 * Amplía el presupuesto de CSS inline de WordPress y marca hojas locales sin `url()` para inyectarlas inline en móvil.
 *
 * @param int $limit Límite actual en bytes.
 * @return int
 */
function aralia_theme_inline_css_limit( int $limit ): int {
	return is_admin() ? $limit : max( $limit, 120000 );
}
add_filter( 'styles_inline_size_limit', 'aralia_theme_inline_css_limit' );

/**
 * Desencola PhotoSwipe si el tema no activa lightbox y permite a WordPress inyectar inline hojas pequeñas sin `url()`.
 *
 * @return void
 */
function aralia_theme_optimize_styles(): void {
	if ( is_admin() || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_cart' ) && is_cart() ) ) {
		return;
	}
	if ( ! current_theme_supports( 'wc-product-gallery-lightbox' ) ) {
		wp_dequeue_style( 'photoswipe' );
		wp_dequeue_style( 'photoswipe-default-skin' );
		wp_dequeue_script( 'photoswipe' );
		wp_dequeue_script( 'photoswipe-ui-default' );
	}
	$styles = wp_styles();
	$base   = wp_parse_url( site_url( '/' ), PHP_URL_HOST );
	foreach ( $styles->queue as $handle ) {
		$obj = $styles->registered[ $handle ] ?? null;
		if ( ! $obj || ! empty( $obj->extra['path'] ) || ! is_string( $obj->src ) || '' === $obj->src ) {
			continue;
		}
		$host = wp_parse_url( $obj->src, PHP_URL_HOST );
		if ( $host && $base && 0 !== strcasecmp( (string) $host, (string) $base ) ) {
			continue;
		}
		$rel  = (string) wp_parse_url( $obj->src, PHP_URL_PATH );
		$file = '' !== $rel ? ABSPATH . ltrim( $rel, '/' ) : '';
		if ( '' === $file || ! is_file( $file ) || filesize( $file ) > 15000 ) {
			continue;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Lectura local para decidir si puede ir inline sin romper rutas relativas.
		$css = (string) file_get_contents( $file );
		if ( false === strpos( $css, 'url(' ) ) {
			wp_style_add_data( $handle, 'path', $file );
		}
	}
}
add_action( 'wp_enqueue_scripts', 'aralia_theme_optimize_styles', 999 );
add_action( 'wp_head', 'aralia_theme_optimize_styles', 0 );

/**
 * Usa el carrito lateral del tema en vez de insertar también el carrito automático de WooCommerce.
 *
 * @param string[] $block_types Bloques que se insertan automáticamente.
 * @return string[]
 */
function aralia_theme_cart_hooked_blocks( array $block_types ): array {
	return array_values( array_diff( $block_types, array( 'woocommerce/mini-cart' ) ) );
}
add_filter( 'hooked_block_types', 'aralia_theme_cart_hooked_blocks', 20 );

/** Difiere y mueve al pie las dependencias clásicas del catálogo para evitar bloqueo de renderizado en `<head>`. */
function aralia_theme_catalog_scripts(): void {
	if ( ! function_exists( 'is_woocommerce' ) || ( ! is_front_page() && ! is_woocommerce() ) || is_checkout() || is_cart() || is_account_page() ) {
		return;
	}
	foreach ( array( 'jquery', 'jquery-core', 'jquery-migrate' ) as $handle ) {
		wp_script_add_data( $handle, 'group', 1 );
		wp_script_add_data( $handle, 'strategy', 'defer' );
	}
	if ( ! current_theme_supports( 'wc-product-gallery-lightbox' ) ) {
		wp_dequeue_style( 'photoswipe' );
		wp_dequeue_style( 'photoswipe-default-skin' );
		wp_dequeue_script( 'photoswipe' );
		wp_dequeue_script( 'photoswipe-ui-default' );
	}
}
add_action( 'wp_enqueue_scripts', 'aralia_theme_catalog_scripts', 99 );

/**
 * Añade las sugerencias al buscador de productos del encabezado.
 *
 * @param string $content HTML del bloque Buscar.
 * @param array  $block Bloque analizado.
 * @return string
 */
function aralia_theme_search_suggestions( string $content, array $block ): string {
	if ( 'aralia-product-search' !== ( $block['attrs']['className'] ?? '' ) ) {
		return $content;
	}
	$html = new WP_HTML_Tag_Processor( $content );
	if ( ! $html->next_tag( 'form' ) ) {
		return $content;
	}
	$html->set_attribute( 'data-aralia-suggest', rest_url( 'aralia/v1/search/suggest' ) );
	wp_enqueue_script( 'aralia-search-suggestions', get_theme_file_uri( 'assets/js/search-suggestions.js' ), array(), (string) wp_get_theme()->get( 'Version' ), true );
	return $html->get_updated_html();
}
add_filter( 'render_block_core/search', 'aralia_theme_search_suggestions', 10, 2 );


/**
 * Encola GSAP auto-alojado y el script de movimiento (siempre archivos propios: sin scripts inline).
 *
 * @return void
 */
function aralia_theme_enqueue_motion(): void {
	if ( ! aralia_theme_motion_allowed() ) {
		return;
	}
	$dir = get_template_directory_uri() . '/assets/js/';
	$ver = (string) wp_get_theme()->get( 'Version' );
	wp_enqueue_script(
		'aralia-gsap',
		$dir . 'gsap.min.js',
		array(),
		'3.12.5',
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
	wp_enqueue_script(
		'aralia-scrolltrigger',
		$dir . 'ScrollTrigger.min.js',
		array( 'aralia-gsap' ),
		'3.12.5',
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
	wp_enqueue_script(
		'aralia-motion',
		$dir . 'motion.js',
		array( 'aralia-gsap', 'aralia-scrolltrigger' ),
		$ver,
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
}

/**
 * GSAP solo donde se usa (R-04): se encola al renderizar el primer bloque con la clase `ara-reveal`, y nunca donde el movimiento no está permitido.
 *
 * @param mixed $content Contenido renderizado del bloque.
 * @return mixed
 */
function aralia_theme_maybe_enqueue_motion( $content ) {
	if ( is_string( $content ) && false !== strpos( $content, 'ara-reveal' ) ) {
		aralia_theme_enqueue_motion();
	}
	return $content;
}
add_filter( 'render_block', 'aralia_theme_maybe_enqueue_motion' );

/**
 * Soporte del tema.
 *
 * @return void
 */
function aralia_theme_setup(): void {
	add_theme_support( 'woocommerce' );
	add_theme_support( 'responsive-embeds' );
	add_theme_support( 'wp-block-styles' );
}
add_action( 'after_setup_theme', 'aralia_theme_setup' );

/**
 * Añade un indicador que consulta inventario al abrir una ficha o tarjeta.
 *
 * @param string              $content Botón renderizado.
 * @param array<string,mixed> $parsed Bloque analizado.
 * @param WP_Block            $block Instancia del bloque.
 * @return string
 */
function aralia_theme_stock_indicator( string $content, array $parsed, WP_Block $block ): string {
	$id = (int) ( $block->context['postId'] ?? get_the_ID() );
	if ( '' === $content || 'product' !== get_post_type( $id ) ) {
		return $content;
	}
	return aralia_theme_card_availability( $content, $id );
}

/**
 * Añade la disponibilidad al contenido de una tarjeta.
 *
 * @param string $content Contenido de la tarjeta.
 * @param int    $id ID del producto.
 * @return string
 */
function aralia_theme_card_availability( string $content, int $id ): string {
	wp_enqueue_script(
		'aralia-availability',
		get_theme_file_uri( 'assets/js/availability.js' ),
		array(),
		(string) wp_get_theme()->get( 'Version' ),
		true
	);
	return $content . sprintf(
		'<p hidden data-aralia-stock-id="%1$d" data-aralia-stock-url="%2$s" data-aralia-stock-low="%3$s" data-aralia-stock-out="%4$s" role="status"></p>',
		$id,
		esc_url( rest_url( 'aralia/v1/availability' ) ),
		esc_attr__( 'Últimas unidades', 'aralia' ),
		esc_attr__( 'Agotado', 'aralia' )
	);
}
add_filter( 'render_block_woocommerce/product-button', 'aralia_theme_stock_indicator', 10, 3 );
add_filter( 'render_block_woocommerce/add-to-cart-form', 'aralia_theme_stock_indicator', 10, 3 );
add_filter( 'aralia_product_card_availability', 'aralia_theme_card_availability', 10, 2 );

/**
 * Encabezado compartido por la tienda y las categorías.
 */
function aralia_theme_catalog_heading(): string {
	if ( ! class_exists( \Aralia\Catalog\CatalogListing::class ) || ! \Aralia\Catalog\CatalogListing::is_listing() ) {
		return '';
	}
	$category = is_product_category() ? get_queried_object() : null;
	$title    = $category instanceof WP_Term ? $category->name : __( 'Tienda', 'aralia' );
	$cover    = $category instanceof WP_Term ? (int) get_term_meta( $category->term_id, 'thumbnail_id', true ) : (int) get_post_thumbnail_id( wc_get_page_id( 'shop' ) );
	$intro    = $category instanceof WP_Term && '' !== trim( $category->description )
		? wpautop( wp_kses_post( $category->description ) )
		: '<p>' . esc_html__( 'Encuentra las piezas para armar tu look.', 'aralia' ) . '</p>';

	wp_enqueue_script(
		'aralia-catalog-affinity',
		get_theme_file_uri( 'assets/js/catalog-affinity.js' ),
		array(),
		(string) wp_get_theme()->get( 'Version' ),
		true
	);
	return '<header class="ara-catalog-heading alignwide">'
		. ( $cover > 0 ? wp_get_attachment_image(
			$cover,
			'large',
			false,
			array(
				'class'         => 'ara-catalog-cover',
				'alt'           => '',
				'fetchpriority' => 'high',
				'loading'       => 'eager',
			)
		) : '' )
		. '<div class="ara-catalog-intro"><h1>' . esc_html( $title ) . '</h1>' . $intro . '</div></header>';
}
add_shortcode( 'aralia_catalog_heading', 'aralia_theme_catalog_heading' );

/**
 * Formulario de reposición para piezas y variantes agotadas.
 */
function aralia_theme_stock_alert_form(): string {
	if ( ! function_exists( 'is_product' ) || ! is_product() ) {
		return '';
	}
	return aralia_theme_stock_alert_for_piece( get_queried_object_id() );
}

/**
 * Formulario de una pieza agotada o de sus variantes agotadas.
 *
 * @param int $id Producto del catálogo.
 */
function aralia_theme_stock_alert_for_piece( int $id ): string {
	$product = $id > 0 ? wc_get_product( $id ) : false;
	if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || '' !== get_post_field( 'post_password', $id, 'raw' ) ) {
		return '';
	}

	$variants = array();
	if ( $product instanceof WC_Product_Variable ) {
		foreach ( $product->get_children() as $child ) {
			$variation = wc_get_product( $child );
			if ( $variation instanceof WC_Product_Variation && 'publish' === $variation->get_status() && ! $variation->is_in_stock() && '' === get_post_field( 'post_password', $child, 'raw' ) ) {
				$name = wc_get_formatted_variation( $variation, true, false );
				if ( '' !== $name ) {
					$variants[ $child ] = $name;
				}
			}
		}
		if ( ! $variants ) {
			return '';
		}
	} elseif ( $product->is_in_stock() ) {
		return '';
	}

	$key = defined( 'ARALIA_TURNSTILE_SITE_KEY' ) ? (string) constant( 'ARALIA_TURNSTILE_SITE_KEY' ) : '';
	if ( '' === $key ) {
		return '<p>' . esc_html__( 'El aviso de reposición no está disponible por ahora.', 'aralia' ) . '</p>';
	}
	wp_enqueue_script(
		'aralia-stock-alert',
		get_theme_file_uri( 'assets/js/stock-alert.js' ),
		array(),
		(string) wp_get_theme()->get( 'Version' ),
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
	return aralia_theme_render_stock_alert( $id, $variants, $key );
}
add_shortcode( 'aralia_stock_alert', 'aralia_theme_stock_alert_form' );

/**
 * Renderiza el formulario de reposición.
 *
 * @param int               $id ID del producto.
 * @param array<int,string> $variants Variantes disponibles para solicitar aviso.
 * @param string            $key Clave pública de Turnstile.
 */
function aralia_theme_render_stock_alert( int $id, array $variants, string $key ): string {
	ob_start();
	?>
	<details class="ara-stock-alert" data-stock-alert data-endpoint="<?php echo esc_url( rest_url( 'aralia/v1/stock-alert' ) ); ?>" data-confirm="<?php echo esc_url( rest_url( 'aralia/v1/stock-alert/confirm' ) ); ?>" data-product="<?php echo esc_attr( (string) $id ); ?>" data-sitekey="<?php echo esc_attr( $key ); ?>">
		<summary><?php esc_html_e( 'Avísame cuando vuelva', 'aralia' ); ?></summary>
		<form method="post" data-request>
			<?php if ( $variants ) : ?>
				<label><?php esc_html_e( 'Variante agotada', 'aralia' ); ?>
					<select name="variation" required>
						<option value=""><?php esc_html_e( 'Selecciona una variante', 'aralia' ); ?></option>
						<?php foreach ( $variants as $variant_id => $name ) : ?>
							<option value="<?php echo esc_attr( (string) $variant_id ); ?>"><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			<?php endif; ?>
			<label><?php esc_html_e( 'Recibir aviso por', 'aralia' ); ?>
				<select name="channel">
					<option value="email"><?php esc_html_e( 'Correo', 'aralia' ); ?></option>
					<option value="sms"><?php esc_html_e( 'SMS', 'aralia' ); ?></option>
				</select>
			</label>
			<label data-email><?php esc_html_e( 'Correo electrónico', 'aralia' ); ?>
				<input name="email" type="email" autocomplete="email" maxlength="254" required>
			</label>
			<label data-phone hidden><?php esc_html_e( 'Celular', 'aralia' ); ?>
				<input name="phone" type="tel" autocomplete="tel" maxlength="32" disabled>
			</label>
			<label class="ara-alert-consent"><input name="consent" type="checkbox" required> <?php esc_html_e( 'Acepto recibir el aviso de reposición de esta pieza por el medio seleccionado.', 'aralia' ); ?></label>
			<div data-challenge></div>
			<button type="submit" class="wp-element-button" disabled><?php esc_html_e( 'Solicitar aviso', 'aralia' ); ?></button>
		</form>
		<form method="post" data-verification hidden>
			<label><?php esc_html_e( 'Código de seis dígitos', 'aralia' ); ?>
				<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
			</label>
			<button type="submit" class="wp-element-button"><?php esc_html_e( 'Confirmar SMS', 'aralia' ); ?></button>
		</form>
		<p role="status" aria-live="polite" data-message></p>
	</details>
	<?php
	return (string) ob_get_clean();
}

require_once __DIR__ . '/inc/product-detail.php';

/**
 * Resuelve los enlaces de secciones del menú con la taxonomía del sitio.
 *
 * @param array<string,mixed> $block Bloque antes del renderizado.
 * @return array<string,mixed>
 */
function aralia_theme_section_navigation( array $block ): array {
	if ( 'core/navigation-link' === $block['blockName'] && '/regalos/' === ( $block['attrs']['url'] ?? '' ) ) {
		$page = get_page_by_path( 'regalos', OBJECT, 'page' );
		if ( $page instanceof WP_Post && 'publish' === $page->post_status ) {
			$block['attrs']['url'] = get_permalink( $page );
		} else {
			$block['attrs']['araliaMissingSection'] = true;
		}
		return $block;
	}
	if ( 'core/navigation-link' !== $block['blockName'] || ! preg_match( '~^/secciones/([a-z0-9-]+)/$~D', $block['attrs']['url'] ?? '', $match ) ) {
		return $block;
	}
	if ( 'full-face' === $match[1] ) {
		if ( class_exists( \Aralia\FullFace\Routes::class ) && count( \Aralia\FullFace\Routes::brands() ) >= 2 ) {
			$block['attrs']['url'] = home_url( '/full-face/' );
		} else {
			$block['attrs']['araliaMissingSection'] = true;
		}
		return $block;
	}
	$term = get_term_by( 'slug', $match[1], 'aralia_seccion' );
	if ( $term instanceof WP_Term ) {
		$url = get_term_link( $term );
		if ( is_string( $url ) ) {
			$block['attrs']['url'] = $url;
			return $block;
		}
	}
	// Una sección editorial aún sin crear no tiene archivo público.
	$block['attrs']['araliaMissingSection'] = true;
	return $block;
}
add_filter( 'render_block_data', 'aralia_theme_section_navigation' );
add_filter(
	'render_block_core/navigation-link',
	static fn( string $html, array $block ): string => empty( $block['attrs']['araliaMissingSection'] ) ? $html : '',
	10,
	2
);

add_shortcode(
	'aralia_gift_shop',
	static fn(): string => function_exists( 'wc_get_page_permalink' ) ? '<a class="wp-element-button" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">Elegir un regalo</a>' : ''
);

require_once __DIR__ . '/inc/home.php';
