<?php
/**
 * Plugin — lecteur de la vidéo de la fiche produit (famma-core 0.3.58) :
 * une vidéo téléversée arrive avec `preload="none"` et sa valeur d'origine
 * dans `data-famma-preload`, le script de chargement à l'approche n'est mis
 * en file que pour elle (pied de page, `defer`), une adresse de plateforme
 * passe toujours par oEmbed sans script, une adresse inutilisable ne rend
 * rien.
 * Run with: php scripts/tests-unit/test-product-video.php
 *
 * @package Famma_Test_Scenarios
 */

// Standalone runner: WordPress is never loaded.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Doubles keep the names of the API they replace.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Doubles keep the signatures of the API they replace.
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Small test doubles kept in one runner.

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
define( 'FAMMA_CORE_FILE', '/srv/plugins/famma-core/famma-core.php' );
define( 'FAMMA_CORE_VERSION', '9.9.9' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['video_enqueued']   = array();
$GLOBALS['video_transients'] = array();
$GLOBALS['video_oembed']     = 0;

/**
 * Double of esc_url_raw: keeps http(s) addresses only.
 *
 * @param string $url       Address.
 * @param array  $protocols Allowed schemes.
 * @return string
 */
function esc_url_raw( $url, $protocols = array() ) {
	return preg_match( '#^https?://#', (string) $url ) ? (string) $url : '';
}

/**
 * Double of esc_url.
 *
 * @param string $url Address.
 * @return string
 */
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES );
}

/**
 * Double of wp_parse_url.
 *
 * @param string $url       Address.
 * @param int    $component Component.
 * @return mixed
 */
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- This is the double.
}

/**
 * Double of plugins_url.
 *
 * @param string $path   Relative path.
 * @param string $plugin Plugin file.
 * @return string
 */
function plugins_url( $path, $plugin ) {
	return 'https://shop.test/wp-content/plugins/famma-core/' . $path;
}

/**
 * Double of wp_enqueue_script: records every call.
 *
 * @param string     $handle Handle.
 * @param string     $src    Address.
 * @param array      $deps   Dependencies.
 * @param string     $ver    Version.
 * @param array|bool $args   Arguments.
 * @return void
 */
function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
	$GLOBALS['video_enqueued'][] = compact( 'handle', 'src', 'deps', 'ver', 'args' );
}

/**
 * Double of get_transient.
 *
 * @param string $key Key.
 * @return mixed
 */
function get_transient( $key ) {
	return $GLOBALS['video_transients'][ $key ] ?? false;
}

/**
 * Double of set_transient.
 *
 * @param string $key   Key.
 * @param mixed  $value Value.
 * @param int    $ttl   Lifetime.
 * @return bool
 */
function set_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['video_transients'][ $key ] = $value;
	return true;
}

/**
 * Double of wp_oembed_get.
 *
 * @param string $url Address.
 * @return string
 */
function wp_oembed_get( $url ) {
	++$GLOBALS['video_oembed'];
	return '<iframe title="video" src="https://www.youtube-nocookie.com/embed/x"></iframe>';
}

/**
 * Double of is_admin: front end.
 *
 * @return bool
 */
function is_admin() {
	return false;
}

require ABSPATH . 'wp-content/plugins/famma-core/includes/product-video.php';

$failed = 0;
$total  = 0;

/**
 * Records one check.
 *
 * @param string $label Label.
 * @param bool   $ok    Result.
 * @return void
 */
function video_test_check( string $label, bool $ok ): void {
	global $failed, $total;
	++$total;
	if ( ! $ok ) {
		++$failed;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI runner.
}

$video = \Famma\Core\Product_Video::instance();

// --- Vidéo téléversée ---
$html = $video->player( 'https://shop.test/wp-content/uploads/2026/10/chaussettes-video-1.mp4' );
video_test_check( 'mp4 : lecteur <video> rendu', 0 === strpos( $html, '<video class="famma-product-video__player"' ) );
video_test_check( 'mp4 : rien téléchargé à l\'ouverture (preload="none")', false !== strpos( $html, ' preload="none" ' ) );
video_test_check( 'mp4 : valeur d\'origine gardée pour l\'approche', false !== strpos( $html, ' data-famma-preload="metadata" ' ) );
video_test_check( 'mp4 : plus de preload="metadata" direct', false === strpos( $html, ' preload="metadata"' ) );
video_test_check( 'mp4 : commandes et lecture en ligne gardées', false !== strpos( $html, ' controls ' ) && false !== strpos( $html, ' playsinline ' ) );
video_test_check( 'mp4 : adresse échappée dans src', false !== strpos( $html, 'src="https://shop.test/wp-content/uploads/2026/10/chaussettes-video-1.mp4"' ) );

$script   = $GLOBALS['video_enqueued'][0] ?? array();
$deferred = array(
	'strategy'  => 'defer',
	'in_footer' => true,
);
video_test_check( 'mp4 : un seul script mis en file', 1 === count( $GLOBALS['video_enqueued'] ) );
video_test_check( 'script : nom famma-product-video', 'famma-product-video' === ( $script['handle'] ?? '' ) );
video_test_check( 'script : fichier assets/js/product-video.js', 'https://shop.test/wp-content/plugins/famma-core/assets/js/product-video.js' === ( $script['src'] ?? '' ) );
video_test_check( 'script : sans dépendance (pas de jQuery)', array() === ( $script['deps'] ?? null ) );
video_test_check( 'script : version du plugin', '9.9.9' === ( $script['ver'] ?? '' ) );
$args = $script['args'] ?? null;
video_test_check( 'script : différé, en pied de page', $deferred === $args );
video_test_check( 'script : le fichier existe', is_file( ABSPATH . 'wp-content/plugins/famma-core/assets/js/product-video.js' ) );

$webm = $video->player( 'https://shop.test/wp-content/uploads/clip.WEBM' );
video_test_check( 'webm en majuscules : même lecteur différé', false !== strpos( $webm, ' preload="none" data-famma-preload="metadata" ' ) );

// --- Vidéo de plateforme : oEmbed, aucun script ---
$GLOBALS['video_enqueued'] = array();
$embed                     = $video->player( 'https://www.youtube.com/watch?v=x' );
video_test_check( 'YouTube : intégration oEmbed rendue', false !== strpos( $embed, '<iframe' ) );
video_test_check( 'YouTube : pas de <video>, pas de script', false === strpos( $embed, '<video' ) && array() === $GLOBALS['video_enqueued'] );
$video->player( 'https://www.youtube.com/watch?v=x' );
video_test_check( 'YouTube : oEmbed gardé en cache (1 seul appel)', 1 === $GLOBALS['video_oembed'] );

// --- Adresse inutilisable ---
video_test_check( 'adresse javascript: refusée, aucun script', '' === $video->player( 'javascript:alert(1)' ) && array() === $GLOBALS['video_enqueued'] );
video_test_check( 'adresse vide refusée', '' === $video->player( '' ) );

echo ( $failed ? 'RESULT ' . $failed . ' échec(s)' : 'RESULT ' . $total . '/' . $total . ' contrôles du lecteur vidéo réussis.' ) . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI runner.
exit( $failed ? 1 : 0 );
