<?php
/**
 * Pages traduites dans le plan du site (lot 8 de l'audit SEO + GEO du 16/11).
 *
 * Le plan du site de WordPress ne liste que la langue par défaut, et
 * TranslatePress (version gratuite) ne publie pas de plan pour `/ar/` : les
 * 35 pages arabes n'étaient connues de Google que par les liens `hreflang`.
 *
 * Pour chaque langue publiée par TranslatePress, un fournisseur s'ajoute à
 * l'index `/wp-sitemap.xml` (ex. `/wp-sitemap-ar-product-1.xml`). Il reprend
 * les listes des fournisseurs « contenus » et « taxonomies » de WordPress,
 * donc leurs exclusions (pages de tunnel, comptes), et convertit chaque
 * adresse avec le convertisseur de TranslatePress, déjà utilisé par le
 * réchauffage du cache. Une adresse que la conversion ne change pas n'est
 * pas répétée, sauf l'accueil, construit en `/<slug>/` (0.3.57).
 *
 * @package Famma\Core
 */

namespace Famma\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Enregistre un fournisseur de plan de site par langue traduite.
 */
final class Seo_Sitemap_Languages {

	/**
	 * Fournisseurs de WordPress dont les listes sont traduites.
	 */
	public const SOURCES = array( 'posts', 'taxonomies' );

	/**
	 * Enregistre les fournisseurs. Branché sur `init`.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! function_exists( 'wp_register_sitemap_provider' ) || ! class_exists( Seo_Sitemap_Language::class ) || ! class_exists( '\TRP_Translate_Press' ) ) {
			return;
		}

		$trp       = \TRP_Translate_Press::get_trp_instance();
		$settings  = $trp->get_component( 'settings' );
		$converter = $trp->get_component( 'url_converter' );

		if ( ! is_object( $settings ) || ! is_object( $converter ) || ! method_exists( $converter, 'get_url_for_language' ) || ! method_exists( $settings, 'get_settings' ) ) {
			return;
		}

		$conf  = (array) $settings->get_settings();
		$slugs = (array) ( $conf['url-slugs'] ?? array() );

		foreach ( self::providers( $conf ) as $name => $language ) {
			$slug = isset( $slugs[ $language ] ) ? (string) $slugs[ $language ] : $language;

			wp_register_sitemap_provider(
				$name,
				new Seo_Sitemap_Language(
					$name,
					static function ( string $url ) use ( $converter, $language, $slug ): string {
						return self::home_fallback( $url, (string) $converter->get_url_for_language( $language, $url, '' ), home_url( '/' ), $slug );
					}
				)
			);
		}
	}

	/**
	 * Adresse traduite de l'accueil quand le convertisseur la rend inchangée.
	 *
	 * En production, TranslatePress rend l'adresse de l'accueil telle quelle
	 * (constat du 28/11) : sans ce repli, `/ar/` manquait au plan arabe. Seule
	 * l'adresse de l'accueil est construite (`<accueil>/<slug>/`, celle des
	 * liens `hreflang`) ; toute autre adresse non convertie reste écartée.
	 *
	 * @param string $source    Adresse de la langue par défaut.
	 * @param string $converted Adresse rendue par le convertisseur.
	 * @param string $home      Adresse de l'accueil (`home_url( '/' )`).
	 * @param string $slug      Slug d'adresse de la langue (ex. `ar`).
	 * @return string
	 */
	public static function home_fallback( string $source, string $converted, string $home, string $slug ): string {
		$converted = trim( $converted );

		if ( '' !== $converted && $converted !== $source ) {
			return $converted;
		}

		$home = rtrim( trim( $home ), '/' );
		$slug = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $slug );

		if ( '' === $home || '' === $slug || rtrim( $source, '/' ) !== $home ) {
			return $converted;
		}

		return $home . '/' . $slug . '/';
	}

	/**
	 * Noms de fournisseur des langues traduites, à partir des réglages TranslatePress.
	 *
	 * Le nom figure dans l'adresse du plan (`wp-sitemap-<nom>-…`) : WordPress
	 * n'y accepte que des lettres minuscules.
	 *
	 * @param array<string, mixed> $conf Réglages TranslatePress.
	 * @return array<string, string> Nom de fournisseur => code de langue.
	 */
	public static function providers( array $conf ): array {
		$default   = (string) ( $conf['default-language'] ?? '' );
		$languages = (array) ( $conf['publish-languages'] ?? array() );
		$slugs     = (array) ( $conf['url-slugs'] ?? array() );
		$reserved  = array_merge( self::SOURCES, array( 'users', 'index' ) );
		$out       = array();

		foreach ( $languages as $language ) {
			$language = (string) $language;

			if ( '' === $language || $language === $default ) {
				continue;
			}

			$slug = isset( $slugs[ $language ] ) ? (string) $slugs[ $language ] : $language;
			$name = (string) preg_replace( '/[^a-z]/', '', strtolower( $slug ) );

			if ( '' === $name || in_array( $name, $reserved, true ) || isset( $out[ $name ] ) ) {
				continue;
			}

			$out[ $name ] = $language;
		}

		return $out;
	}

	/**
	 * Traduit les entrées d'une liste de plan de site.
	 *
	 * @param array<int, mixed> $entries Entrées `loc` / `lastmod` de WordPress.
	 * @param callable          $convert Convertit une adresse vers la langue visée.
	 * @return array<int, array<string, string>>
	 */
	public static function translate_entries( array $entries, callable $convert ): array {
		$out  = array();
		$seen = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['loc'] ) ) {
				continue;
			}

			$source = (string) $entry['loc'];
			$loc    = trim( (string) $convert( $source ) );

			if ( '' === $loc || $loc === $source || isset( $seen[ $loc ] ) ) {
				continue;
			}

			$seen[ $loc ] = true;
			$entry['loc'] = $loc;
			$out[]        = array_map( 'strval', $entry );
		}

		return $out;
	}
}

if ( ! class_exists( '\WP_Sitemaps_Provider' ) ) {
	return;
}

/**
 * Plan du site d'une langue traduite.
 */
final class Seo_Sitemap_Language extends \WP_Sitemaps_Provider {

	/**
	 * Convertit une adresse vers la langue du fournisseur.
	 *
	 * @var callable
	 */
	private $convert;

	/**
	 * Constructeur.
	 *
	 * @param string   $name    Nom du fournisseur, lettres minuscules.
	 * @param callable $convert Convertisseur d'adresse.
	 */
	public function __construct( string $name, callable $convert ) {
		$this->name        = $name;
		$this->object_type = 'translation';
		$this->convert     = $convert;
	}

	/**
	 * Sous-types : ceux des fournisseurs source, le premier l'emporte.
	 *
	 * @return array<string, mixed>
	 */
	public function get_object_subtypes() {
		$out = array();

		foreach ( self::sources() as $source ) {
			foreach ( (array) $source->get_object_subtypes() as $subtype => $data ) {
				if ( ! isset( $out[ $subtype ] ) ) {
					$out[ $subtype ] = $data;
				}
			}
		}

		return $out;
	}

	/**
	 * Liste traduite d'une page du plan.
	 *
	 * @param int    $page_num       Page de résultats.
	 * @param string $object_subtype Sous-type (ex. `product`, `product_cat`).
	 * @return array<int, array<string, string>>
	 */
	public function get_url_list( $page_num, $object_subtype = '' ) {
		$source = self::source_for( (string) $object_subtype );

		if ( null === $source ) {
			return array();
		}

		return Seo_Sitemap_Languages::translate_entries( (array) $source->get_url_list( $page_num, $object_subtype ), $this->convert );
	}

	/**
	 * Nombre de pages : celui du fournisseur source.
	 *
	 * @param string $object_subtype Sous-type.
	 * @return int
	 */
	public function get_max_num_pages( $object_subtype = '' ) {
		$source = self::source_for( (string) $object_subtype );

		return null === $source ? 0 : (int) $source->get_max_num_pages( $object_subtype );
	}

	/**
	 * Fournisseur source d'un sous-type.
	 *
	 * @param string $subtype Sous-type.
	 * @return \WP_Sitemaps_Provider|null
	 */
	private static function source_for( string $subtype ): ?\WP_Sitemaps_Provider {
		foreach ( self::sources() as $source ) {
			if ( array_key_exists( $subtype, (array) $source->get_object_subtypes() ) ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Fournisseurs source enregistrés.
	 *
	 * @return array<int, \WP_Sitemaps_Provider>
	 */
	private static function sources(): array {
		$out = array();

		foreach ( Seo_Sitemap_Languages::SOURCES as $name ) {
			$provider = wp_sitemaps_get_server()->registry->get_provider( $name );

			if ( $provider instanceof \WP_Sitemaps_Provider ) {
				$out[] = $provider;
			}
		}

		return $out;
	}
}
