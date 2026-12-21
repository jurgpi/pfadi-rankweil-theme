<?php
/**
 * Vorschaudaten fürs Teilen (Open Graph): Facebook, WhatsApp, Signal, Telegram, LinkedIn …
 *
 * Gibt og:title/description/image/url u. a. aus. Bild: Beitragsbild in einer Größe unter
 * ca. 300 KB (WhatsApp zeigt größere Bilder oft nicht), sonst das erste Foto im Inhalt,
 * sonst das Standard-Vorschaubild aus dem Customizer (Website-Informationen), sonst das Website-Icon.
 *
 * Ist ein SEO-Plugin aktiv, das das selbst macht (Yoast, Rank Math, SEOPress, AIOSEO,
 * The SEO Framework), gibt das Theme nichts aus. Jetpack-eigene Tags werden abgeschaltet,
 * damit nichts doppelt im Kopf steht.
 *
 * @package pfadi-rankweil
 */

defined( 'ABSPATH' ) || exit;

/** Übernimmt ein SEO-Plugin die Vorschaudaten? */
function pfadi_og_handled_elsewhere() {
	return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'SEOPRESS_VERSION' )
		|| defined( 'AIOSEO_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' );
}

/** Jetpack (z. B. Jetpack Social) soll keine zweiten Tags ausgeben. */
add_filter( 'jetpack_enable_open_graph', function ( $enabled ) {
	return pfadi_og_handled_elsewhere() ? $enabled : false;
}, 99 );

/** Customizer: Standard-Vorschaubild für Seiten ohne Beitragsbild. */
function pfadi_og_customize( $wp_customize ) {
	$wp_customize->add_setting( 'pfadi_og_default_image', array(
		'default'           => 0,
		'sanitize_callback' => 'absint',
	) );
	$wp_customize->add_control( new WP_Customize_Media_Control( $wp_customize, 'pfadi_og_default_image', array(
		'label'       => __( 'Vorschaubild beim Teilen', 'pfadi-rankweil' ),
		'description' => __( 'Wird bei Facebook, WhatsApp & Co. gezeigt, wenn eine Seite kein Beitragsbild hat. Ideal: 1200 × 630 px, Querformat.', 'pfadi-rankweil' ),
		'section'     => 'title_tagline',
		'mime_type'   => 'image',
		'priority'    => 90,
	) ) );
}
add_action( 'customize_register', 'pfadi_og_customize' );

/**
 * Bild eines Anhangs in der größten Größe unter $max_bytes.
 *
 * @return array|null [url, width, height]
 */
function pfadi_og_image_src( $id, $max_bytes = 300000 ) {
	$id = (int) $id;
	if ( ! $id || ! wp_attachment_is_image( $id ) ) {
		return null;
	}
	$file = get_attached_file( $id );
	$meta = wp_get_attachment_metadata( $id );
	$dir  = $file ? dirname( $file ) : '';
	$base = trailingslashit( dirname( wp_get_attachment_url( $id ) ) );
	$fits = static function ( $path ) use ( $max_bytes ) {
		return ! file_exists( $path ) || filesize( $path ) <= $max_bytes;
	};
	// Große Zwischengrößen zuerst. Maße aus den Metadaten (nicht von der Inhaltsbreite gekürzt).
	foreach ( array( 'large', 'medium_large' ) as $size ) {
		$s = $meta['sizes'][ $size ] ?? null;
		if ( ! empty( $s['file'] ) && $fits( $dir . '/' . $s['file'] ) ) {
			return array( $base . rawurlencode( $s['file'] ), (int) $s['width'], (int) $s['height'] );
		}
	}
	// Dann das Original, wenn es nicht zu groß ist (oft bei kleinen, älteren Bildern).
	if ( $file && file_exists( $file ) && filesize( $file ) <= $max_bytes * 2 && ! empty( $meta['width'] ) ) {
		return array( $base . rawurlencode( wp_basename( $file ) ), (int) $meta['width'], (int) $meta['height'] );
	}
	// Sonst die mittlere Größe.
	$s = $meta['sizes']['medium'] ?? null;
	if ( ! empty( $s['file'] ) ) {
		return array( $base . rawurlencode( $s['file'] ), (int) $s['width'], (int) $s['height'] );
	}
	$src = wp_get_attachment_image_src( $id, 'full' );
	return $src ? array( $src[0], (int) $src[1], (int) $src[2] ) : null;
}

/** Erstes Bild aus der Mediathek im Inhalt (viele ältere Beiträge haben kein Beitragsbild). */
function pfadi_og_first_content_image( $post ) {
	if ( preg_match( '/wp-image-(\d+)/', (string) $post->post_content, $m ) || preg_match( '/"id":(\d+)/', (string) $post->post_content, $m ) ) {
		return (int) $m[1];
	}
	return 0;
}

/** Kurzbeschreibung aus Auszug oder Text, ohne HTML und Shortcodes. */
function pfadi_og_description() {
	if ( is_front_page() ) {
		$text = get_bloginfo( 'description' );
		if ( '' === trim( $text ) ) {
			$text = pfadi_mod( 'pfadi_hero_text', '' );
		}
		if ( '' === trim( wp_strip_all_tags( (string) $text ) ) ) {
			$text = pfadi_mod( 'pfadi_topbar_text', 'Allzeit bereit! – Pfadfinder*innen in Rankweil' );
		}
	} elseif ( is_singular() ) {
		$post = get_queried_object();
		// Passwortgeschützt: nichts aus dem Beitrag verraten.
		$text = post_password_required( $post ) ? '' : ( has_excerpt( $post ) ? $post->post_excerpt : $post->post_content );
		$text = wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $text ) ) );
	} elseif ( is_category() || is_tag() || is_tax() ) {
		$text = wp_strip_all_tags( term_description() );
	} else {
		$text = '';
	}
	$text = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) );
	if ( '' === $text ) {
		$text = get_bloginfo( 'description' );
	}
	return wp_html_excerpt( $text, 200, '…' );
}

function pfadi_og_tags() {
	if ( pfadi_og_handled_elsewhere() || is_404() || is_search() ) {
		return;
	}

	$site  = get_bloginfo( 'name' );
	$type  = 'website';
	$title = wp_get_document_title();
	$url   = home_url( add_query_arg( array() ) );
	$image = null;
	$alt   = '';

	if ( is_front_page() ) {
		$title = $site;
		$url   = home_url( '/' );
		$image = pfadi_og_image_src( pfadi_mod( 'pfadi_hero_image', 0 ) );
	} elseif ( is_singular() ) {
		$post  = get_queried_object();
		$title = wp_strip_all_tags( get_the_title( $post ) );
		$url   = get_permalink( $post );
		$type  = 'post' === $post->post_type ? 'article' : 'website';
		$thumb = get_post_thumbnail_id( $post );
		if ( ! $thumb && ! post_password_required( $post ) ) {
			$thumb = pfadi_og_first_content_image( $post );
		}
		if ( $thumb ) {
			$image = pfadi_og_image_src( $thumb );
			$alt   = (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true );
		}
	} elseif ( is_category() || is_tag() || is_tax() ) {
		$title = single_term_title( '', false );
		$url   = get_term_link( get_queried_object() );
	}

	if ( ! $image ) {
		$image = pfadi_og_image_src( get_theme_mod( 'pfadi_og_default_image', 0 ) );
	}
	if ( ! $image && has_site_icon() ) {
		$image = array( get_site_icon_url( 512 ), 512, 512 );
	}
	if ( ! $image ) {
		$image = pfadi_og_image_src( get_theme_mod( 'custom_logo', 0 ) );
	}

	$tags = array(
		'og:locale'      => get_locale(),
		'og:type'        => $type,
		'og:site_name'   => $site,
		'og:title'       => $title,
		'og:description' => pfadi_og_description(),
		'og:url'         => is_wp_error( $url ) ? home_url( '/' ) : $url,
	);
	if ( $image ) {
		$tags['og:image']        = $image[0];
		$tags['og:image:width']  = $image[1];
		$tags['og:image:height'] = $image[2];
		if ( $alt ) {
			$tags['og:image:alt'] = $alt;
		}
	}
	if ( 'article' === $type ) {
		$tags['article:published_time'] = get_the_date( 'c', $post );
		$tags['article:modified_time']  = get_the_modified_date( 'c', $post );
	}

	echo "\n<!-- Vorschaudaten (pfadi-rankweil) -->\n";
	if ( '' !== $tags['og:description'] ) {
		printf( '<meta name="description" content="%s">' . "\n", esc_attr( $tags['og:description'] ) );
	}
	foreach ( $tags as $property => $content ) {
		if ( '' === (string) $content ) {
			continue;
		}
		$value = 0 === strpos( $property, 'og:image' ) && 'og:image:alt' !== $property && ! is_int( $content )
			? esc_url( $content ) : esc_attr( $content );
		printf( '<meta property="%s" content="%s">' . "\n", esc_attr( $property ), $value );
	}
	printf( '<meta name="twitter:card" content="%s">' . "\n", $image && $image[1] >= 600 ? 'summary_large_image' : 'summary' );
}
add_action( 'wp_head', 'pfadi_og_tags', 5 );
