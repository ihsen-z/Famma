<?php
/**
 * Événements e-commerce GA4 : view_item, add_to_cart, begin_checkout, purchase.
 *
 * Constat du 30/11/2026 (audit SEO + GEO, classement et GA4) : depuis le
 * retour de la balise GA4 le 18/10 (mu-plugin `famma-google-tags.php`), GA4
 * ne reçoit que des vues de page. Le seul événement clé (`purchase`) est vide :
 * impossible de savoir ce que rapporte une visite Google ou Meta.
 *
 * Choix du propriétaire (30/11) : l'achat est compté À LA COMMANDE, depuis le
 * navigateur (page « commande reçue », formulaire normal comme express), et
 * tout le tunnel est mesuré. Meta, lui, garde son Purchase à « Livrée » : les
 * deux chiffres ne mesurent pas la même chose, et c'est voulu.
 *
 * ── Ce module ne charge pas GA4 ─────────────────────────────────────────────
 *
 * La balise reste celle du mu-plugin (ou de famma-core, ou de Site Kit : un
 * seul émetteur). Ce module n'ajoute des événements que si l'une d'elles est
 * en file : sans balise (administrateur connecté, balise retirée), rien n'est
 * imprimé. Rien non plus pour un visiteur interne (`Tracking::browser_tracking_allowed()`),
 * ni quand la case « Ventes dans GA4 » de « Mesure » est décochée.
 *
 * ── D'où part chaque événement ──────────────────────────────────────────────
 *
 * - `view_item` : fiche produit, imprimé avec la page (rien de propre au
 *   visiteur, compatible avec le cache de pages) ;
 * - `add_to_cart` : comme AddToCart côté Meta, une fois l'ajout réellement
 *   fait (`woocommerce_add_to_cart`), mis de côté en session et émis au rendu
 *   suivant ; en AJAX (boutique), par l'écouteur `added_to_cart` du script ;
 *   dans le formulaire express, par le pont `fammaGa4()` appelé avec les
 *   événements Meta du devis ;
 * - `begin_checkout` : page de commande, une fois par panier et par session ;
 *   formulaire express, dès le téléphone saisi (ou au clic, selon « Mesure ») ;
 * - `purchase` : page « commande reçue » avec une clé valide, une fois par
 *   commande (sessionStorage, et `transaction_id` que GA4 déduplique).
 *
 * L'identifiant d'article (`item_id`) suit la règle unique de Meta
 * (`Meta_Ids::content_id()`) : le même produit porte le même identifiant
 * partout.
 *
 * @package famma-core
 */

namespace Famma\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Émet les événements e-commerce GA4 derrière la balise Google déjà posée.
 */
final class Ga4_Ecommerce {

	/**
	 * Handle du script.
	 */
	public const HANDLE = 'famma-ga4-ecommerce';

	/**
	 * Clé de session des ajouts au panier restant à annoncer.
	 */
	private const PENDING = 'famma_ga4_pending_add_to_cart';

	/**
	 * Plafond des ajouts gardés en session (rien ne doit grossir sans fin).
	 */
	private const PENDING_MAX = 20;

	/**
	 * Handles de la balise GA4 : mu-plugin, famma-core, Site Kit.
	 */
	private const TAG_HANDLES = array( 'famma-google-tags-ga4', 'famma-ga4', 'google_gtagjs' );

	/**
	 * Instance partagée.
	 *
	 * @var Ga4_Ecommerce|null
	 */
	private static ?Ga4_Ecommerce $i = null;

	/**
	 * Renvoie l'instance partagée.
	 *
	 * @return Ga4_Ecommerce
	 */
	public static function instance(): Ga4_Ecommerce {
		if ( null === self::$i ) {
			self::$i = new self();
			self::$i->hooks();
		}
		return self::$i;
	}

	/**
	 * Enregistre les points d'accroche.
	 *
	 * Priorité 110 sur `wp_enqueue_scripts` : après le mu-plugin (100), qui met
	 * sa balise en file seulement si aucune autre n'y est déjà.
	 *
	 * @return void
	 */
	private function hooks(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 110 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'remember_add_to_cart' ), 10, 6 );
		add_filter( 'woocommerce_loop_add_to_cart_args', array( $this, 'loop_button_data' ), 20, 2 );
	}

	/**
	 * Mesure autorisée : case de « Mesure » cochée et visiteur non interne.
	 *
	 * @return bool
	 */
	private static function allowed(): bool {
		return Config::instance()->ga4_ecommerce() && Tracking::browser_tracking_allowed();
	}

	/**
	 * Des événements doivent-ils partir pour cette page ? Il faut en plus une
	 * balise GA4 en file. Filtre `famma_ga4_ecommerce_active`.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		$tag = false;
		foreach ( self::TAG_HANDLES as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) ) {
				$tag = true;
				break;
			}
		}

		return (bool) apply_filters( 'famma_ga4_ecommerce_active', $tag && self::allowed() );
	}

	/**
	 * Article GA4 d'un produit.
	 *
	 * @param \WC_Product $product  Produit ou variation.
	 * @param int         $quantity Quantité.
	 * @param float|null  $unit     Prix unitaire payé ; prix affiché si null.
	 * @return array<string, mixed>
	 */
	public static function item( \WC_Product $product, int $quantity, ?float $unit = null ): array {
		$price = null === $unit ? (float) wc_get_price_to_display( $product ) : $unit;
		$item  = array(
			'item_id'   => Meta_Ids::content_id( $product ),
			'item_name' => wp_strip_all_tags( $product->get_name() ),
			'price'     => round( $price, wc_get_price_decimals() ),
			'quantity'  => max( 1, $quantity ),
		);

		$category = self::category( $product );
		if ( '' !== $category ) {
			$item['item_category'] = $category;
		}

		return $item;
	}

	/**
	 * Première catégorie du produit (celle du parent pour une variation).
	 *
	 * @param \WC_Product $product Produit.
	 * @return string
	 */
	private static function category( \WC_Product $product ): string {
		$id    = $product->get_parent_id() > 0 ? $product->get_parent_id() : $product->get_id();
		$terms = get_the_terms( $id, 'product_cat' );

		if ( ! is_array( $terms ) || array() === $terms ) {
			return '';
		}

		$first = reset( $terms );

		return $first instanceof \WP_Term ? wp_strip_all_tags( $first->name ) : '';
	}

	/**
	 * Paramètres d'un événement : devise, valeur (somme prix × quantité), articles.
	 *
	 * @param array<int, array<string, mixed>> $items    Articles.
	 * @param string                           $currency Devise ISO 4217.
	 * @return array<string, mixed>
	 */
	public static function params( array $items, string $currency ): array {
		$value = 0.0;
		foreach ( $items as $item ) {
			$value += (float) $item['price'] * (int) $item['quantity'];
		}

		return array(
			'currency' => $currency,
			'value'    => round( $value, wc_get_price_decimals() ),
			'items'    => array_values( $items ),
		);
	}

	/**
	 * Met de côté un ajout au panier réellement effectué (hors AJAX).
	 *
	 * Mêmes règles que `Tracking_Events::remember_add_to_cart()` : l'AJAX est
	 * servi par l'écouteur du script, et un échange contre un lot
	 * (`famma_cart_add_counts` faux) n'est pas un ajout.
	 *
	 * @param string    $key       Clé de la ligne de panier.
	 * @param int       $id        Identifiant du produit.
	 * @param int|float $quantity  Quantité ajoutée.
	 * @param int       $variation Identifiant de la variation.
	 * @param array     $data      Données de variation.
	 * @param array     $items     Données de la ligne de panier.
	 * @return void
	 *
	 * @phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter
	 */
	public function remember_add_to_cart( $key, $id, $quantity, $variation, $data, $items ): void {
		if ( ! self::allowed() || ! WC()->session || ! apply_filters( 'famma_cart_add_counts', true ) ) {
			return;
		}
		if ( wp_doing_ajax() || ( defined( 'WC_DOING_AJAX' ) && WC_DOING_AJAX ) ) {
			return;
		}

		$product = wc_get_product( $variation > 0 ? $variation : $id );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$pending   = WC()->session->get( self::PENDING, array() );
		$pending   = is_array( $pending ) ? $pending : array();
		$pending[] = self::params( array( self::item( $product, (int) round( (float) $quantity ) ) ), get_woocommerce_currency() );

		WC()->session->set( self::PENDING, array_slice( $pending, -self::PENDING_MAX ) );
	}
	// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter

	/**
	 * Récupère et vide les ajouts en attente.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function take_pending(): array {
		if ( ! WC()->session ) {
			return array();
		}

		$pending = WC()->session->get( self::PENDING, array() );
		if ( ! is_array( $pending ) || array() === $pending ) {
			return array();
		}

		WC()->session->set( self::PENDING, array() );

		return $pending;
	}

	/**
	 * Ajoute l'article GA4 et la devise aux boutons « Ajouter au panier » de la boucle.
	 *
	 * @param array<string, mixed> $args    Attributs du bouton.
	 * @param \WC_Product          $product Produit de la carte.
	 * @return array<string, mixed>
	 */
	public function loop_button_data( array $args, \WC_Product $product ): array {
		if ( ! Config::instance()->ga4_ecommerce() ) {
			return $args;
		}

		$attributes = isset( $args['attributes'] ) && is_array( $args['attributes'] ) ? $args['attributes'] : array();

		$attributes['data-famma-ga4-item']     = (string) wp_json_encode( self::item( $product, 1 ) );
		$attributes['data-famma-ga4-currency'] = get_woocommerce_currency();

		$args['attributes'] = $attributes;

		return $args;
	}

	/**
	 * Événements de la page en cours.
	 *
	 * @return array<int, array<string, mixed>> Chacun : `name`, `params`, `once` (clé sessionStorage ou vide).
	 */
	public function events(): array {
		$events = array();

		if ( is_product() ) {
			$product = wc_get_product();
			if ( $product instanceof \WC_Product ) {
				$events[] = $this->event( 'view_item', self::params( array( self::item( $product, 1 ) ), get_woocommerce_currency() ) );
			}
		}

		foreach ( $this->take_pending() as $params ) {
			$events[] = $this->event( 'add_to_cart', $params );
		}

		$checkout = $this->begin_checkout();
		if ( null !== $checkout ) {
			$events[] = $checkout;
		}

		$purchase = $this->purchase();
		if ( null !== $purchase ) {
			$events[] = $purchase;
		}

		return $events;
	}

	/**
	 * Forme un événement de la file.
	 *
	 * @param string               $name   Nom GA4.
	 * @param array<string, mixed> $params Paramètres.
	 * @param string               $once   Clé « une seule fois », ou vide.
	 * @return array<string, mixed>
	 */
	private function event( string $name, array $params, string $once = '' ): array {
		return array(
			'name'   => $name,
			'params' => $params,
			'once'   => $once,
		);
	}

	/**
	 * `begin_checkout` du panier, une fois par panier et par session.
	 *
	 * @return array<string, mixed>|null
	 */
	private function begin_checkout(): ?array {
		if ( ! is_checkout() || is_order_received_page() || ! WC()->cart || WC()->cart->is_empty() ) {
			return null;
		}

		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$product  = $line['data'] ?? null;
			$quantity = (int) ( $line['quantity'] ?? 0 );
			if ( ! $product instanceof \WC_Product || $quantity <= 0 ) {
				continue;
			}
			// Total de ligne après remise quand le panier l'a calculé ; sinon le prix affiché.
			$paid    = isset( $line['line_total'] ) && (float) $line['line_total'] > 0 ? (float) $line['line_total'] / $quantity : null;
			$items[] = self::item( $product, $quantity, $paid );
		}

		if ( array() === $items ) {
			return null;
		}

		$params = self::params( $items, get_woocommerce_currency() );
		$hash   = (string) WC()->cart->get_cart_hash();
		if ( '' === $hash ) {
			$hash = md5( (string) wp_json_encode( $params ) );
		}

		return $this->event( 'begin_checkout', $params, 'famma_ga4_bc_' . $hash );
	}

	/**
	 * `purchase` de la page « commande reçue », une fois par commande.
	 *
	 * Mêmes conditions que l'OrderPlaced navigateur : clé de commande valide,
	 * commande passée par le site (normal ou express), ni échouée, ni
	 * annulée, ni d'essai. La valeur est la somme des lignes après remise,
	 * sans livraison ni taxe (recommandation de GA4).
	 *
	 * @return array<string, mixed>|null
	 */
	private function purchase(): ?array {
		if ( ! is_order_received_page() ) {
			return null;
		}

		$order = Browser_Order_Placed::received_order();
		if ( null === $order ) {
			return null;
		}

		$items = array();
		foreach ( $order->get_items() as $line ) {
			if ( ! $line instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product  = $line->get_product();
			$quantity = (int) $line->get_quantity();
			if ( ! $product instanceof \WC_Product || $quantity <= 0 ) {
				continue;
			}
			$items[] = self::item( $product, $quantity, (float) $line->get_total() / $quantity );
		}

		if ( array() === $items ) {
			return null;
		}

		$params                   = self::params( $items, $order->get_currency() );
		$params['transaction_id'] = (string) $order->get_order_number();

		return $this->event( 'purchase', $params, 'famma_ga4_purchase_' . $order->get_id() );
	}

	/**
	 * Articles de la fiche, pour le pont du formulaire express (nom, catégorie, prix par `item_id`).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function page_items(): array {
		if ( ! is_product() ) {
			return array();
		}

		$product = wc_get_product();
		if ( ! $product instanceof \WC_Product ) {
			return array();
		}

		$item = self::item( $product, 1 );
		unset( $item['quantity'] );

		return array( (string) $item['item_id'] => $item );
	}

	/**
	 * Met le script en file, précédé des événements de la page.
	 *
	 * Le script est toujours chargé quand GA4 est actif : il porte l'écouteur
	 * des ajouts AJAX et le pont du formulaire express. Données en position
	 * « before » : un code « after » retirerait le `defer`.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( ! self::active() ) {
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/ga4-ecommerce.js', FAMMA_CORE_FILE ),
			array(),
			FAMMA_CORE_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		$data   = '';
		$events = $this->events();
		$items  = $this->page_items();

		if ( array() !== $events ) {
			$data .= 'window.fammaGa4Queue=window.fammaGa4Queue||[];';
			foreach ( $events as $event ) {
				$data .= 'window.fammaGa4Queue.push(' . wp_json_encode( $event ) . ');';
			}
		}
		if ( array() !== $items ) {
			$data .= 'window.fammaGa4Items=' . wp_json_encode( $items ) . ';';
		}

		if ( '' !== $data ) {
			wp_add_inline_script( self::HANDLE, $data, 'before' );
		}
	}
}
