/**
 * famma-core 0.3.59 — événements e-commerce GA4 (view_item, add_to_cart,
 * begin_checkout, purchase).
 *
 * Chargé en `defer` seulement quand une balise GA4 est déjà en file
 * (`Ga4_Ecommerce::active()`). Trois sources d'événements :
 * - la file `window.fammaGa4Queue`, imprimée avec la page ;
 * - l'événement jQuery `added_to_cart` de WooCommerce (ajout AJAX réussi,
 *   pas un simple clic), lu sur le bouton (`data-famma-ga4-item`) ;
 * - le pont `window.fammaGa4( nomMeta, paramsMeta, id )`, appelé par le
 *   formulaire express avec ses événements Meta (AddToCart, InitiateCheckout).
 *
 * Un événement « une seule fois » garde sa clé en sessionStorage : un
 * rechargement ou un retour arrière ne le renvoie pas. Sans `gtag` (balise
 * bloquée), rien ne part et rien n'est retenu. Une erreur de mesure ne doit
 * jamais gêner une commande : tout est sous try/catch.
 */
( function ( w, d ) {
	'use strict';

	var MAP = { AddToCart: 'add_to_cart', InitiateCheckout: 'begin_checkout' };

	function storage() {
		try {
			return w.sessionStorage;
		} catch ( error ) {
			return null;
		}
	}

	/**
	 * Envoie un événement GA4.
	 *
	 * @param {string} name   Nom GA4.
	 * @param {Object} params Paramètres.
	 * @param {string} once   Clé « une seule fois », ou vide.
	 * @return {boolean} Vrai si l'événement est parti.
	 */
	function send( name, params, once ) {
		if ( 'function' !== typeof w.gtag || ! name || ! params ) {
			return false;
		}
		var store = once ? storage() : null;
		try {
			if ( store && store.getItem( once ) ) {
				return false;
			}
		} catch ( error ) {
			store = null;
		}
		try {
			w.gtag( 'event', name, params );
		} catch ( error ) {
			return false;
		}
		try {
			if ( store ) {
				store.setItem( once, '1' );
			}
		} catch ( error ) {
			// GA4 déduplique déjà purchase par transaction_id.
		}
		return true;
	}

	function round( value ) {
		return Math.round( value * 1000 ) / 1000;
	}

	/**
	 * Paramètres GA4 tirés de paramètres Meta (contents ou content_ids, value,
	 * currency), complétés par les articles de la fiche (`fammaGa4Items`).
	 *
	 * @param {Object} meta Paramètres Meta.
	 * @return {Object|null}
	 */
	function fromMeta( meta ) {
		var known = w.fammaGa4Items || {};
		var lines = meta.contents && meta.contents.length ? meta.contents : ( meta.content_ids || [] ).map( function ( id ) {
			return { id: id, quantity: 1 };
		} );
		var value = parseFloat( meta.value );
		var items = lines.map( function ( line ) {
			var id = String( line.id );
			var base = known[ id ] || {};
			var item = { item_id: id, quantity: Math.max( 1, Math.round( parseFloat( line.quantity ) || 1 ) ) };
			if ( base.item_name ) {
				item.item_name = base.item_name;
			}
			if ( base.item_category ) {
				item.item_category = base.item_category;
			}
			if ( 'number' === typeof base.price ) {
				item.price = base.price;
			}
			return item;
		} );
		if ( ! items.length ) {
			return null;
		}
		if ( 1 === items.length && ! isNaN( value ) && value > 0 ) {
			// Prix payé à cet instant (quantité choisie, palier éventuel) plutôt que le prix imprimé.
			items[ 0 ].price = round( value / items[ 0 ].quantity );
		}
		var params = { items: items };
		if ( ! isNaN( value ) ) {
			params.value = value;
		}
		if ( meta.currency ) {
			params.currency = String( meta.currency );
		}
		return params;
	}

	/**
	 * Pont du formulaire express : un événement Meta → son équivalent GA4.
	 *
	 * @param {string} metaName   AddToCart ou InitiateCheckout.
	 * @param {Object} metaParams Paramètres Meta.
	 * @param {string} id         Identifiant stable (une seule fois), ou vide.
	 * @return {boolean}
	 */
	w.fammaGa4 = function ( metaName, metaParams, id ) {
		var name = MAP[ metaName ];
		if ( ! name || ! metaParams ) {
			return false;
		}
		var params;
		try {
			params = fromMeta( metaParams );
		} catch ( error ) {
			return false;
		}
		return params ? send( name, params, id ? 'famma_ga4_' + id : '' ) : false;
	};

	/** Ajout AJAX réussi depuis une liste de produits. */
	function added( event, fragments, hash, button ) {
		try {
			var b = button && button.length ? button[ 0 ] : button;
			if ( ! b || ! b.getAttribute ) {
				return;
			}
			var item = JSON.parse( b.getAttribute( 'data-famma-ga4-item' ) || 'null' );
			if ( ! item || ! item.item_id ) {
				return;
			}
			item.quantity = Math.max( 1, Math.round( parseFloat( b.getAttribute( 'data-quantity' ) || '1' ) || 1 ) );
			var params = { items: [ item ], value: round( ( parseFloat( item.price ) || 0 ) * item.quantity ) };
			var currency = b.getAttribute( 'data-famma-ga4-currency' );
			if ( currency ) {
				params.currency = currency;
			}
			send( 'add_to_cart', params, '' );
		} catch ( error ) {
			// Jamais bloquant.
		}
	}

	var listening = false;
	function listen() {
		if ( listening || ! w.jQuery || ! d.body ) {
			return;
		}
		listening = true;
		w.jQuery( d.body ).on( 'added_to_cart', added );
	}

	function run( event ) {
		if ( event && event.name ) {
			send( event.name, event.params, event.once || '' );
		}
	}

	var queue = w.fammaGa4Queue && w.fammaGa4Queue.forEach ? w.fammaGa4Queue : [];
	// Ce qui arrive après le chargement part tout de suite.
	w.fammaGa4Queue = { push: function ( event ) {
		run( event );
		return 0;
	} };
	queue.forEach( run );

	listen();
	if ( ! listening ) {
		d.addEventListener( 'DOMContentLoaded', listen );
		w.addEventListener( 'load', listen );
	}
}( window, document ) );
