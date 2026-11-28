<?php
/**
 * SEO lots 4 and 8 (audit of 16/11): merchant data of the product schema,
 * llms.txt product lines, translated pages in the sitemap.
 *
 * Covers the pure decisions (no WordPress): delivery delay read from the
 * owner's text, OfferShippingDetails, brand fallback, product lines,
 * provider names from TranslatePress settings, translated sitemap entries.
 *
 * Run with: php scripts/tests-unit/test-seo-merchant-sitemap.php
 *
 * @package Famma_Test_Scenarios
 */

// Standalone runner: WordPress is never loaded, see bootstrap.php for the doubles.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Standalone script.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Command-line report.
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test report prints the failing values.

require __DIR__ . '/bootstrap.php';

if ( ! function_exists( '_n' ) ) {
	/**
	 * Double of _n().
	 *
	 * @param string $single Singular.
	 * @param string $plural Plural.
	 * @param int    $number Count.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function _n( string $single, string $plural, int $number, string $domain = 'default' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Double keeps the signature.
		return 1 === $number ? $single : $plural;
	}
}

require dirname( __DIR__, 2 ) . '/wp-content/plugins/famma-core/includes/seo-merchant.php';
require dirname( __DIR__, 2 ) . '/wp-content/plugins/famma-core/includes/seo-sitemap-languages.php';

use Famma\Core\Seo_Merchant as M;
use Famma\Core\Seo_Sitemap_Languages as L;

$total  = 0;
$passed = 0;

/**
 * Compare one result and print a PASS or FAIL line.
 *
 * @param string $label    Scenario.
 * @param mixed  $actual   Result.
 * @param mixed  $expected Expectation.
 * @return void
 */
function check( string $label, $actual, $expected ): void {
	global $total, $passed;
	++$total;
	if ( $actual === $expected ) {
		++$passed;
		echo "PASS $label\n";
		return;
	}
	echo "FAIL $label : " . var_export( $actual, true ) . ' au lieu de ' . var_export( $expected, true ) . "\n";
}

// --- Délai de livraison lu dans le texte du propriétaire ---
check( 'texte en ligne « Livraison en 24 h à 48 h »', M::parse_delivery_days( 'Livraison en 24 h à 48 h' ), array( 1, 2 ) );
check( 'heures collées et tiret', M::parse_delivery_days( 'Livraison 24h-48h' ), array( 1, 2 ) );
check( 'entité HTML de l’espace insécable', M::parse_delivery_days( 'Livraison en 24&nbsp;h à 72&nbsp;h' ), array( 1, 3 ) );
check( 'jours', M::parse_delivery_days( 'Livraison en 2 à 4 jours' ), array( 2, 4 ) );
check( 'durée unique en heures', M::parse_delivery_days( 'Livraison en 48 h' ), array( 2, 2 ) );
check( 'durée unique en jours', M::parse_delivery_days( 'Livré en 3 jours' ), array( 3, 3 ) );
check( 'champ vide : aucun délai', M::parse_delivery_days( '' ), null );
check( 'texte sans durée : aucun délai', M::parse_delivery_days( 'Livraison rapide partout en Tunisie' ), null );
check( 'bornes inversées : aucun délai', M::parse_delivery_days( 'Livraison en 5 à 2 jours' ), null );
check( 'arabe seul : aucun délai inventé', M::parse_delivery_days( 'التوصيل في 24 ساعة' ), null );

// --- Bloc de livraison ---
$with = M::shipping_details( array( 1, 2 ), 'TND' );
check(
	'frais 0 en TND',
	$with['shippingRate'],
	array(
		'@type'    => 'MonetaryAmount',
		'value'    => 0,
		'currency' => 'TND',
	)
);
check( 'destination Tunisie', $with['shippingDestination']['addressCountry'], 'TN' );
check( 'transport 1 à 2 jours', array( $with['deliveryTime']['transitTime']['minValue'], $with['deliveryTime']['transitTime']['maxValue'], $with['deliveryTime']['transitTime']['unitCode'] ), array( 1, 2, 'DAY' ) );
check( 'préparation comptée à 0', array( $with['deliveryTime']['handlingTime']['minValue'], $with['deliveryTime']['handlingTime']['maxValue'] ), array( 0, 0 ) );
$without = M::shipping_details( null, 'TND' );
check( 'sans délai lisible : pas de deliveryTime', isset( $without['deliveryTime'] ), false );
check( 'devise vide : TND', M::shipping_details( null, '' )['shippingRate']['currency'], 'TND' );

$offer = array(
	'@type' => 'Offer',
	'price' => '39',
);
check( 'offre complétée', M::with_shipping( $offer, $with )['shippingDetails'], $with );
check( 'offre qui déclare déjà sa livraison : inchangée', M::with_shipping( array( 'shippingDetails' => 'x' ), $with ), array( 'shippingDetails' => 'x' ) );
check( 'prix de l’offre intact', M::with_shipping( $offer, $with )['price'], '39' );

// --- Marque ---
check(
	'marque saisie, produit sans marque',
	M::with_brand( array( 'name' => 'Masque' ), 'FAMMA MINNOU' )['brand'],
	array(
		'@type' => 'Brand',
		'name'  => 'FAMMA MINNOU',
	)
);
check( 'marque WooCommerce attribuée : elle l’emporte', M::with_brand( array( 'brand' => array( 'name' => 'Xiaomi' ) ), 'FAMMA MINNOU' )['brand'], array( 'name' => 'Xiaomi' ) );
check( 'réglage vide : aucune marque', array_key_exists( 'brand', M::with_brand( array( 'name' => 'Masque' ), '  ' ) ), false );

// --- Lignes produits de llms.txt ---
check( 'produit simple', M::product_line( 'Ceinture dorsale Confort', 'https://qa.invalid/produit/c/', '39', '39', 'TND', true ), '- [Ceinture dorsale Confort](https://qa.invalid/produit/c/) : 39 TND' );
check( 'variations à prix différents', M::product_line( 'Lot', 'https://qa.invalid/p/', '22.500', '40', 'TND', true ), '- [Lot](https://qa.invalid/p/) : 22,5 à 40 TND' );
check( 'rupture signalée', M::product_line( 'Raclette', 'https://qa.invalid/r/', '25', '25', 'TND', false ), '- [Raclette](https://qa.invalid/r/) : 25 TND (indisponible)' );
check( 'entité et crochets du nom', M::product_line( 'Beauté &amp; Soin [XL]', 'https://qa.invalid/b/', '10', '10', 'TND', true ), '- [Beauté & Soin (XL)](https://qa.invalid/b/) : 10 TND' );
check( 'sans prix : pas de ligne', M::product_line( 'Sans prix', 'https://qa.invalid/s/', '', '', 'TND', true ), '' );
check( 'délai pour llms.txt', M::delay_sentence( array( 1, 2 ) ), '1 à 2 jours' );
check( 'délai unique pour llms.txt', M::delay_sentence( array( 1, 1 ) ), '1 jour' );
check( 'pas de délai pour llms.txt', M::delay_sentence( null ), '' );

// --- Fournisseurs de plan de site par langue ---
$conf = array(
	'default-language'  => 'fr_FR',
	'publish-languages' => array( 'fr_FR', 'ar' ),
	'url-slugs'         => array(
		'fr_FR' => 'fr',
		'ar'    => 'ar',
	),
);
check( 'arabe publié : fournisseur « ar »', L::providers( $conf ), array( 'ar' => 'ar' ) );
check(
	'langue par défaut seule : aucun fournisseur',
	L::providers(
		array(
			'default-language'  => 'fr_FR',
			'publish-languages' => array( 'fr_FR' ),
		)
	),
	array()
);
check(
	'slug avec chiffres et tiret réduit aux lettres',
	L::providers(
		array(
			'default-language'  => 'fr_FR',
			'publish-languages' => array( 'en_US' ),
			'url-slugs'         => array( 'en_US' => 'en-2' ),
		)
	),
	array( 'en' => 'en_US' )
);
check(
	'nom réservé de WordPress refusé',
	L::providers(
		array(
			'default-language'  => 'fr_FR',
			'publish-languages' => array( 'xx' ),
			'url-slugs'         => array( 'xx' => 'posts' ),
		)
	),
	array()
);
check(
	'sans slug : code de langue',
	L::providers(
		array(
			'default-language'  => 'fr_FR',
			'publish-languages' => array( 'ar' ),
		)
	),
	array( 'ar' => 'ar' )
);

// --- Entrées traduites ---
$to_ar   = static function ( string $url ): string {
	return str_replace( 'https://qa.invalid/produit/', 'https://qa.invalid/ar/product/', $url );
};
$entries = array(
	array(
		'loc'     => 'https://qa.invalid/produit/masque/',
		'lastmod' => '2026-11-28T10:00:00+01:00',
	),
	array( 'loc' => 'https://qa.invalid/autre/' ),
	array( 'loc' => 'https://qa.invalid/produit/masque/' ),
	array( 'lastmod' => 'sans adresse' ),
	'pas une entrée',
);
check(
	'adresse traduite, date gardée, doublon et non traduite écartés',
	L::translate_entries( $entries, $to_ar ),
	array(
		array(
			'loc'     => 'https://qa.invalid/ar/product/masque/',
			'lastmod' => '2026-11-28T10:00:00+01:00',
		),
	)
);
// --- Accueil traduit (0.3.57) ---
check( 'accueil rendu tel quel : /ar/ construit', L::home_fallback( 'https://qa.invalid/', 'https://qa.invalid/', 'https://qa.invalid/', 'ar' ), 'https://qa.invalid/ar/' );
check( 'accueil sans barre finale', L::home_fallback( 'https://qa.invalid', 'https://qa.invalid', 'https://qa.invalid/', 'ar' ), 'https://qa.invalid/ar/' );
check( 'accueil rendu vide : /ar/ construit', L::home_fallback( 'https://qa.invalid/', '', 'https://qa.invalid/', 'ar' ), 'https://qa.invalid/ar/' );
check( 'accueil déjà converti : inchangé', L::home_fallback( 'https://qa.invalid/', 'https://qa.invalid/ar/', 'https://qa.invalid/', 'ar' ), 'https://qa.invalid/ar/' );
check( 'autre page non convertie : toujours écartée', L::home_fallback( 'https://qa.invalid/contact/', 'https://qa.invalid/contact/', 'https://qa.invalid/', 'ar' ), 'https://qa.invalid/contact/' );
check( 'slug vide : pas de construction', L::home_fallback( 'https://qa.invalid/', 'https://qa.invalid/', 'https://qa.invalid/', '/' ), 'https://qa.invalid/' );
check( 'accueil dans un sous-dossier', L::home_fallback( 'https://qa.invalid/boutique/', 'https://qa.invalid/boutique/', 'https://qa.invalid/boutique/', 'ar' ), 'https://qa.invalid/boutique/ar/' );
$home_ar = static function ( string $url ): string {
	return L::home_fallback( $url, $url, 'https://qa.invalid/', 'ar' );
};
check(
	'liste de pages : accueil gardé, page non convertie écartée',
	L::translate_entries( array( array( 'loc' => 'https://qa.invalid/' ), array( 'loc' => 'https://qa.invalid/contact/' ) ), $home_ar ),
	array( array( 'loc' => 'https://qa.invalid/ar/' ) )
);
check( 'convertisseur vide : rien', L::translate_entries( array( array( 'loc' => 'https://qa.invalid/x/' ) ), static fn(): string => '' ), array() );

echo "RESULT $passed/$total\n";
exit( $passed === $total ? 0 : 1 );
