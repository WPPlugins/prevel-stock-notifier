<?php
/**
 * Veritabanı şeması ve tablo yardımcıları.
 *
 * İki tablo:
 *   {prefix}prevelstock_subscribers  — takip kayıtları (asıl veri)
 *   {prefix}prevelstock_log    — gönderim denemeleri (teşhis, WhatsApp hata kodları)
 *
 * Neden postmeta değil ayrı tablo: bir mağazada stok dışı ürün sayısı binleri
 * bulabilir (ilk kurulumda 1.829), abonelikler onbinlere çıkabilir. postmeta'ya
 * yazmak wp_postmeta'yı şişirir ve "durum=bekliyor olan, şu ürüne ait, skora
 * göre sıralı ilk N kayıt" gibi asıl sorguyu indekssiz bırakır.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Database {

	/** Şema sürümü — arttırılırsa kur() yeniden çalışır (dbDelta ile güvenli). */
	const SEMA_SURUM = '7';

	/**
	 * Abone tablosunun tam adı.
	 *
	 * @return string
	 */
	public static function abone_tablo() {
		global $wpdb;
		return $wpdb->prefix . 'prevelstock_subscribers';
	}

	/**
	 * Log tablosunun tam adı.
	 *
	 * @return string
	 */
	public static function log_tablo() {
		global $wpdb;
		return $wpdb->prefix . 'prevelstock_log';
	}

	/**
	 * Tabloları oluşturur / günceller.
	 */
	public static function kur() {
		global $wpdb;

		$onceki_sema = get_option( 'prevelstock_schema' );

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$abone   = self::abone_tablo();
		$log     = self::log_tablo();

		/*
		 * durum akışı:
		 *   bekliyor   → henüz bildirim gönderilmedi
		 *   kuyrukta   → dalgaya alındı, gönderim işi planlandı
		 *   gonderildi → en az bir kanaldan iletildi
		 *   donustu    → bildirimden sonra sipariş verdi
		 *   iptal      → müşteri takibi bıraktı ya da ürünü zaten satın aldı
		 *   hata       → gönderim kalıcı olarak başarısız
		 *
		 * benzersiz indeks: aynı e-posta aynı ürün+varyasyona iki kez kaydolamaz.
		 * Farklı bedenler ayrı satır (varyasyon_id farklı) → çoklu beden takibi serbest.
		 *
		 * varyasyon_id = 0 → ürünün tamamı takip ediliyor (basit ürün ya da
		 * bütün bedenleri biten varyasyonlu ürün).
		 */
		$sql_abone = "CREATE TABLE {$abone} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			urun_id BIGINT UNSIGNED NOT NULL,
			varyasyon_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			varyant_etiket VARCHAR(120) NOT NULL DEFAULT '',
			kullanici_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			eposta VARCHAR(190) DEFAULT NULL,
			telefon VARCHAR(15) DEFAULT NULL,
			wa_izin TINYINT(1) NOT NULL DEFAULT 0,
			kvkk_surum VARCHAR(32) NOT NULL DEFAULT '',
			kvkk_ip VARCHAR(45) NOT NULL DEFAULT '',
			kvkk_tarih DATETIME NULL DEFAULT NULL,
			dil VARCHAR(20) NOT NULL DEFAULT '',
			durum VARCHAR(20) NOT NULL DEFAULT 'bekliyor',
			token CHAR(24) NOT NULL,
			skor SMALLINT NOT NULL DEFAULT 0,
			olusturma DATETIME NOT NULL,
			gonderim DATETIME NULL DEFAULT NULL,
			gonderim_kanal VARCHAR(20) NOT NULL DEFAULT '',
			bildirim_adedi SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			tiklama DATETIME NULL DEFAULT NULL,
			tiklama_kanal VARCHAR(10) NOT NULL DEFAULT '',
			siparis_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			hata VARCHAR(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY benzersiz_eposta (urun_id, varyasyon_id, eposta),
			UNIQUE KEY benzersiz_telefon (urun_id, varyasyon_id, telefon),
			KEY durum_hedef (durum, urun_id, varyasyon_id),
			KEY sira (durum, skor, olusturma),
			KEY token (token),
			KEY eposta (eposta),
			KEY telefon (telefon),
			KEY kullanici (kullanici_id, durum)
		) {$charset};";

		$sql_log = "CREATE TABLE {$log} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			abone_id BIGINT UNSIGNED NOT NULL,
			kanal VARCHAR(20) NOT NULL,
			basarili TINYINT(1) NOT NULL DEFAULT 0,
			mesaj VARCHAR(500) NOT NULL DEFAULT '',
			dis_id VARCHAR(120) NOT NULL DEFAULT '',
			olusturma DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY abone (abone_id),
			KEY tarih (olusturma)
		) {$charset};";

		dbDelta( $sql_abone );
		dbDelta( $sql_log );

		self::gecis_2( $abone );

		/*
		 * Schema 6 (2.0.0): the UTM campaign prefix became "stock-". A store that already sent links
		 * keeps "stok-", so its analytics campaigns do not split in two.
		 */
		if ( false !== $onceki_sema && version_compare( (string) $onceki_sema, '6', '<' ) && class_exists( 'PREVELSTOCK_Settings' ) && ! array_key_exists( 'utm_kampanya_onek', PREVELSTOCK_Settings::ham() ) ) {
			PREVELSTOCK_Settings::kaydet( array( 'utm_kampanya_onek' => 'stok-' ) );
		}

		/*
		 * Schema 6 (2.0.0): the default consent text of 1.x named email and WhatsApp. Recording that lets
		 * PREVELSTOCK_Settings::kvkk_surumu() raise the consent version when the store now shows the
		 * email-only default, and leave it as it is when an extension shows the same text as before.
		 */
		if ( false !== $onceki_sema && version_compare( (string) $onceki_sema, '6', '<' ) ) {
			add_option( 'prevelstock_kvkk_kimlik', 'eposta-whatsapp', '', false );
		}

		/*
		 * Schema 7 (2.1.0): a new install follows the theme's button. A store updated from an earlier
		 * version keeps the look it had: the old built-in colours and the corner and size it set in
		 * pixels are written as the new settings.
		 */
		if ( false !== $onceki_sema && version_compare( (string) $onceki_sema, '7', '<' ) && class_exists( 'PREVELSTOCK_Settings' ) ) {
			self::gecis_7();
		}

		update_option( 'prevelstock_schema', self::SEMA_SURUM );
	}

	/**
	 * Schema 7: the design of a store that existed before 2.1.0 stays as it was.
	 */
	private static function gecis_7() {
		$ham  = PREVELSTOCK_Settings::ham();
		$yeni = array();

		foreach ( array(
			'buton_zemin'       => '#1d1d1f',
			'buton_yazi'        => '#ffffff',
			'buton_zemin_hover' => '#000000',
		) as $anahtar => $eski ) {
			if ( ! array_key_exists( $anahtar, $ham ) ) {
				$yeni[ $anahtar ] = $eski;
			}
		}

		if ( ! array_key_exists( 'buton_kose_tipi', $ham ) ) {
			$kose                    = isset( $ham['buton_kose'] ) ? (int) $ham['buton_kose'] : 6;
			$yeni['buton_kose_tipi'] = 0 === $kose ? 'kare' : ( $kose > 12 ? 'yuvarlak' : 'hafif' );
		}

		if ( ! array_key_exists( 'buton_boyut', $ham ) ) {
			$boyut               = isset( $ham['buton_yazi_boyut'] ) ? (int) $ham['buton_yazi_boyut'] : 15;
			$yeni['buton_boyut'] = $boyut <= 13 ? 'kucuk' : ( $boyut >= 17 ? 'buyuk' : 'orta' );
		}

		if ( $yeni ) {
			PREVELSTOCK_Settings::kaydet( $yeni );
		}
	}

	/**
	 * Şema 2'ye geçiş: e-posta ARTIK zorunlu değil.
	 *
	 * Müşteri yalnızca WhatsApp numarası da bırakabiliyor. Bunun için:
	 *
	 * 1. Boş metin yerine NULL saklanır. MySQL benzersiz indekste birden
	 *    fazla NULL'a izin verir; boş metne izin vermez. Boş metin kalsaydı
	 *    e-postasız ikinci kayıt "mükerrer" sayılıp reddedilirdi.
	 * 2. Tek benzersiz anahtar yerine iki tane: biri e-postaya, biri
	 *    telefona. Böylece aynı ürüne aynı e-posta / aynı numara iki kez
	 *    kaydolamaz, ama kimliğini diğer kanaldan verenler engellenmez.
	 *
	 * dbDelta indeks değiştiremediği için bu adım elle yapılır.
	 *
	 * @param string $tablo Abone tablosu adı.
	 */
	private static function gecis_2( $tablo ) {
		global $wpdb;

		/*
		 * Geçiş sırasında hata çıktısı bastırılır.
		 *
		 * İki istek aynı anda geçişi tetikleyebilir (canlıda oldu): biri
		 * indeksi eklerken diğeri "Duplicate key name" alır, biri düşürürken
		 * diğeri "check that column/key exists" alır. Sonuç doğru — indeksler
		 * kurulur — ama hata log'a düşüp izleme botunu tetikler. Adımların
		 * hepsi zaten "varsa atla" mantığıyla yazıldığı için bu gürültü
		 * güvenle susturulabilir.
		 */
		$onceki = $wpdb->suppress_errors( true );
		$gizli  = $wpdb->hide_errors();

		/*
		 * dbDelta sütunun NULL'lanabilirliğini DEĞİŞTİRMEZ — mevcut tabloda
		 * NOT NULL olarak kalır (canlıda ölçüldü). Elle çeviriyoruz, yoksa
		 * e-postasız ikinci kayıt boş metinle çakışıp mükerrer sayılır.
		 */
		$wpdb->query( "ALTER TABLE {$tablo} MODIFY eposta VARCHAR(190) DEFAULT NULL" ); // phpcs:ignore
		$wpdb->query( "ALTER TABLE {$tablo} MODIFY telefon VARCHAR(15) DEFAULT NULL" ); // phpcs:ignore

		$indeksler = $wpdb->get_col( "SHOW INDEX FROM {$tablo}", 2 ); // phpcs:ignore

		if ( in_array( 'benzersiz_kayit', (array) $indeksler, true ) ) {
			$wpdb->query( "ALTER TABLE {$tablo} DROP INDEX benzersiz_kayit" ); // phpcs:ignore
		}

		// Eski satırlardaki boş metinler NULL'a çevrilir, yoksa yeni indeks çakışır.
		$wpdb->query( "UPDATE {$tablo} SET telefon = NULL WHERE telefon = ''" ); // phpcs:ignore
		$wpdb->query( "UPDATE {$tablo} SET eposta  = NULL WHERE eposta  = ''" ); // phpcs:ignore

		foreach ( array(
			'benzersiz_eposta'  => 'eposta',
			'benzersiz_telefon' => 'telefon',
		) as $ad => $sutun ) {
			if ( ! in_array( $ad, (array) $indeksler, true ) ) {
				$wpdb->query( "ALTER TABLE {$tablo} ADD UNIQUE KEY {$ad} (urun_id, varyasyon_id, {$sutun})" ); // phpcs:ignore
			}
		}

		$wpdb->suppress_errors( $onceki );

		if ( ! $gizli ) {
			$wpdb->show_errors();
		}
	}

	/**
	 * Şema güncel değilse kur(). Her yüklemede tek bir option okuması.
	 */
	public static function sema_kontrol() {
		if ( get_option( 'prevelstock_schema' ) !== self::SEMA_SURUM ) {
			self::kur();
		}
	}

	/**
	 * Tahmin edilemez, URL güvenli token üretir.
	 *
	 * Token bildirim bağlantısında açıkta gider; kısa ya da tahmin edilebilir
	 * olursa bir başkasının takibini bırakmak veya tıklama verisini kirletmek
	 * mümkün olur.
	 *
	 * @return string 24 karakterlik token.
	 */
	public static function token_uret() {
		if ( function_exists( 'random_bytes' ) ) {
			try {
				$ham = base64_encode( random_bytes( 18 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			} catch ( Exception $e ) {
				$ham = wp_generate_password( 32, false, false );
			}
		} else {
			$ham = wp_generate_password( 32, false, false );
		}

		return substr( strtr( $ham, '+/=', 'xyz' ), 0, 24 );
	}
}
