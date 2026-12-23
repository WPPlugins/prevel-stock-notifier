<?php
/**
 * Sipariş eşleştirme ve dönüşüm takibi.
 *
 * NEDEN GEREKLİ
 * Tıklama bazlı atıf tek başına yetmez: müşteri bildirimi görüp tıklamadan,
 * iki gün sonra arama motorundan gelip satın alabilir. O sipariş, tıklama
 * verisiyle yakalanamaz. Kimlik (e-posta/telefon) eşleştirmesi bunu yakalar.
 *
 * İKİNCİ FAYDA
 * Bildirim gönderilmemiş ama ürünü zaten satın almış kişilere sonradan
 * "stoğa geldi" mesajı gitmesini engeller — hem gereksiz maliyet hem kötü
 * müşteri deneyimi olurdu.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Orders {

	/**
	 * Bu numaradan daha önce sipariş verilmiş mi.
	 *
	 * Skorlamada kullanılır: e-posta bırakmayan, yalnızca WhatsApp numarası
	 * veren müşterinin de geçmişi görülebilsin diye.
	 *
	 * billing_phone is stored as typed ("+90 (545) 261 09 07"), so the last nine digits are
	 * compared. REGEXP_REPLACE would do it in SQL but does not exist in MySQL 5.7 or MariaDB
	 * before 10.0.5; instead a LIKE pattern with the digits in order ("%5%4%5%...") narrows the
	 * rows and PHP confirms each candidate.
	 *
	 * @param string $telefon E.164 numara.
	 * @return bool
	 */
	public static function telefonla_siparis_var( $telefon ) {
		global $wpdb;

		$rakam = preg_replace( '/\D/', '', (string) $telefon );

		if ( strlen( $rakam ) < 9 ) {
			return false;
		}

		$son = substr( $rakam, -9 );

		/*
		 * HPOS'ta telefon wc_orders'ta DEĞİL, wc_order_addresses tablosundadır
		 * (canlıda ölçüldü: wc_orders'ta billing_phone sütunu yok). Tablo yoksa
		 * bu adım atlanır ve postmeta'ya düşülür.
		 */
		$adresler = $wpdb->prefix . 'wc_order_addresses';
		$kalip    = '%' . implode( '%', str_split( $son ) ) . '%';
		$uyuyor   = function ( $adaylar ) use ( $son ) {
			foreach ( (array) $adaylar as $aday ) {
				if ( substr( preg_replace( '/\D/', '', (string) $aday ), -9 ) === $son ) {
					return true;
				}
			}

			return false;
		};

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $adresler ) ) === $adresler ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$adaylar = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT phone FROM {$adresler} WHERE address_type = 'billing' AND phone LIKE %s LIMIT 50", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$kalip
				)
			);

			if ( $uyuyor( $adaylar ) ) {
				return true;
			}
		}

		$adaylar = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_billing_phone' AND meta_value LIKE %s LIMIT 50",
				$kalip
			)
		);

		$var = $uyuyor( $adaylar );
		return (bool) $var;
	}

	/**
	 * Kancaları bağla.
	 */
	public static function baslat() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'esle' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'esle' ), 20 );
	}

	/**
	 * Siparişteki ürünleri takip kayıtlarıyla eşleştirir.
	 *
	 * @param int $siparis_id Sipariş kimliği.
	 */
	public static function esle( $siparis_id ) {
		global $wpdb;

		$siparis = wc_get_order( $siparis_id );

		if ( ! $siparis ) {
			return;
		}

		$eposta  = strtolower( trim( (string) $siparis->get_billing_email() ) );
		$telefon = PREVELSTOCK_Phone::e164( $siparis->get_billing_phone(), $siparis->get_billing_country() );
		$user_id = (int) $siparis->get_customer_id();

		if ( ! $eposta && ! $telefon && ! $user_id ) {
			return;
		}

		$tablo = PREVELSTOCK_Database::abone_tablo();

		foreach ( $siparis->get_items() as $kalem ) {
			$urun_id      = (int) $kalem->get_product_id();
			$varyasyon_id = (int) $kalem->get_variation_id();

			if ( ! $urun_id ) {
				continue;
			}

			/*
			 * Kimlik eşleşmesi: e-posta VEYA telefon VEYA kullanıcı kimliği.
			 * Varyasyon eşleşmesi gevşek tutulur — müşteri "ürünün tamamını"
			 * takip etmiş de olabilir (varyasyon_id = 0), o kayıt da kapanmalı.
			 */
			$kimlik   = array();
			$degerler = array( $urun_id );

			if ( $eposta ) {
				$kimlik[]   = 'eposta = %s';
				$degerler[] = $eposta;
			}

			if ( $telefon ) {
				$kimlik[]   = 'telefon = %s';
				$degerler[] = $telefon;
			}

			if ( $user_id ) {
				$kimlik[]   = 'kullanici_id = %d';
				$degerler[] = $user_id;
			}

			$kimlik_sql = '(' . implode( ' OR ', $kimlik ) . ')';

			$varyasyon_sql = ' AND varyasyon_id IN (0';

			if ( $varyasyon_id ) {
				$varyasyon_sql .= ', %d';
				$degerler[]     = $varyasyon_id;
			}

			$varyasyon_sql .= ')';

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix; every value is prepared or cast.
			$kayitlar = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$tablo}
					 WHERE urun_id = %d AND {$kimlik_sql} {$varyasyon_sql}
					   AND durum IN ('bekliyor','kuyrukta','gonderildi','hata')", // phpcs:ignore
					$degerler
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( ! $kayitlar ) {
				continue;
			}

			foreach ( $kayitlar as $k ) {
				/*
				 * Dönüşüm ölçütü DURUM değil, BİLDİRİM GİTMİŞ Mİ.
				 *
				 * Duruma bakmak canlıda yanlış sonuç verdi: müşteri son adedi
				 * satın alınca stok sıfırlanıyor, bu da "alamayanı tekrar sıraya
				 * al" kancasını tetikliyor ve kaydı gönderildi → bekliyor
				 * yapıyor. Saniyeler sonra sipariş eşleştirmesi geldiğinde kayıt
				 * "bildirim gitmemiş" görünüyor ve dönüşüm yerine İPTAL yazılıyordu.
				 * (Kayıt #33/#34, sipariş #51571.)
				 *
				 * gonderim damgası bir kez yazılır ve geri alınmaz; bu yüzden
				 * durum ne olursa olsun doğru ölçüttür.
				 */
				if ( ! empty( $k->gonderim ) ) {
					// Bildirim gitmişti ve satın aldı → DÖNÜŞÜM.
					PREVELSTOCK_Subscription::durum(
						$k->id,
						PREVELSTOCK_Subscription::DONUSTU,
						array(
							'siparis_id' => (int) $siparis_id,
						)
					);

					/**
					 * An alert turned into an order: the customer was notified and then bought the product.
					 *
					 * @param int                   $abone_id   Alert id.
					 * @param int                   $siparis_id Order id.
					 * @param WC_Order_Item_Product $kalem      The order line of the product.
					 */
					do_action( 'prevelstock_alert_converted', (int) $k->id, (int) $siparis_id, $kalem );

					PREVELSTOCK_Subscription::log(
						$k->id,
						'siparis',
						true, /* translators: %d: order number */
						sprintf( __( 'Converted: order #%d', 'prevel-stock-notifier' ), $siparis_id )
					);
				} else {
					/*
					 * Bildirim henüz gitmemişti ama ürünü aldı → kaydı kapat.
					 * Aksi hâlde ürün stoğa girdiğinde, zaten satın almış birine
					 * "stoğa geldi" mesajı gider.
					 */
					PREVELSTOCK_Subscription::durum(
						$k->id,
						PREVELSTOCK_Subscription::IPTAL,
						array( 'siparis_id' => (int) $siparis_id )
					);

					PREVELSTOCK_Subscription::log(
						$k->id,
						'siparis',
						true, /* translators: %d: order number */
						sprintf( __( 'Bought before being notified, alert closed: order #%d', 'prevel-stock-notifier' ), $siparis_id )
					);
				}
			}
		}
	}
}
