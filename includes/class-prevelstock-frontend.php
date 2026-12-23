<?php
/**
 * Ön yüz — buton, modal, zil rozeti, tıklama kaydı, takibi bırakma.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Frontend {

	/** @var bool Buton bu istekte bir kez basıldı mı (mükerrer engeli). */
	private static $buton_basildi = false;

	/** @var bool A shortcode printed a button on a page that is not a product page. */
	private static $kisa_kod = false;

	/** @var bool This request draws the settings preview (no dialog, no storefront script). */
	private static $onizleme = false;

	/** Inline SVG bell (an emoji renders differently on every platform). */
	const ZIL_SVG = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>';

	/**
	 * Kancaları bağla.
	 */
	public static function baslat() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'varliklar' ) );

		/*
		 * Butonun yerleştirileceği çapa TEMA BAĞIMSIZ seçilmiştir.
		 *
		 * woocommerce_single_product_summary standart kancadır ama her temada
		 * çalışmaz: Flatsome kendi ürün sayfası düzenini kullanır ve bu kancayı
		 * hiç tetiklemez (canlı sitede ölçüldü — 31. öncelik hiç çağrılmadı).
		 *
		 * woocommerce_get_stock_html filtresi ise hem basit hem varyasyonlu
		 * üründe, "Stokta yok" metni basılırken mutlaka çalışır. Butonu tam o
		 * metnin altına koyuyoruz: müşterinin zaten baktığı yer.
		 *
		 * Standart kanca yedek olarak duruyor; iki yerde birden basılmasın diye
		 * $buton_basildi bayrağıyla korunuyor.
		 */
		add_filter( 'woocommerce_get_stock_html', array( __CLASS__, 'stok_metnine_ekle' ), 20, 2 );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'buton' ), 31 );

		// Modal, sayfada bir kez.
		add_action( 'wp_footer', array( __CLASS__, 'modal' ) );

		// AJAX (üye ve misafir).
		add_action( 'wp_ajax_prevelstock_subscribe', array( __CLASS__, 'ajax_kaydol' ) );
		add_action( 'wp_ajax_nopriv_prevelstock_subscribe', array( __CLASS__, 'ajax_kaydol' ) );

		// Önbellekten gelen bayat nonce'ı tazelemek için (bkz. ajax_kaydol).
		add_action( 'wp_ajax_prevelstock_nonce', array( __CLASS__, 'ajax_nonce' ) );
		add_action( 'wp_ajax_nopriv_prevelstock_nonce', array( __CLASS__, 'ajax_nonce' ) );

		// Bildirim bağlantısından gelen tıklama + takibi bırakma.
		add_action( 'template_redirect', array( __CLASS__, 'tiklama_kaydet' ) );
		add_action( 'template_redirect', array( __CLASS__, 'birakma_istegi' ) );

		// Takip şeridi (bildirimden gelindiyse ürün sayfasının üstünde).
		add_action( 'woocommerce_before_single_product', array( __CLASS__, 'takip_seridi' ) );

		// Double opt-in confirmation link.
		add_action( 'template_redirect', array( __CLASS__, 'onay_istegi' ) );

		// [prevel_stock_notifier id="123"] for page builders and custom templates.
		add_shortcode( 'prevel_stock_notifier', array( __CLASS__, 'kisa_kod' ) );

		// Live preview on the settings screen: a bare page drawn with the theme's own styles.
		// Before _wp_admin_bar_init (template_redirect, 0): the preview has no admin bar.
		add_action( 'template_redirect', array( __CLASS__, 'onizleme' ), -1 );

		// WP Rocket "Delay JavaScript execution" would leave the button dead until the first scroll.
		add_filter( 'rocket_delay_js_exclusions', array( __CLASS__, 'rocket_muafiyet' ) );
	}

	/**
	 * Keeps the storefront script out of WP Rocket's delayed JavaScript.
	 *
	 * @param array $liste Exclusions.
	 * @return array
	 */
	public static function rocket_muafiyet( $liste ) {
		$liste   = (array) $liste;
		$liste[] = 'prevel-stock-notifier/assets/js/frontend.js';
		$liste[] = 'prevelStock';
		$liste[] = 'jquery-core';

		return $liste;
	}

	/**
	 * Shortcode: the back-in-stock button for a product (only while it is out of stock).
	 *
	 * @param array $atts {id: product id; defaults to the current product}.
	 * @return string
	 */
	public static function kisa_kod( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'prevel_stock_notifier' );
		$id   = absint( $atts['id'] );

		if ( ! $id ) {
			global $product;
			$id = $product instanceof WC_Product ? $product->get_id() : (int) get_the_ID();
		}

		$urun = $id ? wc_get_product( $id ) : false;

		if ( ! $urun || ! PREVELSTOCK_Settings::acik( 'aktif' ) || $urun->is_in_stock() || $urun->is_type( 'variable' ) ) {
			return '';
		}

		self::$kisa_kod = true;
		self::varliklari_yukle();

		$urun_id      = $urun->is_type( 'variation' ) ? $urun->get_parent_id() : $urun->get_id();
		$varyasyon_id = $urun->is_type( 'variation' ) ? $urun->get_id() : 0;

		return self::buton_html( $urun_id, $varyasyon_id );
	}

	/**
	 * Settings preview: a bare page with the theme's styles, our button and the form box.
	 *
	 * Drawn on the storefront (not in the admin), so the theme's and WooCommerce's own stylesheets
	 * style it exactly as on a product page. The settings screen sends unsaved changes with
	 * postMessage; assets/js/onizleme.js applies them. Only for users who may change the settings.
	 */
	public static function onizleme() {
		if ( ! isset( $_GET['prevelstock_onizleme'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The value is the nonce, checked below.
			return;
		}

		$nonce = sanitize_key( wp_unslash( $_GET['prevelstock_onizleme'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked on the next line.
		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( $nonce, 'prevelstock_onizleme' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view this page.', 'prevel-stock-notifier' ), '', array( 'response' => 403 ) );
		}

		self::$onizleme = true;
		show_admin_bar( false );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );

		add_action(
			'wp_enqueue_scripts',
			function () {
				self::varliklari_yukle();
				wp_enqueue_script( 'prevelstock-onizleme', PREVELSTOCK_URL . 'assets/js/onizleme.js', array(), PREVELSTOCK_VERSION, true );
				wp_add_inline_script(
					'prevelstock-onizleme',
					'window.prevelStockOnizleme = ' . wp_json_encode(
						array(
							'koken' => self::koken( admin_url() ),
							'zil'   => self::ZIL_SVG,
						)
					) . ';',
					'before'
				);
			},
			20
		);
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
		<?php wp_head(); ?>
</head>
<body <?php body_class( array( 'woocommerce', 'woocommerce-page', 'single-product', 'prevelstock-onizleme' ) ); ?>>
<div class="prevelstock-onizleme-alan woocommerce">
	<div class="product">
		<div class="summary entry-summary">
			<p class="stock out-of-stock"><?php esc_html_e( 'Out of stock', 'prevel-stock-notifier' ); ?></p>
			<?php echo self::buton_html( 0, 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in buton_html(); wp_kses_post would strip the SVG. ?>
			<div class="prevelstock-onizleme-kutu">
				<?php self::kutu(); ?>
			</div>
		</div>
	</div>
</div>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Scheme, host and port of an address (postMessage origin).
	 *
	 * @param string $adres URL.
	 * @return string
	 */
	public static function koken( $adres ) {
		$p = wp_parse_url( $adres );

		if ( empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return '';
		}

		return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/**
	 * Eklenti bu sayfada çalışmalı mı.
	 *
	 * @return bool
	 */
	private static function gerekli_mi() {
		return PREVELSTOCK_Settings::acik( 'aktif' ) && ( self::$kisa_kod || is_product() || is_shop() || is_product_taxonomy() );
	}

	/**
	 * CSS/JS.
	 */
	public static function varliklar() {
		if ( ! self::gerekli_mi() ) {
			return;
		}

		self::varliklari_yukle();
	}

	/**
	 * Enqueues the storefront CSS/JS once.
	 */
	private static function varliklari_yukle() {
		if ( wp_script_is( 'prevelstock', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_style(
			'prevelstock',
			PREVELSTOCK_URL . 'assets/css/frontend.css',
			array(),
			PREVELSTOCK_VERSION
		);

		/*
		 * Design settings become CSS variables. With no colour chosen nothing is printed and the theme's
		 * button styles win (Quality Standard § 13).
		 */
		$stil = self::tasarim()['stil'];
		if ( '' !== $stil ) {
			wp_add_inline_style( 'prevelstock', $stil );
		}

		if ( self::$onizleme ) {
			return;
		}

		wp_enqueue_script(
			'prevelstock',
			PREVELSTOCK_URL . 'assets/js/frontend.js',
			array( 'jquery' ),
			PREVELSTOCK_VERSION,
			true
		);

		/*
		 * wp_localize_script sayısal ve mantıksal değerleri METNE çevirir
		 * (marka notu, bkz. 04-Prevel/CLAUDE.md tuzaklar bölümü).
		 * wp_add_inline_script + wp_json_encode tipleri olduğu gibi korur.
		 */
		$yapilandirma = array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'prevelstock' ),
			'zil'       => PREVELSTOCK_Settings::acik( 'zil_aktif' ),
			'butonHtml' => self::buton_html( 0, 0 ),
			'duzen'     => 'satir' === PREVELSTOCK_Settings::al( 'form_duzen' ) ? 'satir' : 'acilir',
			'dil'       => determine_locale(),
			'metin'     => array(
				'baslik'           => PREVELSTOCK_Settings::metin( 'modal_baslik' ),
				'buton'            => PREVELSTOCK_Settings::metin( 'buton_metin' ),
				'gonder'           => PREVELSTOCK_Settings::metin( 'form_gonder_metin' ),
				'gonderiliyor'     => __( 'Saving…', 'prevel-stock-notifier' ),
				'iletisim_gerekli' => (string) apply_filters( 'prevelstock_contact_required_message', __( 'Enter a valid email address.', 'prevel-stock-notifier' ) ),
				'onay_gerekli'     => __( 'Please tick the consent box to continue.', 'prevel-stock-notifier' ),
				'hata'             => __( 'Something went wrong. Please try again.', 'prevel-stock-notifier' ),
				'baglanti'         => __( 'Connection error. Please try again.', 'prevel-stock-notifier' ),
				'yenile'           => __( 'Something went wrong. Please reload the page.', 'prevel-stock-notifier' ),
			),
			'kullanici' => array(
				'eposta' => is_user_logged_in() ? wp_get_current_user()->user_email : '',
			),
		);

		/**
		 * Storefront script settings (window.prevelStock). An extension adds its own texts and
		 * values here; its script can listen to the prevelstock:acildi and prevelstock:dogrula events.
		 *
		 * @param array $yapilandirma Settings.
		 */
		$yapilandirma = (array) apply_filters( 'prevelstock_frontend_config', $yapilandirma );

		wp_add_inline_script(
			'prevelstock',
			'window.prevelStock = ' . wp_json_encode( $yapilandirma ) . ';',
			'before'
		);
	}

	/**
	 * Storefront design from the settings (Quality Standard § 13).
	 *
	 * No colour chosen: the button and the submit button wear the theme's own button classes, like
	 * WooCommerce's add-to-cart button, and no CSS variable is printed. A colour chosen: our own look,
	 * coloured through CSS variables. Corner and size are classes, so the stylesheet holds every value.
	 *
	 * @return array {buton: string[] button classes, gonder: string[] submit classes, kutu: string[] form box classes, degiskenler: array CSS variables, stil: string CSS}
	 */
	public static function tasarim() {
		$a     = PREVELSTOCK_Settings::tumu();
		$ortak = array();
		$kutu  = array( 'prevelstock-modal' );
		$deg   = array();

		$zemin = (string) sanitize_hex_color( (string) $a['buton_zemin'] );

		if ( '' !== $zemin ) {
			$yazi  = (string) sanitize_hex_color( (string) $a['buton_yazi'] );
			$hover = (string) sanitize_hex_color( (string) $a['buton_zemin_hover'] );

			$deg['--prevelstock-btn-bg']       = $zemin;
			$deg['--prevelstock-btn-fg']       = '' !== $yazi ? $yazi : self::okunur_renk( $zemin );
			$deg['--prevelstock-btn-bg-hover'] = '' !== $hover ? $hover : self::koyulastir( $zemin );
			$ortak[]                           = 'prevelstock-renk';
		} else {
			$ortak = array( 'button', 'alt', 'wp-element-button' );
		}

		$kose = (string) $a['buton_kose_tipi'];
		if ( in_array( $kose, array( 'kare', 'hafif', 'yuvarlak' ), true ) ) {
			$ortak[] = 'prevelstock-kose-' . $kose;
			$kutu[]  = 'prevelstock-kose-' . $kose;
		}

		$buton = array_merge( array( 'prevelstock-btn' ), $ortak );
		$boyut = (string) $a['buton_boyut'];
		if ( in_array( $boyut, array( 'kucuk', 'orta', 'buyuk' ), true ) ) {
			$buton[] = 'prevelstock-boyut-' . $boyut;
		}

		if ( 'evet' !== $a['buton_tam_genislik'] ) {
			$deg['--prevelstock-btn-width'] = 'auto';
		}

		$sinif = array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', (string) $a['tasarim_sinif'] ) ) );

		$tasarim = array(
			'buton'       => array_merge( $buton, $sinif ),
			'gonder'      => array_merge( array( 'prevelstock-gonder' ), $ortak ),
			'kutu'        => array_merge( $kutu, $sinif ),
			'degiskenler' => $deg,
		);

		/**
		 * Storefront design: classes of the button, the submit button and the form box, and the CSS
		 * variables printed for them. An extension adds its own classes and variables here; the
		 * settings of this plugin stay as they are.
		 *
		 * @param array $tasarim {buton: string[], gonder: string[], kutu: string[], degiskenler: array name => value}.
		 * @param array $a       All settings.
		 */
		$tasarim = (array) apply_filters( 'prevelstock_design', $tasarim, $a );

		$stil = '';
		foreach ( (array) ( $tasarim['degiskenler'] ?? array() ) as $ad => $deger ) {
			if ( preg_match( '/^--prevelstock-[a-z0-9-]+$/', (string) $ad ) && preg_match( '/^[#a-zA-Z0-9.,%() -]+$/', (string) $deger ) ) {
				$stil .= $ad . ':' . $deger . ';';
			}
		}
		$tasarim['stil'] = '' !== $stil ? ':root{' . $stil . '}' : '';

		return $tasarim;
	}

	/**
	 * Black or white, whichever reads better on the colour.
	 *
	 * @param string $renk #rrggbb.
	 * @return string
	 */
	public static function okunur_renk( $renk ) {
		return self::kontrast( $renk, '#ffffff' ) >= self::kontrast( $renk, '#1d1d1f' ) ? '#ffffff' : '#1d1d1f';
	}

	/**
	 * The colour 12% darker (hover).
	 *
	 * @param string $renk #rrggbb.
	 * @return string
	 */
	public static function koyulastir( $renk ) {
		$k = sscanf( $renk, '#%02x%02x%02x' );

		return sprintf( '#%02x%02x%02x', (int) round( $k[0] * 0.88 ), (int) round( $k[1] * 0.88 ), (int) round( $k[2] * 0.88 ) );
	}

	/**
	 * WCAG contrast ratio of two colours (1 to 21).
	 *
	 * @param string $a #rrggbb.
	 * @param string $b #rrggbb.
	 * @return float
	 */
	public static function kontrast( $a, $b ) {
		$parlaklik = function ( $renk ) {
			$agirlik = array( 0.2126, 0.7152, 0.0722 );
			$l       = 0;
			foreach ( sscanf( $renk, '#%02x%02x%02x' ) as $i => $kanal ) {
				$c  = $kanal / 255;
				$l += $agirlik[ $i ] * ( $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
			}
			return $l;
		};

		$x = $parlaklik( $a );
		$y = $parlaklik( $b );

		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}

	/**
	 * "Stokta yok" metninin altına butonu ekler (birincil çapa).
	 *
	 * @param string     $html  Stok durumu HTML'i.
	 * @param WC_Product $urun  Ürün.
	 * @return string
	 */
	public static function stok_metnine_ekle( $html, $urun ) {
		if ( ! is_product() || self::$buton_basildi ) {
			return $html;
		}

		if ( ! PREVELSTOCK_Settings::acik( 'aktif' ) || ! $urun instanceof WC_Product ) {
			return $html;
		}

		/*
		 * WooCommerce also runs this filter for every variation (the availability text in the variation
		 * data). A variation gets its button from the script when it is chosen, with the product and the
		 * variation id; a button here would carry the variation id as the product id and show twice.
		 */
		if ( $urun->is_in_stock() || $urun->is_type( 'variation' ) ) {
			return $html;
		}

		self::$buton_basildi = true;

		return $html . self::buton_html( $urun->get_id(), 0 );
	}

	/**
	 * Standart tema kancası (yedek çapa).
	 */
	public static function buton() {
		global $product;

		if ( self::$buton_basildi || ! PREVELSTOCK_Settings::acik( 'aktif' ) || ! $product instanceof WC_Product ) {
			return;
		}

		if ( $product->is_in_stock() ) {
			return;
		}

		self::$buton_basildi = true;

		echo self::buton_html( $product->get_id(), 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in buton_html(); wp_kses_post would strip the SVG.
	}

	/**
	 * Buton HTML'i.
	 *
	 * @param int $urun_id      Ürün kimliği.
	 * @param int $varyasyon_id Varyasyon kimliği.
	 * @return string
	 */
	private static function buton_html( $urun_id, $varyasyon_id = 0 ) {
		$zil = PREVELSTOCK_Settings::acik( 'buton_zil' )
			? '<span class="prevelstock-bell-ikon">' . self::ZIL_SVG . '</span>'
			: '';

		$alt = trim( PREVELSTOCK_Settings::metin( 'buton_alt_metin' ) );
		$alt = ( '-' === $alt || ! PREVELSTOCK_Settings::acik( 'buton_alt_goster' ) ) ? '' : $alt; // A hyphen also hides the line.

		return sprintf(
			'<button type="button" class="%s" data-urun="%d" data-varyasyon="%d">%s<span class="prevelstock-btn-metin">%s</span></button>%s',
			esc_attr( implode( ' ', self::tasarim()['buton'] ) ),
			(int) $urun_id,
			(int) $varyasyon_id,
			$zil,
			esc_html( PREVELSTOCK_Settings::metin( 'buton_metin' ) ),
			'' !== $alt ? '<p class="prevelstock-not">' . esc_html( $alt ) . '</p>' : ''
		);
	}

	/**
	 * Modal iskeleti (sayfada bir kez, gizli). With the inline layout the script moves the box onto the
	 * product page; the dialog then never opens.
	 */
	public static function modal() {
		if ( self::$onizleme || ! self::gerekli_mi() ) {
			return;
		}
		?>
		<div class="prevelstock-katman" id="prevelstock-katman" aria-hidden="true">
			<?php self::kutu(); ?>
		</div>
		<?php
	}

	/**
	 * The form box: the dialog, the inline form and the settings preview draw the same HTML.
	 */
	private static function kutu() {
		$kvkk    = PREVELSTOCK_Settings::metin( 'kvkk_metin' );
		$tasarim = self::tasarim();
		?>
			<div class="<?php echo esc_attr( implode( ' ', $tasarim['kutu'] ) ); ?>" role="dialog" aria-modal="true" aria-labelledby="prevelstock-baslik">
				<button type="button" class="prevelstock-kapat" aria-label="<?php esc_attr_e( 'Close', 'prevel-stock-notifier' ); ?>">&times;</button>

				<h3 id="prevelstock-baslik"><?php echo esc_html( PREVELSTOCK_Settings::metin( 'modal_baslik' ) ); ?></h3>
				<p class="prevelstock-urun"></p>

				<?php
				/**
				 * Inside the dialog, above the form (for example a line naming the channels).
				 */
				do_action( 'prevelstock_form_before' );
				?>

				<form class="prevelstock-form" novalidate>
					<input type="hidden" name="urun_id" value="0">
					<input type="hidden" name="varyasyon_id" value="0">

					<p class="prevelstock-alan">
						<label for="prevelstock-eposta"><?php esc_html_e( 'Email', 'prevel-stock-notifier' ); ?></label>
						<input type="email" id="prevelstock-eposta" name="eposta" autocomplete="email">
					</p>

					<?php
					/**
					 * More contact fields after the email field. Fields marked data-prevelstock-ek are sent
					 * with the form; one marked data-prevelstock-iletisim also counts as a contact detail,
					 * so the email address is then no longer required on its own.
					 */
					do_action( 'prevelstock_form_fields' );
					?>

					<label class="prevelstock-onay">
						<input type="checkbox" name="kvkk" value="1">
						<span>
						<?php
						// A link to the privacy policy is allowed in the consent text.
						echo wp_kses(
							$kvkk,
							array(
								'a' => array(
									'href'   => true,
									'target' => true,
									'rel'    => true,
								),
							)
						);
						?>
						</span>
					</label>

					<p class="prevelstock-uyari" role="alert"></p>

					<button type="submit" class="<?php echo esc_attr( implode( ' ', $tasarim['gonder'] ) ); ?>"><?php echo esc_html( PREVELSTOCK_Settings::metin( 'form_gonder_metin' ) ); ?></button>
				</form>

				<div class="prevelstock-basarili" hidden>
					<p class="prevelstock-basarili-metin"></p>
				</div>
			</div>
		<?php
	}

	/**
	 * AJAX: taze nonce verir.
	 *
	 * Yalnızca bir nonce üretir; hiçbir veri okumaz/yazmaz. Bu uç noktanın
	 * kendisi korunamaz (korunsaydı bayat nonce sorununu çözmezdi); kayıt
	 * uç noktasının asıl koruması IP hız sınırı ve KVKK onayıdır.
	 */
	public static function ajax_nonce() {
		wp_send_json_success( array( 'nonce' => wp_create_nonce( 'prevelstock' ) ) );
	}

	/**
	 * AJAX: takip kaydı.
	 */
	public static function ajax_kaydol() {
		/*
		 * Nonce doğrulaması ÖLÜMCÜL DEĞİL.
		 *
		 * Sayfa önbelleği (WP Rocket) 24 saat, WP nonce ömrü de 24 saat.
		 * Bir sayfa tick'in ortasında önbelleğe alınırsa, ömrünün son
		 * saatlerinde ÖLÜ nonce ile servis edilir. Varsayılan davranışta
		 * check_ajax_referer "-1" basıp die() eder: müşteri düğmeye basar,
		 * hiçbir şey olmaz, hata bile görünmez — sessiz kayıp.
		 *
		 * Bu yüzden hatayı yapılandırılmış döndürüyoruz; ön yüz taze nonce
		 * alıp isteği bir kez tekrarlıyor.
		 */
		if ( ! check_ajax_referer( 'prevelstock', 'nonce', false ) ) {
			wp_send_json_error(
				array(
					'kod'     => 'nonce',
					'message' => __( 'Your session has expired. Please try again.', 'prevel-stock-notifier' ),
				),
				403
			);
		}

		if ( ! PREVELSTOCK_Settings::acik( 'aktif' ) ) {
			wp_send_json_error( array( 'message' => __( 'The notification system is currently disabled.', 'prevel-stock-notifier' ) ) );
		}

		$veri = array(
			'urun_id'      => absint( $_POST['urun_id'] ?? 0 ),
			'varyasyon_id' => absint( $_POST['varyasyon_id'] ?? 0 ),
			'eposta'       => sanitize_text_field( wp_unslash( $_POST['eposta'] ?? '' ) ),
			'dil'          => sanitize_text_field( wp_unslash( $_POST['dil'] ?? '' ) ),
			'kvkk'         => ! empty( $_POST['kvkk'] ),
		);

		/**
		 * The alert about to be saved from the storefront form (nonce already checked). An extension
		 * that added form fields reads them here; returning a WP_Error stops the request with its message.
		 *
		 * @param array $veri Data for PREVELSTOCK_Subscription::kaydet().
		 */
		$veri = apply_filters( 'prevelstock_subscription_request', $veri );

		$sonuc = is_wp_error( $veri ) ? $veri : PREVELSTOCK_Subscription::kaydet( (array) $veri );

		if ( is_wp_error( $sonuc ) ) {
			wp_send_json_error( array( 'message' => $sonuc->get_error_message() ) );
		}

		if ( ! empty( $sonuc['onay'] ) ) {
			$mesaj = __( 'Almost done: we have sent you an email. Click the link in it to confirm your alert.', 'prevel-stock-notifier' );
		} elseif ( $sonuc['yeni'] ) {
			$mesaj = __( 'You are on the list. We will let you know as soon as it is back in stock.', 'prevel-stock-notifier' );
		} else {
			$mesaj = __( 'You are already on the list. Your details have been updated.', 'prevel-stock-notifier' );
		}

		wp_send_json_success( array( 'message' => $mesaj ) );
	}

	/**
	 * Bildirim bağlantısından gelen tıklamayı kaydeder.
	 *
	 * İlk tıklama yeterli; sonraki tıklamalar üzerine yazmaz ki "ilk tepki
	 * süresi" ölçülebilsin.
	 *
	 * The link is in the notification sent to one customer and opens without a login, so the alert's
	 * token (24 random characters) is the proof; it only stamps the time of the first click.
	 */
	public static function tiklama_kaydet() {
		if ( empty( $_GET['takip'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$kayit = PREVELSTOCK_Subscription::token_ile( wp_unslash( $_GET['takip'] ) ); // phpcs:ignore

		if ( ! $kayit || $kayit->tiklama ) {
			return;
		}

		$kanal = isset( $_GET['k'] ) ? substr( sanitize_key( wp_unslash( $_GET['k'] ) ), 0, 10 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$kanal = '' !== $kanal ? $kanal : 'mail';

		PREVELSTOCK_Subscription::durum(
			$kayit->id,
			$kayit->durum,
			array(
				'tiklama'       => current_time( 'mysql' ),
				'tiklama_kanal' => $kanal,
			)
		);
	}

	/**
	 * Takibi bırakma onay sayfası (GET isteğinde gösterilir).
	 *
	 * @param bool   $gecerli Token bir kayda karşılık geliyor mu.
	 * @param string $token   Kaydın token'ı (formun nonce'u buna bağlanır).
	 */
	private static function birakma_onayi( $gecerli, $token = '' ) {
		if ( ! $gecerli ) {
			wp_die(
				esc_html__( 'The link is invalid or this alert has already been cancelled.', 'prevel-stock-notifier' ),
				esc_html__( 'Alert cancelled', 'prevel-stock-notifier' ),
				array(
					'response'  => 200,
					'back_link' => true,
				)
			);
		}

		$form = sprintf(
			'<form method="post" style="margin-top:18px"><input type="hidden" name="prevelstock_onay" value="1">'
			. '<input type="hidden" name="_wpnonce" value="%s">'
			. '<button type="submit" style="background:#1d1d1f;color:#fff;border:0;border-radius:6px;padding:12px 22px;font-size:15px;font-weight:700;cursor:pointer">%s</button></form>',
			esc_attr( wp_create_nonce( 'prevelstock_birak_' . $token ) ),
			esc_html__( 'Yes, stop notifying me', 'prevel-stock-notifier' )
		);

		wp_die(
			esc_html__( 'Do you want to stop receiving notifications for this product?', 'prevel-stock-notifier' ) . wp_kses(
				$form,
				array(
					'form'   => array(
						'method' => true,
						'style'  => true,
					),
					'input'  => array(
						'type'  => true,
						'name'  => true,
						'value' => true,
					),
					'button' => array(
						'type'  => true,
						'style' => true,
					),
				)
			),
			esc_html__( 'Stop notifications', 'prevel-stock-notifier' ),
			array(
				'response'  => 200,
				'back_link' => true,
			)
		);
	}

	/**
	 * Bildirimden gelindiyse ürün sayfasının üstünde şerit gösterir.
	 *
	 * Bu şerit, WhatsApp mesajından çıkış yolunu da sağlar — Meta şablonlarında
	 * ikinci bir URL butonuna izin verilmediği için "takibi bırak" burada durur.
	 */
	public static function takip_seridi() {
		if ( empty( $_GET['takip'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$kayit = PREVELSTOCK_Subscription::token_ile( wp_unslash( $_GET['takip'] ) ); // phpcs:ignore

		if ( ! $kayit ) {
			return;
		}

		/*
		 * Takip bırakıldıysa şerit gösterilmez.
		 *
		 * Bağlantıdaki token silinmediği için müşteri "Takibi bırak" dedikten
		 * sonra geri tuşuyla ürün sayfasına dönünce şerit hâlâ görünüyordu ve
		 * "bırakmadı mı?" izlenimi veriyordu.
		 */
		if ( PREVELSTOCK_Subscription::IPTAL === $kayit->durum ) {
			return;
		}

		printf(
			'<div class="prevelstock-serit">%s <a href="%s">%s</a></div>',
			esc_html__( 'You were following this product. It is back in stock.', 'prevel-stock-notifier' ),
			esc_url( PREVELSTOCK_Link::birak( $kayit ) ),
			esc_html__( 'Stop following', 'prevel-stock-notifier' )
		);
	}

	/**
	 * Takibi bırakma isteği (e-posta bağlantısı, List-Unsubscribe ve şerit).
	 *
	 * The request comes from a link in an email, usually from a visitor who is not logged in, so the
	 * alert's own token (24 random characters, sent only to that customer) is the proof: without it
	 * nothing is read or changed. The confirmation page form also carries a nonce; the one-click
	 * List-Unsubscribe-Post of mail apps (RFC 8058) cannot carry one and is checked by the token alone.
	 */
	public static function birakma_istegi() {
		if ( empty( $_GET['prevelstock_unsub'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$token = sanitize_text_field( wp_unslash( $_GET['prevelstock_unsub'] ) ); // phpcs:ignore
		$kayit = PREVELSTOCK_Subscription::token_ile( $token );

		/*
		 * İPTAL YALNIZCA POST İLE YAPILIR.
		 *
		 * Kurumsal mail tarayıcıları (Outlook Safe Links, antivirüs ağ geçitleri)
		 * e-postadaki bağlantıları müşteri tıklamadan ÖNCE açar. GET isteğinde
		 * anında iptal edilseydi müşteri hiçbir şey yapmadan takipten çıkar ve
		 * bunu asla öğrenmezdi.
		 *
		 * POST iki yoldan gelir: Gmail/Outlook'un kendi "abonelikten çık"
		 * düğmesi (List-Unsubscribe-Post) ve aşağıdaki onay sayfası. İkisi de
		 * gerçek kullanıcı eylemidir.
		 */
		if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			self::birakma_onayi( (bool) $kayit, $token );
			exit;
		}

		$formdan = ! empty( $_POST['prevelstock_onay'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next lines.

		// The confirmation page form: its nonce must match, otherwise the page is shown again.
		if ( $formdan && ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'prevelstock_birak_' . $token ) ) ) {
			wp_die(
				esc_html__( 'This page has expired. Reload and try again.', 'prevel-stock-notifier' ),
				esc_html__( 'Stop notifications', 'prevel-stock-notifier' ),
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		$basarili = $kayit ? PREVELSTOCK_Subscription::iptal( $kayit->id ) : false;

		// List-Unsubscribe-Post gövde beklemez; 200 dönmek doğru davranıştır.
		if ( ! $formdan ) {
			status_header( 200 );
			exit;
		}

		wp_die(
			$basarili
				? esc_html__( 'Done. You will no longer receive notifications for this product.', 'prevel-stock-notifier' )
				: esc_html__( 'The link is invalid or this alert has already been cancelled.', 'prevel-stock-notifier' ),
			esc_html__( 'Alert cancelled', 'prevel-stock-notifier' ),
			array(
				'response'  => 200,
				'back_link' => true,
			)
		);
	}

	/**
	 * Double opt-in confirmation (link in the confirmation email).
	 *
	 * Confirmation is a GET: unlike unsubscribing, a mail scanner opening the link early only
	 * confirms what the customer asked for a minute ago. The alert's token (24 random characters,
	 * sent only to the address being confirmed) is the proof; a nonce cannot be used in an email.
	 */
	public static function onay_istegi() {
		if ( empty( $_GET['prevelstock_confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$kayit = PREVELSTOCK_Subscription::token_ile( sanitize_text_field( wp_unslash( $_GET['prevelstock_confirm'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $kayit && PREVELSTOCK_Subscription::onayla( $kayit ) ) {
			$mesaj = esc_html__( 'Thank you, your alert is confirmed. We will let you know as soon as the product is back in stock.', 'prevel-stock-notifier' );
		} elseif ( $kayit && PREVELSTOCK_Subscription::IPTAL !== $kayit->durum ) {
			$mesaj = esc_html__( 'This alert is already confirmed.', 'prevel-stock-notifier' );
		} else {
			$mesaj = esc_html__( 'The link is invalid or this alert has already been cancelled.', 'prevel-stock-notifier' );
		}

		if ( $kayit ) {
			$link = get_permalink( $kayit->urun_id );

			if ( $link ) {
				$mesaj .= sprintf( '<p><a href="%s">%s</a></p>', esc_url( $link ), esc_html__( 'Back to the product', 'prevel-stock-notifier' ) );
			}
		}

		wp_die(
			$mesaj, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
			esc_html__( 'Stock alert', 'prevel-stock-notifier' ),
			array( 'response' => 200 )
		);
	}
}
