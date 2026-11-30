<?php
/**
 * Ordre de chargement des feuilles et des scripts (lot 10, étapes C et D).
 *
 * Rien ici ne change une règle CSS ni son rang : seules changent la façon et
 * le moment où le navigateur reçoit les fichiers. L'affichage final reste le
 * même ; c'est le premier affichage qui n'attend plus ce qui ne s'y voit pas.
 *
 * - Scripts : jQuery et les deux scripts de TranslatePress passent en
 *   `defer`. WordPress garde de lui-même un script bloquant si l'un de ses
 *   dépendants l'est encore (stratégie « jamais plus stricte »), d'où la
 *   liste de pages où jQuery est proposé en `defer`.
 * - Feuilles de l'accueil invisibles au premier écran (mesurées le 30/11 en
 *   ligne et sur le banc, téléphone et ordinateur, FR et AR) : elles restent
 *   à leur place dans le `<head>`, donc au même rang de cascade, mais ne
 *   bloquent plus l'affichage, sauf sur les écrans assez hauts pour montrer
 *   la grille de produits d'emblée.
 * - Petites feuilles servies partout : écrites dans la page par WordPress
 *   (`wp_maybe_inline_styles()`), au même endroit et dans le même ordre.
 *
 * @package famma-child
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pages où jQuery et ses dépendants sont proposés en `defer`.
 *
 * Fiche produit exclue : `kadence-product-cls` doit fixer la hauteur de la
 * galerie AVANT que WooCommerce la construise ; différé, il passe après et
 * la fige (page plus haute, compteur de photos absent : mesuré le 30/11).
 * Panier, commande et compte exclus aussi : leurs scripts WooCommerce et
 * les nôtres y dépendent de jQuery sans être différés.
 *
 * @return bool
 */
function famma_child_perf_defer_jquery_page(): bool {
	if ( is_admin() || ! function_exists( 'is_shop' ) ) {
		return false;
	}

	return is_front_page() || is_shop() || is_product_taxonomy();
}

/**
 * Scripts proposés en `defer` sur la page courante.
 *
 * Les deux scripts de TranslatePress n'agissent qu'à `DOMContentLoaded`.
 *
 * @return array<int, string>
 */
function famma_child_perf_deferred_scripts(): array {
	$handles = array( 'trp-frontend-compatibility', 'trp-language-switcher-js-v2' );

	if ( famma_child_perf_defer_jquery_page() ) {
		$handles = array_merge( $handles, array( 'jquery-core', 'jquery-migrate' ) );
	}

	/**
	 * Filtre les scripts proposés en `defer`.
	 *
	 * @param array<int, string> $handles Identifiants de scripts.
	 */
	return array_values( array_filter( (array) apply_filters( 'famma_child_perf_deferred_scripts', $handles ), 'is_string' ) );
}

/**
 * Pose la stratégie `defer` sur ces scripts, sans toucher à ceux qui en ont
 * déjà une. Les alias sans fichier (`jquery`) sont ignorés : WordPress refuse
 * d'y poser une stratégie (avis PHP) et les traverse de lui-même quand il
 * décide si un script peut être différé.
 *
 * @return void
 */
function famma_child_perf_script_strategies(): void {
	$scripts = wp_scripts();

	foreach ( famma_child_perf_deferred_scripts() as $handle ) {
		if ( ! wp_script_is( $handle, 'registered' ) || empty( $scripts->registered[ $handle ]->src ) ) {
			continue;
		}

		if ( ! $scripts->get_data( $handle, 'strategy' ) ) {
			wp_script_add_data( $handle, 'strategy', 'defer' );
		}
	}
}
add_action( 'wp_enqueue_scripts', 'famma_child_perf_script_strategies', 999 );

/**
 * Feuilles de l'accueil qui ne servent pas au premier écran.
 *
 * `famma-product-card` reste bloquante : sans elle ni celle de Kadence, les
 * photos des cartes débordent un instant, et le script de Kadence qui mesure
 * la barre de défilement en tête de page (`--scrollbar-offset`, une seule
 * fois) lirait 1 px au lieu de 0 sur téléphone (mesuré le 30/11).
 *
 * @return array<int, string>
 */
function famma_child_perf_late_styles(): array {
	if ( is_admin() || ! is_front_page() ) {
		return array();
	}

	$handles = array( 'kadence-woocommerce', 'kadence-content', 'famma-new-look-home-extras' );

	/**
	 * Filtre les feuilles de l'accueil chargées sans bloquer l'affichage.
	 *
	 * @param array<int, string> $handles Identifiants de feuilles.
	 */
	return array_values( array_filter( (array) apply_filters( 'famma_child_perf_late_styles', $handles ), 'is_string' ) );
}

/**
 * Écrans où ces feuilles restent bloquantes : assez hauts pour montrer la
 * grille de produits dès l'arrivée (elle commence vers 1 000 px sur
 * ordinateur, vers 1 470 px sur tablette, vers 1 600 px sur téléphone).
 *
 * @return string Requête média.
 */
function famma_child_perf_tall_media(): string {
	/**
	 * Filtre la requête média des écrans où ces feuilles restent bloquantes.
	 *
	 * @param string $media Requête média.
	 */
	return (string) apply_filters( 'famma_child_perf_tall_media', '(min-height: 950px)' );
}

/**
 * Réécrit la balise d'une feuille tardive, à la même place du `<head>`.
 *
 * Trois balises : la feuille bloquante pour les écrans hauts seulement, la
 * même feuille non bloquante pour tous (le navigateur ne la télécharge
 * qu'une fois), et une copie pour les navigateurs sans JavaScript.
 *
 * @param string $tag    Balise d'origine.
 * @param string $handle Identifiant de la feuille.
 * @param string $href   Adresse de la feuille.
 * @param string $media  Média d'origine.
 * @return string
 */
function famma_child_perf_style_tag( string $tag, string $handle, string $href, string $media ): string {
	if ( 'all' !== $media || '' === $href || ! in_array( $handle, famma_child_perf_late_styles(), true ) ) {
		return $tag;
	}

	// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- réécriture de la balise d'une feuille déjà mise en file (filtre style_loader_tag).
	$tags  = sprintf( "<link rel='stylesheet' id='%s' href='%s' media='%s' />\n", esc_attr( $handle . '-css' ), esc_url( $href ), esc_attr( famma_child_perf_tall_media() ) );
	$tags .= sprintf( "<link rel='stylesheet' id='%s' href='%s' media='print' onload=\"this.media='all';this.onload=null\" />\n", esc_attr( $handle . '-late-css' ), esc_url( $href ) );
	$tags .= sprintf( "<noscript><link rel='stylesheet' href='%s' /></noscript>\n", esc_url( $href ) );
	// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet

	return $tags;
}
add_filter( 'style_loader_tag', 'famma_child_perf_style_tag', 10, 4 );

/**
 * Petites feuilles écrites dans la page plutôt que demandées à part.
 *
 * @return array<int, string>
 */
function famma_child_perf_inline_styles(): array {
	$handles = array( 'famma-fonts', 'famma-tokens', 'famma-new-look-transitions', 'famma-new-look-notices', 'trp-language-switcher-v2', 'brands-styles' );

	/**
	 * Filtre les feuilles écrites dans la page.
	 *
	 * @param array<int, string> $handles Identifiants de feuilles.
	 */
	return array_values( array_filter( (array) apply_filters( 'famma_child_perf_inline_styles', $handles ), 'is_string' ) );
}

/**
 * Chemin disque d'une feuille servie depuis wp-content, ou chaîne vide.
 *
 * Refuse les feuilles à variante RTL, alternatives ou conditionnelles :
 * WordPress écrirait la variante gauche-droite à la place de la bonne.
 *
 * @param string $handle Identifiant de la feuille.
 * @return string
 */
function famma_child_perf_style_path( string $handle ): string {
	$styles = wp_styles();

	if ( ! wp_style_is( $handle, 'enqueued' ) || ! isset( $styles->registered[ $handle ] ) ) {
		return '';
	}

	foreach ( array( 'rtl', 'suffix', 'alt', 'title', 'conditional', 'path' ) as $key ) {
		if ( $styles->get_data( $handle, $key ) ) {
			return '';
		}
	}

	$src = famma_child_perf_strip_scheme( (string) strtok( (string) $styles->registered[ $handle ]->src, '?' ) );

	// Du plus précis au plus large : thème enfant, thème parent, extensions, wp-content.
	$roots = array(
		get_stylesheet_directory_uri() => get_stylesheet_directory(),
		get_template_directory_uri()   => get_template_directory(),
		plugins_url()                  => WP_PLUGIN_DIR,
		content_url()                  => WP_CONTENT_DIR,
	);

	foreach ( $roots as $url => $dir ) {
		$url = famma_child_perf_strip_scheme( (string) $url ) . '/';

		if ( '' === $src || ! str_starts_with( $src, $url ) ) {
			continue;
		}

		$relative = substr( $src, strlen( $url ) );
		$path     = rtrim( (string) $dir, '/\\' ) . '/' . $relative;

		if ( str_contains( $relative, '..' ) || ! str_ends_with( $relative, '.css' ) || ! is_readable( $path ) ) {
			return '';
		}

		return $path;
	}

	return '';
}

/**
 * Adresse sans son protocole, pour comparer http et https.
 *
 * @param string $url Adresse.
 * @return string
 */
function famma_child_perf_strip_scheme( string $url ): string {
	return (string) preg_replace( '#^https?:#', '', $url );
}

/**
 * Indique à WordPress le chemin des petites feuilles : il les écrit alors
 * dans la page, au même rang, tant que leur total reste sous la limite.
 *
 * @return void
 */
function famma_child_perf_mark_inline_styles(): void {
	if ( is_admin() ) {
		return;
	}

	foreach ( famma_child_perf_inline_styles() as $handle ) {
		$path = famma_child_perf_style_path( $handle );

		if ( '' !== $path ) {
			wp_style_add_data( $handle, 'path', $path );
		}
	}
}
add_action( 'wp_enqueue_scripts', 'famma_child_perf_mark_inline_styles', 999 );

/**
 * Limite des feuilles écrites dans la page : 48 Ko, pour que les jetons du
 * design system (15 Ko) y entrent avec les autres petites feuilles.
 *
 * @param int $limit Limite en octets.
 * @return int
 */
function famma_child_perf_inline_limit( $limit ): int {
	return max( (int) $limit, 48000 );
}
add_filter( 'styles_inline_size_limit', 'famma_child_perf_inline_limit' );
