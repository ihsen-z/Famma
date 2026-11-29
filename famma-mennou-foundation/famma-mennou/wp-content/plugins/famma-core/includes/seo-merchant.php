<?php
/**
 * Données marchand des fiches produit (lot 4 de l'audit SEO + GEO du 16/11).
 *
 * Complète le schéma `Product` de WooCommerce avec ce que Google attend pour
 * l'affichage enrichi des fiches marchandes :
 *  - `shippingDetails` sur chaque offre : livraison offerte en Tunisie
 *    (§4 : 0 TND affiché au client) et délai repris du réglage « Délai de
 *    livraison » (FAMMA → Contenus → Contact) ;
 *  - `brand` quand aucune marque WooCommerce n'est attribuée, à partir du
 *    réglage « Marque des produits » (FAMMA → Référencement).
 *
 * Rien n'est inventé (§58/§60) : sans délai lisible, pas de `deliveryTime` ;
 * sans marque saisie, pas de `brand`. La politique de retour
 * (`hasMerchantReturnPolicy`) attend la décision D8 et n'est pas émise.
 *
 * @package Famma\Core
 */

namespace Famma\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Données marchand du schéma produit.
 */
final class Seo_Merchant {

	/**
	 * Pays desservi (ISO 3166-1 alpha-2).
	 */
	public const COUNTRY = 'TN';

	/**
	 * Frais de livraison facturés au client (§4 : 0 TND affiché).
	 */
	public const CLIENT_SHIPPING_RATE = 0;

	/**
	 * Instance unique.
	 *
	 * @var Seo_Merchant|null
	 */
	private static ?Seo_Merchant $i = null;

	/**
	 * Retourne l'instance partagée, en enregistrant les hooks au premier appel.
	 *
	 * @return Seo_Merchant
	 */
	public static function instance(): Seo_Merchant {
		if ( null === self::$i ) {
			self::$i = new self();
			self::$i->hooks();
		}
		return self::$i;
	}

	/**
	 * Enregistre les hooks.
	 *
	 * @return void
	 */
	private function hooks(): void {
		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'filter_offer' ), 20 );
		// Après WooCommerce Brands (priorité 20) : une marque attribuée l'emporte.
		add_filter( 'woocommerce_structured_data_product', array( $this, 'filter_product' ), 30 );
	}

	/**
	 * Ajoute la livraison à une offre du schéma produit.
	 *
	 * @param mixed $offer Offre préparée par WooCommerce.
	 * @return mixed
	 */
	public function filter_offer( $offer ) {
		if ( ! is_array( $offer ) || ! function_exists( 'get_woocommerce_currency' ) ) {
			return $offer;
		}

		$delay = Pages_Content::text_in( 'contact', 'delivery_delay', 'fr' );

		return self::with_shipping(
			$offer,
			self::shipping_details( self::parse_delivery_days( $delay ), (string) get_woocommerce_currency() )
		);
	}

	/**
	 * Ajoute la marque par défaut au schéma produit.
	 *
	 * @param mixed $markup Schéma produit préparé par WooCommerce.
	 * @return mixed
	 */
	public function filter_product( $markup ) {
		if ( ! is_array( $markup ) ) {
			return $markup;
		}

		return self::with_brand( $markup, Seo::setting( 'product_brand' ) );
	}

	/**
	 * Lignes « produits » de `llms.txt` : nom, adresse et prix réels du catalogue.
	 *
	 * @return array<int, string>
	 */
	public static function llms_products(): array {
		if ( ! function_exists( 'wc_get_products' ) || ! function_exists( 'get_woocommerce_currency' ) ) {
			return array();
		}

		$products = wc_get_products(
			array(
				'status'     => 'publish',
				'visibility' => 'catalog',
				'limit'      => 200,
				'orderby'    => 'menu_order',
				'order'      => 'ASC',
			)
		);

		$currency = (string) get_woocommerce_currency();
		$lines    = array();

		foreach ( (array) $products as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$min = $product->is_type( 'variable' ) ? (string) $product->get_variation_price( 'min', true ) : (string) $product->get_price();
			$max = $product->is_type( 'variable' ) ? (string) $product->get_variation_price( 'max', true ) : $min;

			$line = self::product_line( $product->get_name(), (string) get_permalink( $product->get_id() ), $min, $max, $currency, $product->is_in_stock() );

			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		return $lines;
	}

	// --- Décisions pures, testées sans WordPress ---

	/**
	 * Ligne d'un produit dans `llms.txt`.
	 *
	 * @param string $name     Nom du produit.
	 * @param string $url      Adresse de la fiche.
	 * @param string $min      Prix minimum.
	 * @param string $max      Prix maximum (égal au minimum hors variations).
	 * @param string $currency Devise.
	 * @param bool   $in_stock Disponible à la commande.
	 * @return string Chaîne vide sans nom, adresse ou prix.
	 */
	public static function product_line( string $name, string $url, string $min, string $max, string $currency, bool $in_stock ): string {
		$name = trim( wp_strip_all_tags( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) );

		if ( '' === $name || '' === $url || ! is_numeric( $min ) ) {
			return '';
		}

		$price = self::amount( $min );

		if ( is_numeric( $max ) && (float) $max > (float) $min ) {
			$price .= ' à ' . self::amount( $max );
		}

		$line = sprintf( '- [%s](%s) : %s %s', str_replace( array( '[', ']' ), array( '(', ')' ), $name ), $url, $price, $currency );

		return $in_stock ? $line : $line . ' (indisponible)';
	}

	/**
	 * Montant sans zéros inutiles : « 39 », « 22,5 ».
	 *
	 * @param string $value Montant décimal.
	 * @return string
	 */
	private static function amount( string $value ): string {
		$text = rtrim( rtrim( number_format( (float) $value, 3, '.', '' ), '0' ), '.' );

		return str_replace( '.', ',', $text );
	}

	/**
	 * Lit un délai de livraison en jours dans le texte saisi par le propriétaire.
	 *
	 * Formes reconnues : « 24 h à 48 h », « 24h-48h », « 2 à 4 jours »,
	 * « 48 h », « 3 jours ». Les heures sont arrondies au jour supérieur.
	 *
	 * @param string $text Texte du réglage, ex. « Livraison en 24 h à 48 h ».
	 * @return array{0: int, 1: int}|null Jours minimum et maximum, ou null si illisible.
	 */
	public static function parse_delivery_days( string $text ): ?array {
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$sep  = '\s*(?:à|a|-|–|—|au|et)\s*';

		$patterns = array(
			'h' => array( '/(\d{1,3})\s*h' . $sep . '(\d{1,3})\s*h\b/iu', '/(\d{1,3})\s*h\b/iu' ),
			'j' => array( '/(\d{1,2})' . $sep . '(\d{1,2})\s*jours?\b/iu', '/(\d{1,2})\s*jours?\b/iu' ),
		);

		foreach ( $patterns as $unit => $pair ) {
			$matches = array();

			if ( 1 === preg_match( $pair[0], $text, $matches ) ) {
				$min = (int) $matches[1];
				$max = (int) $matches[2];
			} elseif ( 1 === preg_match( $pair[1], $text, $matches ) ) {
				$min = (int) $matches[1];
				$max = $min;
			} else {
				continue;
			}

			if ( 'h' === $unit ) {
				$min = (int) ceil( $min / 24 );
				$max = (int) ceil( $max / 24 );
			}

			if ( $min < 1 || $max < $min || $max > 60 ) {
				return null;
			}

			return array( $min, $max );
		}

		return null;
	}

	/**
	 * Compose le bloc `OfferShippingDetails`.
	 *
	 * Le délai publié couvre la commande jusqu'à la porte : il est porté en
	 * entier par le transport, la préparation étant comptée à 0 jour.
	 *
	 * @param array{0: int, 1: int}|null $days     Jours minimum et maximum, ou null.
	 * @param string                     $currency Devise de la boutique.
	 * @return array<string, mixed>
	 */
	public static function shipping_details( ?array $days, string $currency ): array {
		$details = array(
			'@type'               => 'OfferShippingDetails',
			'shippingRate'        => array(
				'@type'    => 'MonetaryAmount',
				'value'    => self::CLIENT_SHIPPING_RATE,
				'currency' => '' !== $currency ? $currency : 'TND',
			),
			'shippingDestination' => array(
				'@type'          => 'DefinedRegion',
				'addressCountry' => self::COUNTRY,
			),
		);

		if ( null !== $days ) {
			$details['deliveryTime'] = array(
				'@type'        => 'ShippingDeliveryTime',
				'handlingTime' => self::days_value( 0, 0 ),
				'transitTime'  => self::days_value( $days[0], $days[1] ),
			);
		}

		return $details;
	}

	/**
	 * Ajoute la livraison à une offre qui n'en déclare pas encore.
	 *
	 * @param array<string, mixed> $offer   Offre.
	 * @param array<string, mixed> $details Bloc de livraison.
	 * @return array<string, mixed>
	 */
	public static function with_shipping( array $offer, array $details ): array {
		if ( ! isset( $offer['shippingDetails'] ) ) {
			$offer['shippingDetails'] = $details;
		}

		return $offer;
	}

	/**
	 * Ajoute la marque par défaut quand le produit n'en a pas.
	 *
	 * @param array<string, mixed> $markup Schéma produit.
	 * @param string               $brand  Marque saisie, vide pour ne rien émettre.
	 * @return array<string, mixed>
	 */
	public static function with_brand( array $markup, string $brand ): array {
		$brand = trim( $brand );

		if ( '' === $brand || ! empty( $markup['brand'] ) ) {
			return $markup;
		}

		$markup['brand'] = array(
			'@type' => 'Brand',
			'name'  => $brand,
		);

		return $markup;
	}

	/**
	 * Phrase de délai pour `llms.txt`.
	 *
	 * @param array{0: int, 1: int}|null $days Jours minimum et maximum, ou null.
	 * @return string Chaîne vide sans délai lisible.
	 */
	public static function delay_sentence( ?array $days ): string {
		if ( null === $days ) {
			return '';
		}

		if ( $days[0] === $days[1] ) {
			/* translators: %d: nombre de jours. */
			return sprintf( _n( '%d jour', '%d jours', $days[0], 'famma-core' ), $days[0] );
		}

		/* translators: 1: jours minimum, 2: jours maximum. */
		return sprintf( __( '%1$d à %2$d jours', 'famma-core' ), $days[0], $days[1] );
	}

	/**
	 * Durée en jours au format `QuantitativeValue`.
	 *
	 * @param int $min Minimum.
	 * @param int $max Maximum.
	 * @return array<string, mixed>
	 */
	private static function days_value( int $min, int $max ): array {
		return array(
			'@type'    => 'QuantitativeValue',
			'minValue' => $min,
			'maxValue' => $max,
			'unitCode' => 'DAY',
		);
	}
}
