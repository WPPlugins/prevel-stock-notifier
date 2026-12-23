<?php
/**
 * Abonelik modeli — kayıt, doğrulama, skorlama, yaşam döngüsü.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Subscription {

	/* Durumlar */
	const BEKLIYOR   = 'bekliyor';
	const KUYRUKTA   = 'kuyrukta';
	const GONDERILDI = 'gonderildi';
	const DONUSTU    = 'donustu';
	const IPTAL      = 'iptal';
	const HATA       = 'hata';
	const ONAY       = 'onay'; // Double opt-in: waiting for the email confirmation click.

	/**
	 * Yeni takip kaydı oluşturur (ya da mevcut kaydı tazeler).
	 *
	 * Mükerrer kayıt DB'de UNIQUE(urun_id, varyasyon_id, eposta) ile engellenir.
	 * Aynı kişi tekrar kaydolursa hata vermek yerine kaydı GÜNCELLERİZ: daha önce
	 * telefon vermemişse ekleriz, "iptal" ettiyse yeniden aktifleştiririz. Kullanıcı
	 * açısından "zaten kayıtlısınız" demek yerine sessizce doğru şeyi yapmak daha iyi.
	 *
	 * @param array $veri {
	 *     @type int    $urun_id       Zorunlu.
	 *     @type int    $varyasyon_id  0 = ürünün tamamı.
	 *     @type string $eposta        Zorunlu.
	 *     @type string $telefon       Ham girdi; geçersizse sessizce boş bırakılır.
	 *     @type bool   $wa_izin       WhatsApp onayı.
	 *     @type bool   $kvkk          KVKK onayı (zorunlu).
	 * }
	 * @return array|WP_Error ['id'=>int,'token'=>string,'yeni'=>bool]
	 */
	public static function kaydet( array $veri ) {
		global $wpdb;

		$urun_id      = absint( $veri['urun_id'] ?? 0 );
		$varyasyon_id = absint( $veri['varyasyon_id'] ?? 0 );
		$eposta_ham   = trim( (string) ( $veri['eposta'] ?? '' ) );
		$eposta       = sanitize_email( $eposta_ham );
		$telefon_ham  = (string) ( $veri['telefon'] ?? '' );
		$ulke         = strtoupper( sanitize_key( (string) ( $veri['ulke'] ?? '' ) ) );
		$wa_izin      = ! empty( $veri['wa_izin'] );
		$kvkk         = ! empty( $veri['kvkk'] );

		/*
		 * Ham girdiye bakılır: sanitize_email( "bozuk@" ) boş metin döndürür ve
		 * kontrol ham girdiye değil temizlenmiş değere yapılırsa müşteri
		 * "adres girin" uyarısı alır — oysa girmişti, biçimi hatalıydı.
		 */
		if ( '' !== $eposta_ham && ( ! $eposta || ! is_email( $eposta ) ) ) {
			return new WP_Error( 'eposta', __( 'Enter a valid email address.', 'prevel-stock-notifier' ) );
		}

		if ( ! $kvkk ) {
			return new WP_Error( 'kvkk', __( 'You must tick the consent box to continue.', 'prevel-stock-notifier' ) );
		}

		$urun = wc_get_product( $varyasyon_id ? $varyasyon_id : $urun_id );

		if ( ! $urun ) {
			return new WP_Error( 'urun', __( 'Product not found.', 'prevel-stock-notifier' ) );
		}

		// Stokta olan bir ürüne takip kaydı anlamsız — kullanıcıyı doğru yere yönlendir.
		if ( $urun->is_in_stock() ) {
			return new WP_Error( 'stokta', __( 'This product is in stock right now. You can order it directly.', 'prevel-stock-notifier' ) );
		}

		$telefon = PREVELSTOCK_Phone::e164( $telefon_ham, $ulke );

		/*
		 * A number that was typed but is not valid is not swallowed silently: the customer expects the
		 * notification there. The extension that collects the number checks it first and shows its own
		 * message; this is the last line of defence for direct callers.
		 */
		if ( false === $telefon ) {
			if ( '' !== trim( $telefon_ham ) ) {
				return new WP_Error( 'telefon', __( 'Enter a valid phone number, including the country code.', 'prevel-stock-notifier' ) );
			}

			$telefon = '';
			$wa_izin = false; // No number, no consent for it.
		}

		// One address we can notify is enough.
		if ( ! $eposta && ! $telefon ) {
			/**
			 * Message shown when the form has no contact detail. An extension that adds another
			 * channel (a phone number) changes it to name both.
			 *
			 * @param string $mesaj Message.
			 */
			return new WP_Error( 'iletisim', (string) apply_filters( 'prevelstock_contact_required_message', __( 'Enter a valid email address.', 'prevel-stock-notifier' ) ) );
		}

		$sinir = self::ip_limiti_asildi();

		if ( is_wp_error( $sinir ) ) {
			return $sinir;
		}

		$tablo = PREVELSTOCK_Database::abone_tablo();

		/*
		 * The existing alert is looked up by EVERY identity given: email first, then phone.
		 *
		 * Before 0.17.0 only the email was used when one was given. A customer who first subscribed
		 * with only a phone number and later with email + the same phone was not found, the INSERT hit
		 * the unique (product, variation, phone) key and they saw "could not save your request".
		 */
		$mevcut         = null;
		$telefon_satiri = null;

		if ( $eposta ) {
			$mevcut = $wpdb->get_row( $wpdb->prepare( "SELECT id, token, durum FROM {$tablo} WHERE urun_id = %d AND varyasyon_id = %d AND eposta = %s", $urun_id, $varyasyon_id, $eposta ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		if ( '' !== $telefon ) {
			$telefon_satiri = $wpdb->get_row( $wpdb->prepare( "SELECT id, token, durum FROM {$tablo} WHERE urun_id = %d AND varyasyon_id = %d AND telefon = %s", $urun_id, $varyasyon_id, $telefon ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		if ( ! $mevcut ) {
			$mevcut = $telefon_satiri;
		}

		$simdi      = current_time( 'mysql' );
		$onay_gerek = self::onay_gerekli( $eposta );

		if ( $mevcut ) {
			/*
			 * A confirmed alert stays confirmed when the customer subscribes again; an unconfirmed one
			 * stays unconfirmed and gets a fresh confirmation email.
			 */
			$yeni_durum = ( $onay_gerek && self::ONAY === $mevcut->durum ) ? self::ONAY : self::BEKLIYOR;

			$guncelle = array(
				'durum'      => $yeni_durum,
				'kvkk_surum' => PREVELSTOCK_Settings::kvkk_surumu(),
				'kvkk_ip'    => self::ip(),
				'kvkk_tarih' => $simdi,
				'dil'        => self::dil( $veri ),
				'hata'       => '',
			);

			/*
			 * Phone: only overwritten when a number was given (an empty field must not erase it), and
			 * not when the same number already belongs to a SEPARATE alert of this product (that row
			 * would make the update fail on the unique key; it keeps the number).
			 */
			if ( '' !== $telefon && ( ! $telefon_satiri || (int) $telefon_satiri->id === (int) $mevcut->id ) ) {
				$guncelle['telefon'] = $telefon;
				$guncelle['wa_izin'] = $wa_izin ? 1 : 0;
			}

			// Aynısı e-posta için: telefonla kaydolan müşteri sonradan mail eklerse.
			if ( '' !== $eposta ) {
				$guncelle['eposta'] = $eposta;
			}

			$wpdb->update( $tablo, $guncelle, array( 'id' => $mevcut->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			self::skoru_tazele( (int) $mevcut->id );

			if ( self::ONAY === $yeni_durum ) {
				PREVELSTOCK_Email::onay_gonder( (int) $mevcut->id );
			}

			return array(
				'id'    => (int) $mevcut->id,
				'token' => $mevcut->token,
				'yeni'  => false,
				'onay'  => self::ONAY === $yeni_durum,
			);
		}

		$token = PREVELSTOCK_Database::token_uret();

		$satir = array(
			'urun_id'        => $urun_id,
			'varyasyon_id'   => $varyasyon_id,
			'varyant_etiket' => self::varyant_etiketi( $urun, $varyasyon_id ),
			'kullanici_id'   => get_current_user_id(),
			// Boş metin değil NULL — benzersiz indeks birden fazla NULL'a izin verir.
			'eposta'         => '' !== $eposta ? $eposta : null,
			'telefon'        => '' !== $telefon ? $telefon : null,
			'wa_izin'        => $wa_izin ? 1 : 0,
			'kvkk_surum'     => PREVELSTOCK_Settings::kvkk_surumu(),
			'kvkk_ip'        => self::ip(),
			'kvkk_tarih'     => $simdi,
			'dil'            => self::dil( $veri ),
			'durum'          => $onay_gerek ? self::ONAY : self::BEKLIYOR,
			'token'          => $token,
			'skor'           => 0,
			'olusturma'      => $simdi,
		);

		$ok = $wpdb->insert( $tablo, $satir ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( ! $ok ) {
			return new WP_Error( 'kayit', __( 'Could not save your request, please try again.', 'prevel-stock-notifier' ) );
		}

		$id = (int) $wpdb->insert_id;

		self::skoru_tazele( $id );

		/**
		 * Yeni takip kaydı oluştu.
		 *
		 * @param int   $id    Kayıt kimliği.
		 * @param array $satir Kayıt verisi.
		 */
		do_action( 'prevelstock_abonelik_olustu', $id, $satir );

		if ( $onay_gerek ) {
			PREVELSTOCK_Email::onay_gonder( $id );
		}

		return array(
			'id'    => $id,
			'token' => $token,
			'yeni'  => true,
			'onay'  => $onay_gerek,
		);
	}

	/**
	 * Whether a new email alert has to be confirmed (double opt-in).
	 *
	 * Not needed when no email was given (phone-only alerts rely on the consent box) or when a
	 * logged-in customer uses their own account address, which WordPress already verified.
	 *
	 * @param string $eposta Email given in the form.
	 * @return bool
	 */
	private static function onay_gerekli( $eposta ) {
		if ( '' === (string) $eposta || ! PREVELSTOCK_Settings::acik( 'cift_onay' ) ) {
			return false;
		}

		if ( is_user_logged_in() && 0 === strcasecmp( wp_get_current_user()->user_email, $eposta ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Language of the page the customer subscribed on (WordPress locale such as de_DE).
	 *
	 * Sent by the storefront script, because an AJAX request does not always carry the
	 * language of a WPML/Polylang page. Notifications are later written in this language.
	 *
	 * @param array $veri Request data.
	 * @return string
	 */
	private static function dil( $veri ) {
		$dil = isset( $veri['dil'] ) ? (string) $veri['dil'] : '';

		if ( ! preg_match( '/^[a-z]{2,3}(_[A-Za-z0-9]{2,8}){0,2}$/', $dil ) ) {
			$dil = determine_locale();
		}

		return substr( $dil, 0, 20 );
	}

	/**
	 * Confirms a double opt-in alert.
	 *
	 * @param object $kayit Subscriber row.
	 * @return bool True when the alert was waiting for confirmation and is now active.
	 */
	public static function onayla( $kayit ) {
		if ( ! $kayit || self::ONAY !== $kayit->durum ) {
			return false;
		}

		self::durum( (int) $kayit->id, self::BEKLIYOR );
		self::log( (int) $kayit->id, 'sistem', true, __( 'Email address confirmed.', 'prevel-stock-notifier' ) );

		/*
		 * Confirmed while the product is already back in stock: the restock event has passed,
		 * so the alert is queued now instead of waiting for the next one.
		 */
		$hedef = wc_get_product( $kayit->varyasyon_id ? $kayit->varyasyon_id : $kayit->urun_id );

		if ( $hedef && $hedef->is_in_stock() && PREVELSTOCK_Settings::acik( 'otomatik_gonderim' ) ) {
			PREVELSTOCK_Queue::planla( (int) $kayit->urun_id, (int) $kayit->varyasyon_id );
		}

		return true;
	}

	/**
	 * Varyasyon için okunabilir etiket üretir: "Beden XL", "Beden XL, Renk Siyah".
	 *
	 * Etiketi kayıt anında saklıyoruz; varyasyon sonradan silinse bile panelde
	 * ve bildirimde ne takip edildiği görünsün diye.
	 *
	 * @param WC_Product $urun         Ürün ya da varyasyon nesnesi.
	 * @param int        $varyasyon_id Varyasyon kimliği (0 ise boş döner).
	 * @return string
	 */
	private static function varyant_etiketi( $urun, $varyasyon_id ) {
		if ( ! $varyasyon_id || ! is_a( $urun, 'WC_Product_Variation' ) ) {
			return '';
		}

		/*
		 * "Size: M, Colour: Red". WooCommerce's own formatter reads the attribute names from the
		 * parent product, so custom (non-taxonomy) attributes keep their name as typed. Before 2.0.0
		 * the name was looked up without the product and custom attributes showed their slug ("size M").
		 */
		$etiket = wp_strip_all_tags( wc_get_formatted_variation( $urun, true, true, false ) );

		return mb_substr( trim( preg_replace( '/\s+/', ' ', $etiket ) ), 0, 120 );
	}

	/**
	 * Variation label for screens: read from the product now (so rows saved before 2.0.0 show the
	 * same label as new ones), or the stored one when the variation no longer exists.
	 *
	 * @param object $k Row with varyasyon_id and varyant_etiket.
	 * @return string
	 */
	public static function varyant_etiketi_goster( $k ) {
		static $onbellek = array();

		$id = isset( $k->varyasyon_id ) ? (int) $k->varyasyon_id : 0;

		if ( ! $id ) {
			return '';
		}

		if ( ! isset( $onbellek[ $id ] ) ) {
			$urun            = wc_get_product( $id );
			$onbellek[ $id ] = $urun ? self::varyant_etiketi( $urun, $id ) : '';
		}

		return '' !== $onbellek[ $id ] ? $onbellek[ $id ] : (string) ( $k->varyant_etiket ?? '' );
	}

	/**
	 * Visitor IP, for the consent record and the per-IP rate limit.
	 *
	 * REMOTE_ADDR is the only value the client cannot forge, so it is the only one read by default.
	 * Forwarded headers (CF-Connecting-IP, X-Real-IP, X-Forwarded-For) can be sent by anyone; a proxy
	 * that passed them through unchanged would let a script dodge the rate limit and write any
	 * address into the consent record. They are read only when the site owner says the proxy in
	 * front of the site sets them, by returning true from the prevelstock_trust_proxy_headers filter.
	 *
	 * Behind a proxy on the server itself (REMOTE_ADDR is a private or loopback address for every
	 * visitor), the per-IP limit cannot tell visitors apart and is not applied; see ip_limiti_asildi().
	 *
	 * @return string
	 */
	private static function ip() {
		$uzak = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$uzak = filter_var( $uzak, FILTER_VALIDATE_IP ) ? $uzak : '';

		/**
		 * Whether forwarded IP headers (CF-Connecting-IP, X-Real-IP, X-Forwarded-For) are read.
		 * Return true only when a proxy you control sets them and drops the ones the visitor sent.
		 *
		 * @param bool   $guven Default false: only REMOTE_ADDR is used.
		 * @param string $uzak  REMOTE_ADDR.
		 */
		$guven = (bool) apply_filters( 'prevelstock_trust_proxy_headers', false, $uzak );

		if ( $guven ) {
			$adaylar = array();

			foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $baslik ) {
				if ( ! empty( $_SERVER[ $baslik ] ) ) {
					$zincir    = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $baslik ] ) ) );
					$adaylar[] = trim( (string) current( $zincir ) );
				}
			}

			foreach ( $adaylar as $aday ) {
				if ( filter_var( $aday, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					return substr( $aday, 0, 45 );
				}
			}
		}

		return substr( $uzak, 0, 45 );
	}

	/**
	 * Kaydın skorunu hesaplar ve yazar.
	 *
	 * Skor YALNIZCA stok kıt olduğunda (stok < bekleyen kişi) sıralama için
	 * kullanılır. Stok bolsa herkese aynı anda gönderilir ve skorun hükmü yoktur.
	 *
	 * Bileşenler bilinçli olarak az ve açıklanabilir tutulmuştur; panelde her
	 * kaydın skoru gerekçesiyle gösterilebilsin diye.
	 *
	 * @param int $id Kayıt kimliği.
	 * @return int Hesaplanan skor.
	 */
	public static function skoru_tazele( $id ) {
		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();
		$k     = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tablo} WHERE id = %d", $id ) ); // phpcs:ignore

		if ( ! $k ) {
			return 0;
		}

		$skor = 0;

		// Kanıtlı alıcı: daha önce sipariş vermiş.
		if ( self::daha_once_siparis_verdi( $k->eposta, $k->kullanici_id, $k->telefon ) ) {
			$skor += 3;
		}

		// Tazelik: yeni kaydolan daha sıcak.
		$gun = ( time() - strtotime( $k->olusturma ) ) / DAY_IN_SECONDS;

		if ( $gun <= 7 ) {
			$skor += 2;
		} elseif ( $gun <= 30 ) {
			$skor += 1;
		}

		// Ulaşılabilirlik: e-postanın yanında onaylı bir telefon numarası da var.
		if ( $k->telefon && $k->wa_izin ) {
			$skor += 2;
		}

		// Yüksek niyet: aynı üründe birden fazla varyasyon takip ediyor.
		$varyant_sayisi = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tablo} WHERE urun_id = %d AND eposta = %s AND durum IN (%s, %s)", // phpcs:ignore
				$k->urun_id,
				$k->eposta,
				self::BEKLIYOR,
				self::KUYRUKTA
			)
		);

		if ( $varyant_sayisi > 1 ) {
			$skor += 1;
		}

		// Soğuk: daha önce bildirim aldı ama tıklamadı.
		$tiklamayan = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tablo} WHERE eposta = %s AND gonderim IS NOT NULL AND tiklama IS NULL", // phpcs:ignore
				$k->eposta
			)
		);

		if ( $tiklamayan > 0 ) {
			$skor -= 1;
		}

		/**
		 * Skoru özelleştir.
		 *
		 * @param int    $skor Hesaplanan skor.
		 * @param object $k    Kayıt satırı.
		 */
		$skor = (int) apply_filters( 'prevelstock_score', $skor, $k );

		$wpdb->update( $tablo, array( 'skor' => $skor ), array( 'id' => $id ) ); // phpcs:ignore

		return $skor;
	}

	/**
	 * Bu e-posta/kullanıcı daha önce sipariş vermiş mi.
	 *
	 * wc_get_orders kullanılır; HPOS açık ya da kapalı olsun aynı çalışır.
	 * İstek başına önbelleklenir — bir dalgada aynı e-posta birden çok kez sorulabilir.
	 *
	 * @param string $eposta       E-posta (boş olabilir).
	 * @param int    $kullanici_id Kullanıcı kimliği (0 olabilir).
	 * @param string $telefon      E.164 telefon (boş olabilir).
	 * @return bool
	 */
	private static function daha_once_siparis_verdi( $eposta, $kullanici_id = 0, $telefon = '' ) {
		static $onbellek = array();

		$anahtar = $eposta . '|' . $kullanici_id . '|' . $telefon;

		if ( isset( $onbellek[ $anahtar ] ) ) {
			return $onbellek[ $anahtar ];
		}

		$args = array(
			'limit'  => 1,
			'return' => 'ids',
			'status' => array( 'wc-processing', 'wc-completed' ),
		);

		if ( $kullanici_id ) {
			$args['customer_id'] = $kullanici_id;
		} elseif ( $eposta ) {
			$args['billing_email'] = $eposta;
		} elseif ( $telefon ) {
			/*
			 * E-posta yoksa telefondan bakılır. billing_phone sipariş
			 * kayıtlarında serbest biçimde durduğu için doğrudan sorgulanamaz;
			 * eşleştirmeyi PREVELSTOCK_Orders'ın normalize edilmiş sorgusu yapar.
			 */
			$onbellek[ $anahtar ] = PREVELSTOCK_Orders::telefonla_siparis_var( $telefon );

			return $onbellek[ $anahtar ];
		} else {
			$onbellek[ $anahtar ] = false;

			return false;
		}

		$sonuc = wc_get_orders( $args );

		$onbellek[ $anahtar ] = ! empty( $sonuc );

		return $onbellek[ $anahtar ];
	}

	/**
	 * Aynı IP'den kısa sürede çok sayıda kayıt açılmasını engeller.
	 *
	 * E-posta zorunluluğu kalkınca kayıt eşiği düştü: bir betik rastgele
	 * numaralarla tabloyu şişirebilir. Cloudflare hacimli saldırıyı keser ama
	 * yavaş ve düşük hacimli kötüye kullanımı görmez; bu yüzden uygulama
	 * seviyesinde de basit bir sayaç tutuluyor.
	 *
	 * @return true|WP_Error
	 */
	private static function ip_limiti_asildi() {
		$ip = self::ip();

		/*
		 * A private or loopback address is the proxy on the server, the same for every visitor: a limit
		 * on it would stop all customers of the store after a few alerts. The nonce and the consent box
		 * still apply.
		 */
		if ( ! $ip || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}

		/** Saatte aynı IP'den azami kayıt. 0 = sınırsız. */
		$azami = (int) apply_filters( 'prevelstock_ip_saatlik_limit', 20 );

		if ( $azami <= 0 ) {
			return true;
		}

		$anahtar = 'prevelstock_ip_' . md5( $ip );
		$adet    = (int) get_transient( $anahtar );

		if ( $adet >= $azami ) {
			return new WP_Error(
				'limit',
				__( 'Too many requests from this connection. Please try again later.', 'prevel-stock-notifier' )
			);
		}

		set_transient( $anahtar, $adet + 1, HOUR_IN_SECONDS );

		return true;
	}

	/**
	 * Token ile kayıt getirir.
	 *
	 * @param string $token Token.
	 * @return object|null
	 */
	public static function token_ile( $token ) {
		global $wpdb;

		$token = sanitize_text_field( $token );

		if ( 24 !== strlen( $token ) ) {
			return null;
		}

		$tablo = PREVELSTOCK_Database::abone_tablo();

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tablo} WHERE token = %s", $token ) ); // phpcs:ignore
	}

	/**
	 * Bir ürün/varyasyon için bekleyen kayıt sayısı.
	 *
	 * @param int $urun_id      Ürün kimliği.
	 * @param int $varyasyon_id Varyasyon kimliği.
	 * @return int
	 */
	public static function bekleyen_sayisi( $urun_id, $varyasyon_id = 0 ) {
		global $wpdb;

		$tablo    = PREVELSTOCK_Database::abone_tablo();
		$ulasilir = PREVELSTOCK_Queue::ulasilabilir_sql();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tablo} WHERE urun_id = %d AND varyasyon_id = %d AND durum = %s AND {$ulasilir}", // phpcs:ignore
				$urun_id,
				$varyasyon_id,
				self::BEKLIYOR
			)
		);
	}

	/**
	 * Dalga için sıradaki kayıtları getirir.
	 *
	 * Sıralama: skor DESC, sonra kayıt sırası (eşitlikte ilk kaydolan önce).
	 *
	 * @param int $urun_id      Ürün kimliği.
	 * @param int $varyasyon_id Varyasyon kimliği.
	 * @param int $limit        Azami kayıt.
	 * @return array
	 */
	public static function siradakiler( $urun_id, $varyasyon_id, $limit ) {
		global $wpdb;

		$tablo    = PREVELSTOCK_Database::abone_tablo();
		$limit    = max( 1, (int) $limit );
		$ulasilir = PREVELSTOCK_Queue::ulasilabilir_sql();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix; every value is prepared or cast.
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$tablo}
				 WHERE urun_id = %d AND varyasyon_id = %d AND durum = %s AND {$ulasilir}
				 ORDER BY skor DESC, olusturma ASC, id ASC
				 LIMIT %d", // phpcs:ignore
				$urun_id,
				$varyasyon_id,
				self::BEKLIYOR,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Durum günceller.
	 *
	 * @param int    $id     Kayıt kimliği.
	 * @param string $durum Yeni durum.
	 * @param array  $ek    Ek alanlar.
	 * @return bool
	 */
	public static function durum( $id, $durum, array $ek = array() ) {
		global $wpdb;

		$veri = array_merge( array( 'durum' => $durum ), $ek );

		return (bool) $wpdb->update( PREVELSTOCK_Database::abone_tablo(), $veri, array( 'id' => absint( $id ) ) ); // phpcs:ignore
	}

	/**
	 * Takibi bırakır.
	 *
	 * @param int $id Kayıt kimliği.
	 * @return bool
	 */
	public static function iptal( $id ) {
		$sonuc = self::durum( $id, self::IPTAL );

		if ( $sonuc ) {
			do_action( 'prevelstock_abonelik_iptal', absint( $id ) );
		}

		return $sonuc;
	}

	/**
	 * Bir müşterinin takip listesi (Hesabım sayfası ve tokenli erişim için).
	 *
	 * @param string $eposta       E-posta.
	 * @param int    $kullanici_id Kullanıcı kimliği (0 olabilir).
	 * @return array
	 */
	public static function musteri_takipleri( $eposta, $kullanici_id = 0 ) {
		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();

		if ( $kullanici_id ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix; every value is prepared or cast.
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$tablo}
					 WHERE (kullanici_id = %d OR eposta = %s) AND durum <> %s
					 ORDER BY olusturma DESC", // phpcs:ignore
					$kullanici_id,
					$eposta,
					self::IPTAL
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$tablo} WHERE eposta = %s AND durum <> %s ORDER BY olusturma DESC", // phpcs:ignore
				$eposta,
				self::IPTAL
			)
		);
	}

	/**
	 * Gönderim denemesini loglar.
	 *
	 * @param int    $abone_id Kayıt kimliği.
	 * @param string $kanal    eposta|whatsapp.
	 * @param bool   $basarili Başarılı mı.
	 * @param string $mesaj    Hata ya da bilgi mesajı.
	 * @param string $dis_id   Sağlayıcı mesaj kimliği (WhatsApp wamid vb.).
	 */
	public static function log( $abone_id, $kanal, $basarili, $mesaj = '', $dis_id = '' ) {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			PREVELSTOCK_Database::log_tablo(),
			array(
				'abone_id'  => absint( $abone_id ),
				'kanal'     => substr( $kanal, 0, 20 ),
				'basarili'  => $basarili ? 1 : 0,
				'mesaj'     => mb_substr( (string) $mesaj, 0, 500 ),
				'dis_id'    => substr( (string) $dis_id, 0, 120 ),
				'olusturma' => current_time( 'mysql' ),
			)
		);
	}
}
