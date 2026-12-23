<?php
/**
 * Talepler listesi (WP_List_Table).
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class PREVELSTOCK_List_Table extends WP_List_Table {

	/**
	 * Çoğul ad — WP_List_Table bundan "bulk-<çoğul>" nonce'unu üretir.
	 *
	 * Sabit tutuluyor: doğrulama tarafı (PREVELSTOCK_Admin) aynı değeri
	 * kullanmak zorunda; iki yerde elle yazılırsa sessizce ayrışır ve toplu
	 * işlemler "bağlantının süresi dolmuş" hatası verir.
	 */
	const COGUL = 'requests';

	/** @var int Toplam kayıt. */
	private $toplam = 0;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'request',
				'plural'   => self::COGUL,
				'ajax'     => false,
			)
		);
	}

	/**
	 * Sütunlar.
	 *
	 * @return array
	 */
	public function get_columns() {
		$sutunlar = array(
			'cb'        => '<input type="checkbox" />',
			'urun'      => __( 'Product', 'prevel-stock-notifier' ),
			'varyant'   => __( 'Variation', 'prevel-stock-notifier' ),
			'eposta'    => __( 'Email', 'prevel-stock-notifier' ),
			'telefon'   => __( 'Phone', 'prevel-stock-notifier' ),
			'skor'      => __( 'Score', 'prevel-stock-notifier' ),
			'olusturma' => __( 'Created', 'prevel-stock-notifier' ),
			'durum'     => __( 'Status', 'prevel-stock-notifier' ),
		);

		if ( ! self::telefon_sutunu() ) {
			unset( $sutunlar['telefon'] );
		}

		return $sutunlar;
	}

	/**
	 * Whether the phone column is shown: when a phone channel is installed, or when alerts saved
	 * with a number exist (stores upgraded from 1.x), so those alerts stay visible.
	 *
	 * @return bool
	 */
	private static function telefon_sutunu() {
		global $wpdb;

		static $var = null;

		if ( null === $var ) {
			$tablo = PREVELSTOCK_Database::abone_tablo();
			$var   = (bool) $wpdb->get_var( "SELECT 1 FROM {$tablo} WHERE telefon IS NOT NULL AND telefon <> '' LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, no values.
		}

		/**
		 * Whether the Requests table shows the phone column.
		 *
		 * @param bool $var Alerts with a number exist.
		 */
		return (bool) apply_filters( 'prevelstock_phone_column', $var );
	}

	/**
	 * Sıralanabilir sütunlar.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'olusturma' => array( 'olusturma', true ),
			'skor'      => array( 'skor', false ),
			'durum'     => array( 'durum', false ),
			'eposta'    => array( 'eposta', false ),
		);
	}

	/**
	 * Toplu işlemler.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		$gonder = array( 'gonder_eposta' => __( 'Send now by email', 'prevel-stock-notifier' ) );

		/**
		 * "Send now" bulk actions: gonder_<channel> => label (gonder_ikisi sends on every channel).
		 *
		 * @param array $gonder Actions.
		 */
		$gonder = (array) apply_filters( 'prevelstock_send_actions', $gonder );

		return $gonder + array(
			'beklemeye_al'    => __( 'Move back to waiting', 'prevel-stock-notifier' ),
			'iptal'           => __( 'Cancel alert', 'prevel-stock-notifier' ),
			'sil'             => __( 'Delete permanently', 'prevel-stock-notifier' ),
		);
	}

	/**
	 * Durum filtresi bağlantıları.
	 *
	 * @return array
	 */
	protected function get_views() {
		global $wpdb;

		$tablo   = PREVELSTOCK_Database::abone_tablo();
		$sayilar = $wpdb->get_results( "SELECT durum, COUNT(*) adet FROM {$tablo} GROUP BY durum", OBJECT_K ); // phpcs:ignore
		$toplam  = 0;

		foreach ( $sayilar as $s ) {
			$toplam += (int) $s->adet;
		}

		$aktif    = isset( $_GET['durum'] ) ? sanitize_key( wp_unslash( $_GET['durum'] ) ) : ''; // phpcs:ignore
		$temel     = PREVELSTOCK_Admin::url();
		$etiketler = array( '' => __( 'All', 'prevel-stock-notifier' ) );

		foreach ( array( 'bekliyor', 'onay', 'kuyrukta', 'gonderildi', 'donustu', 'hata', 'iptal' ) as $d ) {
			// "Unconfirmed" appears only when there are such rows (double opt-in is off by default).
			if ( 'onay' !== $d || ! empty( $sayilar['onay'] ) ) {
				$etiketler[ $d ] = PREVELSTOCK_Admin::durum_etiketi( $d );
			}
		}

		$cikti = array();

		foreach ( $etiketler as $anahtar => $etiket ) {
			$adet = ( '' === $anahtar ) ? $toplam : (int) ( $sayilar[ $anahtar ]->adet ?? 0 );
			$url  = $anahtar ? add_query_arg( 'durum', $anahtar, $temel ) : $temel;

			$cikti[ $anahtar ? $anahtar : 'tumu' ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $url ),
				$aktif === $anahtar ? ' class="current"' : '',
				esc_html( $etiket ),
				$adet
			);
		}

		return $cikti;
	}

	/**
	 * Veriyi hazırla.
	 */
	public function prepare_items() {
		global $wpdb;

		$tablo    = PREVELSTOCK_Database::abone_tablo();
		$sayfa    = $this->get_pagenum();
		$adet     = 25;
		$offset   = ( $sayfa - 1 ) * $adet;
		$kosullar = array( '1=1' );
		$degerler = array();

		$durum = isset( $_GET['durum'] ) ? sanitize_key( wp_unslash( $_GET['durum'] ) ) : ''; // phpcs:ignore

		if ( $durum ) {
			$kosullar[] = 'durum = %s';
			$degerler[] = $durum;
		}

		$arama = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore

		if ( $arama ) {
			$kosullar[] = '(eposta LIKE %s OR telefon LIKE %s OR varyant_etiket LIKE %s)';
			$joker      = '%' . $wpdb->esc_like( $arama ) . '%';
			$degerler[] = $joker;
			$degerler[] = $joker;
			$degerler[] = $joker;
		}

		$urun = isset( $_GET['urun'] ) ? absint( $_GET['urun'] ) : 0; // phpcs:ignore

		if ( $urun ) {
			$kosullar[] = 'urun_id = %d';
			$degerler[] = $urun;
		}

		$where = implode( ' AND ', $kosullar );

		$izinli_sirala = array( 'olusturma', 'skor', 'durum', 'eposta' );
		$sirala        = isset( $_GET['orderby'] ) && in_array( $_GET['orderby'], $izinli_sirala, true ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'olusturma'; // phpcs:ignore
		$yon           = ( isset( $_GET['order'] ) && 'asc' === strtolower( $_GET['order'] ) ) ? 'ASC' : 'DESC'; // phpcs:ignore

		$sayi_sql = "SELECT COUNT(*) FROM {$tablo} WHERE {$where}";
		$veri_sql = "SELECT * FROM {$tablo} WHERE {$where} ORDER BY {$sirala} {$yon} LIMIT %d OFFSET %d";

		$this->toplam = (int) ( $degerler
			? $wpdb->get_var( $wpdb->prepare( $sayi_sql, $degerler ) ) // phpcs:ignore
			: $wpdb->get_var( $sayi_sql ) ); // phpcs:ignore

		$this->items = $wpdb->get_results( $wpdb->prepare( $veri_sql, array_merge( $degerler, array( $adet, $offset ) ) ) ); // phpcs:ignore

		$this->set_pagination_args(
			array(
				'total_items' => $this->toplam,
				'per_page'    => $adet,
				'total_pages' => (int) ceil( $this->toplam / $adet ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	/**
	 * Seçim kutusu.
	 *
	 * @param object $k Satır.
	 * @return string
	 */
	public function column_cb( $k ) {
		return sprintf( '<input type="checkbox" name="kayit[]" value="%d" />', (int) $k->id );
	}

	/**
	 * Ürün sütunu.
	 *
	 * @param object $k Satır.
	 * @return string
	 */
	public function column_urun( $k ) {
		$urun = wc_get_product( $k->urun_id );
		/* translators: %d: product ID */
		$ad = $urun ? $urun->get_name() : sprintf( __( '(deleted product #%d)', 'prevel-stock-notifier' ), $k->urun_id );

		$stok = '';

		if ( $urun ) {
			$hedef = $k->varyasyon_id ? wc_get_product( $k->varyasyon_id ) : $urun;

			if ( $hedef ) {
				$stok = $hedef->is_in_stock()
					? '<span class="prsn-durum prsn-durum--ok">' . esc_html__( 'in stock', 'prevel-stock-notifier' ) . '</span>'
					: '<span class="prsn-durum prsn-durum--danger">' . esc_html__( 'out of stock', 'prevel-stock-notifier' ) . '</span>';
			}
		}

		/*
		 * Bağlantı ÖN YÜZE gider — yönetici çoğunlukla müşterinin gördüğü
		 * sayfayı kontrol etmek istiyor. Düzenleme ekranı satır altındaki
		 * eylemlerde duruyor.
		 */
		$uyari = '';

		if ( $urun && 'publish' !== get_post_status( $k->urun_id ) ) {
			$uyari = ' <span class="prsn-durum prsn-durum--danger" title="' . esc_attr__( 'Visitors cannot open this page; no notification is sent.', 'prevel-stock-notifier' ) . '">'
				. esc_html__( 'not published', 'prevel-stock-notifier' ) . '</span>';
		}

		$eylemler = $urun
			? $this->row_actions(
				array(
					'duzenle' => sprintf( '<a href="%s">%s</a>', esc_url( get_edit_post_link( $k->urun_id ) ), esc_html__( 'Edit product', 'prevel-stock-notifier' ) ),
				)
			)
			: '';

		$varyant = PREVELSTOCK_Subscription::varyant_etiketi_goster( $k );

		return sprintf(
			'<strong>%s</strong>%s<small>%s%s</small>%s',
			$urun ? '<a href="' . esc_url( get_permalink( $k->urun_id ) ) . '">' . esc_html( $ad ) . '</a>' : esc_html( $ad ),
			'<br>' . ( '' !== $varyant ? '<span class="prsn-mobil-varyant">' . esc_html( $varyant ) . '</span>' : '' ),
			$stok,
			$uyari,
			$eylemler
		);
	}

	/**
	 * Varyasyon sütunu.
	 *
	 * @param object $k Satır.
	 * @return string
	 */
	public function column_varyant( $k ) {
		$etiket = PREVELSTOCK_Subscription::varyant_etiketi_goster( $k );

		return '' !== $etiket ? esc_html( $etiket ) : '<span class="prsn-muted">' . esc_html__( 'whole product', 'prevel-stock-notifier' ) . '</span>';
	}

	/**
	 * Telefon sütunu (maskeli).
	 *
	 * @param object $k Satır.
	 * @return string
	 */
	public function column_telefon( $k ) {
		if ( ! $k->telefon ) {
			return '<span aria-hidden="true" class="prsn-muted">&ndash;</span>';
		}

		/*
		 * Numara MASKESİZ gösterilir: yönetici müşteriyi arayabilmeli ve
		 * numarayı kopyalayabilmeli. Maskeleme yardımcısı (PREVELSTOCK_Phone::maskele)
		 * duruyor; dışa aktarım dışı bir bağlamda gerekirse kullanılabilir.
		 */
		$gosterim = PREVELSTOCK_Phone::goster( $k->telefon );
		$gosterim = $gosterim ? $gosterim : $k->telefon;

		$rakam = preg_replace( '/[^0-9]/', '', $k->telefon );

		/**
		 * Link of a number in the Phone column: a call link here; the extension that sends to the
		 * number may open its own app instead.
		 *
		 * @param string $url   URL, "tel:+<digits>".
		 * @param string $rakam E.164 digits without the plus.
		 */
		$url  = (string) apply_filters( 'prevelstock_phone_link', 'tel:+' . $rakam, $rakam );
		$hedef = 0 === strpos( $url, 'https:' ) ? ' target="_blank" rel="noopener"' : '';
		$link  = sprintf( '<a href="%s"%s>%s</a>', esc_url( $url, array( 'tel', 'https' ) ), $hedef, esc_html( $gosterim ) );

		return $k->wa_izin
			? $link
			: $link . ' <small class="prsn-durum prsn-durum--danger">' . esc_html__( 'no consent', 'prevel-stock-notifier' ) . '</small>';
	}

	/**
	 * Durum sütunu.
	 *
	 * @param object $k Satır.
	 * @return string
	 */
	public function column_durum( $k ) {
		$siniflar = array(
			'onay'       => 'warning',
			'bekliyor'   => 'neutral',
			'kuyrukta'   => 'neutral',
			'gonderildi' => 'ok',
			'donustu'    => 'ok',
			'hata'       => 'danger',
			'iptal'      => 'neutral',
		);

		$kanallar = array(
			'eposta'   => __( 'email', 'prevel-stock-notifier' ),
			'whatsapp' => 'WhatsApp',
			'wa'       => 'WhatsApp',
		);

		$kanal_adi = function ( $deger ) use ( $kanallar ) {
			$parcalar = array();

			foreach ( explode( '+', (string) $deger ) as $p ) {
				$parcalar[] = $kanallar[ $p ] ?? $p;
			}

			return implode( ' + ', $parcalar );
		};

		$cikti = sprintf(
			'<span class="prsn-badge prsn-badge--%s">%s</span>',
			esc_attr( $siniflar[ $k->durum ] ?? 'neutral' ),
			esc_html( PREVELSTOCK_Admin::durum_etiketi( $k->durum ) )
		);

		if ( $k->gonderim ) {
			$cikti .= '<br><small>' . esc_html( PREVELSTOCK_Admin::tarih( $k->gonderim ) );
			$cikti .= $k->gonderim_kanal ? ', ' . esc_html( $kanal_adi( $k->gonderim_kanal ) ) : '';
			$cikti .= '</small>';
		}

		if ( $k->tiklama ) {
			$cikti .= '<br><small>' . esc_html__( 'clicked', 'prevel-stock-notifier' ) . ( $k->tiklama_kanal ? ', ' . esc_html( $kanal_adi( $k->tiklama_kanal ) ) : '' ) . '</small>';
		}

		if ( $k->siparis_id ) {
			$siparis = wc_get_order( (int) $k->siparis_id );

			// HPOS-safe: the order screen URL comes from the order itself.
			$cikti .= $siparis
				? '<br><small><a href="' . esc_url( $siparis->get_edit_order_url() ) . '">' . esc_html( sprintf( '#%s', $siparis->get_order_number() ) ) . '</a></small>'
				: '<br><small>#' . (int) $k->siparis_id . '</small>';
		}

		if ( $k->hata ) {
			$cikti .= '<br><small class="prsn-durum prsn-durum--danger">' . esc_html( $k->hata ) . '</small>';
		}

		return $cikti;
	}

	/**
	 * Varsayılan sütun çıktısı.
	 *
	 * @param object $k   Satır.
	 * @param string $sut Sütun adı.
	 * @return string
	 */
	public function column_default( $k, $sut ) {
		switch ( $sut ) {
			case 'eposta':
				/*
				 * E-posta yoksa sütun BOŞ kalır.
				 *
				 * Önceden telefon basılıyordu ("kimlik olarak"), ama sütunun
				 * adı E-posta ve yanında zaten Telefon sütunu var: aynı numara
				 * iki kez görünüyor ve müşteri e-posta vermiş gibi duruyordu.
				 */
				return $k->eposta
					? esc_html( $k->eposta )
					: '<span aria-hidden="true" class="prsn-muted">&ndash;</span><span class="screen-reader-text">'
						. esc_html__( 'No email address', 'prevel-stock-notifier' ) . '</span>';

			case 'skor':
				return (int) $k->skor;

			case 'olusturma':
				return esc_html( PREVELSTOCK_Admin::tarih( $k->olusturma ) );

			default:
				return isset( $k->$sut ) ? esc_html( $k->$sut ) : '';
		}
	}

	/**
	 * Kayıt yoksa.
	 */
	public function no_items() {
		esc_html_e( 'No alerts yet.', 'prevel-stock-notifier' );
	}
}
