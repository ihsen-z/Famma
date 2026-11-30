/**
 * Commande express : un clic, une commande.
 *
 * Ce script n'invente aucun parcours. Il prépare puis envoie :
 *
 *   0. `?wc-ajax=famma_express_nonce`    — dès la première interaction avec le
 *      formulaire, en parallèle de la saisie : jeton de checkout et session ;
 *   1. `?wc-ajax=famma_express_prepare` — devis isolé (ce produit, cette quantité) ;
 *   2. `?wc-ajax=famma_express_checkout` — commande, une seule fois par intention ;
 *   3. `?wc-ajax=famma_express_status` — retrouve un résultat après interruption.
 *
 * ── Machine d'états du bouton « Confirmer ma commande » ─────────────────────
 *
 *   idle ──clic──▶ validation locale ──KO──▶ idle (message au-dessus du bouton,
 *                                             champ fautif en rouge)
 *                         │OK
 *                         ▼
 *   busy (bouton désactivé, « Envoi en cours… », indicateur) ──▶ prepare
 *        prepare KO / réseau ──▶ idle + message (aucun renvoi automatique)
 *        prepare OK : AddToCart (InitiateCheckout part déjà dès le téléphone saisi, lot 6) puis
 *          total serveur = total affiché ──▶ checkout
 *          total différent ──▶ review (modale ; « Valider ma commande – XX DT »
 *                              ──▶ checkout ; fermer ──▶ idle, nouveau devis)
 *        checkout OK ──▶ (OrderPlaced navigateur si le serveur l'a joint) ──▶
 *                         redirecting (bouton laissé désactivé) ──▶ page WooCommerce
 *        checkout refusé (validation) ──▶ idle + messages WooCommerce
 *        checkout perdu / ambigu ──▶ recovery (champs verrouillés ; le bouton
 *                              interroge famma_express_status, jamais une 2e commande)
 *
 * La commande, ses validations et son statut restent entièrement l'affaire de
 * WooCommerce. En cas d'échec, ce sont ses propres messages qui s'affichent.
 * Aucune commande n'est renvoyée automatiquement après une erreur réseau ou
 * HTTP. Seul cas de renvoi : `famma_token: expired`, que le serveur répond
 * AVANT toute écriture — un nouveau jeton est demandé, une seule fois.
 *
 * Sans JavaScript, la validation est inerte — mais « Ajouter au panier », à
 * côté d'elle, poste encore le produit vers le panier de WooCommerce.
 */
( function () {
	'use strict';

	var form = document.querySelector( '.famma-express__form' );

	if ( ! form || 'undefined' === typeof fammaExpress ) {
		return;
	}

	var button = form.querySelector( '.famma-express__submit' );
	var submitText = button && button.querySelector ? button.querySelector( '.famma-express__submit-text' ) : null;
	var notices = form.querySelector( '.famma-express__notices' );
	var info = form.querySelector( '.famma-express__info' );
	var busy = false;

	var qtyInput = form.querySelector( '[name="famma_quantity"]' );
	var totalNode = form.querySelector( '.famma-express__total' );
	var phoneInput = form.querySelector( '[name="billing_phone"]' );
	// Premier identifiant de `aria-describedby` : l'erreur (la phrase sous le téléphone suit, 0.3.9).
	var phoneError = phoneInput ? document.getElementById( String( phoneInput.getAttribute( 'aria-describedby' ) || '' ).split( ' ' )[ 0 ] ) : null;

	/*
	 * Choix de taille (0.3.0), seulement sur les produits qui en proposent.
	 * Absent de l'ancien balisage servi par le cache : tout ce qui suit le
	 * vérifie avant de s'en servir.
	 */
	var sizeGroup = form.querySelector( '[data-famma-sizes]' );
	var sizeError = sizeGroup ? sizeGroup.querySelector( '.famma-express__error' ) : null;

	/**
	 * Taille cochée, ou chaîne vide (aucune taille choisie, ou pas de choix).
	 *
	 * @return {string}
	 */
	function currentSize() {
		var checked = sizeGroup ? sizeGroup.querySelector( 'input[name="famma_size"]:checked' ) : null;
		return checked ? String( checked.value ) : '';
	}

	/**
	 * Message de taille sous les boutons (vide : message retiré).
	 *
	 * @param {string} text Message.
	 */
	function sizeMessage( text ) {
		if ( sizeError ) {
			sizeError.textContent = text || '';
			sizeError.hidden = ! text;
		}
	}

	/**
	 * Une taille est-elle choisie, quand le produit en propose ?
	 *
	 * @return {boolean}
	 */
	function sizeChosen() {
		return ! sizeGroup || '' !== currentSize();
	}

	/*
	 * Ancien balisage (avant 0.2.7) encore servi par le cache de page : case
	 * CGV obligatoire et récapitulatif inséré. Le serveur n'exige plus la
	 * case : elle devient facultative et disparaît, le récapitulatif aussi, et
	 * la commande passe toujours par la modale de vérification (l'ancienne
	 * page n'annonce pas que seul cet article est commandé).
	 */
	var legacyTerms = form.querySelector( '[name="terms"]' );
	var legacyRecap = form.querySelector( '.famma-express__recap' );
	var legacy = !! ( legacyTerms || legacyRecap );

	if ( legacyTerms ) {
		legacyTerms.required = false;
		legacyTerms.removeAttribute( 'required' );
		( ( legacyTerms.closest && legacyTerms.closest( 'p, label, .form-row' ) ) || legacyTerms ).hidden = true;
	}
	if ( legacyRecap ) {
		legacyRecap.hidden = true;
	}

	/**
	 * Indique si l'animation doit être supprimée.
	 *
	 * @return {boolean}
	 */
	function reducedMotion() {
		return !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );
	}

	/**
	 * Amène un élément au centre de l'écran (message d'erreur, en général).
	 *
	 * @param {Element} node Élément.
	 */
	function reveal( node ) {
		if ( node && node.scrollIntoView ) {
			node.scrollIntoView( { behavior: reducedMotion() ? 'auto' : 'smooth', block: 'center' } );
		}
	}

	/**
	 * Met un montant au format de la boutique (décimales, séparateurs, symbole).
	 *
	 * @param {number} amount Montant.
	 * @return {string} Montant formaté, en texte brut.
	 */
	function formatPrice( amount ) {
		var p = fammaExpress.price || {};
		var decimals = parseInt( p.decimals, 10 ) || 0;
		var parts = amount.toFixed( decimals ).split( '.' );

		// Brique « Prix sans décimales inutiles » : « 39 DT », comme wc_price().
		if ( p.trim && parts[ 1 ] && /^0+$/.test( parts[ 1 ] ) ) {
			parts.length = 1;
		}

		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, p.thousand || '' );

		var number = parts.join( p.decimal || ',' );
		var format = p.format || '%2$s %1$s';

		return format
			.replace( '%1$s', p.symbol || '' )
			.replace( '%2$s', number )
			.replace( /&nbsp;/g, ' ' );
	}

	/**
	 * Bornes du champ quantité.
	 *
	 * @return {{min:number,max:number}}
	 */
	function bounds() {
		return {
			min: parseInt( qtyInput.getAttribute( 'min' ), 10 ) || 1,
			max: parseInt( qtyInput.getAttribute( 'max' ), 10 ) || Infinity,
		};
	}

	/**
	 * Quantité courante, bornée par les attributs du champ.
	 *
	 * @return {number}
	 */
	function currentQuantity() {
		if ( ! qtyInput ) {
			return 1;
		}

		var b = bounds();
		var value = parseInt( qtyInput.value, 10 );

		if ( isNaN( value ) || value < b.min ) {
			value = b.min;
		}

		return Math.min( value, b.max );
	}

	var quotedQuantity;

	/**
	 * Quantité changée : total recalculé, devis invalidé.
	 *
	 * @return {void}
	 */
	function syncQuantity() {
		var quantity = currentQuantity();

		if ( quantity !== quotedQuantity ) {
			quotedQuantity = quantity;
			invalidateQuote();
		}
		renderQuantity();
	}

	/**
	 * Reporte la quantité sur le total affiché, sur les boutons − / + et sur le
	 * formulaire WooCommerce rangé par le thème (« Ajouter au panier » doit
	 * ajouter la quantité choisie ici).
	 *
	 * @return {void}
	 */
	function renderQuantity() {
		var quantity = currentQuantity();

		if ( totalNode ) {
			var unit = parseFloat( totalNode.getAttribute( 'data-unit-price' ) || '0' );
			totalNode.textContent = formatPrice( unit * quantity );
		}

		if ( qtyInput ) {
			var b = bounds();
			Array.prototype.forEach.call( form.querySelectorAll( '[data-famma-express-step]' ), function ( step ) {
				var dir = parseInt( step.getAttribute( 'data-famma-express-step' ), 10 );
				step.disabled = ( dir < 0 && quantity <= b.min ) || ( dir > 0 && quantity >= b.max );
			} );
		}

		var cartQty = document.querySelector( 'form.cart input.qty' );

		if ( cartQty && String( quantity ) !== cartQty.value ) {
			cartQty.value = String( quantity );
			cartQty.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	form.addEventListener( 'click', function ( event ) {
		var step = event.target && event.target.closest ? event.target.closest( '[data-famma-express-step]' ) : null;

		if ( ! step || ! qtyInput || busy ) {
			return;
		}

		event.preventDefault();

		var b = bounds();
		var next = currentQuantity() + parseInt( step.getAttribute( 'data-famma-express-step' ), 10 );

		qtyInput.value = String( Math.max( b.min, Math.min( next, b.max ) ) );
		syncQuantity();
	} );

	if ( qtyInput ) {
		qtyInput.addEventListener( 'input', syncQuantity );
		qtyInput.addEventListener( 'change', syncQuantity );
	}

	/*
	 * « Ajouter au panier », à côté de la validation. Le clic est transmis au
	 * bouton du formulaire de WooCommerce, rangé par le thème : c'est lui qui
	 * porte la quantité synchronisée et le parcours standard du panier.
	 *
	 * S'il manque, ce formulaire-ci part tel quel vers la page, avec
	 * `add-to-cart` et une quantité ajoutée à la volée ; `cartSubmit` écarte
	 * alors le traitement de commande express ci-dessous.
	 */
	var cartSubmit = false;
	var cartButton = form.querySelector( '.famma-express__cart' );

	if ( cartButton ) {
		cartButton.addEventListener( 'click', function ( event ) {
			var wooForm = document.querySelector( 'form.cart' );
			var wooButton = wooForm ? wooForm.querySelector( 'button[name="add-to-cart"]' ) : null;

			syncQuantity();

			// Pas d'ajout au panier sans taille : le serveur le refuserait de toute façon.
			if ( ! sizeChosen() ) {
				event.preventDefault();
				clearAllInvalid();
				showProblems( [ [ sizeGroup, sizeText() ] ] );
				return;
			}
			// Le formulaire WooCommerce rangé par le thème n'a pas de taille : elle lui est transmise.
			if ( wooForm && sizeGroup ) {
				var carried = wooForm.querySelector( 'input[type="hidden"][name="famma_size"]' );
				if ( ! carried ) {
					carried = document.createElement( 'input' );
					carried.type = 'hidden';
					carried.name = 'famma_size';
					wooForm.appendChild( carried );
				}
				carried.value = currentSize();
			}

			if ( wooButton ) {
				event.preventDefault();

				if ( 'function' === typeof wooForm.requestSubmit ) {
					wooForm.requestSubmit( wooButton );
				} else {
					wooButton.click();
				}

				return;
			}

			var quantity = form.querySelector( 'input[name="quantity"]' );

			if ( ! quantity ) {
				quantity = document.createElement( 'input' );
				quantity.type = 'hidden';
				quantity.name = 'quantity';
				form.appendChild( quantity );
			}

			quantity.value = String( currentQuantity() );
			cartSubmit = true;
		} );
	}

	/**
	 * Numéro tunisien normalisé sur 8 chiffres, ou chaîne vide.
	 *
	 * Même règle que `Tunisia::normalize_phone()` côté serveur : chiffres
	 * arabes-indiens et persans convertis, tout non-chiffre retiré, indicatif
	 * retiré selon la longueur (13 chiffres « 00216… », 11 chiffres « 216… »),
	 * puis 8 chiffres commençant par 2 à 9. « 21612345 » reste un numéro local
	 * valide. Le serveur reste juge ; ce contrôle évite d'attendre l'envoi.
	 *
	 * @param {string} value Saisie brute.
	 * @return {string}
	 */
	function normalizePhone( value ) {
		var digitsOnly = latinDigits( value ).replace( /\D/g, '' );

		if ( 13 === digitsOnly.length && 0 === digitsOnly.indexOf( '00216' ) ) {
			digitsOnly = digitsOnly.slice( 5 );
		} else if ( 11 === digitsOnly.length && 0 === digitsOnly.indexOf( '216' ) ) {
			digitsOnly = digitsOnly.slice( 3 );
		}

		return /^[2-9]\d{7}$/.test( digitsOnly ) ? digitsOnly : '';
	}

	/**
	 * Affiche ou retire l'erreur du téléphone.
	 *
	 * @param {boolean} strict   Vrai à la sortie du champ et à l'envoi.
	 * @param {boolean} required Vrai à l'envoi : un champ vide est une erreur.
	 * @return {boolean} Vrai si le numéro est acceptable.
	 */
	function checkPhone( strict, required ) {
		if ( ! phoneInput ) {
			return true;
		}

		var value = String( phoneInput.value || '' ).trim();
		var ok = '' === value ? ! required : '' !== normalizePhone( value );

		// Pendant la frappe, on ne signale rien : on se contente d'effacer l'erreur dès qu'elle est corrigée.
		if ( ! strict && ! ok ) {
			return ok;
		}

		phoneInput.setCustomValidity( ok ? '' : fammaExpress.phoneError );
		phoneInput.setAttribute( 'aria-invalid', ok ? 'false' : 'true' );
		if ( phoneInput.classList ) {
			phoneInput.classList.toggle( 'famma-express__invalid', ! ok );
		}

		if ( phoneError ) {
			phoneError.textContent = ok ? '' : fammaExpress.phoneError;
			phoneError.hidden = ok;
		}

		return ok;
	}

	/** Chiffres arabes-indiens et persans en chiffres latins. */
	function latinDigits( value ) {
		return String( value || '' )
			.replace( /[٠-٩]/g, function ( c ) {
				return String( c.charCodeAt( 0 ) - 0x0660 );
			} )
			.replace( /[۰-۹]/g, function ( c ) {
				return String( c.charCodeAt( 0 ) - 0x06F0 );
			} );
	}

	/** « 20123456 » → « 20 123 456 » (aussi en cours de frappe : « 20 1 »). */
	function groupPhone( digits ) {
		return digits.slice( 0, 2 ) + ( digits.length > 2 ? ' ' + digits.slice( 2, 5 ) : '' ) + ( digits.length > 5 ? ' ' + digits.slice( 5, 8 ) : '' );
	}

	var lastPhoneDigits = '';

	/**
	 * Groupe le numéro « XX XXX XXX » pendant la frappe (0.3.9).
	 *
	 * Le curseur reste après le même nombre de chiffres. Un +216 ou 00216
	 * collé est retiré : l'indicatif est affiché à côté du champ. Effacer une
	 * espace efface le chiffre d'avant, sinon le groupage la remettrait. Plus
	 * de 8 chiffres sans indicatif : la saisie reste telle quelle, le contrôle
	 * du numéro la signale.
	 *
	 * @param {Event} event Événement `input`.
	 */
	function formatPhone( event ) {
		var raw = String( phoneInput.value || '' );
		var digits = latinDigits( raw ).replace( /\D/g, '' );
		var caret = 'number' === typeof phoneInput.selectionStart ? phoneInput.selectionStart : raw.length;
		var before = latinDigits( raw.slice( 0, caret ) ).replace( /\D/g, '' ).length;
		var formatted;
		var position;

		if ( 13 === digits.length && 0 === digits.indexOf( '00216' ) ) {
			digits = digits.slice( 5 );
			before = digits.length;
		} else if ( 11 === digits.length && 0 === digits.indexOf( '216' ) ) {
			digits = digits.slice( 3 );
			before = digits.length;
		} else if ( event && 'deleteContentBackward' === event.inputType && digits === lastPhoneDigits && before > 0 ) {
			digits = digits.slice( 0, before - 1 ) + digits.slice( before );
			before -= 1;
		}

		lastPhoneDigits = digits;
		if ( digits.length > 8 ) {
			return;
		}

		formatted = groupPhone( digits );
		if ( formatted === raw ) {
			return;
		}
		phoneInput.value = formatted;

		position = 0;
		while ( position < formatted.length && before > 0 ) {
			if ( /\d/.test( formatted.charAt( position ) ) ) {
				before--;
			}
			position++;
		}
		if ( document.activeElement === phoneInput && phoneInput.setSelectionRange ) {
			try {
				phoneInput.setSelectionRange( position, position );
			} catch ( error ) {
				// Type de champ sans sélection (ancien navigateur) : le curseur part en fin de champ.
			}
		}
	}

	if ( phoneInput ) {
		phoneInput.addEventListener( 'blur', function () {
			checkPhone( true, false );
		} );
		phoneInput.addEventListener( 'input', function ( event ) {
			formatPhone( event );
			checkPhone( false, false );
		} );
	}

	/*
	 * InitiateCheckout dès qu'un numéro tunisien valide est saisi (lot 6, Q16).
	 *
	 * Donnée imprimée par le serveur (`earlyCheckout`, vide si l'interrupteur
	 * « Mesure » est coupé : l'événement part alors au clic « Confirmer », voir
	 * `acknowledgedEvents()`). Une seule fois par affichage de page : le drapeau
	 * vit en mémoire, pas en sessionStorage. Sans Pixel chargé (visiteur
	 * interne, bloqueur), rien n'est émis et le drapeau reste levé pour un
	 * éventuel chargement tardif. Pas de déduplication serveur : la CAPI
	 * n'envoie pas d'InitiateCheckout, l'identifiant est donc propre au navigateur.
	 */
	var earlyCheckout = fammaExpress.earlyCheckout && fammaExpress.earlyCheckout.params ? fammaExpress.earlyCheckout : null;
	var earlyCheckoutSent = false;
	var ga4EarlySent = false;

	function earlyCheckoutId() {
		if ( 'function' === typeof window.fammaEventId ) {
			return String( window.fammaEventId() );
		}
		if ( window.crypto && 'function' === typeof window.crypto.randomUUID ) {
			return 'famma_ic_' + window.crypto.randomUUID();
		}
		return 'famma_ic_' + String( Date.now() ) + '_' + String( Math.floor( Math.random() * 1e9 ) );
	}

	/** Valeur et quantité de l'événement à la quantité choisie à cet instant. */
	function earlyCheckoutParams() {
		var quantity = currentQuantity();
		var params = JSON.parse( JSON.stringify( earlyCheckout.params ) );
		var scale = Math.pow( 10, ( fammaExpress.price && fammaExpress.price.decimals ) || 3 );
		// Même source que le total affiché (`renderQuantity()`) et que `sameTotal()` : le prix unitaire en cours du formulaire ; l'imprimé ne sert que de repli.
		var shown = totalNode ? parseFloat( totalNode.getAttribute( 'data-unit-price' ) || '' ) : NaN;
		var unit = isNaN( shown ) ? earlyCheckout.unit : shown;
		if ( 'number' === typeof unit && 'value' in params ) {
			params.value = Math.round( quantity * unit * scale ) / scale;
		}
		if ( params.contents && params.contents[ 0 ] ) {
			params.contents[ 0 ].quantity = quantity;
		}
		return params;
	}

	/**
	 * Empreinte du téléphone pour la correspondance avancée (lot 59, Q22).
	 *
	 * SHA-256 de « 216 » + les 8 chiffres normalisés : le format que la CAPI
	 * hache déjà (`Capi_User_Data::phone()`). Calculée dans le navigateur
	 * (`fammaSha256`, posé avec le Pixel) ; seule l'empreinte est gardée, en
	 * mémoire et dans l'onglet (sessionStorage) : le relais du doublon serveur
	 * la joint aux événements qui suivent, et `fammaXid()` la passe à
	 * `fbq('init')` aux chargements suivants. Jamais le numéro en clair.
	 */
	function rememberPhoneHash() {
		if ( ! window.fbq || 'function' !== typeof window.fammaSha256 || ! phoneInput ) {
			return;
		}
		var national = normalizePhone( String( phoneInput.value || '' ) );
		var hash = national ? window.fammaSha256( '216' + national ) : '';
		if ( ! hash || hash === window.fammaPh ) {
			return;
		}
		window.fammaPh = hash;
		try {
			window.sessionStorage.setItem( 'famma_ph', hash );
		} catch ( error ) {
			// Sans stockage, l'empreinte vaut pour cette page seulement.
		}
	}

	if ( phoneInput ) {
		[ 'input', 'change', 'blur' ].forEach( function ( type ) {
			phoneInput.addEventListener( type, rememberPhoneHash );
		} );
		form.addEventListener( 'submit', rememberPhoneHash );
	}

	/** Envoie InitiateCheckout si le téléphone est valide et que rien n'est encore parti. */
	function maybeEarlyCheckout() {
		if ( ! earlyCheckout || ! phoneInput ) {
			return;
		}
		if ( ! ga4EarlySent && '' !== normalizePhone( String( phoneInput.value || '' ) ) ) {
			// GA4 (0.3.59) : une fois par affichage, même si le Pixel Meta est absent ou bloqué.
			ga4EarlySent = ga4( 'InitiateCheckout', earlyCheckoutParams(), '' );
		}
		if ( earlyCheckoutSent || ! window.fbq ) {
			return;
		}
		if ( '' === normalizePhone( String( phoneInput.value || '' ) ) ) {
			return;
		}
		rememberPhoneHash();
		if ( pixel( 'InitiateCheckout', earlyCheckoutParams(), earlyCheckoutId(), earlyCheckout.pid ? [ [ earlyCheckout.pid, currentQuantity() ] ] : null ) ) {
			earlyCheckoutSent = true;
		}
	}

	if ( earlyCheckout && phoneInput ) {
		// `input` couvre frappe et collage ; `change`/`blur`, le remplissage automatique ; `paste` en différé, la valeur n'étant pas encore posée.
		[ 'input', 'change', 'blur' ].forEach( function ( type ) {
			phoneInput.addEventListener( type, maybeEarlyCheckout );
		} );
		phoneInput.addEventListener( 'paste', function () {
			window.setTimeout( maybeEarlyCheckout, 0 );
		} );
		// Filet : remplissage automatique sans événement, détecté à l'envoi (même moment qu'avant, toujours une seule fois).
		form.addEventListener( 'submit', maybeEarlyCheckout );
	}

	/*
	 * Touche « Suivant » du clavier (`enterkeyhint="next"`) : passe au champ
	 * à taper suivant au lieu d'envoyer le formulaire. La liste des
	 * gouvernorats est sautée : la mettre au point ne l'ouvre pas sur mobile et
	 * fermerait le clavier ; la ville tapée juste après la remplit, et la
	 * tabulation la dessert toujours dans l'ordre.
	 */
	function nextTypingField( field ) {
		var fields = Array.prototype.filter.call( form.querySelectorAll( 'input[type="text"], input[type="tel"]' ), function ( item ) {
			return ! item.disabled && ! item.readOnly && 0 !== String( item.name || '' ).indexOf( 'famma_hp' );
		} );
		var position = fields.indexOf( field );

		return position >= 0 && position + 1 < fields.length ? fields[ position + 1 ] : null;
	}

	form.addEventListener( 'keydown', function ( event ) {
		var field = event.target;
		var next;

		if ( ( 'Enter' !== event.key && 13 !== event.keyCode ) || event.isComposing ) {
			return;
		}
		if ( ! field || ! field.getAttribute || 'next' !== field.getAttribute( 'enterkeyhint' ) ) {
			return;
		}
		next = nextTypingField( field );
		if ( next ) {
			event.preventDefault();
			next.focus();
		}
	} );

	/*
	 * Navigateur intégré de Facebook, surtout sur iPhone : le clavier recouvre
	 * la page sans la redimensionner et le champ actif peut rester dessous. Une
	 * fois le clavier ouvert, un champ caché remonte au tiers de la zone
	 * visible (`visualViewport`, à défaut la fenêtre). Un champ déjà visible
	 * ne bouge pas.
	 */
	function keepFieldVisible() {
		var field = document.activeElement;
		var view = window.visualViewport;
		var top = view ? view.offsetTop : 0;
		var height = view ? view.height : window.innerHeight;
		var rect;

		if ( ! field || ! field.getBoundingClientRect || ! form.contains || ! form.contains( field ) || ! height ) {
			return;
		}
		rect = field.getBoundingClientRect();
		if ( rect.top >= top + 8 && rect.bottom <= top + height - 8 ) {
			return;
		}
		window.scrollBy( 0, rect.top - top - height / 3 );
	}

	form.addEventListener( 'focusin', function () {
		// Le temps que le clavier finisse de s'ouvrir.
		window.setTimeout( keepFieldVisible, 350 );
	} );
	if ( window.visualViewport && window.visualViewport.addEventListener ) {
		window.visualViewport.addEventListener( 'resize', keepFieldVisible );
	}

	/*
	 * Champs signalés en rouge : `aria-invalid` (lu par les lecteurs d'écran)
	 * et une classe (le style). L'erreur s'efface dès que le champ est modifié.
	 */
	var invalidFields = [];

	function markInvalid( field ) {
		if ( ! field || ! field.setAttribute ) {
			return;
		}
		field.setAttribute( 'aria-invalid', 'true' );
		if ( field.classList ) {
			field.classList.add( 'famma-express__invalid' );
		}
		invalidFields.push( field );
	}

	function clearInvalid( field ) {
		if ( ! field || ! field.setAttribute || -1 === invalidFields.indexOf( field ) ) {
			return;
		}
		field.setAttribute( 'aria-invalid', 'false' );
		if ( field.classList ) {
			field.classList.remove( 'famma-express__invalid' );
		}
		invalidFields.splice( invalidFields.indexOf( field ), 1 );
	}

	function clearAllInvalid() {
		invalidFields.slice().forEach( clearInvalid );
	}

	form.addEventListener( 'input', function ( event ) {
		clearInvalid( event.target );
	} );

	/**
	 * Champ visible correspondant à un nom de champ WooCommerce (`data-id`).
	 *
	 * Le nom complet est redécoupé en prénom + nom côté serveur : une erreur
	 * sur le nom pointe le champ unique. Depuis 0.3.9, le gouvernorat est la
	 * liste native elle-même ; avec l'ancien gabarit encore en cache, il est
	 * saisi dans le menu à recherche, pas dans le `<select>` masqué.
	 *
	 * @param {string} name Nom du champ.
	 * @return {Element|null}
	 */
	function fieldFor( name ) {
		name = String( name || '' ).replace( /[^a-z0-9_\-]/gi, '' );
		if ( ! name ) {
			return null;
		}
		if ( 'billing_last_name' === name ) {
			name = 'billing_first_name';
		}
		if ( 'famma_size' === name && sizeGroup ) {
			return sizeGroup;
		}
		var field = form.querySelector( '[name="' + name + '"]' );
		if ( field && field.classList && field.classList.contains( 'famma-express__native' ) && field.parentNode ) {
			field = field.parentNode.querySelector( '[role="combobox"]' ) || field;
		}
		return field;
	}

	/**
	 * Code de journal d'un champ WooCommerce. Un champ inconnu compte comme
	 * un refus du serveur.
	 *
	 * @param {string} name Nom du champ (`data-id` d'une erreur WooCommerce).
	 * @return {string}
	 */
	function errorCode( name ) {
		var codes = {
			billing_phone: 'phone',
			billing_first_name: 'name',
			billing_last_name: 'name',
			billing_state: 'state',
			famma_size: 'size'
		};
		return Object.prototype.hasOwnProperty.call( codes, name ) ? codes[ name ] : 'server';
	}

	/**
	 * Signale un envoi refusé au journal des visites (`visitor-journal.js`).
	 *
	 * Seuls des codes partent, jamais une valeur saisie ; le serveur les filtre
	 * encore par liste blanche. Sans journal sur la page (équipe connectée,
	 * ancien script en cache), l'événement se perd sans effet.
	 *
	 * @param {Array<string>} codes phone, name, state, size, form, storage, network, server, changed.
	 */
	function blocked( codes ) {
		var unique = [];
		codes.forEach( function ( code ) {
			if ( code && unique.indexOf( code ) < 0 ) {
				unique.push( code );
			}
		} );
		try {
			document.dispatchEvent( new CustomEvent( 'famma:express-error', { detail: { fields: unique } } ) );
		} catch ( error ) {
			// La mesure ne bloque jamais une commande.
		}
	}

	/**
	 * Refus sans champ précis : message au-dessus du bouton, cause au journal.
	 *
	 * @param {string} code Cause : form, storage, network, server ou changed.
	 * @param {string} text Message affiché.
	 */
	function refuse( code, text ) {
		message( text );
		blocked( [ code ] );
	}

	/**
	 * Affiche les avis WooCommerce au-dessus du bouton et marque les champs.
	 *
	 * Les `<li>` d'erreur de WooCommerce portent `data-id="<champ>"`.
	 *
	 * @param {string} html Message, déjà mis en forme par WooCommerce.
	 * @return {void}
	 */
	function showError( html ) {
		var codes = [];

		if ( notices ) {
			notices.innerHTML = html;

			if ( ! String( notices.textContent || html ).trim() ) {
				notices.textContent = fammaExpress.genericError;
			}

			if ( notices.querySelectorAll ) {
				Array.prototype.forEach.call( notices.querySelectorAll( '[data-id]' ), function ( item ) {
					var name = item.getAttribute( 'data-id' );
					markInvalid( fieldFor( name ) );
					codes.push( errorCode( name ) );
				} );
			}

			reveal( notices );
		}

		blocked( codes.length ? codes : [ 'server' ] );
	}

	/**
	 * Validation locale, avant tout appel réseau : nom, téléphone, gouvernorat.
	 *
	 * @return {Array<Array>} Triplets [champ, message, code du journal].
	 */
	function validate() {
		var problems = [];
		var name = form.querySelector( '[name="billing_first_name"]' );
		var state = form.querySelector( '[name="billing_state"]' );

		// Même règle que `Tunisia::validate_full_name()` : au moins 3 caractères.
		if ( name && String( name.value || '' ).trim().length < 3 ) {
			problems.push( [ name, fammaExpress.nameError, 'name' ] );
		}
		if ( ! sizeChosen() ) {
			problems.push( [ sizeGroup, sizeText(), 'size' ] );
		}
		if ( phoneInput && ! checkPhone( true, true ) ) {
			problems.push( [ phoneInput, fammaExpress.phoneError, 'phone' ] );
		}
		if ( state && ! state.value ) {
			problems.push( [ fieldFor( 'billing_state' ), fammaExpress.stateError, 'state' ] );
		}

		return problems;
	}

	/** Message « choisissez votre taille » (repli : message générique, ancien `fammaExpress`). */
	function sizeText() {
		return fammaExpress.sizeError || fammaExpress.genericError;
	}

	/**
	 * Liste les erreurs locales au-dessus du bouton, champs en rouge.
	 *
	 * @param {Array<Array>} problems Couples [champ, message].
	 */
	function showProblems( problems ) {
		if ( ! notices ) {
			return;
		}
		notices.innerHTML = '';
		var list = document.createElement( 'ul' );
		problems.forEach( function ( problem ) {
			var item = document.createElement( 'li' );
			item.textContent = problem[ 1 ] || fammaExpress.genericError;
			list.appendChild( item );
			markInvalid( problem[ 0 ] );
			if ( sizeGroup && problem[ 0 ] === sizeGroup ) {
				sizeMessage( problem[ 1 ] );
			}
		} );
		notices.appendChild( list );
		reveal( notices );
	}

	/**
	 * Rend le bouton à son état d'origine.
	 *
	 * @return {void}
	 */
	function release() {
		busy = false;
		if ( button ) {
			button.disabled = false;
		}
		if ( ! unresolved() ) {
			unlockFields();
		}
		label();
	}

	/**
	 * Émet un événement Meta, si le Pixel est présent.
	 *
	 * Avec `items` (ID WooCommerce, quantité), l'événement est aussi relayé au
	 * doublon serveur, même eventID et même valeur (lot 59, `fammaRelay`,
	 * absent si coupé ; le serveur borne la valeur).
	 *
	 * @param {string} name   Nom de l'événement standard.
	 * @param {Object} params Paramètres de l'événement.
	 * @param {string} id     Identifiant de déduplication (celui du serveur).
	 * @param {Array}  items  Articles `[ID, quantité]` pour le relais (facultatif).
	 * @return {boolean}
	 */
	/**
	 * Même événement vers GA4, par le pont de `ga4-ecommerce.js` (famma-core 0.3.59).
	 * Sans ce script (pas de balise GA4, visiteur interne), rien ne part.
	 *
	 * @param {string} name   AddToCart ou InitiateCheckout.
	 * @param {Object} params Paramètres Meta.
	 * @param {string} id     Identifiant stable, ou vide.
	 * @return {boolean} Vrai si l'événement est parti.
	 */
	function ga4( name, params, id ) {
		if ( 'function' !== typeof window.fammaGa4 || ! params ) {
			return false;
		}
		try {
			return true === window.fammaGa4( name, params, id );
		} catch ( error ) {
			return false;
		}
	}

	function pixel( name, params, id, items ) {
		if ( ! window.fbq || ! id || ! params ) {
			return false;
		}
		try {
			window.fbq( 'track', name, params, { eventID: id } );
			if ( items && items.length && 'function' === typeof window.fammaRelay ) {
				window.fammaRelay( name, id, items, params.value );
			}
			return true;
		} catch ( error ) {
			// A third-party tracking failure must never block a valid checkout.
			return false;
		}
	}

	/**
	 * Poste un jeu de données à un point d'entrée `wc-ajax`.
	 *
	 * `credentials: 'same-origin'` est indispensable : sans les cookies, la
	 * session WooCommerce de la commande ne serait pas celle pour laquelle le
	 * jeton a été calculé, et le checkout le refuserait.
	 *
	 * @param {string}   url  Point d'entrée.
	 * @param {FormData} data Données à poster.
	 * @return {Promise<Object>} Réponse décodée.
	 */
	function post( url, data ) {
		return fetch( url, {
			method: 'POST',
			body: data,
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest' },
		} ).then( function ( response ) {
			return response.text();
		} ).then( function ( text ) {
			/*
			 * WooCommerce répond en JSON, mais une extension bavarde ou un
			 * avertissement PHP peut le précéder : on récupère le JSON là où il
			 * commence, comme le script de checkout de WooCommerce.
			 */
			try {
				return JSON.parse( text );
			} catch ( e ) {
				var start = text.indexOf( '{' );
				var end = text.lastIndexOf( '}' );

				if ( start > -1 && end > start ) {
					try {
						return JSON.parse( text.slice( start, end + 1 ) );
					} catch ( inner ) {
						return null;
					}
				}

				return null;
			}
		} );
	}

	/*
	 * Jeton de checkout, demandé une seule fois et partagé, dès la première
	 * interaction avec le formulaire. Voir `Express_Order::send_nonce()`.
	 */
	var tokenRequest = null;

	/**
	 * Renvoie le jeton de checkout, en le demandant si besoin.
	 *
	 * @param {boolean} fresh Vrai pour ignorer le jeton déjà obtenu.
	 * @return {Promise<string>} Jeton, ou chaîne vide en cas d'échec.
	 */
	function checkoutToken( fresh ) {
		if ( tokenRequest && ! fresh ) {
			return tokenRequest;
		}

		tokenRequest = post( fammaExpress.nonceUrl, new FormData() ).then( function ( token ) {
			if ( token && token.success && token.data && token.data.nonce ) {
				return String( token.data.nonce );
			}

			tokenRequest = null;
			return '';
		} ).catch( function () {
			tokenRequest = null;
			return '';
		} );

		return tokenRequest;
	}

	function prepareToken() {
		form.removeEventListener( 'focusin', prepareToken );
		form.removeEventListener( 'pointerdown', prepareToken );
		checkoutToken( false );
	}

	form.addEventListener( 'focusin', prepareToken );
	form.addEventListener( 'pointerdown', prepareToken );

	var productId = form.querySelector( '[name="famma_product_id"]' ).value;
	var storageKey = 'famma_express_intent_' + productId;
	var checkoutKey = 'famma_express_ic_' + productId;
	var cartKey = 'famma_express_atc_' + productId;
	var record = null;
	var storageReady = false;
	var quoted = false;
	var reviewedTotal = null;
	var lastSummary = null;
	var pendingTracking = null;
	var lockedFields = [];
	var emitted = {};
	var idleHtml = submitText ? submitText.innerHTML : '';

	/** Secure IDs and session persistence are required before final submission. */
	function uuid() {
		if ( ! window.crypto ) {
			return '';
		}
		if ( window.crypto.randomUUID ) {
			return window.crypto.randomUUID();
		}
		if ( ! window.crypto.getRandomValues ) {
			return '';
		}
		var bytes = new Uint8Array( 16 );
		window.crypto.getRandomValues( bytes );
		bytes[ 6 ] = ( bytes[ 6 ] & 15 ) | 64;
		bytes[ 8 ] = ( bytes[ 8 ] & 63 ) | 128;
		var hex = Array.prototype.map.call( bytes, function ( value ) {
			return ( '0' + value.toString( 16 ) ).slice( -2 );
		} ).join( '' );
		return hex.slice( 0, 8 ) + '-' + hex.slice( 8, 12 ) + '-' + hex.slice( 12, 16 ) + '-' + hex.slice( 16, 20 ) + '-' + hex.slice( 20 );
	}

	function saveRecord() {
		try {
			window.sessionStorage.setItem( storageKey, JSON.stringify( record ) );
			storageReady = window.sessionStorage.getItem( storageKey ) === JSON.stringify( record );
		} catch ( error ) {
			storageReady = false;
		}
		return storageReady;
	}

	function newRecord() {
		var requestId = uuid();
		var preparationId = uuid();
		if ( ! requestId || ! preparationId ) {
			storageReady = false;
			return false;
		}
		record = { version: 1, product: productId, request_id: requestId, preparation_id: preparationId, phase: 'draft', cart_hash: '', events: [] };
		return saveRecord();
	}

	function unresolved() {
		return record && ( 'submitted' === record.phase || 'unknown' === record.phase || 'processing' === record.phase );
	}

	/**
	 * Texte du bouton principal, selon l'état.
	 *
	 * Au repos, le balisage d'origine (français + derja) est remis tel quel :
	 * il vient du gabarit PHP, jamais d'une réponse réseau.
	 *
	 * @param {string} state `idle`, `busy` ou `recovery` (déduit si absent).
	 */
	function label( state ) {
		if ( ! button ) {
			return;
		}
		state = state || ( unresolved() ? 'recovery' : 'idle' );
		button.setAttribute( 'aria-busy', 'busy' === state ? 'true' : 'false' );
		var text = 'busy' === state ? fammaExpress.sending : ( 'recovery' === state ? fammaExpress.retryLabel : '' );
		if ( submitText ) {
			if ( text ) {
				submitText.textContent = text;
			} else {
				submitText.innerHTML = idleHtml;
			}
			return;
		}
		button.textContent = text || fammaExpress.confirmLabel;
	}

	function lockFields() {
		if ( lockedFields.length ) {
			return;
		}
		Array.prototype.forEach.call( form.querySelectorAll( 'input, select, textarea, button' ), function ( field ) {
			if ( field !== button ) {
				lockedFields.push( { field: field, disabled: field.disabled } );
				field.disabled = true;
			}
		} );
	}

	function unlockFields() {
		lockedFields.forEach( function ( entry ) { entry.field.disabled = entry.disabled; } );
		lockedFields = [];
	}

	/**
	 * Affiche un message en texte brut au-dessus du bouton. Jamais vide : à
	 * défaut de texte précis, le message générique.
	 *
	 * @param {string} text Message.
	 */
	function message( text ) {
		if ( notices ) {
			notices.textContent = text || fammaExpress.genericError;
			reveal( notices );
		}
	}

	/** Message informatif sous le bouton : il ne bloque rien et ne décale pas le bouton. */
	function inform( text ) {
		if ( info ) {
			info.textContent = text || '';
			info.hidden = ! text;
		}
	}

	/**
	 * Le devis n'est plus valable (quantité ou gouvernorat changé) : la
	 * prochaine préparation porte un nouvel identifiant. Jamais pendant qu'un
	 * résultat final est inconnu.
	 */
	function invalidateQuote() {
		if ( busy || unresolved() || ! record ) {
			return;
		}
		quoted = false;
		reviewedTotal = null;
		record.preparation_id = uuid();
		record.cart_hash = '';
		record.phase = 'draft';
		saveRecord();
	}

	form.addEventListener( 'change', function ( event ) {
		if ( event.target && 'billing_state' === event.target.name ) {
			// Liste native (0.3.9) : un vieux navigateur intégré n'émet pas `input` sur un <select>.
			clearInvalid( event.target );
			invalidateQuote();
		}
		if ( event.target && 'famma_size' === event.target.name ) {
			clearInvalid( sizeGroup );
			sizeMessage( '' );
			invalidateQuote();
		}
	} );

	/*
	 * La ville tapée propose le gouvernorat (0.3.9). Le code est partagé avec
	 * la page commande depuis 0.3.48 : `governorate-places.js`. Rien n'est
	 * rempli pendant un envoi ni tant qu'un résultat est attendu.
	 */
	var stateList = form.querySelector( 'select[name="billing_state"]:not([data-famma-combo])' );
	var addressInput = form.querySelector( 'input[name="billing_address_1"]' );

	if ( stateList && addressInput && window.fammaGovernoratePlaces ) {
		window.fammaGovernoratePlaces.attach( stateList, addressInput, {
			canFill: function () {
				return ! busy && ! unresolved();
			},
			found: fammaExpress.stateFound,
			flashClass: 'famma-express__flash',
		} );
	}

	/** InitiateCheckout déjà envoyé par ce navigateur pour ce produit (persisté, survit au rechargement). */
	function checkoutEmitted() {
		if ( record && record.checkout_emitted ) {
			return true;
		}
		try {
			return !! window.sessionStorage.getItem( checkoutKey );
		} catch ( error ) {
			return false;
		}
	}

	function rememberCheckout( id ) {
		record.checkout_emitted = true;
		try {
			window.sessionStorage.setItem( checkoutKey, String( id ) );
		} catch ( error ) {
			// Le drapeau du registre suffit pour cette page.
		}
	}

	/**
	 * AddToCart déjà envoyé pour ce produit (persisté hors du registre, qu'un
	 * refus de validation remplace) : un refus suivi d'un nouvel essai, ou un
	 * rechargement, ne compte pas un second ajout au panier.
	 */
	function cartEmitted() {
		try {
			return !! window.sessionStorage.getItem( cartKey );
		} catch ( error ) {
			return false;
		}
	}

	function rememberCart( id ) {
		try {
			window.sessionStorage.setItem( cartKey, String( id ) );
		} catch ( error ) {
			// Sans stockage, la déduplication par event_id de la page suffit.
		}
	}

	/**
	 * Use the exact server acknowledgement and event ID, including replays.
	 * InitiateCheckout part une seule fois : au premier clic qui obtient un
	 * devis, avec l'event_id du serveur (déduplication avec la CAPI).
	 */
	function acknowledgedEvents( tracking ) {
		if ( ! tracking ) {
			return;
		}
		[ [ 'AddToCart', tracking.add_to_cart ], [ 'InitiateCheckout', tracking.initiate_checkout ] ].forEach( function ( entry ) {
			var data = entry[ 1 ];
			var isCheckout = 'InitiateCheckout' === entry[ 0 ];
			if ( isCheckout && earlyCheckout ) {
				// Déjà parti (ou à partir) dès le téléphone saisi : jamais au clic « Confirmer ».
				return;
			}
			if ( data && false !== data.emit && data.event_id && ! emitted[ data.event_id ] && ! ( isCheckout ? checkoutEmitted() : cartEmitted() ) ) {
				// GA4 (0.3.59) : mêmes règles que Meta, sans dépendre du Pixel ; l'identifiant du serveur évite tout doublon.
				ga4( entry[ 0 ], data.params, data.event_id );
			}
			if ( ! data || false === data.emit || ! data.event_id || emitted[ data.event_id ] || ! window.fbq || ( isCheckout && checkoutEmitted() ) || ( ! isCheckout && cartEmitted() ) ) {
				return;
			}
			if ( ! pixel( entry[ 0 ], data.params, data.event_id, data.items ) ) {
				return;
			}
			if ( isCheckout ) {
				rememberCheckout( data.event_id );
			} else {
				rememberCart( data.event_id );
			}
			emitted[ data.event_id ] = true;
			record.events.push( data.event_id );
			record.events = record.events.slice( -100 );
			saveRecord();
		} );
	}

	/** Refresh only the nonce; IDs and final payload are never regenerated. */
	function request( url, fields, canRetry ) {
		return checkoutToken( false ).then( function ( token ) {
			if ( ! token ) {
				return null;
			}
			var data = new FormData();
			fields.forEach( function ( entry ) { data.append( entry[ 0 ], entry[ 1 ] ); } );
			data.append( 'woocommerce-process-checkout-nonce', token );
			return post( url, data );
		} ).then( function ( result ) {
			if ( result && 'expired' === result.famma_token && canRetry ) {
				return checkoutToken( true ).then( function ( fresh ) {
					return fresh ? request( url, fields, false ) : null;
				} );
			}
			return result;
		} );
	}

	/**
	 * Champs d'attribution de WooCommerce (origine de la commande, D7).
	 *
	 * Normalement fournis par l'élément `<wc-order-attribution-inputs>` du
	 * formulaire. S'il manque (HTML servi par le cache avant la 0.3.2, ou
	 * élément retiré par WooCommerce comme doublon d'un autre formulaire de la
	 * page), les valeurs sont demandées au script de WooCommerce lui-même.
	 *
	 * @param {Array} fields Champs déjà lus dans le formulaire.
	 * @return {Array} Les mêmes champs, complétés au besoin.
	 */
	function attributionFields( fields ) {
		var api = window.wc_order_attribution;
		var prefix = api && api.params && api.params.prefix;
		if ( ! prefix || 'function' !== typeof api.getAttributionData ) {
			return fields;
		}
		var present = fields.some( function ( entry ) {
			return 0 === String( entry[ 0 ] ).indexOf( prefix );
		} );
		if ( present ) {
			return fields;
		}
		var data;
		try {
			data = api.getAttributionData() || {};
		} catch ( error ) {
			return fields;
		}
		Object.keys( data ).forEach( function ( key ) {
			var value = data[ key ];
			fields.push( [ prefix + key, null === value || undefined === value ? '' : String( value ) ] );
		} );
		return fields;
	}

	function snapshot() {
		var fields = [];
		new FormData( form ).forEach( function ( value, name ) {
			if ( 'woocommerce-process-checkout-nonce' !== name && 'string' === typeof value ) {
				fields.push( [ name, value ] );
			}
		} );
		return attributionFields( fields );
	}

	/**
	 * Devis isolé du serveur : ce produit, cette quantité, ce gouvernorat.
	 * Le panier n'en garde aucune trace (contrat SERVEUR).
	 *
	 * @return {Promise<Object|null>} Réponse décodée, ou `null`.
	 */
	function prepare() {
		var state = form.querySelector( '[name="billing_state"]' );
		var trap = form.querySelector( '[name="famma_hp_site"]' );
		return request( fammaExpress.prepareUrl, [
			[ 'famma_product_id', productId ], [ 'famma_quantity', String( currentQuantity() ) ],
			[ 'famma_preparation_id', record.preparation_id ], [ 'billing_country', 'TN' ],
			[ 'billing_state', state ? state.value : '' ], [ 'famma_hp_site', trap ? trap.value : '' ],
		].concat( sizeGroup ? [ [ 'famma_size', currentSize() ] ] : [] ), true );
	}

	/** Chiffres seuls d'un montant HTML : « 231,000&nbsp;DT » devient « 231000 ». */
	function digits( html ) {
		return String( html || '' ).replace( /<[^>]*>/g, '' ).replace( /&[a-z0-9#]+;/gi, '' ).replace( /\D/g, '' );
	}

	/** Montant serveur, en nombre (ou NaN). */
	function serverTotal( summary ) {
		return 'number' === typeof summary.total ? summary.total : parseFloat( summary.total );
	}

	/**
	 * Le total serveur est-il celui que la cliente a sous les yeux (prix
	 * unitaire × quantité) ? Comparaison à la précision de la boutique.
	 */
	function sameTotal( summary ) {
		if ( ! totalNode ) {
			return false;
		}
		var unit = parseFloat( totalNode.getAttribute( 'data-unit-price' ) || '' );
		var server = serverTotal( summary );
		if ( isNaN( unit ) || isNaN( server ) ) {
			return digits( summary.total_html ) === digits( totalNode.textContent );
		}
		var decimals = parseInt( ( fammaExpress.price && fammaExpress.price.decimals ), 10 );
		var scale = Math.pow( 10, isNaN( decimals ) ? 3 : decimals );
		return Math.round( server * scale ) === Math.round( unit * currentQuantity() * scale );
	}

	/** Montant lisible du devis, pour le bouton final. */
	function totalText( summary ) {
		var server = serverTotal( summary );
		if ( ! isNaN( server ) ) {
			return formatPrice( server );
		}
		return String( summary.total_html || '' ).replace( /<[^>]*>/g, '' ).replace( /&nbsp;|&#160;/g, ' ' ).trim();
	}

	/** AddToCart sur la quantité réellement ajoutée depuis le premier devis, pas sur le dernier delta. */
	function clickTracking() {
		var t = pendingTracking;
		var add = t && t.add_to_cart;
		if ( ! add || ! add.params || 'number' !== typeof add.unit || 'number' !== typeof record.base_prev ) {
			return t;
		}
		var delta = Math.max( 0, currentQuantity() - record.base_prev );
		var params = JSON.parse( JSON.stringify( add.params ) );
		var scale = Math.pow( 10, ( fammaExpress.price && fammaExpress.price.decimals ) || 3 );
		params.value = Math.round( delta * add.unit * scale ) / scale;
		if ( params.contents && params.contents[ 0 ] ) {
			params.contents[ 0 ].quantity = delta;
		}
		// Articles du relais (lot 59) : même quantité que le Pixel, sinon l'AddToCart express n'a pas de doublon serveur.
		var items = ( add.items || [] ).map( function ( item, index ) {
			return 0 === index ? [ item[ 0 ], delta ] : item;
		} );
		return { add_to_cart: { emit: delta > 0, event_id: add.event_id, params: params, items: items }, initiate_checkout: t.initiate_checkout };
	}

	/**
	 * Parcours d'un clic : devis isolé → (modale seulement si le total a
	 * changé) → commande → redirection.
	 *
	 * @param {Array} fields Champs du formulaire, lus avant le verrouillage.
	 * @return {Promise}
	 */
	function confirmFlow( fields ) {
		var id = record.preparation_id;

		return prepare().then( function ( result ) {
			if ( id !== record.preparation_id ) {
				refuse( 'changed', fammaExpress.changed );
				return null;
			}
			if ( result && 'success' === result.result && result.summary && result.cart_hash && result.preparation_id === id ) {
				lastSummary = result.summary;
				record.cart_hash = result.cart_hash;
				record.phase = 'quoted';
				quoted = true;
				pendingTracking = result.tracking || null;
				if ( 'number' !== typeof record.base_prev && pendingTracking && pendingTracking.add_to_cart && 'number' === typeof pendingTracking.add_to_cart.previous ) {
					record.base_prev = pendingTracking.add_to_cart.previous;
				}
				saveRecord();
				acknowledgedEvents( clickTracking() );
				inform( result.other_items > 0 ? fammaExpress.otherItems : '' );
				if ( legacy || ! sameTotal( result.summary ) ) {
					return review( result.summary, fields );
				}
				return submitFinal( fields );
			}
			if ( result && result.messages ) {
				showError( result.messages );
			} else if ( result ) {
				refuse( 'server', fammaExpress.genericError );
			} else {
				refuse( 'network', fammaExpress.networkError || fammaExpress.genericError );
			}
			return null;
		} );
	}

	/**
	 * Fige la commande finale (registre persistant AVANT tout HTTP) puis l'envoie.
	 *
	 * @param {Array} fields Champs du formulaire.
	 * @return {Promise}
	 */
	function submitFinal( fields ) {
		record.fields = fields.slice();
		record.fields.push( [ 'famma_request_id', record.request_id ], [ 'famma_preparation_id', record.preparation_id ], [ 'famma_cart_hash', record.cart_hash ] );
		record.phase = 'submitted';
		// Persist before any HTTP. A response lost after creation replays this snapshot.
		if ( ! saveRecord() ) {
			record.phase = 'quoted';
			delete record.fields;
			refuse( 'storage', fammaExpress.storageError );
			return Promise.resolve( null );
		}
		return sendFinal();
	}

	function status() {
		return request( fammaExpress.statusUrl, [ [ 'famma_request_id', record.request_id ] ], true );
	}

	/**
	 * OrderPlaced navigateur (S3-a), seulement si le serveur l'a joint à la
	 * réponse (interrupteur « OrderPlaced côté navigateur », coupé par défaut).
	 *
	 * Même eventID que la CAPI (`famma_orderplaced_<id>`), et même clé de
	 * session que la page de confirmation : l'événement ne part qu'une fois.
	 * Si la bibliothèque Meta n'est pas encore chargée, rien n'est émis ici :
	 * la page de confirmation s'en charge, plutôt qu'un appel perdu dans la
	 * redirection.
	 *
	 * @param {Object} result Réponse de succès du checkout.
	 */
	function orderPlaced( result ) {
		var data = result && result.famma_order_placed;
		if ( ! data || ! data.event_id || ! data.params || ! window.fbq || 'function' !== typeof window.fbq.callMethod ) {
			return;
		}
		var store = null;
		try {
			store = window.sessionStorage;
			if ( store.getItem( data.event_id ) ) {
				return;
			}
		} catch ( error ) {
			store = null;
		}
		try {
			window.fbq( 'trackCustom', 'OrderPlaced', data.params, { eventID: data.event_id } );
		} catch ( error ) {
			// A third-party tracking failure must never block a valid checkout.
			return;
		}
		try {
			if ( store ) {
				store.setItem( data.event_id, '1' );
			}
		} catch ( error ) {
			// Meta déduplique par l'eventID si la page de confirmation le renvoie.
		}
	}

	function accepted( result ) {
		record.phase = 'accepted';
		delete record.fields;
		saveRecord();
		try {
			// Une nouvelle commande, plus tard, sera une nouvelle intention d'achat.
			window.sessionStorage.removeItem( checkoutKey );
			window.sessionStorage.removeItem( cartKey );
		} catch ( error ) {
			// Sans effet sur la commande.
		}
		orderPlaced( result );
		if ( offerTakesOver( result ) ) {
			return;
		}
		window.location.href = result.redirect;
	}

	/**
	 * Offre après achat (extension Upsell One Click) : quand la réponse de la
	 * commande porte une offre, l'extension l'affiche aussitôt et ouvre
	 * elle-même la page de confirmation. Sans l'extension, ou au moindre
	 * souci, la redirection habituelle a lieu.
	 *
	 * @param {Object} result Réponse de succès du checkout.
	 * @return {boolean} Vrai si l'extension a pris la main.
	 */
	function offerTakesOver( result ) {
		var offer = window.upsellOneClick;
		if ( ! offer || 'function' !== typeof offer.takeOver ) {
			return false;
		}
		try {
			return true === offer.takeOver( result );
		} catch ( error ) {
			return false;
		}
	}

	/**
	 * Résultat final connu, ou à retrouver.
	 *
	 * @param {Object|null} result   Réponse de checkout ou de status.
	 * @param {Object|null} original Réponse du checkout, pour ses messages WooCommerce.
	 */
	function resolve( result, original ) {
		if ( result && 'success' === result.result && result.redirect ) {
			accepted( result );
			return;
		}
		if ( result && 'failed' === result.famma_state && 'validation_failed' === result.famma_code ) {
			newRecord();
			quoted = false;
			reviewedTotal = null;
			unlockFields();
			// Le message précis de WooCommerce (avec data-id) est dans la réponse du checkout ; celui du statut est générique.
			var html = ( original && original.messages ) || result.messages;
			if ( html ) {
				showError( html );
			} else {
				refuse( 'server', fammaExpress.genericError );
			}
			return;
		}
		record.phase = result && 'processing' === result.result ? 'processing' : 'unknown';
		saveRecord();
		lockFields();
		message( 'processing' === record.phase ? fammaExpress.pending : fammaExpress.recovery );
	}

	/**
	 * Aucune commande n'existe pour cette intention : retour au repos, nouveau
	 * devis au prochain clic (même request_id, rien n'a été réservé).
	 */
	function backToDraft() {
		record.phase = 'draft';
		record.preparation_id = uuid();
		record.cart_hash = '';
		delete record.fields;
		saveRecord();
		quoted = false;
		reviewedTotal = null;
		unlockFields();
	}

	function sendFinal() {
		return request( fammaExpress.expressUrl, record.fields, true ).then( function ( result ) {
			if ( result && ( 'cart_changed' === result.famma_code || 'preparation_missing' === result.famma_code ) ) {
				// The backend guarantees these guards ran before intent reservation.
				backToDraft();
				refuse( 'changed', fammaExpress.changed );
				return;
			}
			if ( result && ( 'success' === result.result || 'processing' === result.result || 'failed' === result.famma_state ) ) {
				resolve( result, result );
				return;
			}
			// A WooCommerce failure alone does not prove that no order was created.
			return status().then( function ( state ) {
				/*
				 * Refus explicite (plafond, jeton, panier, registre) et aucune
				 * intention connue dans cette session : rien n'a été réservé,
				 * donc aucune commande. Retour au repos plutôt qu'un état
				 * « à vérifier » qui rejouerait l'envoi à chaque clic.
				 * Une réponse perdue ou illisible (`result` nul) reste ambiguë.
				 */
				if ( result && 'failure' === result.result && state && 'unknown_intent' === state.famma_code ) {
					backToDraft();
					if ( result.messages ) {
						showError( result.messages );
					} else {
						refuse( 'server', fammaExpress.genericError );
					}
					return;
				}
				resolve( state, result );
			} );
		} );
	}

	function recover() {
		return status().then( function ( result ) {
			if ( result && 'unknown_intent' === result.famma_code && record.fields ) {
				// Retry the identical snapshot and ID, never create a fresh intent.
				return sendFinal();
			}
			resolve( result, null );
		} );
	}

	/*
	 * Modale « le total a changé ». Elle n'apparaît QUE si le total du serveur
	 * diffère de celui affiché : rien ne s'insère dans la page, le bouton
	 * principal ne bouge pas. Le bouton final est collé en bas de la modale,
	 * visible sans défiler (hauteur maximale = écran).
	 */
	var modal = null;
	var modalFields = null;
	var modalReturn = null;

	function node( tag, className ) {
		var element = document.createElement( tag );
		if ( className ) {
			element.className = className;
		}
		return element;
	}

	function cell( row, text, html, heading ) {
		var element = document.createElement( heading ? 'th' : 'td' );
		if ( html ) {
			// These amount fragments come only from WooCommerce's server summary.
			element.innerHTML = text;
		} else {
			element.textContent = String( text );
		}
		if ( heading ) {
			element.setAttribute( 'scope', 'col' );
		}
		row.appendChild( element );
		return element;
	}

	/** Tableau du devis : lignes (uniquement ce produit) puis totaux non nuls. */
	function summaryTable( summary ) {
		var names = fammaExpress.recapLabels || {};
		var table = node( 'table' );
		var head = node( 'thead' );
		var title = node( 'tr' );
		var body = node( 'tbody' );
		var foot = node( 'tfoot' );

		cell( title, names.product, false, true );
		cell( title, names.quantity, false, true );
		cell( title, names.amount, false, true );
		head.appendChild( title );
		table.appendChild( head );

		( summary.items || [] ).forEach( function ( item ) {
			var row = node( 'tr' );
			cell( row, item.size ? item.name + ' – ' + item.size : item.name, false );
			cell( row, item.quantity, false );
			cell( row, item.line_total_html || '', true );
			body.appendChild( row );
		} );
		table.appendChild( body );

		[ 'subtotal', 'discount', 'shipping', 'fees', 'tax', 'total' ].forEach( function ( key ) {
			if ( ! summary[ key + '_html' ] ) {
				return;
			}
			var row = node( 'tr' );
			cell( row, names[ key ], false ).setAttribute( 'colspan', '2' );
			cell( row, summary[ key + '_html' ], true );
			foot.appendChild( row );
		} );
		table.appendChild( foot );

		return table;
	}

	function modalOpen() {
		return !! ( modal && ! modal.overlay.hidden );
	}

	function focusables() {
		return [ modal.close, modal.confirm ].filter( function ( element ) {
			return ! element.disabled;
		} );
	}

	/** Construit la modale une fois, hors du formulaire (fin du `<body>`). */
	function buildModal() {
		if ( modal ) {
			return modal;
		}
		if ( ! document.body || 'function' !== typeof document.body.appendChild ) {
			return null;
		}

		var overlay = node( 'div', 'famma-express-modal' );
		var dialog = node( 'div', 'famma-express-modal__dialog' );
		var head = node( 'div', 'famma-express-modal__head' );
		var title = node( 'h2', 'famma-express-modal__title' );
		var close = node( 'button', 'famma-express-modal__close' );
		var body = node( 'div', 'famma-express-modal__body' );
		var text = node( 'p', 'famma-express-modal__text' );
		var content = node( 'div', 'famma-express-modal__content' );
		var foot = node( 'div', 'famma-express-modal__foot' );
		var confirm = node( 'button', 'famma-express-modal__confirm' );
		var spinner = node( 'span', 'famma-express__spinner' );
		var confirmText = node( 'span', 'famma-express-modal__confirm-text' );

		overlay.hidden = true;
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );
		dialog.setAttribute( 'aria-labelledby', 'famma-express-modal-title' );
		dialog.setAttribute( 'aria-describedby', 'famma-express-modal-text' );
		dialog.tabIndex = -1;
		title.id = 'famma-express-modal-title';
		// Replis pour l'ancien `fammaExpress` servi par le cache : jamais de titre ni de bouton sans nom.
		title.textContent = fammaExpress.modalTitle || fammaExpress.confirmLabel || '';
		text.id = 'famma-express-modal-text';
		text.textContent = fammaExpress.amountChanged || '';
		close.type = 'button';
		if ( fammaExpress.modalClose ) {
			close.setAttribute( 'aria-label', fammaExpress.modalClose );
		}
		close.textContent = '×';
		confirm.type = 'button';
		spinner.setAttribute( 'aria-hidden', 'true' );

		head.appendChild( title );
		head.appendChild( close );
		body.appendChild( text );
		body.appendChild( content );
		confirm.appendChild( spinner );
		confirm.appendChild( confirmText );
		foot.appendChild( confirm );
		dialog.appendChild( head );
		dialog.appendChild( body );
		dialog.appendChild( foot );
		overlay.appendChild( dialog );

		close.addEventListener( 'click', dismissModal );
		confirm.addEventListener( 'click', finalClick );
		overlay.addEventListener( 'click', function ( event ) {
			if ( event.target === overlay ) {
				dismissModal();
			}
		} );
		overlay.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				dismissModal();
				return;
			}
			if ( 'Tab' !== event.key ) {
				return;
			}
			// Focus piégé : Tab et Maj+Tab tournent entre « Fermer » et le bouton final.
			var list = focusables();
			if ( ! list.length ) {
				event.preventDefault();
				dialog.focus();
				return;
			}
			var index = list.indexOf( document.activeElement );
			var next = event.shiftKey ? index - 1 : index + 1;
			event.preventDefault();
			list[ ( next + list.length ) % list.length ].focus();
		} );

		document.body.appendChild( overlay );
		modal = { overlay: overlay, dialog: dialog, text: text, content: content, close: close, confirm: confirm, confirmText: confirmText };
		return modal;
	}

	function setModalBusy( on, summary ) {
		modal.confirm.disabled = on;
		modal.close.disabled = on;
		modal.confirm.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		var finalText = fammaExpress.finalLabel ? String( fammaExpress.finalLabel ).replace( '%s', totalText( summary ) ) : [ fammaExpress.confirmLabel, totalText( summary ) ].filter( Boolean ).join( ' ' );
		modal.confirmText.textContent = on ? fammaExpress.sending : finalText;
	}

	function hideModal() {
		if ( ! modal ) {
			return;
		}
		modal.overlay.hidden = true;
		if ( document.documentElement && document.documentElement.classList ) {
			document.documentElement.classList.remove( 'famma-express-modal-open' );
		}
		var target = modalReturn || button;
		modalReturn = null;
		if ( target && target.focus ) {
			target.focus( { preventScroll: true } );
		}
	}

	/** Fermeture par la cliente : le devis affiché n'est plus engagé. */
	function dismissModal() {
		if ( busy ) {
			return;
		}
		modalFields = null;
		hideModal();
		invalidateQuote();
	}

	/**
	 * Total serveur différent du total affiché : la cliente revoit le devis.
	 * Sans modale possible (pas de `<body>`), le message s'affiche au-dessus du
	 * bouton et le clic suivant valide ce même devis.
	 *
	 * @param {Object} summary Devis du serveur.
	 * @param {Array}  fields  Champs du formulaire.
	 * @return {null}
	 */
	function review( summary, fields ) {
		var m = buildModal();
		if ( ! m ) {
			reviewedTotal = serverTotal( summary );
			message( fammaExpress.amountChanged + ' ' + totalText( summary ) );
			return null;
		}
		modalFields = fields;
		modalReturn = button;
		m.content.innerHTML = '';
		m.content.appendChild( summaryTable( summary ) );
		// Modale forcée par l'ancien balisage : « total mis à jour » seulement s'il a changé.
		m.text.textContent = sameTotal( summary ) ? '' : ( fammaExpress.amountChanged || '' );
		m.text.hidden = ! m.text.textContent;
		setModalBusy( false, summary );
		m.overlay.hidden = false;
		if ( document.documentElement && document.documentElement.classList ) {
			document.documentElement.classList.add( 'famma-express-modal-open' );
		}
		m.confirm.focus();
		return null;
	}

	/** « Valider ma commande – XX DT » : la commande part avec le devis revu. */
	function finalClick() {
		if ( busy || ! modalFields || ! record ) {
			return;
		}
		var fields = modalFields;
		busy = true;
		setModalBusy( true, lastSummary );
		lockFields();
		if ( button ) {
			button.disabled = true;
		}
		label( 'busy' );
		if ( notices ) {
			notices.innerHTML = '';
		}
		submitFinal( fields ).catch( failed ).then( function () {
			if ( record && 'accepted' === record.phase ) {
				// Redirection en cours : rien ne se réactive.
				return;
			}
			modalFields = null;
			setModalBusy( false, lastSummary );
			hideModal();
			release();
			if ( notices && notices.textContent ) {
				reveal( notices );
			}
		} );
	}

	/** Tout chemin d'erreur affiche un message : jamais d'échec silencieux. */
	function failed() {
		if ( unresolved() ) {
			record.phase = 'unknown';
			saveRecord();
			lockFields();
			message( fammaExpress.recovery );
		} else {
			refuse( 'network', fammaExpress.networkError || fammaExpress.genericError );
		}
	}

	try {
		var saved = JSON.parse( window.sessionStorage.getItem( storageKey ) || 'null' );
		if ( saved && 1 === saved.version && saved.product === productId && saved.request_id && saved.preparation_id && 'accepted' !== saved.phase ) {
			record = saved;
			record.events = Array.isArray( record.events ) ? record.events : [];
			record.events.forEach( function ( id ) { emitted[ id ] = true; } );
			storageReady = saveRecord();
		} else {
			newRecord();
		}
	} catch ( error ) {
		storageReady = false;
	}
	if ( unresolved() ) {
		message( fammaExpress.recovery );
	} else if ( record ) {
		// Reload requires a fresh quote; no stale amount can be confirmed.
		record.phase = 'draft';
		record.preparation_id = uuid();
		record.cart_hash = '';
		delete record.base_prev;
		saveRecord();
	}
	label();
	renderQuantity();

	/**
	 * Gouvernorat : menu déroulant à recherche (gabarit d'avant 0.3.9).
	 *
	 * Le gabarit 0.3.9 affiche la liste native sans `data-famma-combo` : ce
	 * menu ne s'applique plus qu'à l'ancien HTML que le cache LiteSpeed peut
	 * encore servir avec ce script. À retirer une fois ce cache expiré.
	 *
	 * Le `<select>` natif reste dans le formulaire et porte la valeur envoyée ;
	 * sans script, c'est lui qui s'affiche. Le champ de saisie le remplace : on
	 * tape « sfa » ou « صفاقس », la liste se réduit, et seule une valeur de la
	 * liste est acceptée (aucun gouvernorat inventé).
	 *
	 * @param {HTMLSelectElement} select Liste native des gouvernorats.
	 */
	function initCombo( select ) {
		var listId = select.id + '-list';
		var options = [];

		function norm( text ) {
			return String( text )
				.normalize( 'NFD' )
				.replace( /[̀-ًͯ-ٟ]/g, '' )
				.replace( /[أإآ]/g, 'ا' )
				.toLowerCase()
				.trim();
		}

		Array.prototype.forEach.call( select.options, function ( option ) {
			if ( ! option.value ) {
				return;
			}

			options.push( {
				value: option.value,
				label: option.textContent,
				alt: option.getAttribute( 'data-alt' ) || '',
				key: norm( option.textContent ),
				altKey: norm( option.getAttribute( 'data-alt' ) || '' ),
			} );
		} );

		var wrap = document.createElement( 'div' );
		var input = document.createElement( 'input' );
		var list = document.createElement( 'ul' );
		var active = -1;
		var shown = [];

		wrap.className = 'famma-express__combo';
		input.type = 'text';
		input.id = select.id;
		input.required = true;
		input.setAttribute( 'role', 'combobox' );
		input.setAttribute( 'aria-autocomplete', 'list' );
		input.setAttribute( 'aria-expanded', 'false' );
		input.setAttribute( 'aria-controls', listId );
		input.setAttribute( 'autocomplete', 'off' );
		input.setAttribute( 'autocapitalize', 'off' );
		input.setAttribute( 'spellcheck', 'false' );
		input.setAttribute( 'placeholder', fammaExpress.stateHint || '' );
		list.id = listId;
		list.className = 'famma-express__combo-list';
		list.setAttribute( 'role', 'listbox' );
		list.hidden = true;

		select.id = select.id + '-native';
		select.tabIndex = -1;
		select.required = false;
		select.setAttribute( 'aria-hidden', 'true' );
		select.removeAttribute( 'autocomplete' );
		select.classList.add( 'famma-express__native' );

		select.parentNode.insertBefore( wrap, select );
		wrap.appendChild( input );
		wrap.appendChild( list );
		wrap.appendChild( select );

		function chosen() {
			for ( var i = 0; i < options.length; i++ ) {
				if ( options[ i ].value === select.value ) {
					return options[ i ];
				}
			}

			return null;
		}

		function validity() {
			var current = chosen();

			input.setCustomValidity( '' === input.value || current ? '' : ( fammaExpress.stateError || '' ) );
			input.setAttribute( 'aria-invalid', '' !== input.value && ! current ? 'true' : 'false' );
		}

		function close() {
			list.hidden = true;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
			active = -1;
		}

		function highlight( index ) {
			var items = list.children;

			if ( active >= 0 && items[ active ] ) {
				items[ active ].removeAttribute( 'aria-selected' );
			}

			active = index;

			if ( active >= 0 && items[ active ] ) {
				items[ active ].setAttribute( 'aria-selected', 'true' );
				input.setAttribute( 'aria-activedescendant', items[ active ].id );
				items[ active ].scrollIntoView( { block: 'nearest' } );
			}
		}

		function pick( option ) {
			select.value = option.value;
			input.value = option.label;
			validity();
			close();
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		function render( term ) {
			var q = norm( term );

			shown = options.filter( function ( o ) {
				return '' === q || -1 !== o.key.indexOf( q ) || -1 !== o.altKey.indexOf( q );
			} ).sort( function ( a, b ) {
				var aStart = 0 === a.key.indexOf( q ) || 0 === a.altKey.indexOf( q ) ? 0 : 1;
				var bStart = 0 === b.key.indexOf( q ) || 0 === b.altKey.indexOf( q ) ? 0 : 1;

				return aStart - bStart;
			} );

			list.innerHTML = '';

			shown.forEach( function ( o, i ) {
				var item = document.createElement( 'li' );
				var name = document.createElement( 'span' );

				item.id = listId + '-' + i;
				item.setAttribute( 'role', 'option' );
				name.textContent = o.label;
				item.appendChild( name );

				if ( o.alt ) {
					var alt = document.createElement( 'span' );

					alt.lang = 'ar';
					alt.dir = 'rtl';
					alt.textContent = o.alt;
					item.appendChild( alt );
				}

				item.addEventListener( 'mousedown', function ( event ) {
					// Garde le focus dans le champ : le blur fermerait la liste avant le clic.
					event.preventDefault();
					pick( o );
				} );
				list.appendChild( item );
			} );

			if ( ! shown.length ) {
				var empty = document.createElement( 'li' );

				empty.className = 'famma-express__combo-empty';
				empty.textContent = fammaExpress.noMatch || '';
				list.appendChild( empty );
			}

			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
			active = -1;
			highlight( shown.length && '' !== q ? 0 : -1 );
		}

		input.addEventListener( 'input', function () {
			select.value = '';
			validity();
			render( input.value );
		} );

		input.addEventListener( 'focus', function () {
			input.select();
			render( chosen() ? '' : input.value );
		} );

		input.addEventListener( 'blur', function () {
			// Un seul résultat possible : on le retient au lieu de laisser un champ « invalide ».
			if ( ! chosen() && '' !== input.value ) {
				var q = norm( input.value );
				var exact = options.filter( function ( o ) {
					return o.key === q || o.altKey === q;
				} );
				var found = exact[ 0 ] || ( 1 === shown.length ? shown[ 0 ] : null );

				if ( found ) {
					pick( found );
					return;
				}
			}

			validity();
			close();
		} );

		input.addEventListener( 'keydown', function ( event ) {
			var key = event.key;

			if ( 'ArrowDown' === key || 'ArrowUp' === key ) {
				event.preventDefault();

				if ( list.hidden ) {
					render( input.value );
					return;
				}

				if ( shown.length ) {
					var step = 'ArrowDown' === key ? 1 : -1;

					highlight( ( active + step + shown.length ) % shown.length );
				}
			} else if ( 'Enter' === key && ! list.hidden && active >= 0 && shown[ active ] ) {
				event.preventDefault();
				pick( shown[ active ] );
			} else if ( 'Escape' === key && ! list.hidden ) {
				event.preventDefault();
				close();
			}
		} );

		var initial = chosen();

		if ( initial ) {
			input.value = initial.label;
		}
	}

	Array.prototype.forEach.call( form.querySelectorAll( 'select[data-famma-combo]' ), initCombo );

	if ( unresolved() ) {
		// Include the search input created by initCombo in the recovery lock.
		lockFields();
	}

	form.addEventListener( 'submit', function ( event ) {
		if ( cartSubmit ) {
			return;
		}

		event.preventDefault();

		// Double clic, ou clic pendant la modale : ignoré. Une seule commande par intention.
		if ( busy || modalOpen() ) {
			return;
		}

		if ( ! unresolved() ) {
			clearAllInvalid();
			var problems = validate();
			if ( problems.length ) {
				showProblems( problems );
				blocked( problems.map( function ( problem ) {
					return problem[ 2 ];
				} ) );
				return;
			}
			if ( 'function' === typeof form.reportValidity && ! form.reportValidity() ) {
				// Contrôle natif du navigateur (champ `required`) : il affiche sa bulle.
				blocked( [ 'form' ] );
				return;
			}
		}
		if ( ! record || ! saveRecord() ) {
			refuse( 'storage', fammaExpress.storageError );
			return;
		}
		if ( qtyInput && ! unresolved() ) {
			qtyInput.value = String( currentQuantity() );
		}

		var operation;
		if ( unresolved() ) {
			operation = recover;
		} else {
			// Lus avant le verrouillage : un champ désactivé n'est pas envoyé.
			var fields = snapshot();
			operation = quoted && null !== reviewedTotal ? function () {
				return submitFinal( fields );
			} : function () {
				return confirmFlow( fields );
			};
		}

		busy = true;
		if ( notices ) {
			notices.innerHTML = '';
		}
		inform( '' );
		lockFields();
		if ( button ) {
			button.disabled = true;
		}
		label( 'busy' );
		operation().catch( failed ).then( function () {
			if ( record && 'accepted' === record.phase ) {
				// Redirection en cours : le bouton reste désactivé, aucun second envoi possible.
				return;
			}
			release();
		} );
	} );
} )();
