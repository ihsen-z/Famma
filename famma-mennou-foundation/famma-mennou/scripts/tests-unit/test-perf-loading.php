<?php
/**
 * Thème — ordre de chargement des feuilles et scripts (lot 10, étapes C et D,
 * `inc/perf-loading.php`) : quels scripts passent en `defer` et sur quelles
 * pages, réécriture des balises des feuilles tardives de l'accueil, et
 * chemin disque des petites feuilles écrites dans la page.
 * Run with: php scripts/tests-unit/test-perf-loading.php
 *
 * @package Famma_Test_Scenarios
 */

// Standalone runner: WordPress is never loaded.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Doubles keep the names of the API they replace.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Doubles keep the signatures of the API they replace.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures written to a temporary folder.
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Small test doubles kept in one runner.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Small test doubles kept in one runner.
// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The link tags under test are strings, never printed.

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );

$fixture = sys_get_temp_dir() . '/famma-perf-' . getmypid();
foreach ( array( '/content/themes/child/assets/css', '/content/themes/parent/assets/css', '/content/plugins/trp/assets/css' ) as $sub ) {
	if ( ! is_dir( $fixture . $sub ) ) {
		mkdir( $fixture . $sub, 0777, true );
	}
}
file_put_contents( $fixture . '/content/themes/child/assets/css/tokens.css', ':root{--a:1}' );
file_put_contents( $fixture . '/content/themes/child/assets/css/notes.txt', 'x' );
file_put_contents( $fixture . '/content/plugins/trp/assets/css/switcher.css', '.s{}' );

define( 'WP_CONTENT_DIR', $fixture . '/content' );
define( 'WP_PLUGIN_DIR', $fixture . '/content/plugins' );

$GLOBALS['famma_page']  = 'front';
$GLOBALS['famma_admin'] = false;

/**
 * Double of add_action: hooks are not run here.
 *
 * @param string   $hook     Hook.
 * @param callable $callback Callback.
 * @param int      $priority Priority.
 * @param int      $args     Accepted args.
 * @return bool
 */
function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return true;
}

/**
 * Double of add_filter.
 *
 * @param string   $hook     Hook.
 * @param callable $callback Callback.
 * @param int      $priority Priority.
 * @param int      $args     Accepted args.
 * @return bool
 */
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return true;
}

/**
 * Double of apply_filters: returns the value unchanged.
 *
 * @param string $hook  Hook.
 * @param mixed  $value Value.
 * @return mixed
 */
function apply_filters( string $hook, $value ) {
	return $value;
}

/**
 * Test double.
 *
 * @return bool
 */
function is_admin(): bool {
	return $GLOBALS['famma_admin'];
}

/**
 * Test double.
 *
 * @return bool
 */
function is_front_page(): bool {
	return 'front' === $GLOBALS['famma_page'];
}

/**
 * Test double.
 *
 * @return bool
 */
function is_shop(): bool {
	return 'shop' === $GLOBALS['famma_page'];
}

/**
 * Test double.
 *
 * @return bool
 */
function is_product_taxonomy(): bool {
	return 'cat' === $GLOBALS['famma_page'];
}

/**
 * Test double.
 *
 * @return bool
 */
function is_product(): bool {
	return 'product' === $GLOBALS['famma_page'];
}

/**
 * Double of esc_attr.
 *
 * @param string $text Text.
 * @return string
 */
function esc_attr( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

/**
 * Double of esc_url.
 *
 * @param string $url Address.
 * @return string
 */
function esc_url( $url ): string {
	return str_replace( array( '"', "'", '<', '>' ), '', (string) $url );
}

/**
 * Test double.
 *
 * @return string
 */
function get_stylesheet_directory_uri(): string {
	return 'https://shop.test/wp-content/themes/child';
}

/**
 * Test double.
 *
 * @return string
 */
function get_stylesheet_directory(): string {
	return WP_CONTENT_DIR . '/themes/child';
}

/**
 * Test double.
 *
 * @return string
 */
function get_template_directory_uri(): string {
	return 'https://shop.test/wp-content/themes/parent';
}

/**
 * Test double.
 *
 * @return string
 */
function get_template_directory(): string {
	return WP_CONTENT_DIR . '/themes/parent';
}

/**
 * Test double.
 *
 * @return string
 */
function plugins_url(): string {
	return 'https://shop.test/wp-content/plugins';
}

/**
 * Test double.
 *
 * @return string
 */
function content_url(): string {
	return 'https://shop.test/wp-content';
}

/**
 * Registry double shared by scripts and styles.
 */
class Famma_Test_Deps {
	/**
	 * Registered items.
	 *
	 * @var array<string, object>
	 */
	public $registered = array();

	/**
	 * Enqueued handles.
	 *
	 * @var array<int, string>
	 */
	public $queue = array();

	/**
	 * Extra data.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public $data = array();

	/**
	 * Registers a handle.
	 *
	 * @param string $handle Handle.
	 * @param string $src    Source.
	 * @param bool   $queue  Enqueued too.
	 * @return void
	 */
	public function add( string $handle, string $src, bool $queue = true ): void {
		$this->registered[ $handle ] = (object) array( 'src' => $src );
		if ( $queue ) {
			$this->queue[] = $handle;
		}
	}

	/**
	 * Reads extra data.
	 *
	 * @param string $handle Handle.
	 * @param string $key    Key.
	 * @return mixed
	 */
	public function get_data( string $handle, string $key ) {
		return $this->data[ $handle ][ $key ] ?? false;
	}
}

$GLOBALS['famma_scripts'] = new Famma_Test_Deps();
$GLOBALS['famma_styles']  = new Famma_Test_Deps();

/**
 * Test double.
 *
 * @return Famma_Test_Deps
 */
function wp_scripts(): Famma_Test_Deps {
	return $GLOBALS['famma_scripts'];
}

/**
 * Test double.
 *
 * @return Famma_Test_Deps
 */
function wp_styles(): Famma_Test_Deps {
	return $GLOBALS['famma_styles'];
}

/**
 * Double of wp_script_is.
 *
 * @param string $handle Handle.
 * @param string $status Status.
 * @return bool
 */
function wp_script_is( string $handle, string $status = 'enqueued' ): bool {
	return isset( $GLOBALS['famma_scripts']->registered[ $handle ] );
}

/**
 * Double of wp_style_is.
 *
 * @param string $handle Handle.
 * @param string $status Status.
 * @return bool
 */
function wp_style_is( string $handle, string $status = 'enqueued' ): bool {
	return in_array( $handle, $GLOBALS['famma_styles']->queue, true );
}

/**
 * Double of wp_script_add_data.
 *
 * @param string $handle Handle.
 * @param string $key    Key.
 * @param mixed  $value  Value.
 * @return bool
 */
function wp_script_add_data( string $handle, string $key, $value ): bool {
	$GLOBALS['famma_scripts']->data[ $handle ][ $key ] = $value;
	return true;
}

/**
 * Double of wp_style_add_data.
 *
 * @param string $handle Handle.
 * @param string $key    Key.
 * @param mixed  $value  Value.
 * @return bool
 */
function wp_style_add_data( string $handle, string $key, $value ): bool {
	$GLOBALS['famma_styles']->data[ $handle ][ $key ] = $value;
	return true;
}

require ABSPATH . 'wp-content/themes/famma-child/inc/perf-loading.php';

$failed = 0;
$total  = 0;

/**
 * Records one check.
 *
 * @param string $label Label.
 * @param bool   $ok    Result.
 * @param string $info  Detail on failure.
 * @return void
 */
function perf_test_check( string $label, bool $ok, string $info = '' ): void {
	global $failed, $total;
	++$total;
	if ( $ok ) {
		echo 'OK   ' . $label . PHP_EOL;
	} else {
		++$failed;
		echo 'FAIL ' . $label . ( '' !== $info ? ' : ' . $info : '' ) . PHP_EOL;
	}
}

// 1. Pages où jQuery est proposé en defer.
$jquery = array( 'jquery-core', 'jquery-migrate' );
foreach ( array(
	'front'    => true,
	'shop'     => true,
	'cat'      => true,
	'product'  => false,
	'cart'     => false,
	'checkout' => false,
) as $page_name => $expected ) {
	$GLOBALS['famma_page'] = $page_name;
	$list                  = famma_child_perf_deferred_scripts();
	perf_test_check( "jQuery en defer sur « $page_name » : " . ( $expected ? 'oui' : 'non' ), ( array() === array_diff( $jquery, $list ) ) === $expected && ( $expected || array() === array_intersect( $jquery, $list ) ) );
	perf_test_check( "TranslatePress en defer sur « $page_name »", array() === array_diff( array( 'trp-frontend-compatibility', 'trp-language-switcher-js-v2' ), $list ) );
	perf_test_check( "kadence-product-cls jamais différé (« $page_name »)", ! in_array( 'kadence-product-cls', $list, true ) );
}
$GLOBALS['famma_page']  = 'front';
$GLOBALS['famma_admin'] = true;
perf_test_check( 'administration : jQuery jamais différé', array() === array_intersect( $jquery, famma_child_perf_deferred_scripts() ) );
$GLOBALS['famma_admin'] = false;

// 2. La stratégie n'est posée que sur les scripts enregistrés, sans écraser.
$GLOBALS['famma_scripts']->add( 'jquery-core', '/wp-includes/js/jquery/jquery.min.js' );
$GLOBALS['famma_scripts']->add( 'trp-frontend-compatibility', '/x.js' );
$GLOBALS['famma_scripts']->data['trp-frontend-compatibility']['strategy'] = 'async';
famma_child_perf_script_strategies();
perf_test_check( 'jquery-core reçoit defer', 'defer' === $GLOBALS['famma_scripts']->get_data( 'jquery-core', 'strategy' ) );
perf_test_check( 'stratégie existante gardée (async)', 'async' === $GLOBALS['famma_scripts']->get_data( 'trp-frontend-compatibility', 'strategy' ) );
perf_test_check( 'script absent : rien posé', false === $GLOBALS['famma_scripts']->get_data( 'jquery-migrate', 'strategy' ) );
$GLOBALS['famma_scripts']->add( 'trp-language-switcher-js-v2', '' );
famma_child_perf_script_strategies();
perf_test_check( 'alias sans fichier : aucune stratégie posée (avis PHP évité)', false === $GLOBALS['famma_scripts']->get_data( 'trp-language-switcher-js-v2', 'strategy' ) );
perf_test_check( 'alias jquery absent de la liste (WordPress refuse une stratégie sur un alias)', ! in_array( 'jquery', famma_child_perf_deferred_scripts(), true ) );

// 3. Balises des feuilles tardives de l'accueil.
$href     = 'https://shop.test/wp-content/themes/kadence/assets/css/woocommerce.min.css?ver=1';
$link_tag = "<link rel='stylesheet' id='kadence-woocommerce-css' href='$href' media='all' />\n";
$out      = famma_child_perf_style_tag( $link_tag, 'kadence-woocommerce', $href, 'all' );
perf_test_check( 'accueil : copie bloquante réservée aux écrans hauts', str_contains( $out, "id='kadence-woocommerce-css' href='$href' media='(min-height: 950px)'" ), $out );
perf_test_check( 'accueil : copie non bloquante (print puis all)', str_contains( $out, "id='kadence-woocommerce-late-css' href='$href' media='print' onload=\"this.media='all';this.onload=null\"" ), $out );
perf_test_check( 'accueil : copie sans JavaScript', str_contains( $out, "<noscript><link rel='stylesheet' href='$href' /></noscript>" ), $out );
perf_test_check( 'accueil : 3 balises link', 3 === substr_count( $out, '<link ' ) );
perf_test_check( 'famma-product-card reste bloquante (mesure --scrollbar-offset)', famma_child_perf_style_tag( $link_tag, 'famma-product-card', $href, 'all' ) === $link_tag );
perf_test_check( 'feuille non listée : balise inchangée', famma_child_perf_style_tag( $link_tag, 'famma-layout', $href, 'all' ) === $link_tag );
perf_test_check( 'média autre que all : balise inchangée', famma_child_perf_style_tag( $link_tag, 'kadence-woocommerce', $href, 'print' ) === $link_tag );
$GLOBALS['famma_page'] = 'shop';
perf_test_check( 'boutique : balise inchangée', famma_child_perf_style_tag( $link_tag, 'kadence-woocommerce', $href, 'all' ) === $link_tag );
$GLOBALS['famma_page'] = 'product';
perf_test_check( 'fiche produit : balise inchangée', famma_child_perf_style_tag( $link_tag, 'kadence-content', $href, 'all' ) === $link_tag );
$GLOBALS['famma_page'] = 'front';
$evil                  = famma_child_perf_style_tag( $link_tag, 'kadence-content', "https://shop.test/a.css?x='><script>", 'all' );
perf_test_check( 'adresse échappée', ! str_contains( $evil, '<script>' ) && ! str_contains( $evil, "x='>" ) );

// 4. Chemin disque des petites feuilles.
$styles = $GLOBALS['famma_styles'];
$styles->add( 'famma-tokens', 'https://shop.test/wp-content/themes/child/assets/css/tokens.css?ver=2' );
$styles->add( 'trp-language-switcher-v2', 'http://shop.test/wp-content/plugins/trp/assets/css/switcher.css?ver=3' );
$styles->add( 'famma-rtl', 'https://shop.test/wp-content/themes/child/assets/css/tokens.css' );
$styles->data['famma-rtl']['rtl'] = 'replace';
$styles->add( 'famma-dots', 'https://shop.test/wp-content/themes/child/../child/assets/css/tokens.css' );
$styles->add( 'famma-txt', 'https://shop.test/wp-content/themes/child/assets/css/notes.txt' );
$styles->add( 'famma-gone', 'https://shop.test/wp-content/themes/child/assets/css/missing.css' );
$styles->add( 'famma-cdn', 'https://cdn.example/wp-content/themes/child/assets/css/tokens.css' );
$styles->add( 'famma-waiting', 'https://shop.test/wp-content/themes/child/assets/css/tokens.css', false );

perf_test_check( 'thème enfant : chemin du dossier du thème', WP_CONTENT_DIR . '/themes/child/assets/css/tokens.css' === famma_child_perf_style_path( 'famma-tokens' ) );
perf_test_check( 'extension en http : chemin du dossier des extensions', WP_PLUGIN_DIR . '/trp/assets/css/switcher.css' === famma_child_perf_style_path( 'trp-language-switcher-v2' ) );
perf_test_check( 'variante RTL : refusée', '' === famma_child_perf_style_path( 'famma-rtl' ) );
perf_test_check( 'chemin avec « .. » : refusé', '' === famma_child_perf_style_path( 'famma-dots' ) );
perf_test_check( 'fichier autre que .css : refusé', '' === famma_child_perf_style_path( 'famma-txt' ) );
perf_test_check( 'fichier absent : refusé', '' === famma_child_perf_style_path( 'famma-gone' ) );
perf_test_check( 'autre domaine : refusé', '' === famma_child_perf_style_path( 'famma-cdn' ) );
perf_test_check( 'feuille non mise en file : refusée', '' === famma_child_perf_style_path( 'famma-waiting' ) );

famma_child_perf_mark_inline_styles();
perf_test_check( 'famma-tokens reçoit son chemin', WP_CONTENT_DIR . '/themes/child/assets/css/tokens.css' === $styles->get_data( 'famma-tokens', 'path' ) );
perf_test_check( 'chemin déjà posé : refusé ensuite', '' === famma_child_perf_style_path( 'famma-tokens' ) );
perf_test_check( 'limite d\'écriture dans la page : au moins 48 000 octets', 48000 === famma_child_perf_inline_limit( 40000 ) && 60000 === famma_child_perf_inline_limit( 60000 ) );

array_map( 'unlink', array_filter( (array) glob( $fixture . '/content/*/*/assets/css/*' ), 'is_file' ) );

echo ( $failed ? 'RESULT ' . $failed . ' échec(s)' : 'RESULT ' . $total . '/' . $total . ' contrôles de chargement réussis.' ) . PHP_EOL;
exit( $failed ? 1 : 0 );
