<?php
/**
 * FAMMA — page d'accueil.
 *
 * Chaque section est pilotée par la donnée réelle et **disparaît quand cette
 * donnée n'existe pas**. La maquette montrait six catégories, cinq produits,
 * « + 2 500 clients » et trois témoignages signés : ce sont des valeurs de
 * prototype. Une boutique qui démarre les afficherait en mentant à ses
 * premiers visiteurs (§58, §60).
 *
 * Les agrégats passent par des transients : l'accueil est la page la plus
 * demandée du site, elle ne doit pas rejouer les mêmes requêtes à chaque
 * chargement (§10).
 *
 * @package Famma\Child
 */

defined( 'ABSPATH' ) || exit;

/**
 * Durée de vie des agrégats de l'accueil.
 *
 * Un quart d'heure : assez pour absorber une pointe de trafic publicitaire,
 * assez court pour qu'un produit mis en ligne apparaisse sans intervention.
 */
const FAMMA_CHILD_HOME_TTL = 15 * MINUTE_IN_SECONDS;

/**
 * Échappe une balise image en gardant `fetchpriority`.
 *
 * `wp_kses_post()` ne connaît pas cet attribut et le retirerait : la priorité
 * posée sur l'image LCP disparaîtrait sans bruit.
 *
 * @param string $html Balise `<img>` produite par WordPress ou WooCommerce.
 * @return string
 */
function famma_child_kses_image( string $html ): string {
	$allowed = wp_kses_allowed_html( 'post' );

	$allowed['img']['fetchpriority'] = true;
	$allowed['img']['decoding']      = true;

	// Sans eux, l'image LCP partait en 600 × 600 sur tous les écrans (CODE-34).
	$allowed['img']['srcset'] = true;
	$allowed['img']['sizes']  = true;

	// Diapos du héros chargées après `load` (PERF-09, voir hero.js).
	$allowed['img']['data-src']    = true;
	$allowed['img']['data-srcset'] = true;

	return wp_kses( $html, $allowed );
}

/**
 * Diffère le téléchargement d'une image : `src` et `srcset` passent en
 * `data-src` et `data-srcset`, que hero.js rétablit après l'événement `load`.
 *
 * `loading="lazy"` ne suffit pas pour les diapos du héros : empilées dans la
 * fenêtre (position absolue, opacité nulle), le navigateur les juge visibles
 * et les télécharge d'emblée, au détriment de l'image LCP (PERF-09).
 *
 * @param string $html Balise `<img>` produite par WooCommerce.
 * @return string
 */
function famma_child_defer_image( string $html ): string {
	return (string) preg_replace( '/\s(src|srcset)=/', ' data-$1=', $html );
}

/**
 * Titre de section — le motif « trait orange · titre · trait orange ».
 *
 * @param string $title Libellé du titre.
 * @return void
 */
function famma_child_home_title( string $title ): void {
	printf(
		'<div class="famma-sectitle"><span class="famma-sectitle__rule" aria-hidden="true"></span>'
		. '<h2 class="famma-sectitle__text">%s</h2>'
		. '<span class="famma-sectitle__rule" aria-hidden="true"></span></div>',
		esc_html( $title )
	);
}

/**
 * Produits mis en avant pour le carrousel du héros.
 *
 * Les produits « à la une » d'abord, les plus récents ensuite. Aucun visuel
 * inventé : un produit sans image ne devient pas une diapositive, il ferait un
 * cadre gris au premier écran.
 *
 * @return array<int, WC_Product>
 */
function famma_child_home_hero_products(): array {
	if ( ! function_exists( 'wc_get_products' ) ) {
		return array();
	}

	$cached = get_transient( 'famma_home_hero' );

	if ( is_array( $cached ) ) {
		return array_filter( array_map( 'wc_get_product', $cached ) );
	}

	$products = wc_get_products(
		array(
			'status'   => 'publish',
			'limit'    => 4,
			'featured' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		)
	);

	if ( count( $products ) < 2 ) {
		$products = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 4,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
	}

	$products = array_values(
		array_filter(
			$products,
			static function ( $product ): bool {
				return $product instanceof WC_Product && $product->get_image_id();
			}
		)
	);

	set_transient(
		'famma_home_hero',
		array_map(
			static function ( WC_Product $product ): int {
				return $product->get_id();
			},
			$products
		),
		FAMMA_CHILD_HOME_TTL
	);

	return $products;
}

/**
 * Texte de l'accueil saisi dans FAMMA → Pages, dans la langue de la page.
 *
 * Sans famma-core, la chaîne traduite du thème prend le relais : l'accueil
 * garde ses textes actuels. Avec famma-core, une valeur vidée dans
 * l'administration renvoie une chaîne vide, et le bloc concerné disparaît.
 *
 * @param string $key      Clé du champ (Home_Content::schema()).
 * @param string $fallback Texte utilisé si famma-core est inactif.
 * @return string
 */
function famma_child_home_text( string $key, string $fallback ): string {
	if ( ! class_exists( '\Famma\Core\Home_Content' ) ) {
		return $fallback;
	}

	return \Famma\Core\Home_Content::text( $key );
}

/**
 * Le héros : mot-symbole, slogan, avantages, appel à l'action.
 *
 * Le carrousel n'apparaît qu'à partir de deux visuels. Avec un seul produit —
 * ou aucun — le héros reste un panneau fixe : des flèches et des points qui ne
 * mènent nulle part sont un mécanisme qui ment sur ce qu'il y a à voir.
 *
 * @return void
 */
function famma_child_home_hero(): void {
	$products = famma_child_home_hero_products();
	$slides   = count( $products );
	$style    = famma_child_home_hero_style();
	$shop_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' );

	$perks = array(
		array(
			'icon'  => 'card',
			'title' => famma_child_home_text( 'hero_perk_1_title', __( 'Paiement à la livraison', 'famma-child' ) ),
			// En derja, le titre traduit dit déjà la même chose : pas de doublon.
			'sub'   => famma_child_is_derja() ? '' : famma_child_home_text( 'hero_perk_1_sub', 'خلص كي توصل' ),
		),
		array(
			'icon'  => 'truck',
			'title' => famma_child_home_text( 'hero_perk_2_title', __( 'Livraison offerte', 'famma-child' ) ),
			'sub'   => famma_child_home_text( 'hero_perk_2_sub', __( 'partout en Tunisie', 'famma-child' ) ),
		),
		array(
			'icon'  => 'user',
			'title' => famma_child_home_text( 'hero_perk_3_title', __( 'Commande sans compte', 'famma-child' ) ),
			'sub'   => famma_child_home_text( 'hero_perk_3_sub', __( 'nom, téléphone, adresse', 'famma-child' ) ),
		),
	);
	$perks = array_filter(
		$perks,
		static function ( array $perk ): bool {
			return '' !== $perk['title'];
		}
	);

	$title  = famma_child_home_text( 'hero_title', __( 'Il y a toujours quelque chose de nouveau.', 'famma-child' ) );
	$slogan = explode( ' ', famma_child_home_text( 'hero_slogan', 'فمّا ديما حاجة جديدة' ), 2 );
	$lead   = famma_child_home_text( 'hero_lead', __( 'FAMMA choisit des produits pratiques et utiles, livrés partout en Tunisie et payés à la livraison.', 'famma-child' ) );
	$cta    = famma_child_home_text( 'hero_cta', __( 'Découvrir la boutique', 'famma-child' ) );
	?>
	<section class="famma-hero2 famma-hero2--<?php echo esc_attr( $style ); ?><?php echo $slides > 1 ? ' has-carousel' : ''; ?>">
		<div class="famma-hero2__text">
			<?php
			/*
			 * Le mot-symbole porte le `<h1>` de la page.
			 *
			 * Constaté au rendu : après le retrait du bloc héros de l'éditeur,
			 * l'accueil se retrouvait avec **zéro** `<h1>` — le titre du thème
			 * étant lui aussi détaché sur cette page (voir
			 * famma_child_remove_front_page_hero). Une page d'accueil sans
			 * titre principal est une régression de référencement et de
			 * navigation au lecteur d'écran.
			 *
			 * « FAMMA » seul ne décrirait pas la page : la baseline française
			 * la complète pour les lecteurs d'écran et les moteurs, sans rien
			 * changer au dessin. C'est le titre que portait l'ancien bloc.
			 *
			 * Le nom est isolé de gauche à droite (`dir="ltr"`) : sur la page
			 * arabe, le « A » animé (inline-block, brique « accueil animé »)
			 * est un objet neutre pour l'algorithme bidirectionnel, que le sens
			 * droite-à-gauche plaçait avant « FAMM » : « AFAMM » en
			 * production le 29/11/2026.
			 */
			?>
			<h1 class="famma-hero2__word"><span class="famma-hero2__brand" dir="ltr">FAMM<span class="famma-hero2__a">A</span></span><?php echo '' !== $title ? '<span class="screen-reader-text"> — ' . esc_html( $title ) . '</span>' : ''; ?></h1>

			<?php if ( '' !== $slogan[0] ) : ?>
			<p class="famma-hero2__slogan" lang="ar" dir="rtl">
				<span class="famma-hero2__rule" aria-hidden="true"></span>
				<span><span class="famma-hero2__ar"><?php echo esc_html( $slogan[0] ); ?></span><?php echo isset( $slogan[1] ) ? ' ' . esc_html( $slogan[1] ) : ''; ?></span>
				<span class="famma-hero2__rule" aria-hidden="true"></span>
			</p>
			<?php endif; ?>

			<?php if ( '' !== $lead ) : ?>
			<p class="famma-hero2__lead">
				<?php echo esc_html( $lead ); ?>
			</p>
			<?php endif; ?>

			<ul class="famma-hero2__perks">
				<?php foreach ( $perks as $perk ) : ?>
					<li class="famma-hero2__perk">
						<?php famma_child_the_icon( $perk['icon'] ); ?>
						<span>
							<span class="famma-hero2__perk-title"><?php echo esc_html( $perk['title'] ); ?></span>
							<?php if ( '' !== $perk['sub'] ) : ?>
								<span class="famma-hero2__perk-sub"<?php echo ! famma_child_is_derja() && preg_match( '/\p{Arabic}/u', $perk['sub'] ) ? ' lang="ar" dir="rtl"' : ''; ?>>
									<?php echo esc_html( $perk['sub'] ); ?>
								</span>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php if ( '' !== $cta ) : ?>
			<a class="famma-hero2__cta" href="<?php echo esc_url( (string) $shop_url ); ?>">
				<span><?php echo esc_html( $cta ); ?></span>
				<span class="famma-hero2__cta-sep" aria-hidden="true"></span>
				<svg class="famma-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h13M13 6l6 6-6 6"/></svg>
			</a>
			<?php endif; ?>
		</div>

		<?php if ( $slides > 0 && 'classic' !== $style ) : ?>
			<?php famma_child_home_hero_media( $style, $products ); ?>
		<?php elseif ( $slides > 0 ) : ?>
			<div class="famma-hero2__media">
				<span class="famma-hero2__disc" aria-hidden="true"></span>
				<span class="famma-hero2__base" aria-hidden="true"></span>

				<div class="famma-hero2__slides"<?php echo $slides > 1 ? ' data-famma-hero' : ''; ?>>
					<?php foreach ( $products as $index => $product ) : ?>
						<a
							class="famma-hero2__slide<?php echo 0 === $index ? ' is-active' : ''; ?>"
							href="<?php echo esc_url( (string) $product->get_permalink() ); ?>"
							<?php echo 0 === $index ? '' : 'aria-hidden="true" tabindex="-1"'; ?>
						>
							<?php echo famma_child_home_hero_image( $product, $index ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- échappé par famma_child_kses_image(). ?>
							<span class="screen-reader-text"><?php echo esc_html( $product->get_name() ); ?></span>
						</a>
					<?php endforeach; ?>
				</div>

				<?php if ( $slides > 1 ) : ?>
					<div class="famma-hero2__dots" role="tablist" aria-label="<?php esc_attr_e( 'Visuels', 'famma-child' ); ?>">
						<?php for ( $i = 0; $i < $slides; $i++ ) : ?>
							<button
								type="button"
								class="famma-hero2__dot<?php echo 0 === $i ? ' is-active' : ''; ?>"
								data-famma-hero-dot="<?php echo esc_attr( (string) $i ); ?>"
								aria-selected="<?php echo 0 === $i ? 'true' : 'false'; ?>"
								role="tab"
							>
								<span class="screen-reader-text">
									<?php
									printf(
										/* translators: %d: numéro du visuel. */
										esc_html__( 'Visuel %d', 'famma-child' ),
										(int) $i + 1
									);
									?>
								</span>
							</button>
						<?php endfor; ?>
					</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</section>
	<?php
}

/**
 * Photo d'un rayon, en grand dans sa carte.
 *
 * La photo occupe toute la largeur de la carte (≈ 170 px sur bureau, ≈ 30 %
 * de l'écran sur téléphone) : la taille `thumbnail` (150 px) serait floue sur
 * un écran Retina. On demande donc `medium` — jamais recadrée par WordPress,
 * contrairement à `woocommerce_thumbnail` qui suit le réglage de recadrage de
 * WooCommerce ; la photo du rayon est carrée et le CSS la recadre de toute
 * façon (`object-fit: cover`). Le `sizes` dit la vraie largeur affichée
 * (carte moins ses marges, 3 colonnes sur téléphone, 6 au-delà de 800 px) :
 * le navigateur choisit dans le `srcset` l'image juste assez grande — la
 * 300 px sur un iPhone, au lieu de la 600 px qu'annoncerait `30vw`. Section
 * sous la ligne de flottaison : chargement différé, sans priorité haute.
 * `alt` vide : le nom du rayon est écrit juste sous la photo.
 *
 * @param int $thumb_id Identifiant de la pièce jointe (miniature du rayon).
 * @return string Balise <img>, ou chaîne vide si la pièce jointe n'existe plus.
 */
function famma_child_home_cat_photo( int $thumb_id ): string {
	return wp_get_attachment_image(
		$thumb_id,
		'medium',
		false,
		array(
			'alt'     => '',
			'class'   => 'famma-cats__photo',
			'sizes'   => '(min-width: 1240px) 170px, (min-width: 800px) calc(16.67vw - 40px), calc(33.33vw - 40px)',
			'loading' => 'lazy',
		)
	);
}

/**
 * Carrousel des rayons du catalogue.
 *
 * Source : `famma_child_product_categories()`, la meme que la colonne de
 * filtres et que le sous-menu « Categories » de l'en-tete. La section listait
 * auparavant les termes non vides tries par nombre de produits : elle affichait
 * donc « Sans rayon » — le fourre-tout de WooCommerce — et cachait les rayons
 * encore sans produit, alors que ce sont justement ceux qu'un catalogue jeune a
 * besoin de montrer. Aucune categorie n'est creee ni suggeree ; la section
 * disparait si le catalogue n'en a aucune.
 *
 * Le carrousel est un defilement natif : la piste glisse au doigt sans
 * JavaScript, et `carousel.js` n'ajoute que les fleches, uniquement quand la
 * piste depasse vraiment. Les fleches sont donc `hidden` cote serveur — une
 * commande qui ne commande rien est pire que pas de commande.
 *
 * @return void
 */
function famma_child_home_categories(): void {
	if ( ! taxonomy_exists( 'product_cat' ) ) {
		return;
	}

	$terms = famma_child_product_categories();

	if ( array() === $terms ) {
		return;
	}
	?>
	<section class="famma-home__section">
		<?php famma_child_home_title( __( 'Parcourez nos catégories', 'famma-child' ) ); ?>

		<div class="famma-cats" data-famma-carousel>
			<button
				class="famma-cats__nav famma-cats__nav--prev"
				type="button"
				data-famma-carousel-prev
				hidden
			>
				<?php famma_child_the_icon( 'chevron', 'famma-cats__nav-icon' ); ?>
				<span class="screen-reader-text"><?php esc_html_e( 'Catégories précédentes', 'famma-child' ); ?></span>
			</button>

			<?php
			/*
			 * Photos calculées avant la piste : si au moins un rayon en a une, la
			 * piste le dit (`--photos`) et les rayons sans photo prennent le même
			 * cadre carré, étoile au centre — sinon leurs noms ne seraient pas à
			 * la même hauteur que ceux des rayons voisins.
			 */
			$famma_photos = array();
			foreach ( $terms as $term ) {
				$thumb_id                       = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
				$famma_photos[ $term->term_id ] = $thumb_id > 0 ? famma_child_home_cat_photo( $thumb_id ) : '';
			}
			$famma_track_class = array() !== array_filter( $famma_photos ) ? 'famma-cats__track famma-cats__track--photos' : 'famma-cats__track';
			?>
			<ul class="<?php echo esc_attr( $famma_track_class ); ?>" data-famma-carousel-track>
				<?php
				foreach ( $terms as $term ) :
					$famma_photo = $famma_photos[ $term->term_id ];
					?>
					<li class="famma-cats__item">
						<a class="<?php echo esc_attr( '' !== $famma_photo ? 'famma-cats__card famma-cats__card--photo' : 'famma-cats__card' ); ?>" href="<?php echo esc_url( famma_child_product_category_url( $term->slug ) ); ?>">
							<span class="famma-cats__media">
								<?php
								$famma_icon = '' !== $famma_photo ? '' : famma_child_home_cat_icon( (int) $term->term_id );
								if ( '' !== $famma_photo ) :
									?>
									<?php echo $famma_photo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- balise <img> construite et échappée par wp_get_attachment_image(). ?>
								<?php elseif ( '' !== $famma_icon ) : ?>
									<span class="famma-cats__mark famma-cats__mark--icon" aria-hidden="true"><?php echo $famma_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG constant de famma-core, filtré par wp_kses. ?></span>
								<?php else : ?>
									<span class="famma-cats__mark" aria-hidden="true">
										<svg viewBox="0 0 24 24" fill="currentColor" focusable="false"><path d="M12 2.6l2.9 5.9 6.5.9-4.7 4.6 1.1 6.4L12 17.4 6.2 20.4l1.1-6.4L2.6 9.4l6.5-.9z"/></svg>
									</span>
								<?php endif; ?>
							</span>
							<span class="famma-cats__name"><?php echo esc_html( $term->name ); ?></span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>

			<button
				class="famma-cats__nav famma-cats__nav--next"
				type="button"
				data-famma-carousel-next
				hidden
			>
				<?php famma_child_the_icon( 'chevron', 'famma-cats__nav-icon' ); ?>
				<span class="screen-reader-text"><?php esc_html_e( 'Catégories suivantes', 'famma-child' ); ?></span>
			</button>
		</div>
	</section>
	<?php
}

/**
 * « Nos nouveautés » — les derniers produits publiés.
 *
 * Rend la même carte que la boutique, via `wc_get_template_part( 'content',
 * 'product' )` : deux balisages de carte finiraient par diverger au premier
 * ajustement.
 *
 * @return void
 */
function famma_child_home_new_products(): void {
	if ( ! function_exists( 'wc_get_products' ) ) {
		return;
	}

	$ids = get_transient( 'famma_home_new' );

	if ( ! is_array( $ids ) ) {
		$products = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 5,
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'ids',
			)
		);

		$ids = is_array( $products ) ? $products : array();
		set_transient( 'famma_home_new', $ids, FAMMA_CHILD_HOME_TTL );
	}

	if ( array() === $ids ) {
		return;
	}

	$query = new WP_Query(
		array(
			'post_type'           => 'product',
			'post__in'            => $ids,
			'orderby'             => 'post__in',
			'posts_per_page'      => count( $ids ),
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		)
	);

	if ( ! $query->have_posts() ) {
		return;
	}
	?>
	<section class="famma-home__section">
		<?php famma_child_home_title( __( 'Nos nouveautés', 'famma-child' ) ); ?>

		<div class="famma-home__grid woocommerce">
			<ul class="products famma-cards">
				<?php
				while ( $query->have_posts() ) :
					$query->the_post();
					wc_get_template_part( 'content', 'product' );
				endwhile;
				?>
			</ul>
		</div>
	</section>
	<?php
	wp_reset_postdata();
}

/**
 * « Pourquoi choisir FAMMA ? »
 *
 * Quatre affirmations vérifiables dans le code de la boutique, pas des
 * promesses : le paiement n'est encaissé qu'au statut « livré », la livraison
 * est offerte sur les 24 gouvernorats, le checkout ne demande pas de compte.
 * La quatrième ligne n'existe que si un numéro WhatsApp est configuré.
 *
 * @return void
 */
function famma_child_home_why(): void {
	$heading = famma_child_home_text( 'why_title', __( 'Pourquoi choisir FAMMA ?', 'famma-child' ) );

	if ( '' === $heading ) {
		return;
	}

	$items = array(
		array(
			'icon'  => 'card',
			'title' => famma_child_home_text( 'why_1_title', __( 'Vous payez à la réception', 'famma-child' ) ),
			'text'  => famma_child_home_text( 'why_1_text', __( 'La commande n\'est réglée qu\'une fois livrée, en espèces, au livreur.', 'famma-child' ) ),
		),
		array(
			'icon'  => 'truck',
			'title' => famma_child_home_text( 'why_2_title', __( 'Livraison offerte', 'famma-child' ) ),
			'text'  => famma_child_home_text( 'why_2_text', __( 'Partout en Tunisie, dans les 24 gouvernorats, sans frais ajoutés.', 'famma-child' ) ),
		),
		array(
			'icon'  => 'user',
			'title' => famma_child_home_text( 'why_3_title', __( 'Commande sans compte', 'famma-child' ) ),
			'text'  => famma_child_home_text( 'why_3_text', __( 'Nom, téléphone, adresse. Aucun mot de passe à créer.', 'famma-child' ) ),
		),
	);

	if ( '' !== famma_child_whatsapp_number() ) {
		$items[] = array(
			'icon'  => 'chat',
			'title' => famma_child_home_text( 'why_4_title', __( 'Une équipe joignable', 'famma-child' ) ),
			'text'  => famma_child_home_text( 'why_4_text', __( 'Vos questions trouvent une réponse sur WhatsApp, avant comme après la commande.', 'famma-child' ) ),
		);
	}

	$items = array_filter(
		$items,
		static function ( array $item ): bool {
			return '' !== $item['title'];
		}
	);

	if ( ! $items ) {
		return;
	}
	?>
	<section class="famma-home__section">
		<?php famma_child_home_title( $heading ); ?>

		<ul class="famma-why">
			<?php foreach ( $items as $item ) : ?>
				<li class="famma-why__item">
					<span class="famma-why__mark"><?php famma_child_the_icon( $item['icon'] ); ?></span>
					<span class="famma-why__text">
						<span class="famma-why__title"><?php echo esc_html( $item['title'] ); ?></span>
						<?php echo '' !== $item['text'] ? '<span class="famma-why__sub">' . esc_html( $item['text'] ) . "</span>\n" : "\n"; ?>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
	<?php
}

/**
 * Agrégat des avis de la boutique.
 *
 * @return array{count: int, average: float}
 */
function famma_child_home_review_stats(): array {
	$cached = get_transient( 'famma_home_reviews' );

	if ( is_array( $cached ) && isset( $cached['count'], $cached['average'] ) ) {
		return array(
			'count'   => (int) $cached['count'],
			'average' => (float) $cached['average'],
		);
	}

	$ratings = get_comments(
		array(
			'post_type' => 'product',
			'status'    => 'approve',
			'parent'    => 0,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- requete lourde assumee : resultat mis en cache par transient (FAMMA_CHILD_HOME_TTL) et purge a chaque nouvel avis.
			'meta_key'  => 'rating',
			'fields'    => 'ids',
			'number'    => 500,
		)
	);

	$count = is_array( $ratings ) ? count( $ratings ) : 0;
	$sum   = 0;

	foreach ( (array) $ratings as $comment_id ) {
		$sum += (int) get_comment_meta( (int) $comment_id, 'rating', true );
	}

	$stats = array(
		'count'   => $count,
		'average' => $count > 0 ? round( $sum / $count, 1 ) : 0.0,
	);

	set_transient( 'famma_home_reviews', $stats, FAMMA_CHILD_HOME_TTL );

	return $stats;
}

/*
 * La section « Ils nous font confiance » vit dans inc/home-social.php, avec la
 * newsletter : ses textes sont désormais réglables dans FAMMA → Pages.
 */

/**
 * Vide les agrégats de l'accueil dès qu'un produit ou un avis change.
 *
 * Sans cette purge, un produit mis en ligne pourrait rester invisible un quart
 * d'heure — le pire moment pour un propriétaire qui vient de publier sa
 * première fiche et rafraîchit son accueil.
 *
 * @return void
 */
function famma_child_home_flush_cache(): void {
	delete_transient( 'famma_home_hero' );
	delete_transient( 'famma_home_new' );
	delete_transient( 'famma_home_reviews' );
}
add_action( 'save_post_product', 'famma_child_home_flush_cache' );
add_action( 'deleted_post', 'famma_child_home_flush_cache' );
add_action( 'woocommerce_new_product', 'famma_child_home_flush_cache' );
add_action( 'woocommerce_update_product', 'famma_child_home_flush_cache' );
add_action( 'comment_post', 'famma_child_home_flush_cache' );
add_action( 'edit_comment', 'famma_child_home_flush_cache' );
add_action( 'wp_set_comment_status', 'famma_child_home_flush_cache' );

/**
 * Masque le bloc « Les premiers produits arrivent » dès qu'un produit existe.
 *
 * Ce bloc (`famma-soon`, posé par scripts/create-homepage.php) annonce un
 * catalogue fermé ; affiché sous 16 produits en vente, il faisait croire que
 * la boutique n'était pas ouverte (audit du 23/09, UX-10). Il reste dans le
 * contenu de la page, modifiable depuis l'éditeur, et réapparaît de lui-même
 * si le catalogue redevient vide.
 *
 * @param string               $content Rendu du bloc.
 * @param array<string, mixed> $block   Bloc analysé.
 * @return string
 */
function famma_child_hide_soon_block( $content, $block ) {
	if ( ! is_front_page() || 'core/group' !== ( $block['blockName'] ?? '' ) ) {
		return $content;
	}

	$classes = explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) );

	if ( ! in_array( 'famma-soon', $classes, true ) ) {
		return $content;
	}

	return (int) wp_count_posts( 'product' )->publish > 0 ? '' : $content;
}
add_filter( 'render_block', 'famma_child_hide_soon_block', 10, 2 );
