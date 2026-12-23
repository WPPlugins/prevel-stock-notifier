<?php
/**
 * Hesabım → "Takip Ettiklerim" sekmesi.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Account {

	/** Varsayılan uç nokta adı. Gerçek değer için endpoint() kullan. */
	const ENDPOINT = 'stock-alerts';

	/**
	 * Hesabım uç noktasının adresi.
	 *
	 * Çevrilebilir: Türkçe kurulumda .mo dosyası "stok-takip" döndürür, böylece
	 * müşteriye görünen URL de yerelleşir. Filtreyle tamamen ezilebilir.
	 *
	 * @return string
	 */
	public static function endpoint() {
		$slug = _x( 'stock-alerts', 'My Account endpoint slug', 'prevel-stock-notifier' );

		return sanitize_title( apply_filters( 'prevelstock_account_endpoint', $slug ) );
	}

	/**
	 * Kancaları bağla.
	 */
	public static function baslat() {
		add_action( 'init', array( __CLASS__, 'endpoint_ekle' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ), 20 );

		// The slug is translatable, so it is read at init (WordPress 6.7 warns about translations loaded earlier).
		add_action(
			'init',
			static function () {
				add_action( 'woocommerce_account_' . self::endpoint() . '_endpoint', array( __CLASS__, 'icerik' ) );
			},
			5
		);
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'sorgu_degiskeni' ) );
		add_action( 'template_redirect', array( __CLASS__, 'birakma' ) );
	}

	/**
	 * Endpoint kaydı.
	 *
	 * Aktivasyonda değil init'te kaydediyoruz; eklenti sonradan etkinleştirilse
	 * bile kural mevcut olsun. Kalıcı bağlantı yenilemesi yalnızca kural
	 * eksikse yapılır (her istekte flush pahalıdır).
	 */
	public static function endpoint_ekle() {
		$uc = self::endpoint();

		add_rewrite_endpoint( $uc, EP_ROOT | EP_PAGES );

		/*
		 * Boolean bayrağa GÜVENME.
		 *
		 * Önceki sürümde "flush yapıldı" diye bir option tutuluyordu; option
		 * yazılmış ama kural üretilmemişti ve Hesabım sekmesi 404 veriyordu.
		 * Bayrak, işin yapıldığını değil yalnızca denendiğini kanıtlıyor.
		 *
		 * Bunun yerine kuralın kendisi aranır. Yoksa yeniden üretilir —
		 * uç nokta adı değişse (çeviri/filtre) bile kendini onarır.
		 *
		 * Kontrol ucuz: tek option okuması, istek başına bir kez.
		 */
		if ( self::kural_var( $uc ) ) {
			return;
		}

		flush_rewrite_rules( false );
	}

	/**
	 * Uç noktaya ait rewrite kuralı üretilmiş mi.
	 *
	 * @param string $uc Uç nokta adı.
	 * @return bool
	 */
	private static function kural_var( $uc ) {
		$kurallar = get_option( 'rewrite_rules' );

		if ( ! is_array( $kurallar ) || empty( $kurallar ) ) {
			return true; // Kalıcı bağlantılar sade/kapalı — flush işe yaramaz.
		}

		foreach ( $kurallar as $desen => $hedef ) {
			if ( false !== strpos( $desen, $uc ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * WooCommerce sorgu değişkenlerine ekle.
	 *
	 * @param array $vars Değişkenler.
	 * @return array
	 */
	public static function sorgu_degiskeni( $vars ) {
		$vars[ self::endpoint() ] = self::endpoint();

		return $vars;
	}

	/**
	 * Hesabım menüsüne ekle (Çıkış'tan önce).
	 *
	 * @param array $ogeler Menü öğeleri.
	 * @return array
	 */
	public static function menu( $ogeler ) {
		$yeni = array();

		foreach ( $ogeler as $anahtar => $etiket ) {
			if ( 'customer-logout' === $anahtar ) {
				$yeni[ self::endpoint() ] = __( 'My Stock Alerts', 'prevel-stock-notifier' );
			}

			$yeni[ $anahtar ] = $etiket;
		}

		if ( ! isset( $yeni[ self::endpoint() ] ) ) {
			$yeni[ self::endpoint() ] = __( 'My Stock Alerts', 'prevel-stock-notifier' );
		}

		return $yeni;
	}

	/**
	 * Sekme içeriği.
	 */
	public static function icerik() {
		$kullanici = wp_get_current_user();
		$kayitlar  = PREVELSTOCK_Subscription::musteri_takipleri( $kullanici->user_email, $kullanici->ID );

		if ( ! $kayitlar ) {
			echo '<p>' . esc_html__( 'You are not following any products yet. Use the back-in-stock button on any out-of-stock product.', 'prevel-stock-notifier' ) . '</p>';
			return;
		}

		$durumlar = array(
			'onay'       => __( 'Waiting for email confirmation', 'prevel-stock-notifier' ),
			'bekliyor'   => __( 'Waiting', 'prevel-stock-notifier' ),
			'kuyrukta'   => __( 'Sending', 'prevel-stock-notifier' ),
			'gonderildi' => __( 'Notified', 'prevel-stock-notifier' ),
			'donustu'    => __( 'Purchased', 'prevel-stock-notifier' ),
			'hata'       => __( 'Failed', 'prevel-stock-notifier' ),
		);
		?>
		<table class="woocommerce-orders-table shop_table prevelstock-takipler">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'prevel-stock-notifier' ); ?></th>
					<th><?php esc_html_e( 'Variation', 'prevel-stock-notifier' ); ?></th>
					<th><?php esc_html_e( 'Date', 'prevel-stock-notifier' ); ?></th>
					<th><?php esc_html_e( 'Status', 'prevel-stock-notifier' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $kayitlar as $k ) : ?>
				<?php
				$urun  = wc_get_product( $k->urun_id );
				$hedef = $k->varyasyon_id ? wc_get_product( $k->varyasyon_id ) : $urun;

				if ( ! $urun ) {
					continue;
				}
				?>
				<tr>
					<td>
						<a href="<?php echo esc_url( get_permalink( $k->urun_id ) ); ?>"><?php echo esc_html( $urun->get_name() ); ?></a>
						<?php if ( $hedef && $hedef->is_in_stock() ) : ?>
							<br><small style="color:#1c6b3d"><?php esc_html_e( 'in stock now', 'prevel-stock-notifier' ); ?></small>
						<?php endif; ?>
					</td>
					<td><?php echo $k->varyant_etiket ? esc_html( $k->varyant_etiket ) : '&ndash;'; ?></td>
					<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), $k->olusturma ) ); ?></td>
					<td>
						<span class="prevelstock-rozet <?php echo esc_attr( $k->durum ); ?>">
							<?php echo esc_html( $durumlar[ $k->durum ] ?? $k->durum ); ?>
						</span>
					</td>
					<td>
						<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'prevelstock_unsub_id', (int) $k->id ), 'prevelstock_unsub_' . $k->id ) ); ?>"
							class="button"><?php esc_html_e( 'Stop following', 'prevel-stock-notifier' ); ?></a>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Hesabım sayfasından takibi bırakma.
	 *
	 * Kimlik doğrulaması iki katmanlı: nonce + kaydın gerçekten bu kullanıcıya
	 * ait olması. Yalnızca nonce yeterli değil; başka bir kullanıcının kayıt
	 * kimliği tahmin edilebilir.
	 */
	public static function birakma() {
		if ( empty( $_GET['prevelstock_unsub_id'] ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$id = absint( $_GET['prevelstock_unsub_id'] ); // phpcs:ignore

		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'prevelstock_unsub_' . $id ) ) {
			// Never a silent no-op (Kalite §12, item 9): the list is shown again with the reason.
			wc_add_notice( __( 'This page has expired. Reload and try again.', 'prevel-stock-notifier' ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( self::endpoint() ) );
			exit;
		}

		global $wpdb;

		$tablo     = PREVELSTOCK_Database::abone_tablo();
		$kullanici = wp_get_current_user();

		$kayit = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$tablo} WHERE id = %d AND (kullanici_id = %d OR eposta = %s)", // phpcs:ignore
				$id,
				$kullanici->ID,
				$kullanici->user_email
			)
		);

		if ( $kayit ) {
			PREVELSTOCK_Subscription::iptal( $kayit->id );
			wc_add_notice( __( 'You have stopped following this product.', 'prevel-stock-notifier' ), 'success' );
		}

		wp_safe_redirect( wc_get_account_endpoint_url( self::endpoint() ) );
		exit;
	}
}
