<?php
/**
 * Kuyruk motoru — stok tetikleyici, dalga hesabı, gönderim planlaması.
 *
 * AKIŞ
 *   stok değişti  →  planla()            (milisaniyeler; hiçbir mesaj gönderilmez)
 *                       ↓ Action Scheduler
 *                    dalga()             (kaç kişiye gidecek, kimlere)
 *                       ↓ Action Scheduler (hız sınırına göre yayılmış)
 *                    gonder()            (tek kayıt; stok BURADA yeniden kontrol edilir)
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Queue {

	const ISLEM_DALGA  = 'prevelstock_wave';
	const ISLEM_GONDER = 'prevelstock_send';
	const GRUP         = 'prevel-stock-notifier';

	/** Next free send slot per channel (Unix time), shared by every queued batch. */
	const HIZ_SIRA = 'prevelstock_send_slots';

	/**
	 * Kancaları bağla.
	 */
	public static function baslat() {
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'stok_degisti' ), 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'stok_degisti' ), 10, 3 );

		// Ürün kalıcı silinince bekleyen kayıtlar sahipsiz kalmasın.
		add_action( 'before_delete_post', array( __CLASS__, 'urun_silindi' ), 10, 2 );

		/*
		 * Action Scheduler işi do_action_ref_array( $kanca, array_values( $args ) ) ile çalıştırır:
		 * dizi anahtarları düşer, her değer ayrı parametre olur. Kabul edilen argüman sayısı
		 * işin argüman sayısı kadar olmalı. 0.16.0'a kadar ikisi de 2'ydi; gönderimde `kanal` ve
		 * `elle`, dalgada `stok_kaynagi` kayboluyordu (elle toplu gönderimde seçilen kanal yok
		 * sayılıyor, elle gönderim stok kontrolüne takılıyordu). 0.16.1'de düzeltildi.
		 */
		add_action( self::ISLEM_DALGA, array( __CLASS__, 'dalga' ), 10, count( self::DALGA_ANAHTARLARI ) );
		add_action( self::ISLEM_GONDER, array( __CLASS__, 'gonder' ), 10, count( self::GONDER_ANAHTARLARI ) );
	}

	/**
	 * Dalga işinin argüman sırası (planla() ve dalga() içinde planlanan işlerle aynı sıra).
	 */
	const DALGA_ANAHTARLARI = array( 'urun_id', 'varyasyon_id', 'stok_kaynagi' );

	/**
	 * Gönderim işinin argüman sırası (kayitlari_kuyrukla() ile aynı sıra).
	 */
	const GONDER_ANAHTARLARI = array( 'abone_id', 'hedef_id', 'kanal', 'elle' );

	/**
	 * Action Scheduler kullanılabilir mi.
	 *
	 * WooCommerce ile birlikte gelir; yine de savunmacı kontrol ediyoruz çünkü
	 * yoksa gönderimi senkron yapmak (bu eklentinin var oluş sebebine aykırı)
	 * yerine hiç göndermemeyi tercih ederiz.
	 *
	 * @return bool
	 */
	private static function zamanlayici_var() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_next_scheduled_action' );
	}

	/**
	 * Stok durumu değiştiğinde çalışır. HİÇBİR MESAJ GÖNDERMEZ — yalnızca iş bırakır.
	 *
	 * @param int        $id     Ürün ya da varyasyon kimliği.
	 * @param string     $durum  instock|outofstock|onbackorder.
	 * @param WC_Product $nesne  Ürün nesnesi.
	 */
	public static function stok_degisti( $id, $durum, $nesne = null ) {
		if ( 'instock' !== $durum ) {
			/*
			 * Ürün stoktan düştü: bildirimi alıp SATIN ALAMAMIŞ kayıtlar
			 * tekrar beklemeye alınır, sonraki stokta yine haber alsınlar.
			 *
			 * Müşteri "stoğa gelince haber ver" dedi, haber aldı ama ürün
			 * elinden kaçtı — ilgisi sürüyor. Bunu yapmazsak kayıt sonsuza
			 * kadar "gönderildi"de kalır ve bir daha hiç bildirim almaz.
			 *
			 * Dönüşen (satın alan) ve takibi bırakan kayıtlara dokunulmaz.
			 */
			self::tekrar_beklemeye_al( absint( $id ) );

			return;
		}

		if ( ! PREVELSTOCK_Settings::acik( 'aktif' ) || ! PREVELSTOCK_Settings::acik( 'otomatik_gonderim' ) ) {
			return;
		}

		$id = absint( $id );

		if ( ! $id ) {
			return;
		}

		$nesne = $nesne instanceof WC_Product ? $nesne : wc_get_product( $id );

		if ( ! $nesne ) {
			return;
		}

		if ( $nesne->is_type( 'variation' ) ) {
			$urun_id      = $nesne->get_parent_id();
			$varyasyon_id = $id;
		} else {
			$urun_id      = $id;
			$varyasyon_id = 0;
		}

		self::planla( $urun_id, $varyasyon_id );

		/*
		 * Varyasyon stoğa girdiyse, ürünün TAMAMINI takip edenler de haber almalı
		 * (bütün bedenler bittiğinde ürün seviyesinde kaydolmuş olabilirler).
		 */
		if ( $varyasyon_id ) {
			self::planla( $urun_id, 0, $varyasyon_id );
		}
	}

	/**
	 * Ürün kalıcı olarak silindiğinde bekleyen kayıtları işaretler.
	 *
	 * Çöpe atmak yeterli değil, kalıcı silme kastediliyor: çöpten geri
	 * alınabilir, o yüzden çöpte kayıtlara dokunulmaz (yayın kontrolü zaten
	 * gönderimi durduruyor). Kalıcı silmede ise ürün bir daha gelmeyecektir;
	 * kayıtları sonsuza kadar "bekliyor"da bırakmak yöneticiyi yanıltır.
	 *
	 * @param int          $post_id Silinen kayıt.
	 * @param WP_Post|null $post    Kayıt nesnesi (WP 6.5+ ikinci parametre).
	 */
	public static function urun_silindi( $post_id, $post = null ) {
		$tur = $post instanceof WP_Post ? $post->post_type : get_post_type( $post_id );

		if ( 'product' !== $tur && 'product_variation' !== $tur ) {
			return;
		}

		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix; every value is prepared or cast.
		$idler = $wpdb->get_col( // phpcs:ignore
			$wpdb->prepare(
				"SELECT id FROM {$tablo} WHERE ( urun_id = %d OR varyasyon_id = %d ) AND durum IN ( %s, %s )", // phpcs:ignore
				$post_id,
				$post_id,
				PREVELSTOCK_Subscription::BEKLIYOR,
				PREVELSTOCK_Subscription::KUYRUKTA
			)
		);

		foreach ( $idler as $id ) {
			PREVELSTOCK_Subscription::durum(
				(int) $id,
				PREVELSTOCK_Subscription::HATA,
				array( 'hata' => __( 'The product has been deleted.', 'prevel-stock-notifier' ) )
			);
			PREVELSTOCK_Subscription::log( (int) $id, 'sistem', false, __( 'The product has been deleted.', 'prevel-stock-notifier' ) );
		}
	}

	/**
	 * Bildirimi alıp satın alamamış kayıtları tekrar beklemeye alır.
	 *
	 * Azami bildirim sayısına ulaşmış kayıtlar dışarıda bırakılır — sık stok
	 * girip çıkan bir üründe aynı kişiye sınırsız mesaj gitmesin.
	 *
	 * @param int $id Ürün ya da varyasyon kimliği.
	 */
	private static function tekrar_beklemeye_al( $id ) {
		if ( ! $id || ! PREVELSTOCK_Settings::acik( 'aktif' ) ) {
			return;
		}

		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();
		$azami = (int) PREVELSTOCK_Settings::al( 'azami_bildirim' );

		$sinir = $azami > 0 ? $wpdb->prepare( ' AND bildirim_adedi < %d', $azami ) : '';

		$idler = $wpdb->get_col( // phpcs:ignore
			$wpdb->prepare(
				"SELECT id FROM {$tablo}
				 WHERE ( urun_id = %d OR varyasyon_id = %d ) AND durum = %s" . $sinir, // phpcs:ignore
				$id,
				$id,
				PREVELSTOCK_Subscription::GONDERILDI
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $idler as $abone_id ) {
			PREVELSTOCK_Subscription::durum( (int) $abone_id, PREVELSTOCK_Subscription::BEKLIYOR );
			PREVELSTOCK_Subscription::log( (int) $abone_id, 'sistem', true, __( 'Product went out of stock again; the alert is active once more.', 'prevel-stock-notifier' ) );
		}
	}

	/**
	 * Hedef ürün müşteriye gösterilebilir durumda mı.
	 *
	 * Stokta olmak YETMEZ. Sitede taslak ve "özel" (private) ürünler var;
	 * bunlar stokta görünebilir ama ziyaretçi sayfayı açamaz. Yayın durumu
	 * kontrol edilmezse müşteriye ölü bağlantılı bir bildirim gider.
	 *
	 * Varyasyonda ana ürünün durumuna bakılır — varyasyonun kendi post
	 * durumu her zaman anlamlı değildir.
	 *
	 * @param WC_Product|false $urun Ürün nesnesi.
	 * @return bool
	 */
	private static function yayinda_mi( $urun ) {
		if ( ! $urun instanceof WC_Product ) {
			return false;
		}

		$id = $urun->is_type( 'variation' ) ? $urun->get_parent_id() : $urun->get_id();

		return 'publish' === get_post_status( $id );
	}

	/**
	 * Dalga işini planlar.
	 *
	 * 60 saniyelik gecikme bilinçlidir: stok güncellemeleri çoğu zaman bir ERP
	 * entegrasyonundan toplu gelir ve aynı ürün saniyeler içinde birkaç kez
	 * güncellenebilir. Gecikme, aynı ürün için tekrar tekrar dalga açılmasını
	 * önler (as_next_scheduled_action ile birlikte mükerrer işi de engeller).
	 *
	 * @param int $urun_id       Ürün kimliği.
	 * @param int $varyasyon_id  Varyasyon kimliği (0 = ürün seviyesi).
	 * @param int $stok_kaynagi  Stoğu kontrol edilecek nesne (0 ise hedefin kendisi).
	 */
	public static function planla( $urun_id, $varyasyon_id = 0, $stok_kaynagi = 0 ) {
		if ( ! self::zamanlayici_var() ) {
			return;
		}

		$args = array(
			'urun_id'      => absint( $urun_id ),
			'varyasyon_id' => absint( $varyasyon_id ),
			'stok_kaynagi' => absint( $stok_kaynagi ),
		);

		$sonraki = as_next_scheduled_action( self::ISLEM_DALGA, $args, self::GRUP );

		/*
		 * A wave due within two minutes already covers this restock. A LATER one is the next wave
		 * of a previous restock (dalga_bekleme_saat, 6 hours by default): before 0.17.0 it blocked
		 * this restock, so customers waited up to six hours for stock that was already there.
		 * It is pulled forward instead.
		 */
		if ( $sonraki && ( true === $sonraki || (int) $sonraki <= time() + 120 ) ) {
			return;
		}

		if ( $sonraki ) {
			as_unschedule_action( self::ISLEM_DALGA, $args, self::GRUP );
		}

		as_schedule_single_action( time() + 60, self::ISLEM_DALGA, $args, self::GRUP );
	}

	/**
	 * Dalga: kaç kişiye, kimlere gideceğini belirler ve gönderim işlerini planlar.
	 *
	 * KURAL
	 *   stok belirsiz (stok takibi kapalı) → herkese
	 *   stok >= bekleyen                   → herkese (tek dalga, bekletme yok)
	 *   stok <  bekleyen                   → skora göre sıralı ilk (stok x katsayı) kişi
	 *
	 * @param array $args Planlama argümanları.
	 */
	public static function dalga( $args = array() ) {
		$args = self::args_coz( func_get_args(), self::DALGA_ANAHTARLARI );

		$urun_id      = absint( $args['urun_id'] ?? 0 );
		$varyasyon_id = absint( $args['varyasyon_id'] ?? 0 );
		$stok_kaynagi = absint( $args['stok_kaynagi'] ?? 0 );

		if ( ! $urun_id || ! PREVELSTOCK_Settings::acik( 'aktif' ) ) {
			return;
		}

		$hedef_id = $stok_kaynagi ? $stok_kaynagi : ( $varyasyon_id ? $varyasyon_id : $urun_id );
		$urun     = wc_get_product( $hedef_id );

		if ( ! self::yayinda_mi( $urun ) || ! $urun->is_in_stock() ) {
			return; // Dalga planlandıktan sonra tekrar tükenmiş.
		}

		$bekleyen = PREVELSTOCK_Subscription::bekleyen_sayisi( $urun_id, $varyasyon_id );

		if ( ! $bekleyen ) {
			return;
		}

		$stok = $urun->get_stock_quantity();

		if ( null === $stok || $stok >= $bekleyen ) {
			$adet = $bekleyen; // Bol stok: dalga yok, herkese.
		} else {
			$katsayi = max( 1, (int) PREVELSTOCK_Settings::al( 'dalga_katsayi' ) );
			$adet    = max( 1, (int) $stok * $katsayi );
		}

		$kayitlar = PREVELSTOCK_Subscription::siradakiler( $urun_id, $varyasyon_id, $adet );

		if ( empty( $kayitlar ) ) {
			return;
		}

		self::kayitlari_kuyrukla( $kayitlar, $hedef_id );

		// Kalan varsa sonraki dalgayı planla.
		$kalan = $bekleyen - count( $kayitlar );

		if ( $kalan > 0 && self::zamanlayici_var() ) {
			$saat = max( 1, (int) PREVELSTOCK_Settings::al( 'dalga_bekleme_saat' ) );

			as_schedule_single_action(
				time() + ( $saat * HOUR_IN_SECONDS ),
				self::ISLEM_DALGA,
				array(
					'urun_id'      => $urun_id,
					'varyasyon_id' => $varyasyon_id,
					'stok_kaynagi' => $stok_kaynagi,
				),
				self::GRUP
			);
		}
	}

	/**
	 * Kayıtları "kuyrukta" işaretler ve hız sınırına göre yayılmış gönderim işleri açar.
	 *
	 * @param array $kayitlar Abone satırları.
	 * @param int   $hedef_id Stoğu kontrol edilecek ürün/varyasyon kimliği.
	 * @return int Kuyruğa alınan kayıt sayısı.
	 */
	public static function kayitlari_kuyrukla( array $kayitlar, $hedef_id = 0, $kanal = '', $elle = false ) {
		if ( ! self::zamanlayici_var() ) {
			return 0;
		}

		// Each channel keeps its own per-minute limit: an alert that goes out on two channels waits for
		// a free slot on both, an email-only alert only for the email slot. The next free slot of each
		// channel is kept between calls, so two products coming back at the same time share the limit
		// instead of doubling it. An alert no channel can reach now is left waiting, not queued.
		$kanallar = self::kanallar();
		$basla    = time() + 5;
		$onceki   = (array) get_option( self::HIZ_SIRA, array() );
		$aralik   = array();
		$sira     = array();
		$sayac    = 0;

		foreach ( $kanallar as $ad => $tanim ) {
			$aralik[ $ad ] = max( 1, (int) ceil( 60 / max( 1, (int) $tanim['hiz'] ) ) );
			$sira[ $ad ]   = max( 0, (int) ( $onceki[ $ad ] ?? 0 ) - $basla );
		}

		foreach ( $kayitlar as $k ) {
			$giden = array();

			foreach ( $kanallar as $ad => $tanim ) {
				if ( ( '' === $kanal || $ad === $kanal ) && self::kanal_uygun( $tanim, $k ) ) {
					$giden[] = $ad;
				}
			}

			if ( ! $giden ) {
				continue;
			}

			$an = 0;

			foreach ( $giden as $ad ) {
				$an = max( $an, $sira[ $ad ] );
			}

			foreach ( $giden as $ad ) {
				$sira[ $ad ] = $an + $aralik[ $ad ];
			}

			PREVELSTOCK_Subscription::durum( $k->id, PREVELSTOCK_Subscription::KUYRUKTA );

			as_schedule_single_action(
				$basla + $an,
				self::ISLEM_GONDER,
				array(
					'abone_id' => (int) $k->id,
					'hedef_id' => absint( $hedef_id ),
					'kanal'    => (string) $kanal,
					'elle'     => $elle ? 1 : 0,
				),
				self::GRUP
			);

			++$sayac;
		}

		$yeni_sira = $onceki;

		foreach ( $sira as $ad => $saniye ) {
			$yeni_sira[ $ad ] = $basla + $saniye;
		}

		update_option( self::HIZ_SIRA, $yeni_sira, false );

		return $sayac;
	}

	/**
	 * Tek kaydın bildirimini gönderir.
	 *
	 * BURADA STOK YENİDEN KONTROL EDİLİR. Dalga ortasında ürün tükendiyse
	 * mesaj gönderilmez ve kayıt "bekliyor"a döner — müşteri tekrar kaydolmak
	 * zorunda kalmaz, sıradaki stokta yine aday olur.
	 *
	 * @param array $args İş argümanları.
	 */
	public static function gonder( $args = array() ) {
		global $wpdb;

		$args     = self::args_coz( func_get_args(), self::GONDER_ANAHTARLARI );
		$abone_id = absint( $args['abone_id'] ?? 0 );
		$hedef_id = absint( $args['hedef_id'] ?? 0 );
		$kanal    = isset( $args['kanal'] ) ? (string) $args['kanal'] : '';
		$elle     = ! empty( $args['elle'] );

		if ( ! $abone_id ) {
			return;
		}

		$tablo = PREVELSTOCK_Database::abone_tablo();
		$kayit = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tablo} WHERE id = %d", $abone_id ) ); // phpcs:ignore

		if ( ! $kayit || PREVELSTOCK_Subscription::KUYRUKTA !== $kayit->durum ) {
			return; // Arada iptal edilmiş ya da zaten gönderilmiş.
		}

		/*
		 * Elle gönderimde stok ve kişi-limiti kontrolleri atlanır.
		 *
		 * Yönetici düğmeye bilerek bastı; "stokta değil" diye sessizce
		 * atlamak, ekranda "gönderildi" yazarken hiçbir şey göndermemek
		 * demek olurdu. Otomatik akışta iki kontrol de yerinde duruyor.
		 */
		if ( $elle ) {
			$sonuc = self::tek_gonderim( $kayit, $kanal );

			if ( ! array_filter( $sonuc ) ) {
				PREVELSTOCK_Subscription::durum( $abone_id, PREVELSTOCK_Subscription::BEKLIYOR );
			}

			return;
		}

		// ── Stok kontrolü (gönderim anında) ──
		$hedef = $hedef_id ? $hedef_id : ( $kayit->varyasyon_id ? $kayit->varyasyon_id : $kayit->urun_id );
		$urun  = wc_get_product( $hedef );

		if ( ! $urun ) {
			/*
			 * Ürün kalıcı olarak silinmiş. Kaydı tekrar "bekliyor" yapmak
			 * sonsuz döngü demekti: hiç gelmeyecek bir ürünü sonsuza kadar
			 * bekler, yönetici de bunu göremezdi. Hata olarak işaretlenir,
			 * panelde "Hata" süzgecinde görünür.
			 */
			PREVELSTOCK_Subscription::durum(
				$abone_id,
				PREVELSTOCK_Subscription::HATA,
				array( 'hata' => __( 'The product has been deleted.', 'prevel-stock-notifier' ) )
			);
			PREVELSTOCK_Subscription::log( $abone_id, 'sistem', false, __( 'The product has been deleted.', 'prevel-stock-notifier' ) );

			return;
		}

		if ( ! self::yayinda_mi( $urun ) ) {
			// Taslak/özel/çöp: ziyaretçi açamaz. Ürün geri yayınlanabilir, kayıt beklemede kalır.
			PREVELSTOCK_Subscription::durum( $abone_id, PREVELSTOCK_Subscription::BEKLIYOR );
			PREVELSTOCK_Subscription::log( $abone_id, 'sistem', false, __( 'The product is not published, so no notification was sent.', 'prevel-stock-notifier' ) );

			return;
		}

		if ( ! $urun->is_in_stock() ) {
			PREVELSTOCK_Subscription::durum( $abone_id, PREVELSTOCK_Subscription::BEKLIYOR );
			PREVELSTOCK_Subscription::log( $abone_id, 'sistem', false, __( 'Out of stock again at send time; the alert is waiting again.', 'prevel-stock-notifier' ) );
			return;
		}

		// ── Kişi başı mesaj sınırı ──
		if ( self::kisi_limiti_asildi( $kayit ) ) {
			PREVELSTOCK_Subscription::log( $abone_id, 'sistem', false, __( 'Per-person message limit reached; sending postponed.', 'prevel-stock-notifier' ) );

			if ( self::zamanlayici_var() ) {
				$saat = max( 1, (int) PREVELSTOCK_Settings::al( 'kisi_limit_saat' ) );
				as_schedule_single_action(
					time() + ( $saat * HOUR_IN_SECONDS ),
					self::ISLEM_GONDER,
					array(
						'abone_id' => $abone_id,
						'hedef_id' => $hedef_id,
						'kanal'    => $kanal,
						'elle'     => 0,
					),
					self::GRUP
				);
			}

			return;
		}

		self::tek_gonderim( $kayit );
	}

	/**
	 * Notification channels.
	 *
	 * Email is built in. An extension adds its own channel through the prevelstock_channels filter
	 * with the same keys; the queue, the per-channel speed limit and manual sending then use it.
	 *
	 * @return array key => [
	 *     'ad'     => label,
	 *     'hiz'    => messages per minute,
	 *     'hazir'  => bool, the channel is switched on and set up,
	 *     'uygun'  => callable( object $row ): bool, the row has an address and consent for it,
	 *     'gonder' => callable( object $row ): bool, sends one notification,
	 *     'sql'    => SQL condition on the subscriber table for rows the channel can reach,
	 * ]
	 */
	public static function kanallar() {
		$kanallar = array(
			'eposta' => array(
				'ad'     => __( 'Email', 'prevel-stock-notifier' ),
				'hiz'    => (int) PREVELSTOCK_Settings::al( 'hiz_eposta' ),
				'hazir'  => PREVELSTOCK_Settings::acik( 'eposta_aktif' ),
				'uygun'  => static function ( $k ) {
					return ! empty( $k->eposta );
				},
				'gonder' => array( 'PREVELSTOCK_Email', 'gonder' ),
				'sql'    => "( eposta IS NOT NULL AND eposta <> '' )",
			),
		);

		/**
		 * Notification channels (see PREVELSTOCK_Queue::kanallar() for the keys).
		 *
		 * @param array $kanallar Channels.
		 */
		$kanallar = (array) apply_filters( 'prevelstock_channels', $kanallar );

		foreach ( $kanallar as $ad => $tanim ) {
			if ( ! is_array( $tanim ) || ! isset( $tanim['uygun'], $tanim['gonder'] ) || ! is_callable( $tanim['uygun'] ) || ! is_callable( $tanim['gonder'] ) ) {
				unset( $kanallar[ $ad ] );
				continue;
			}

			$kanallar[ $ad ] = array_merge(
				array(
					'ad'    => (string) $ad,
					'hiz'   => 20,
					'hazir' => false,
					'sql'   => '',
				),
				$tanim
			);
		}

		return $kanallar;
	}

	/**
	 * Whether a channel can send to this row now.
	 *
	 * @param array  $tanim Channel from kanallar().
	 * @param object $k     Subscriber row.
	 * @return bool
	 */
	public static function kanal_uygun( array $tanim, $k ) {
		return ! empty( $tanim['hazir'] ) && (bool) call_user_func( $tanim['uygun'], $k );
	}

	/**
	 * SQL condition for rows at least one ready channel can reach ("0 = 1" when none is ready).
	 *
	 * Waves count and pick only these rows, so an alert nobody can deliver now does not take a
	 * place in the wave or keep scheduling new waves; it simply keeps waiting.
	 *
	 * @return string
	 */
	public static function ulasilabilir_sql() {
		$parca = array();

		foreach ( self::kanallar() as $tanim ) {
			if ( ! empty( $tanim['hazir'] ) && '' !== $tanim['sql'] ) {
				$parca[] = $tanim['sql'];
			}
		}

		return $parca ? '( ' . implode( ' OR ', $parca ) . ' )' : '0 = 1';
	}

	/**
	 * Kanalları çalıştırır ve kaydı günceller. Panelden elle gönderimde de kullanılır.
	 *
	 * @param object $kayit    Abone satırı.
	 * @param string $zorunlu  '' or a channel key (eposta, or one an extension adds): only this channel.
	 * @return array channel => sent (bool)
	 */
	public static function tek_gonderim( $kayit, $zorunlu = '' ) {
		global $wpdb;

		$sonuc   = array();
		$denendi = false;

		foreach ( self::kanallar() as $ad => $tanim ) {
			$sonuc[ $ad ] = false;

			if ( ( '' !== $zorunlu && $ad !== $zorunlu ) || ! self::kanal_uygun( $tanim, $kayit ) ) {
				continue;
			}

			$denendi      = true;
			$sonuc[ $ad ] = (bool) call_user_func( $tanim['gonder'], $kayit );
		}

		// No channel can reach this alert now (a phone-only alert while no phone channel is
		// installed): it keeps waiting instead of failing, and goes out once a channel is there.
		if ( ! $denendi ) {
			PREVELSTOCK_Subscription::durum( $kayit->id, PREVELSTOCK_Subscription::BEKLIYOR );

			return $sonuc;
		}

		$kanallar = array_keys( array_filter( $sonuc ) );

		if ( $kanallar ) {
			PREVELSTOCK_Subscription::durum(
				$kayit->id,
				PREVELSTOCK_Subscription::GONDERILDI,
				array(
					'gonderim'       => current_time( 'mysql' ),
					'gonderim_kanal' => implode( '+', $kanallar ),
					'hata'           => '',
				)
			);

			// Sayaç, "tekrar beklemeye alma" sınırı için tutulur.
			$wpdb->query( // phpcs:ignore
				$wpdb->prepare(
					"UPDATE " . PREVELSTOCK_Database::abone_tablo() . " SET bildirim_adedi = bildirim_adedi + 1 WHERE id = %d", // phpcs:ignore
					$kayit->id
				)
			);

			do_action( 'prevelstock_notice_gonderildi', $kayit, $kanallar );
		} else {
			PREVELSTOCK_Subscription::durum(
				$kayit->id,
				PREVELSTOCK_Subscription::HATA,
				array( 'hata' => __( 'Could not be delivered through any channel.', 'prevel-stock-notifier' ) )
			);
		}

		return $sonuc;
	}

	/**
	 * Bu kişiye son X saatte kaç bildirim gitti.
	 *
	 * WhatsApp kalite puanını korumak için: aynı kişiye arka arkaya çok mesaj
	 * gitmesi engellemeye (block) ve şablon kalite düşüşüne yol açar; kalite
	 * düşerse SİPARİŞ/KARGO şablonları da etkilenir.
	 *
	 * @param object $kayit Abone satırı.
	 * @return bool
	 */
	private static function kisi_limiti_asildi( $kayit ) {
		global $wpdb;

		$adet = (int) PREVELSTOCK_Settings::al( 'kisi_limit_adet' );
		$saat = (int) PREVELSTOCK_Settings::al( 'kisi_limit_saat' );

		if ( $adet <= 0 || $saat <= 0 ) {
			return false;
		}

		$tablo = PREVELSTOCK_Database::abone_tablo();
		$esik  = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - ( $saat * HOUR_IN_SECONDS ) );

		// Kişi kimliği e-posta yoksa telefondur; ikisi de yoksa sınır uygulanamaz.
		$sutun  = $kayit->eposta ? 'eposta' : 'telefon';
		$kimlik = $kayit->eposta ? $kayit->eposta : $kayit->telefon;

		if ( ! $kimlik ) {
			return false;
		}

		$gonderilen = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tablo} WHERE {$sutun} = %s AND gonderim IS NOT NULL AND gonderim >= %s", // phpcs:ignore
				$kimlik,
				$esik
			)
		);

		return $gonderilen >= $adet;
	}

	/**
	 * Action Scheduler argümanlarını isimli diziye çevirir.
	 *
	 * İki biçim karşılanır:
	 *   - Tek dizi argüman: geri çağırma ( array( 'abone_id' => .., ... ) ) aldıysa olduğu gibi.
	 *   - Konumsal (AS'nin gerçek davranışı): değerler, kaydedildikleri sırayla ayrı parametre
	 *     olarak gelir; $anahtarlar sırasıyla adlandırılır. Eksik olanlar varsayılana düşer
	 *     (ör. 0.16.0'da kişi limiti yüzünden yeniden planlanan iki argümanlı gönderim işi:
	 *     kanal '' = iki kanal, elle 0 = otomatik akış).
	 *
	 * Kuyrukta bekleyen eski işler de aynı yoldan doğru çözülür: veritabanındaki argüman dizisi
	 * değişmedi, yalnızca geri çağırmaya kaç değerin ulaştığı değişti.
	 *
	 * @param array $hepsi      func_get_args() çıktısı.
	 * @param array $anahtarlar Konumsal sıranın adları.
	 * @return array
	 */
	private static function args_coz( array $hepsi, array $anahtarlar ) {
		if ( 1 === count( $hepsi ) && is_array( $hepsi[0] ) ) {
			return $hepsi[0];
		}

		$sonuc = array();

		foreach ( $anahtarlar as $sira => $anahtar ) {
			if ( array_key_exists( $sira, $hepsi ) ) {
				$sonuc[ $anahtar ] = $hepsi[ $sira ];
			}
		}

		return $sonuc;
	}
}
