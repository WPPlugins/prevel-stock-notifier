<?php
/**
 * Ürün/varyasyon kırılımı — sıralanabilir, aranabilir, sayfalanabilir liste.
 *
 * Müşteri listesiyle aynı yapıdadır (WP_List_Table): kolon başlıklarından
 * sıralama, arama kutusu, stok durumu süzgeci ve sayfalama. Önceden düz bir
 * HTML tablosuydu; sabit sıralama ve 200 satır tavanı vardı, ürün çoğaldıkça
 * kullanılamaz hâle geliyordu.
 *
 * Toplu işlem YOK: bu ekran özet gösterir, kayıt üzerinde işlem yapılmaz.
 * Ürün adına tıklandığında o ürünün talepleri müşteri listesinde açılır.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class PREVELSTOCK_Report_Table extends WP_List_Table {

	/** @var int Toplam satır (sayfalama için). */
	private $toplam = 0;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'report-row',
				'plural'   => 'report-rows',
				'ajax'     => false,
			)
		);
	}

	/**
	 * @return array
	 */
	public function get_columns() {
		$sutunlar = array(
			'urun'       => __( 'Product', 'prevel-stock-notifier' ),
			'varyant'    => __( 'Variation', 'prevel-stock-notifier' ),
			'bekleyen'   => __( 'Waiting', 'prevel-stock-notifier' ),
			'gonderilen' => __( 'Notified', 'prevel-stock-notifier' ),
			'donusen'    => __( 'Ordered', 'prevel-stock-notifier' ),
			'stok'       => __( 'Stock', 'prevel-stock-notifier' ),
		);

		/**
		 * Columns of the product table (key => label). An extension that adds a column fills it on
		 * prevelstock_report_rows and prints it on prevelstock_report_column.
		 *
		 * @param array $sutunlar key => label.
		 */
		return (array) apply_filters( 'prevelstock_report_columns', $sutunlar );
	}

	/**
	 * Sıralanabilir sütunlar.
	 *
	 * Stok sütunu sıralanamaz: değer veritabanından değil, her satırda
	 * WooCommerce ürün nesnesinden okunuyor. SQL ile sıralanamaz.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		$sutunlar = array(
			'bekleyen'   => array( 'bekleyen', true ),
			'gonderilen' => array( 'gonderilen', false ),
			'donusen'    => array( 'donusen', false ),
		);

		/**
		 * Sortable columns of the product table. A column added by an extension is sorted by that
		 * extension on prevelstock_report_rows.
		 *
		 * @param array $sutunlar key => array( orderby, descending first ).
		 */
		return (array) apply_filters( 'prevelstock_report_sortable_columns', $sutunlar );
	}

	/**
	 * Stok durumu süzgeci.
	 *
	 * @return array
	 */
	protected function get_views() {
		$aktif = isset( $_GET['stok'] ) ? sanitize_key( wp_unslash( $_GET['stok'] ) ) : ''; // phpcs:ignore
		$temel = PREVELSTOCK_Admin::url( 'rapor' );

		$sayilar = $this->stok_sayilari();

		$etiketler = array(
			''           => __( 'All', 'prevel-stock-notifier' ),
			'outofstock' => __( 'Out of stock', 'prevel-stock-notifier' ),
			'instock'    => __( 'In stock', 'prevel-stock-notifier' ),
		);

		$cikti = array();

		foreach ( $etiketler as $anahtar => $etiket ) {
			$url = $anahtar ? add_query_arg( 'stok', $anahtar, $temel ) : $temel;

			$cikti[ $anahtar ? $anahtar : 'tumu' ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $url ),
				$aktif === $anahtar ? ' class="current"' : '',
				esc_html( $etiket ),
				isset( $sayilar[ $anahtar ] ) ? (int) $sayilar[ $anahtar ] : 0
			);
		}

		return $cikti;
	}

	/**
	 * Süzgeç bağlantılarındaki sayılar.
	 *
	 * @return array
	 */
	private function stok_sayilari() {
		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();

		$hedefler = $wpdb->get_col( // phpcs:ignore
			"SELECT DISTINCT CASE WHEN varyasyon_id > 0 THEN varyasyon_id ELSE urun_id END
			 FROM {$tablo} WHERE durum <> 'iptal'" // phpcs:ignore
		);

		$sayilar = array(
			''           => count( $hedefler ),
			'instock'    => 0,
			'outofstock' => 0,
		);

		foreach ( $hedefler as $id ) {
			$urun = wc_get_product( (int) $id );

			if ( ! $urun ) {
				continue;
			}

			$anahtar = $urun->is_in_stock() ? 'instock' : 'outofstock';
			++$sayilar[ $anahtar ];
		}

		return $sayilar;
	}

	/**
	 * Veriyi hazırla.
	 */
	public function prepare_items() {
		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();

		$izinli = array( 'bekleyen', 'gonderilen', 'donusen', 'toplam' );
		$sirala = isset( $_GET['orderby'] ) && in_array( $_GET['orderby'], $izinli, true ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'bekleyen'; // phpcs:ignore
		$yon    = ( isset( $_GET['order'] ) && 'asc' === strtolower( $_GET['order'] ) ) ? 'ASC' : 'DESC'; // phpcs:ignore

		$arama = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore

		/*
		 * Arama ürün ADINDA yapılır; ad wp_posts'ta durduğu için önce eşleşen
		 * ürün kimlikleri bulunur, sonra gruplama sorgusu onlarla sınırlanır.
		 */
		$arama_sql = '';

		if ( '' !== $arama ) {
			$idler = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_title LIKE %s", // phpcs:ignore
					'%' . $wpdb->esc_like( $arama ) . '%'
				)
			);

			if ( ! $idler ) {
				$this->items           = array();
				$this->toplam          = 0;
				$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
				$this->set_pagination_args(
					array(
						'total_items' => 0,
						'per_page'    => 20,
					)
				);

				return;
			}

			$yer       = implode( ',', array_map( 'absint', $idler ) );
			$arama_sql = " AND ( urun_id IN ({$yer}) OR varyasyon_id IN ({$yer}) )";
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix; every value is prepared or cast.
		$satirlar = $wpdb->get_results( // phpcs:ignore
			"SELECT urun_id, varyasyon_id, MAX(varyant_etiket) varyant_etiket,
					COUNT(*) toplam,
					SUM(durum='bekliyor') bekleyen,
					SUM(gonderim IS NOT NULL) gonderilen,
					SUM(durum='donustu') donusen
			 FROM {$tablo}
			 WHERE durum <> 'iptal' {$arama_sql}
			 GROUP BY urun_id, varyasyon_id
			 ORDER BY {$sirala} {$yon}, toplam DESC" // phpcs:ignore
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		/**
		 * Rows of the product table, before the stock filter and the paging. An extension that added
		 * a column sets its value on each row here (and sorts the rows when its column is the one sorted).
		 *
		 * @param array $satirlar Rows: urun_id, varyasyon_id, varyant_etiket, toplam, bekleyen, gonderilen, donusen.
		 */
		$satirlar = array_values( (array) apply_filters( 'prevelstock_report_rows', (array) $satirlar ) );

		// Stok süzgeci SQL'de yapılamaz (stok WooCommerce nesnesinde), burada elenir.
		$stok = isset( $_GET['stok'] ) ? sanitize_key( wp_unslash( $_GET['stok'] ) ) : ''; // phpcs:ignore

		if ( 'instock' === $stok || 'outofstock' === $stok ) {
			$satirlar = array_values(
				array_filter(
					$satirlar,
					function ( $s ) use ( $stok ) {
						$urun = wc_get_product( $s->varyasyon_id ? $s->varyasyon_id : $s->urun_id );

						if ( ! $urun ) {
							return false;
						}

						return 'instock' === $stok ? $urun->is_in_stock() : ! $urun->is_in_stock();
					}
				)
			);
		}

		$sayfa_basi = 20;
		$sayfa      = max( 1, (int) $this->get_pagenum() );

		$this->toplam = count( $satirlar );
		$this->items  = array_slice( $satirlar, ( $sayfa - 1 ) * $sayfa_basi, $sayfa_basi );

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$this->set_pagination_args(
			array(
				'total_items' => $this->toplam,
				'per_page'    => $sayfa_basi,
				'total_pages' => (int) ceil( $this->toplam / $sayfa_basi ),
			)
		);
	}

	/**
	 * Ürün sütunu.
	 *
	 * @param object $s Satır.
	 * @return string
	 */
	public function column_urun( $s ) {
		$urun = wc_get_product( $s->urun_id );

		if ( ! $urun ) {
			return sprintf( '#%d', (int) $s->urun_id );
		}

		$eylemler = array(
			'talepler' => sprintf(
				'<a href="%s">%s</a>',
				esc_url(
					add_query_arg(
						array(
							'page' => 'prevelstock',
							'urun' => (int) $s->urun_id,
						),
						admin_url( 'admin.php' )
					)
				),
				esc_html__( 'View requests', 'prevel-stock-notifier' )
			),
			'duzenle'  => sprintf(
				'<a href="%s">%s</a>',
				esc_url( get_edit_post_link( $s->urun_id ) ),
				esc_html__( 'Edit product', 'prevel-stock-notifier' )
			),
		);

		$uyari = 'publish' === get_post_status( $s->urun_id )
			? ''
			: '<br><small class="prsn-durum prsn-durum--danger">' . esc_html__( 'not published', 'prevel-stock-notifier' ) . '</small>';

		$varyant = PREVELSTOCK_Subscription::varyant_etiketi_goster( $s );

		return sprintf(
			'<strong><a href="%s">%s</a></strong>%s%s%s',
			esc_url( get_permalink( $s->urun_id ) ),
			esc_html( $urun->get_name() ),
			'' !== $varyant ? '<span class="prsn-mobil-varyant">' . esc_html( $varyant ) . '</span>' : '',
			$uyari,
			$this->row_actions( $eylemler )
		);
	}

	/**
	 * @param object $s Satır.
	 * @return string
	 */
	public function column_varyant( $s ) {
		$etiket = PREVELSTOCK_Subscription::varyant_etiketi_goster( $s );

		return '' !== $etiket
			? esc_html( $etiket )
			: '<span class="prsn-muted">' . esc_html__( 'whole product', 'prevel-stock-notifier' ) . '</span>';
	}

	/**
	 * @param object $s Satır.
	 * @return string
	 */
	public function column_stok( $s ) {
		$urun = wc_get_product( $s->varyasyon_id ? $s->varyasyon_id : $s->urun_id );

		if ( ! $urun ) {
			return '&ndash;';
		}

		if ( ! $urun->is_in_stock() ) {
			return '<span class="prsn-durum prsn-durum--danger">0</span>';
		}

		// Adet gösterilir; stok takibi kapalı ürünlerde miktar null gelir.
		$adet = $urun->get_stock_quantity();

		return '<span class="prsn-durum prsn-durum--ok">'
			. esc_html( null === $adet ? __( 'yes', 'prevel-stock-notifier' ) : $adet )
			. '</span>';
	}

	/**
	 * @param object $s   Satır.
	 * @param string $sut Sütun.
	 * @return string
	 */
	public function column_default( $s, $sut ) {
		switch ( $sut ) {
			case 'bekleyen':
			case 'gonderilen':
			case 'donusen':
				$deger = (int) $s->{$sut};

				return $deger ? (string) $deger : '<span class="prsn-muted">0</span>';
		}

		/**
		 * Cell of a column added by an extension. The returned HTML is printed through wp_kses_post().
		 *
		 * @param string $html Cell HTML.
		 * @param string $sut  Column key.
		 * @param object $s    Row.
		 */
		return wp_kses_post( (string) apply_filters( 'prevelstock_report_column', '', $sut, $s ) );
	}

	/**
	 * Boş liste metni.
	 */
	public function no_items() {
		esc_html_e( 'No data yet.', 'prevel-stock-notifier' );
	}
}
