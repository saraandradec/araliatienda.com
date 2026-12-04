<?php
/**
 * Catálogo y contenido de la portada.
 *
 * @package Aralia
 */

use Aralia\Admin\HomeSettings;
use Aralia\Catalog\Taxonomies;

defined( 'ABSPATH' ) || exit;

/**
 * Devuelve las tarjetas de una colección editorial de la portada.
 *
 * @param bool $bestsellers Selecciona productos con ventas registradas.
 * @return string
 */
function aralia_home_products( bool $bestsellers ): string {
	$args = array(
		'post_type'      => 'product',
		'post_status'    => 'publish',
		'has_password'   => false,
		'posts_per_page' => 6,
		'no_found_rows'  => true,
		'orderby'        => array(
			'date' => 'DESC',
			'ID'   => 'DESC',
		),
		'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- visibilidad de WooCommerce.
			array(
				'taxonomy' => 'product_visibility',
				'field'    => 'slug',
				'terms'    => 'exclude-from-catalog',
				'operator' => 'NOT IN',
			),
		),
	);
	if ( $bestsellers ) {
		$args['meta_key']     = 'total_sales'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- contador nativo de ventas.
		$args['meta_value']   = 0; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- productos con ventas.
		$args['meta_compare'] = '>';
		$args['meta_type']    = 'NUMERIC';
		$args['orderby']      = array(
			'meta_value_num' => 'DESC',
			'ID'             => 'DESC',
		);
	} else {
		$days = max( 0, (int) get_option( 'aralia_new_days', 21 ) );
		if ( 0 === $days ) {
			return '';
		}
		$args['date_query'] = array(
			array(
				'column'    => 'post_date_gmt',
				'after'     => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
				'inclusive' => true,
			),
		);
	}
	$collection = new WP_Query( $args );
	$cards      = '';
	foreach ( $collection->posts as $post ) {
		if ( $post instanceof WP_Post ) {
			$card   = new WP_Block( array( 'blockName' => 'aralia/product-card' ), array( 'postId' => $post->ID ) );
			$cards .= $card->render();
		}
	}
	return $cards;
}

/**
 * Pinta las tarjetas que ya tienen un destino configurado.
 *
 * @param string               $title Título de la sección.
 * @param list<string>         $keys Tarjetas asignadas.
 * @param array<string,string> $settings Ajustes guardados.
 */
function aralia_home_editorial( string $title, array $keys, array $settings ): void {
	$labels   = HomeSettings::cards();
	$cards    = array();
	$sections = array(
		'beginner'  => 'principiantes',
		'natural'   => 'makeup-no-makeup',
		'brows_set' => 'cejas-perfectas',
		'lips_set'  => 'labios',
	);
	foreach ( $keys as $key ) {
		$url   = $settings[ $key . '_url' ];
		$label = $settings[ $key . '_name' ] ?? $labels[ $key ];
		$image = (int) $settings[ $key . '_image' ];
		if ( isset( $sections[ $key ] ) && '' === $url ) {
			$card = \Aralia\Sets\SetLinks::section_card( $sections[ $key ], in_array( $key, array( 'brows_set', 'lips_set' ), true ) );
			if ( $card ) {
				$url   = $card['url'];
				$image = $image ? $image : $card['image'];
			}
		}
		if ( '' !== $url && '' !== $label ) {
			$cards[] = array(
				'url'   => $url,
				'label' => $label,
				'image' => $image,
			);
		}
	}
	if ( ! $cards ) {
		return;
	}
	?>
	<section class="aralia-home-section" aria-label="<?php echo esc_attr( $title ); ?>">
		<h2><?php echo esc_html( $title ); ?></h2>
		<ul class="aralia-home-categories">
			<?php foreach ( $cards as $card ) : ?>
				<li><a href="<?php echo esc_url( $card['url'] ); ?>">
					<?php echo wp_get_attachment_image( $card['image'], 'medium', false, array( 'alt' => '' ) ); ?>
					<span><?php echo esc_html( $card['label'] ); ?></span>
				</a></li>
			<?php endforeach; ?>
		</ul>
	</section>
	<?php
}

/** Renderiza el bloque de marcas elegibles, incluidas las destacadas primero. */
function aralia_home_fullface(): string {
	if ( ! class_exists( \Aralia\FullFace\Routes::class ) ) {
		return '';
	}
	$settings = HomeSettings::values();
	ob_start();
	$brands = \Aralia\FullFace\Routes::brands();
	if ( count( $brands ) >= 2 ) {
		$featured = array_filter( $brands, static fn( $brand ): bool => (bool) get_term_meta( $brand->term_id, '_ara_ff_featured', true ) );
		$slots    = array();
		foreach ( array_slice( $featured + $brands, 0, 3 ) as $index => $brand ) {
			$key                        = 'full_face_' . ( $index + 1 );
			$settings[ $key . '_url' ]  = home_url( '/full-face/' . $brand->slug . '/' );
			$settings[ $key . '_name' ] = 'Full face con ' . $brand->name;
			$image                      = (int) get_term_meta( $brand->term_id, '_ara_ff_image_id', true );
			if ( $image ) {
				$settings[ $key . '_image' ] = $image;
			}
			$slots[] = $key;
		}
		aralia_home_editorial( 'Full face', $slots, $settings );
	}
	return (string) ob_get_clean();
}

/** Muestra el registro cuando el entorno tiene Turnstile y correo configurados. */
function aralia_home_early_access(): void {
	$key = defined( 'ARALIA_TURNSTILE_SITE_KEY' ) ? (string) constant( 'ARALIA_TURNSTILE_SITE_KEY' ) : '';
	if ( '' === $key || ! ( new \Aralia\Notifications\BrevoClient() )->is_configured() ) {
		return;
	}
	wp_enqueue_script( 'aralia-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare entrega la versión vigente.
	wp_enqueue_script( 'aralia-early-access', get_theme_file_uri( 'assets/js/early-access.js' ), array( 'aralia-turnstile' ), (string) wp_get_theme()->get( 'Version' ), true );
	?>
	<section class="aralia-home-section aralia-home-early-access" aria-labelledby="aralia-home-access">
		<h2 id="aralia-home-access">Acceso anticipado</h2>
		<form method="post" data-early-access="<?php echo esc_url( rest_url( 'aralia/v1/early-access' ) ); ?>" data-sitekey="<?php echo esc_attr( $key ); ?>">
			<p><label for="aralia-access-email">Correo electrónico</label><br>
				<input id="aralia-access-email" name="email" type="email" autocomplete="email" maxlength="254" required></p>
			<p><label><input type="checkbox" name="consent_marketing" required> Autorizo el tratamiento de mi correo para la lista de acceso anticipado.</label></p>
			<div data-challenge></div>
			<button class="wp-element-button" type="submit" disabled>Unirme a la lista</button>
		</form>
		<p role="status"></p>
	</section>
	<?php
}

/**
 * Renderiza la portada a partir del catálogo y los ajustes.
 *
 * @return string
 */
function aralia_home_render(): string {
	if ( ! class_exists( HomeSettings::class ) || ! function_exists( 'wc_get_page_permalink' ) ) {
		return '';
	}
	$settings   = HomeSettings::values();
	$shop       = wc_get_page_permalink( 'shop' );
	$categories = Taxonomies::CATEGORIES;
	$sales      = aralia_home_products( true );
	$recent     = aralia_home_products( false );
	$delivery   = get_page_by_path( 'como-llega' );
	$gallery    = array_slice( wp_parse_id_list( $settings['gallery'] ), 0, 12 );
	ob_start();
	?>
	<main class="aralia-home">
		<section class="aralia-home-hero">
			<h1><?php echo esc_html( $settings['title'] ); ?></h1>
			<?php if ( '' !== $settings['description'] ) : ?>
				<p><?php echo esc_html( $settings['description'] ); ?></p>
			<?php endif; ?>
			<a class="wp-element-button" href="<?php echo esc_url( '' !== $settings['button_url'] ? $settings['button_url'] : $shop ); ?>"><?php echo esc_html( $settings['button'] ); ?></a>
		</section>
		<section class="aralia-home-section" aria-labelledby="aralia-home-categories">
			<h2 id="aralia-home-categories">Categorías</h2>
			<ul class="aralia-home-categories">
				<?php foreach ( $categories as $name ) : ?>
					<?php
					$term = get_term_by( 'slug', sanitize_title( $name ), 'product_cat' );
					$url  = $term instanceof WP_Term ? get_term_link( $term ) : $shop;
					?>
					<li><a href="<?php echo esc_url( is_string( $url ) ? $url : $shop ); ?>">
						<?php if ( $term instanceof WP_Term ) : ?>
							<?php echo wp_get_attachment_image( (int) get_term_meta( $term->term_id, 'thumbnail_id', true ), 'medium', false, array( 'alt' => '' ) ); ?>
						<?php endif; ?>
						<span><?php echo esc_html( $name ); ?></span>
					</a></li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php echo do_blocks( '<!-- wp:pattern {"slug":"aralia/home-fullface"} /-->' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Patrón del tema. ?>
		<?php if ( '' !== $sales ) : ?>
			<section class="aralia-home-section" aria-labelledby="aralia-home-bestsellers">
				<h2 id="aralia-home-bestsellers">Más vendidos</h2>
				<div class="aralia-home-products"><?php echo $sales; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tarjeta de bloque renderizada. ?></div>
			</section>
		<?php endif; ?>
		<?php aralia_home_editorial( 'Secciones', array( 'beginner', 'natural' ), $settings ); ?>
		<?php aralia_home_editorial( 'Sets', array( 'brows_set', 'lips_set' ), $settings ); ?>
		<?php if ( '' !== $recent ) : ?>
			<section class="aralia-home-section" aria-labelledby="aralia-home-latest">
				<h2 id="aralia-home-latest">Novedades</h2>
				<div class="aralia-home-products"><?php echo $recent; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tarjeta de bloque renderizada. ?></div>
			</section>
		<?php endif; ?>
		<section class="aralia-home-section" aria-labelledby="aralia-home-delivery">
			<h2 id="aralia-home-delivery">Cómo llega</h2>
			<p>Consulta el costo de envío al elegir tu municipio en el checkout.</p>
			<?php if ( $delivery instanceof WP_Post && 'publish' === $delivery->post_status ) : ?>
				<a href="<?php echo esc_url( get_permalink( $delivery ) ); ?>">Ver cómo llega tu pedido</a>
			<?php endif; ?>
		</section>
		<?php
		$photos = '';
		foreach ( $gallery as $id ) {
			if ( wp_attachment_is_image( $id ) ) {
				$photos .= wp_get_attachment_image( $id, 'large' );
			}
		}
		if ( '' !== $photos ) :
			?>
			<section class="aralia-home-section" aria-labelledby="aralia-home-gallery">
				<h2 id="aralia-home-gallery">Así llegan tus pedidos</h2>
				<div class="aralia-home-gallery"><?php echo $photos; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- imágenes generadas por WordPress. ?></div>
			</section>
		<?php endif; ?>
		<?php aralia_home_early_access(); ?>
	</main>
	<?php
	return (string) ob_get_clean();
}

/**
 * Renderiza la barra superior configurada.
 *
 * @return string
 */
function aralia_home_banner(): string {
	do_action( 'litespeed_tag_add', 'ara_home_settings' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- API de LiteSpeed.
	if ( ! class_exists( HomeSettings::class ) ) {
		return '';
	}
	$settings = HomeSettings::values();
	return '1' === $settings['banner_on'] && '' !== $settings['banner']
		? '<p class="aralia-announcement">' . esc_html( $settings['banner'] ) . '</p>'
		: '';
}

/**
 * Renderiza los medios de pago y enlaces sociales configurados.
 *
 * @return string
 */
function aralia_home_footer_details(): string {
	if ( ! class_exists( HomeSettings::class ) ) {
		return '';
	}
	$settings = HomeSettings::values();
	$output   = '' !== $settings['payments'] ? '<p>Medios de pago: ' . esc_html( $settings['payments'] ) . '</p>' : '';
	foreach ( array(
		'instagram' => 'Instagram',
		'tiktok'    => 'TikTok',
	) as $key => $label ) {
		if ( '' !== $settings[ $key ] ) {
			$output .= '<p><a href="' . esc_url( $settings[ $key ] ) . '">' . esc_html( $label ) . '</a></p>';
		}
	}
	return $output;
}

/** Registra los bloques dinámicos utilizados por las plantillas. */
function aralia_home_blocks(): void {
	register_block_type( 'aralia/home-fullface', array( 'render_callback' => 'aralia_home_fullface' ) );
	register_block_type( 'aralia/home', array( 'render_callback' => 'aralia_home_render' ) );
	register_block_type( 'aralia/announcement', array( 'render_callback' => 'aralia_home_banner' ) );
	register_block_type( 'aralia/footer-details', array( 'render_callback' => 'aralia_home_footer_details' ) );
}
add_action( 'init', 'aralia_home_blocks' );
