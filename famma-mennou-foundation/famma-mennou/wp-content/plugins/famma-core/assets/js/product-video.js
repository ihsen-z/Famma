/**
 * FAMMA Core — vidéo de la fiche produit chargée à l'approche.
 *
 * Le lecteur arrive avec `preload="none"` : à l'ouverture de la fiche, le
 * navigateur ne télécharge rien de la vidéo (avant : le fichier entier, plus
 * de 5 Mo, en concurrence avec les photos du premier écran). Quand la section
 * approche de l'écran, on rend au lecteur la valeur d'origine gardée dans
 * `data-famma-preload` : il charge alors sa première image et s'affiche comme
 * avant. Sans ce script, le lecteur reste fonctionnel : un appui sur lecture
 * charge la vidéo.
 */
( function () {
	'use strict';

	var players = document.querySelectorAll( 'video[data-famma-preload]' );

	if ( ! players.length ) {
		return;
	}

	function restore( player ) {
		player.preload = player.getAttribute( 'data-famma-preload' );
		player.removeAttribute( 'data-famma-preload' );
	}

	if ( ! ( 'IntersectionObserver' in window ) ) {
		Array.prototype.forEach.call( players, restore );
		return;
	}

	var observer = new IntersectionObserver(
		function ( entries ) {
			entries.forEach( function ( entry ) {
				if ( entry.isIntersecting ) {
					observer.unobserve( entry.target );
					restore( entry.target );
				}
			} );
		},
		{ rootMargin: '1000px 0px' }
	);

	Array.prototype.forEach.call( players, function ( player ) {
		observer.observe( player );
	} );
}() );
