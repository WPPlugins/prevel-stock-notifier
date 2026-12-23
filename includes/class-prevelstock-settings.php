<?php
/**
 * Settings.
 *
 * All settings live in one option (prevelstock_settings, not autoloaded).
 *
 * CUSTOMER-FACING TEXTS (button, dialog, consent, email) are stored EMPTY by default and fall back to
 * a translatable default at read time. A fresh install therefore speaks the site language out of the
 * box; a text the store owner typed is used as typed and can be translated with WPML String Translation
 * (wpml-config.xml) or Polylang (registered strings). Stores upgraded from 0.16.x keep the texts they saved.
 *
 * SECRETS: the SMTP password can be defined in wp-config.php instead of the database (extensions add
 * their own constants through the prevelstock_constant_settings filter):
 *
 *   define( 'PREVELSTOCK_SMTP_PASS', '...' );
 *
 * A defined constant wins, is shown as "defined in wp-config.php" and is never written to the database.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Settings {

	const OPTION = 'prevelstock_settings';

	/** Polylang string group. */
	const PLL_GRUP = 'Prevel Stock Notifier';

	/** @var array|null In-request cache. */
	private static $onbellek = null;

	/**
	 * Defaults.
	 *
	 * Yes/no settings use 'evet' / 'hayir' (kept from 0.16.x so saved settings stay valid).
	 *
	 * @return array
	 */
	public static function varsayilanlar() {
		$v = array(

			/* General */
			'aktif'                 => 'evet',
			'otomatik_gonderim'     => 'evet',

			/* Wave: only when stock is lower than the number waiting */
			'dalga_katsayi'         => 3,
			'dalga_bekleme_saat'    => 6,

			/* Queue speed (messages per minute) */
			'hiz_eposta'            => 30,

			/* Per-person limits */
			'azami_bildirim'        => 3,
			'kisi_limit_adet'       => 2,
			'kisi_limit_saat'       => 6,

			/* Email */
			'eposta_aktif'          => 'evet',
			'eposta_konu'           => '',
			'eposta_baslik'         => '',
			'eposta_govde'          => '',
			'eposta_buton_metin'    => '',
			'eposta_gonderen_ad'    => '',
			'eposta_gonderen_adres' => '',
			'eposta_buton_renk'     => '',
			'eposta_logo_en'        => 120,
			'smtp_uyari_esigi'      => 50,

			/* Double opt-in (email) */
			'cift_onay'             => 'hayir',

			/* Plugin-specific SMTP */
			'smtp_aktif'            => 'hayir',
			'smtp_host'             => '',
			'smtp_port'             => 587,
			'smtp_guvenlik'         => 'tls',
			'smtp_kullanici'        => '',
			'smtp_sifre'            => '',

			/* Tracking */
			'utm_aktif'             => 'evet',
			'utm_source_mail'       => 'email',
			'utm_medium'            => 'back-in-stock',
			'utm_kampanya_onek'     => 'stock-',

			/* Consent */
			'kvkk_surum'            => '1',
			'kvkk_metin'            => '',

			/* Appearance */
			'zil_aktif'             => 'evet',
			'modal_baslik'          => '',

			/*
			 * Storefront design (Quality Standard § 13). Empty colours and "tema" follow the theme: the button
			 * then wears the theme's own button classes and no CSS variable is printed. See
			 * PREVELSTOCK_Frontend::tasarim().
			 */
			'form_duzen'            => 'acilir',
			'buton_metin'           => '',
			'buton_alt_metin'       => '',
			'form_gonder_metin'     => '',
			'buton_zil'             => 'evet',
			'buton_alt_goster'      => 'evet',
			'buton_zemin'           => '',
			'buton_yazi'            => '',
			'buton_zemin_hover'     => '',
			'buton_kose_tipi'       => 'tema',
			'buton_boyut'           => 'tema',
			'buton_tam_genislik'    => 'evet',
			'tasarim_sinif'         => '',

			/* Lifecycle */
			'veri_sil_kaldirmada'   => 'hayir',
		);

		/**
		 * Settings defaults. Extensions add their own keys here;
		 * a yes/no key must default to 'evet' or 'hayir' so the settings form saves it as a checkbox.
		 *
		 * @param array $v Defaults.
		 */
		return (array) apply_filters( 'prevelstock_settings_defaults', $v );
	}

	/**
	 * Translatable defaults of the customer-facing texts.
	 *
	 * @return array key => text
	 */
	public static function metin_varsayilanlari() {
		$v = array(
			/* translators: {product} is replaced with the product name. Keep the braces. */
			'eposta_konu'        => __( 'Back in stock: {product}', 'prevel-stock-notifier' ),
			'eposta_baslik'      => __( 'It is back in stock', 'prevel-stock-notifier' ),
			/* translators: Email body. Keep the placeholders in braces exactly as they are. */
			'eposta_govde'       => __( "Hi {name},\n\nThe product you asked about is back in stock.\n\n{product_card}\n\n<span class=\"prevelstock-small\">Stock may be limited. Not interested any more? You can stop these alerts {unsubscribe}.</span>", 'prevel-stock-notifier' ),
			'eposta_buton_metin' => __( 'View product', 'prevel-stock-notifier' ),
			'kvkk_metin'         => __( 'I agree to be notified by email when this product is back in stock, and to my email address being processed for this purpose.', 'prevel-stock-notifier' ),
			'modal_baslik'       => __( 'Get notified when it is back', 'prevel-stock-notifier' ),
			'buton_metin'        => __( 'Notify me when available', 'prevel-stock-notifier' ),
			'buton_alt_metin'    => __( 'We will let you know as soon as it is back in stock. Free of charge.', 'prevel-stock-notifier' ),
			'form_gonder_metin'  => __( 'Notify me', 'prevel-stock-notifier' ),
		);

		/**
		 * Translatable defaults of the customer-facing texts. An extension that adds a channel
		 * changes the consent text to name it.
		 *
		 * @param array $v key => text.
		 */
		return (array) apply_filters( 'prevelstock_text_defaults', $v );
	}

	/**
	 * Settings chosen from a list: key => allowed values (the first is the default).
	 *
	 * @return array
	 */
	public static function secenekler() {
		return array(
			'form_duzen'      => array( 'acilir', 'satir' ),
			'buton_kose_tipi' => array( 'tema', 'kare', 'hafif', 'yuvarlak' ),
			'buton_boyut'     => array( 'tema', 'kucuk', 'orta', 'buyuk' ),
		);
	}

	/**
	 * Colour settings: saved as #rrggbb or empty.
	 *
	 * @return array
	 */
	public static function renk_ayarlari() {
		return array( 'buton_zemin', 'buton_yazi', 'buton_zemin_hover', 'eposta_buton_renk' );
	}

	/**
	 * Settings that can be overridden by a wp-config.php constant: key => constant.
	 *
	 * @return array
	 */
	private static function sabit_eslesme() {
		/**
		 * Settings that a wp-config.php constant can override: key => constant name.
		 *
		 * @param array $es Map.
		 */
		return (array) apply_filters( 'prevelstock_constant_settings', array( 'smtp_sifre' => 'PREVELSTOCK_SMTP_PASS' ) );
	}

	/**
	 * Whether a setting is overridden by a wp-config.php constant.
	 *
	 * @param string $anahtar Key.
	 * @return bool
	 */
	public static function sabitle_ezilmis( $anahtar ) {
		$es = self::sabit_eslesme();

		return isset( $es[ $anahtar ] ) && defined( $es[ $anahtar ] ) && '' !== constant( $es[ $anahtar ] );
	}

	/**
	 * The stored option exactly as saved, bypassing WPML/Polylang option translation.
	 *
	 * The settings form and save use this; otherwise an admin working in a second language would save
	 * the translation over the original text.
	 *
	 * @return array
	 */
	/**
	 * Which default consent text is in effect. "eposta": the default names email only. An extension
	 * whose default text names another channel too returns its own id.
	 *
	 * @return string
	 */
	public static function kvkk_varsayilan_kimlik() {
		/**
		 * Id of the default consent text in effect; change it whenever the default text changes.
		 *
		 * @param string $kimlik Id, "eposta" in the free plugin.
		 */
		return (string) apply_filters( 'prevelstock_consent_default_id', 'eposta' );
	}

	/**
	 * Consent text version stored with a new alert.
	 *
	 * A store that keeps the default consent text did not change the text itself, so it cannot know to
	 * raise the version. When the default in effect changes (update from 1.x, or an extension that
	 * adds a channel switched on or off), the version goes up once here; alerts given before keep the old number, so every
	 * alert still tells which text it was given for. A store with its own text raises it by hand.
	 *
	 * @return string
	 */
	public static function kvkk_surumu() {
		$surum  = (string) self::al( 'kvkk_surum' );
		$kimlik = self::kvkk_varsayilan_kimlik();
		$onceki = get_option( 'prevelstock_kvkk_kimlik', null );
		$kendi  = '' !== trim( (string) ( self::ham()['kvkk_metin'] ?? '' ) );

		if ( $onceki === $kimlik ) {
			return $surum;
		}

		if ( null !== $onceki && ! $kendi ) {
			$surum = self::surum_arttir( $surum );
			self::kaydet( array( 'kvkk_surum' => $surum ) );
		}
		update_option( 'prevelstock_kvkk_kimlik', $kimlik, false );

		return $surum;
	}

	/**
	 * Next consent version: the last number goes up by one ("1" → "2", "2024-3" → "2024-4"); a version
	 * without a number gets "-2".
	 *
	 * @param string $surum Version.
	 * @return string
	 */
	public static function surum_arttir( $surum ) {
		$surum = trim( (string) $surum );
		if ( preg_match( '/^(.*?)(\d+)$/', $surum, $m ) ) {
			return $m[1] . ( (int) $m[2] + 1 );
		}

		return ( '' === $surum ? '1' : $surum ) . '-2';
	}

	public static function ham() {
		global $wpdb;

		$deger = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deger = null === $deger ? array() : maybe_unserialize( $deger );

		return is_array( $deger ) ? $deger : array();
	}

	/**
	 * All settings (defaults merged, constants applied).
	 *
	 * @return array
	 */
	public static function tumu() {
		if ( null === self::$onbellek ) {
			$kayitli = get_option( self::OPTION, array() );
			$kayitli = is_array( $kayitli ) ? $kayitli : array();

			self::$onbellek = array_merge( self::varsayilanlar(), $kayitli );

			foreach ( self::sabit_eslesme() as $anahtar => $sabit ) {
				if ( defined( $sabit ) && '' !== constant( $sabit ) ) {
					self::$onbellek[ $anahtar ] = constant( $sabit );
				}
			}
		}

		return self::$onbellek;
	}

	/**
	 * One setting.
	 *
	 * @param string $anahtar    Key.
	 * @param mixed  $varsayilan Fallback.
	 * @return mixed
	 */
	public static function al( $anahtar, $varsayilan = null ) {
		$t = self::tumu();

		return array_key_exists( $anahtar, $t ) ? $t[ $anahtar ] : $varsayilan;
	}

	/**
	 * A customer-facing text: the saved text (translated by Polylang if registered), or the translated default.
	 *
	 * @param string $anahtar Key from metin_varsayilanlari().
	 * @return string
	 */
	public static function metin( $anahtar ) {
		$kayitli = trim( (string) self::al( $anahtar, '' ) );

		if ( '' !== $kayitli ) {
			return function_exists( 'pll__' ) ? (string) pll__( $kayitli ) : $kayitli;
		}

		$v = self::metin_varsayilanlari();

		return isset( $v[ $anahtar ] ) ? (string) $v[ $anahtar ] : '';
	}

	/**
	 * Registers saved customer texts with Polylang (admin_init).
	 */
	public static function polylang_kaydet() {
		if ( ! function_exists( 'pll_register_string' ) ) {
			return;
		}

		$ham = self::ham();

		foreach ( array_keys( self::metin_varsayilanlari() ) as $anahtar ) {
			$metin = trim( (string) ( $ham[ $anahtar ] ?? '' ) );

			if ( '' !== $metin ) {
				$cok_satir = ( false !== strpos( $metin, "\n" ) );
				pll_register_string( 'prevelstock_' . $anahtar, $metin, self::PLL_GRUP, $cok_satir );
			}
		}
	}

	/**
	 * Whether a yes/no setting is on.
	 *
	 * @param string $anahtar Key.
	 * @return bool
	 */
	public static function acik( $anahtar ) {
		return 'evet' === self::al( $anahtar );
	}

	/**
	 * Saves settings (partial arrays are merged into the stored option).
	 *
	 * Keys overridden by a wp-config.php constant are never written.
	 *
	 * @param array $yeni Settings to save.
	 * @return array Full saved settings.
	 */
	public static function kaydet( array $yeni ) {
		$mevcut = self::ham();

		foreach ( array_keys( self::sabit_eslesme() ) as $anahtar ) {
			if ( self::sabitle_ezilmis( $anahtar ) ) {
				unset( $yeni[ $anahtar ] );
			}
		}

		$birlesik = array_merge( $mevcut, $yeni );

		update_option( self::OPTION, $birlesik, false );
		self::$onbellek = null;

		return array_merge( self::varsayilanlar(), $birlesik );
	}

	/**
	 * Clears the in-request cache (tests, after saving).
	 */
	public static function onbellegi_bosalt() {
		self::$onbellek = null;
	}
}
