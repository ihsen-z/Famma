<?php
/**
 * Famma-core 0.3.59 : événements e-commerce GA4 (`Ga4_Ecommerce`), sur la
 * vraie classe : rien sans balise GA4, case décochée ou visiteur interne ;
 * view_item sur la fiche ; add_to_cart mis de côté hors AJAX puis émis une
 * fois ; begin_checkout une fois par panier ; purchase sur la page
 * « commande reçue » (clé valide, commande du site, ni essai, ni échec) ;
 * données des boutons de la boucle ; script en pied de page, `defer`.
 * Run with: php scripts/tests-unit/test-ga4-ecommerce.php
 *
 * @package Famma_Test_Scenarios
 */

// Standalone runner: WordPress is never loaded, see bootstrap-browser.php.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Doubles keep the names of the API they replace.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Doubles keep the signatures of the API they replace.
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Small test doubles kept in one runner.
// phpcs:disable Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.FunctionComment.Missing -- Doubles are documented by the API they replace.

define( 'FAMMA_CORE_FILE', '/srv/plugins/famma-core/famma-core.php' );

require __DIR__ . '/bootstrap-browser.php';

final class WP_Term {
	public function __construct( public string $name = '' ) {}
}
function wp_script_is( string $handle, string $status = 'enqueued' ): bool {
	return ! empty( $GLOBALS['wp_test_scripts'][ $handle ]['enqueued'] );
}
function get_the_terms( $post, string $taxonomy ) {
	return $GLOBALS['wp_test_terms'][ (int) $post ] ?? false;
}
function plugins_url( $path, $plugin ) {
	return 'https://example.test/wp-content/plugins/famma-core/' . $path;
}

Famma_Unit_Harness::load_include( 'ga4-ecommerce.php' );

use Famma\Core\Ga4_Ecommerce;

/**
 * Rend la page : balise GA4 du mu-plugin (sauf si `$tag` faux), puis le module.
 *
 * @param bool $tag Balise GA4 en file.
 * @return array<int, array<string, mixed>>|null Événements de la file, null si le script n'est pas en file.
 */
function g4_render( bool $tag = true ): ?array {
	$GLOBALS['wp_test_scripts'] = array();
	if ( $tag ) {
		wp_enqueue_script( 'famma-google-tags-ga4', 'https://www.googletagmanager.com/gtag/js?id=G-TEST', array(), null, array( 'in_footer' => false ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Same call as the mu-plugin.
	}
	Famma_Unit_Harness::bare( '\Famma\Core\Ga4_Ecommerce' )->enqueue();
	if ( empty( $GLOBALS['wp_test_scripts'][ Ga4_Ecommerce::HANDLE ]['enqueued'] ) ) {
		return null;
	}
	$inline = lb_inline( Ga4_Ecommerce::HANDLE );
	preg_match_all( '/window\.fammaGa4Queue\.push\((\{.*?\})\);/', $inline, $m );
	return array_map( static fn( string $json ): array => json_decode( $json, true ), $m[1] );
}

/**
 * Noms des événements d'une file.
 *
 * @param array<int, array<string, mixed>>|null $events File.
 * @return string[]
 */
function g4_names( ?array $events ): array {
	return array_column( (array) $events, 'name' );
}

$product                      = new WC_Product( 16, 'QA-G4-SKU', 'Ceinture <b>Pro</b>', 'ceinture-pro', 49.0 );
$GLOBALS['wp_test_terms'][16] = array( new WP_Term( 'Bien-être & Sport' ) );

// 1. Pas de balise GA4 : rien.
lb_reset();
$GLOBALS['wc_test_is_product']      = true;
$GLOBALS['wc_test_current_product'] = $product;
l5_check( null === g4_render( false ), 'Sans balise GA4 en file : le script n\'est pas chargé.' );

// 2. Fiche produit avec balise : view_item + articles de la fiche, script en pied de page, defer.
$events = g4_render();
$script = $GLOBALS['wp_test_scripts'][ Ga4_Ecommerce::HANDLE ];
l5_check( array( 'view_item' ) === g4_names( $events ), 'Fiche produit : un seul événement, view_item.' );
l5_check( 'defer' === ( $script['args']['strategy'] ?? '' ) && true === ( $script['args']['in_footer'] ?? false ), 'Script en pied de page, chargé en defer.' );
l5_check( str_ends_with( (string) $script['src'], 'assets/js/ga4-ecommerce.js' ), 'Script servi depuis assets/js/ga4-ecommerce.js.' );
$view = $events[0]['params'];
l5_check( 'TND' === $view['currency'] && 49.0 === (float) $view['value'] && '' === $events[0]['once'], 'view_item : devise TND, valeur 49, sans clé « une seule fois ».' );
l5_check(
	array(
		'item_id'       => '16',
		'item_name'     => 'Ceinture Pro',
		'price'         => 49,
		'quantity'      => 1,
		'item_category' => 'Bien-être & Sport',
	) == $view['items'][0], // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 49 vs 49.0 after JSON.
	'view_item : article (ID de la règle Meta, nom sans balise HTML, prix, quantité, catégorie).'
);
l5_check( str_contains( lb_inline( Ga4_Ecommerce::HANDLE ), 'window.fammaGa4Items={"16":{' ), 'Fiche : articles connus imprimés pour le pont du formulaire express.' );

// 3. Case décochée ou visiteur interne : rien.
lb_reset( array( 'famma_ga4_ecommerce' => false ) );
$GLOBALS['wc_test_is_product']      = true;
$GLOBALS['wc_test_current_product'] = $product;
l5_check( null === g4_render(), 'Case « Ventes dans GA4 » décochée : rien.' );
lb_reset();
lb_login( array( 'manage_woocommerce' ) );
$GLOBALS['wc_test_is_product']      = true;
$GLOBALS['wc_test_current_product'] = $product;
l5_check( null === g4_render(), 'Gérant de boutique connecté (visiteur interne) : rien.' );
add_filter( 'famma_ga4_ecommerce_active', static fn(): bool => true );
l5_check( null !== g4_render(), 'Filtre famma_ga4_ecommerce_active : peut forcer l\'envoi.' );
$GLOBALS['wp_test_hooks'] = array();

// 4. Ajout au panier hors AJAX : mis de côté, émis une fois au rendu suivant.
lb_reset();
$module = Famma_Unit_Harness::bare( '\Famma\Core\Ga4_Ecommerce' );
$module->remember_add_to_cart( 'k', 16, 2, 0, array(), array() );
$events = g4_render();
l5_check( array( 'add_to_cart' ) === g4_names( $events ), 'Ajout hors AJAX : add_to_cart émis au rendu suivant.' );
l5_check( 98.0 === (float) $events[0]['params']['value'] && 2 === $events[0]['params']['items'][0]['quantity'], 'add_to_cart : quantité 2, valeur 98.' );
l5_check( array() === g4_names( g4_render() ), 'add_to_cart : pas renvoyé au rendu d\'après.' );

// 5. Ajout AJAX, échange contre un lot, visiteur interne : rien en session.
lb_reset();
define( 'WC_DOING_AJAX', true );
$module->remember_add_to_cart( 'k', 16, 1, 0, array(), array() );
l5_check( array() === WC()->session->get( 'famma_ga4_pending_add_to_cart', array() ), 'Ajout AJAX : laissé à l\'écouteur du script, rien en session.' );

// 6. begin_checkout : page de commande, une clé par panier.
lb_reset();
$GLOBALS['wc_test_store']       = lb_cart( $product, 2.0 );
$GLOBALS['wc_test_is_checkout'] = true;
$events                         = g4_render();
l5_check( array( 'begin_checkout' ) === g4_names( $events ), 'Page de commande : begin_checkout.' );
l5_check( 98.0 === (float) $events[0]['params']['value'] && str_starts_with( $events[0]['once'], 'famma_ga4_bc_' ), 'begin_checkout : valeur du panier (98) et clé « une fois par panier ».' );

// 7. purchase : page « commande reçue », clé valide.
lb_reset();
$g4_order                                        = new WC_Order( 4242 );
$g4_order->status                                = 'processing';
$g4_order->items                                 = array( new WC_Order_Item_Product( $product, 2 ) );
$GLOBALS['wc_test_is_order_received']            = true;
$GLOBALS['wc_test_is_checkout']                  = true;
$GLOBALS['wp_test_query_vars']['order-received'] = 4242;
$_GET['key']                                     = 'wc_order_unit_test';
$events = g4_render();
l5_check( array( 'purchase' ) === g4_names( $events ), 'Commande reçue : purchase seul (pas de begin_checkout).' );
$buy = $events[0]['params'];
l5_check( '4242' === $buy['transaction_id'] && 98.0 === (float) $buy['value'] && 'TND' === $buy['currency'], 'purchase : transaction_id = numéro de commande, valeur 98, TND.' );
l5_check( 'famma_ga4_purchase_4242' === $events[0]['once'] && 2 === $buy['items'][0]['quantity'] && ! isset( $buy['shipping'] ), 'purchase : une fois par commande, quantité 2, sans livraison.' );

$cases = array(
	'clé invalide'          => static function ( WC_Order $o ): void {
		$_GET['key'] = 'mauvaise';
	},
	'commande d\'essai'     => static function ( WC_Order $o ): void {
		$o->meta['_famma_test_order'] = '1';
	},
	'commande saisie admin' => static function ( WC_Order $o ): void {
		$o->created_via = 'admin';
	},
	'commande échouée'      => static function ( WC_Order $o ): void {
		$o->status = 'failed';
	},
);
foreach ( $cases as $label => $change ) {
	$g4_order->status         = 'processing';
	$g4_order->created_via    = 'checkout';
	$g4_order->meta           = array();
	$_GET['key']              = 'wc_order_unit_test';
	$GLOBALS['wc_test_store'] = new WC_Test_Store( new WC_Test_Cart(), new WC_Test_Session() );
	$change( $g4_order );
	l5_check( array() === g4_names( g4_render() ), "Commande reçue, {$label} : pas de purchase." );
}

// 8. Boutons de la boucle : article et devise pour l'écouteur AJAX.
lb_reset();
$args = $module->loop_button_data( array( 'attributes' => array( 'data-product_id' => 16 ) ), $product );
$item = json_decode( (string) $args['attributes']['data-famma-ga4-item'], true );
l5_check( 16 === $args['attributes']['data-product_id'] && '16' === $item['item_id'] && 49 == $item['price'] && 'TND' === $args['attributes']['data-famma-ga4-currency'], 'Bouton de boucle : data-famma-ga4-item (article) et data-famma-ga4-currency, attributs existants gardés.' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 49 vs 49.0 after JSON.
lb_reset( array( 'famma_ga4_ecommerce' => false ) );
$args = $module->loop_button_data( array( 'attributes' => array() ), $product );
l5_check( array() === $args['attributes'], 'Bouton de boucle, case décochée : rien ajouté.' );

echo PHP_EOL . 'OK: ' . $GLOBALS['l5_checks'] . ' contrôles GA4 e-commerce.' . PHP_EOL;
