<?php
/**
 * Kişisel veri dışa aktarma ve silme (WordPress Araçlar → Kişisel Veri).
 *
 * Eklenti e-posta, telefon ve KVKK onay IP'si saklıyor. WordPress'in yerleşik
 * "verilerimi ver / verilerimi sil" akışına bağlanmazsak, bir müşteri veri
 * talebinde bulunduğunda yönetici bu tabloları elle taramak zorunda kalır ve
 * büyük ihtimalle atlar.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Privacy {

	/** Tek seferde işlenecek kayıt sayısı (WordPress sayfalayarak çağırır). */
	const SAYFA = 100;

	/**
	 * Kancaları bağla.
	 */
	public static function baslat() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'disa_aktarici_ekle' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'silici_ekle' ) );
		add_action( 'admin_init', array( __CLASS__, 'politika_metni' ) );
	}

	/**
	 * Suggested privacy policy text (Settings > Privacy).
	 */
	public static function politika_metni() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$metin = '<p>' . esc_html__( 'When you ask to be notified about an out-of-stock product, we store the email address you enter, the product, the language of the page, and the time and IP address of your consent. We use them only to tell you when the product is back in stock, and keep them until you unsubscribe or ask us to delete them.', 'prevel-stock-notifier' ) . '</p>';

		wp_add_privacy_policy_content( 'Prevel Stock Notifier', wp_kses_post( $metin ) );
	}

	/**
	 * @param array $liste Dışa aktarıcılar.
	 * @return array
	 */
	public static function disa_aktarici_ekle( $liste ) {
		$liste['prevel-stock-notifier'] = array(
			'exporter_friendly_name' => __( 'Stock alerts', 'prevel-stock-notifier' ),
			'callback'               => array( __CLASS__, 'disa_aktar' ),
		);

		return $liste;
	}

	/**
	 * @param array $liste Siliciler.
	 * @return array
	 */
	public static function silici_ekle( $liste ) {
		$liste['prevel-stock-notifier'] = array(
			'eraser_friendly_name' => __( 'Stock alerts', 'prevel-stock-notifier' ),
			'callback'             => array( __CLASS__, 'sil' ),
		);

		return $liste;
	}

	/**
	 * Bu e-postaya ait kayıtlar.
	 *
	 * @param string $eposta E-posta.
	 * @param int    $sayfa  1'den başlar.
	 * @return array
	 */
	private static function kayitlar( $eposta, $sayfa ) {
		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();

		return $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare(
				"SELECT * FROM {$tablo} WHERE eposta = %s ORDER BY id LIMIT %d OFFSET %d", // phpcs:ignore
				$eposta,
				self::SAYFA,
				( max( 1, (int) $sayfa ) - 1 ) * self::SAYFA
			)
		);
	}

	/**
	 * Dışa aktarım.
	 *
	 * @param string $eposta E-posta.
	 * @param int    $sayfa  Sayfa.
	 * @return array
	 */
	public static function disa_aktar( $eposta, $sayfa = 1 ) {
		$kayitlar = self::kayitlar( $eposta, $sayfa );
		$veri     = array();

		foreach ( $kayitlar as $k ) {
			$urun = wc_get_product( $k->varyasyon_id ? $k->varyasyon_id : $k->urun_id );

			$veri[] = array(
				'group_id'    => 'prevelstock',
				'group_label' => __( 'Stock alerts', 'prevel-stock-notifier' ),
				'item_id'     => 'prevelstock-' . (int) $k->id,
				'data'        => array(
					array(
						'name'  => __( 'Product', 'prevel-stock-notifier' ),
						'value' => $urun ? $urun->get_name() : (string) $k->urun_id,
					),
					array(
						'name'  => __( 'Email', 'prevel-stock-notifier' ),
						'value' => (string) $k->eposta,
					),
					array(
						'name'  => __( 'Phone', 'prevel-stock-notifier' ),
						'value' => $k->telefon ? PREVELSTOCK_Phone::goster( $k->telefon ) : '',
					),
					array(
						'name'  => __( 'Status', 'prevel-stock-notifier' ),
						'value' => self::durum_adi( (string) $k->durum ),
					),
					array(
						'name'  => __( 'Created', 'prevel-stock-notifier' ),
						'value' => (string) $k->olusturma,
					),
					array(
						'name'  => __( 'Sent', 'prevel-stock-notifier' ),
						'value' => (string) $k->gonderim,
					),
					array(
						'name'  => __( 'Consent IP', 'prevel-stock-notifier' ),
						'value' => (string) $k->kvkk_ip,
					),
				),
			);
		}

		return array(
			'data' => $veri,
			'done' => count( $kayitlar ) < self::SAYFA,
		);
	}

	/**
	 * Readable status for the export.
	 *
	 * @param string $durum Stored status key.
	 * @return string
	 */
	private static function durum_adi( $durum ) {
		$adlar = array(
			'onay'       => __( 'Unconfirmed', 'prevel-stock-notifier' ),
			'bekliyor'   => __( 'Waiting', 'prevel-stock-notifier' ),
			'kuyrukta'   => __( 'Queued', 'prevel-stock-notifier' ),
			'gonderildi' => __( 'Notified', 'prevel-stock-notifier' ),
			'donustu'    => __( 'Ordered', 'prevel-stock-notifier' ),
			'hata'       => __( 'Error', 'prevel-stock-notifier' ),
			'iptal'      => __( 'Cancelled', 'prevel-stock-notifier' ),
		);

		return isset( $adlar[ $durum ] ) ? $adlar[ $durum ] : $durum;
	}

	/**
	 * Silme.
	 *
	 * Kayıt tamamen silinir; log satırları da birlikte gider (sahipsiz log
	 * bırakmak, silme talebini yarım yapmak olurdu).
	 *
	 * @param string $eposta E-posta.
	 * @param int    $sayfa  Sayfa.
	 * @return array
	 */
	public static function sil( $eposta, $sayfa = 1 ) {
		global $wpdb;

		/*
		 * Always the first page: the rows of the previous call are already deleted, so reading
		 * page 2 would skip the next 100 rows and leave them in the database.
		 */
		unset( $sayfa );
		$kayitlar = self::kayitlar( $eposta, 1 );

		if ( ! $kayitlar ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$idler = wp_list_pluck( $kayitlar, 'id' );
		$yer   = implode( ',', array_map( 'intval', $idler ) );

		$wpdb->query( "DELETE FROM " . PREVELSTOCK_Database::log_tablo() . " WHERE abone_id IN ({$yer})" ); // phpcs:ignore
		$wpdb->query( "DELETE FROM " . PREVELSTOCK_Database::abone_tablo() . " WHERE id IN ({$yer})" ); // phpcs:ignore

		return array(
			'items_removed'  => true,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $kayitlar ) < self::SAYFA,
		);
	}
}
