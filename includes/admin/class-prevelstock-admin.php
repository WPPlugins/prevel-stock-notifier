<?php
/**
 * Admin screen: Requests, Report, Settings, Log.
 *
 * Its own top-level menu (no shared "Prevel" menu); the UI kit loads only on this screen.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page.
 */
class PREVELSTOCK_Admin {

	const YETKI = 'manage_woocommerce';
	const SLUG  = 'prevelstock';

	/** @var string Screen hook suffix from add_menu_page(). */
	private static $hook = '';

	/**
	 * Hooks.
	 */
	public static function baslat() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'islemler' ) );
		add_action( 'admin_notices', array( __CLASS__, 'uyarilar' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'varliklar' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PREVELSTOCK_FILE ), array( __CLASS__, 'eklenti_baglantilari' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'satir_baglantilari' ), 10, 2 );
	}

	/**
	 * Top-level menu. The page slug stays "prevelstock" so bookmarks from 0.16.x
	 * (admin.php?page=prevelstock) keep working.
	 */
	public static function menu() {
		self::$hook = (string) add_menu_page(
			__( 'Stock Notifier', 'prevel-stock-notifier' ),
			__( 'Stock Notifier', 'prevel-stock-notifier' ),
			self::YETKI,
			self::SLUG,
			array( __CLASS__, 'sayfa' ),
			'dashicons-bell',
			56
		);
	}

	/**
	 * Kit styles on our screen only.
	 *
	 * @param string $hook Current screen hook.
	 */
	public static function varliklar( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}

		wp_enqueue_style( 'prevelstock-kit', PREVELSTOCK_URL . 'assets/ui/kit.css', array(), PREVELSTOCK_VERSION );
		wp_enqueue_style( 'prevelstock-admin', PREVELSTOCK_URL . 'assets/ui/admin.css', array( 'prevelstock-kit' ), PREVELSTOCK_VERSION );

		if ( 'ayarlar' === self::sekme() ) {
			wp_enqueue_script( 'prevelstock-ayarlar', PREVELSTOCK_URL . 'assets/ui/ayarlar.js', array(), PREVELSTOCK_VERSION, true );
			wp_add_inline_script(
				'prevelstock-ayarlar',
				'window.prevelStockAyarlar = ' . wp_json_encode(
					array(
						'koken'    => PREVELSTOCK_Frontend::koken( home_url( '/' ) ),
						/* translators: %s: contrast ratio, for example 2.9 */
						'kontrast' => __( 'These two colours are hard to read together (contrast %s:1; at least 4.5:1 is recommended).', 'prevel-stock-notifier' ),
					)
				) . ';',
				'before'
			);
		}
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function eklenti_baglantilari( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'ayarlar' ) ) . '">' . esc_html__( 'Settings', 'prevel-stock-notifier' ) . '</a>' );

		if ( ! self::pro_etkin() ) {
			$links[] = '<a href="' . esc_url( self::pro_url( 'plugins' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get Pro', 'prevel-stock-notifier' ) . '</a>';
		}

		return $links;
	}

	/**
	 * Documentation and Support under the plugin description on the Plugins screen.
	 *
	 * @param array  $links Row meta links.
	 * @param string $dosya Plugin basename of the row.
	 * @return array
	 */
	public static function satir_baglantilari( $links, $dosya ) {
		if ( plugin_basename( PREVELSTOCK_FILE ) !== $dosya ) {
			return $links;
		}

		$links[] = '<a href="https://getprevel.com/docs/prevel-stock-notifier/" target="_blank" rel="noopener">' . esc_html__( 'Documentation', 'prevel-stock-notifier' ) . '</a>';
		$links[] = '<a href="https://getprevel.com/support/" target="_blank" rel="noopener">' . esc_html__( 'Support', 'prevel-stock-notifier' ) . '</a>';

		return $links;
	}

	/**
	 * Whether Stock Notifier Pro is active.
	 *
	 * @return bool
	 */
	public static function pro_etkin() {
		return defined( 'PREVELSTOCK_PRO_VERSION' );
	}

	/**
	 * Campaign tag that tells which link was used.
	 *
	 * @param string $yer Where the link sits (plugins, settings).
	 * @return array
	 */
	private static function utm( $yer ) {
		return array(
			'utm_source'   => 'plugin',
			'utm_medium'   => sanitize_key( $yer ),
			'utm_campaign' => 'prevel-stock-notifier',
		);
	}

	/**
	 * Stock Notifier Pro checkout (Freemius).
	 *
	 * @param string $yer Where the link sits (plugins, settings).
	 * @return string
	 */
	public static function pro_url( $yer ) {
		return add_query_arg( self::utm( $yer ), 'https://checkout.freemius.com/plugin/48928/plan/86416/' );
	}

	/**
	 * What Pro adds, on the plugin page at getprevel.com.
	 *
	 * @param string $yer Where the link sits (settings).
	 * @return string
	 */
	public static function pro_ozellik_url( $yer ) {
		return add_query_arg( self::utm( $yer ), 'https://getprevel.com/plugins/prevel-stock-notifier/' ) . '#pro';
	}

	/**
	 * What Stock Notifier Pro adds. Shown on the settings page while Pro is not active; nothing here exists in this plugin.
	 *
	 * @return string[]
	 */
	public static function pro_ozellikleri() {
		return array(
			__( 'Back-in-stock alerts by WhatsApp, through your own WhatsApp Business account', 'prevel-stock-notifier' ),
			__( 'Step-by-step WhatsApp setup with a live check of the token, number and template', 'prevel-stock-notifier' ),
			__( 'A WhatsApp template for each site language', 'prevel-stock-notifier' ),
			__( 'Revenue from orders placed after an alert, with click and order rates', 'prevel-stock-notifier' ),
			__( 'Excel and CSV export of every alert', 'prevel-stock-notifier' ),
			__( 'Send an alert by WhatsApp or on both channels from the Requests list', 'prevel-stock-notifier' ),
			__( 'Each WhatsApp alert written into Chatwoot as a private note', 'prevel-stock-notifier' ),
		);
	}

	/**
	 * Admin URL of a tab.
	 *
	 * @param string $sekme Tab key.
	 * @param array  $ek    Extra query args.
	 * @return string
	 */
	public static function url( $sekme = '', array $ek = array() ) {
		$args = array( 'page' => self::SLUG );

		if ( '' !== $sekme ) {
			$args['tab'] = $sekme;
		}

		return add_query_arg( array_merge( $args, $ek ), admin_url( 'admin.php' ) );
	}

	/**
	 * Active tab.
	 *
	 * @return string
	 */
	private static function sekme() {
		$s = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'talepler'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.

		return array_key_exists( $s, self::sekmeler() ) ? $s : 'talepler';
	}

	/**
	 * Tabs: key => label.
	 *
	 * @return array
	 */
	private static function sekmeler() {
		$sekmeler = array(
			'talepler' => __( 'Requests', 'prevel-stock-notifier' ),
			'rapor'    => __( 'Report', 'prevel-stock-notifier' ),
			'ayarlar'  => __( 'Settings', 'prevel-stock-notifier' ),
		);

		/**
		 * Tabs of the admin page (key => label). An extension adds its own tab before "Log" and
		 * prints it on the prevelstock_admin_tab_<key> action.
		 *
		 * @param array $sekmeler Tabs.
		 */
		$sekmeler = (array) apply_filters( 'prevelstock_admin_tabs', $sekmeler );

		$sekmeler['log'] = __( 'Log', 'prevel-stock-notifier' );

		return $sekmeler;
	}

	/**
	 * Status label of a subscriber row.
	 *
	 * @param string $durum Stored status key.
	 * @return string
	 */
	public static function durum_etiketi( $durum ) {
		$etiketler = array(
			'onay'       => __( 'Unconfirmed', 'prevel-stock-notifier' ),
			'bekliyor'   => __( 'Waiting', 'prevel-stock-notifier' ),
			'kuyrukta'   => __( 'Queued', 'prevel-stock-notifier' ),
			'gonderildi' => __( 'Notified', 'prevel-stock-notifier' ),
			'donustu'    => __( 'Ordered', 'prevel-stock-notifier' ),
			'hata'       => __( 'Error', 'prevel-stock-notifier' ),
			'iptal'      => __( 'Cancelled', 'prevel-stock-notifier' ),
		);

		return isset( $etiketler[ $durum ] ) ? $etiketler[ $durum ] : (string) $durum;
	}

	/**
	 * Date and time in the site's format and time zone.
	 *
	 * @param string $mysql Stored local date (current_time( 'mysql' )).
	 * @return string
	 */
	public static function tarih( $mysql ) {
		if ( ! $mysql ) {
			return '';
		}

		return mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $mysql );
	}

	/**
	 * Admin page.
	 */
	public static function sayfa() {
		if ( ! current_user_can( self::YETKI ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'prevel-stock-notifier' ) );
		}

		$sekme    = self::sekme();
		$sekmeler = self::sekmeler();
		?>
		<div class="wrap prsn-app">
			<header class="prsn-header">
				<h1 class="prsn-header__title">
					<?php esc_html_e( 'Stock Notifier', 'prevel-stock-notifier' ); ?>
					<span class="prsn-header__version"><?php echo esc_html( 'v' . PREVELSTOCK_VERSION ); ?></span>
				</h1>
				<?php
				/**
				 * Header, after the title (an extension may show its status here).
				 */
				do_action( 'prevelstock_admin_header' );
				?>
				<nav class="prsn-header__links" aria-label="<?php esc_attr_e( 'Help', 'prevel-stock-notifier' ); ?>">
					<a href="https://getprevel.com/docs/prevel-stock-notifier/" target="_blank" rel="noopener"><?php esc_html_e( 'Documentation', 'prevel-stock-notifier' ); ?></a>
					<a href="https://getprevel.com/support/" target="_blank" rel="noopener"><?php esc_html_e( 'Support', 'prevel-stock-notifier' ); ?></a>
				</nav>
			</header>

			<nav class="prsn-tabs" aria-label="<?php esc_attr_e( 'Sections', 'prevel-stock-notifier' ); ?>">
				<?php foreach ( $sekmeler as $anahtar => $etiket ) : ?>
					<a href="<?php echo esc_url( self::url( $anahtar ) ); ?>"<?php echo $sekme === $anahtar ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $etiket ); ?></a>
				<?php endforeach; ?>
			</nav>

			<hr class="wp-header-end">

			<div class="prsn-body"><div class="prsn-stack">
				<?php
				switch ( $sekme ) {
					case 'rapor':
						self::sekme_rapor();
						break;
					case 'ayarlar':
						self::sekme_ayarlar();
						break;
					case 'log':
						self::sekme_log();
						break;
					case 'talepler':
						self::sekme_talepler();
						break;
					default:
						/**
						 * A tab added through prevelstock_admin_tabs.
						 */
						do_action( 'prevelstock_admin_tab_' . $sekme );
				}
				?>
			</div></div>
		</div>
		<?php
	}

	/* ----- Requests ----- */

	/**
	 * Requests tab.
	 */
	private static function sekme_talepler() {
		$tablo = new PREVELSTOCK_List_Table();
		$tablo->prepare_items();
		?>
		<section class="prsn-card prsn-card--tablo">
			<div class="prsn-card__body">
				<form method="get">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
					<?php
					$tablo->views();
					$tablo->search_box( __( 'Search', 'prevel-stock-notifier' ), 'prevelstock-search' );
					?>
				</form>

				<form method="post">
					<?php
					/*
					 * No separate wp_nonce_field here: WP_List_Table::display_tablenav() already prints a
					 * _wpnonce for "bulk-<plural>". A second _wpnonce would make two fields with the same
					 * name, PHP keeps the last one and the check fails ("the link you followed has expired").
					 */
					$tablo->display();
					?>
				</form>
			</div>
		</section>
		<?php

		/**
		 * After the requests table.
		 */
		do_action( 'prevelstock_admin_requests_after_table' );
	}

	/* ----- Report ----- */

	/**
	 * Report tab: how many people wait for which product and variation.
	 */
	private static function sekme_rapor() {
		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();

		$ozet = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT
				COUNT(*) toplam,
				SUM(durum='bekliyor') bekleyen,
				SUM(gonderim IS NOT NULL) gonderilen,
				SUM(durum='donustu') donusen
			 FROM {$tablo}" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$kutular = array(
			__( 'Waiting', 'prevel-stock-notifier' )      => (int) $ozet->bekleyen,
			__( 'Notified', 'prevel-stock-notifier' )     => (int) $ozet->gonderilen,
			__( 'Ordered', 'prevel-stock-notifier' )      => (int) $ozet->donusen,
			__( 'All requests', 'prevel-stock-notifier' ) => (int) $ozet->toplam,
		);
		?>
		<div class="prsn-grid">
			<?php foreach ( $kutular as $etiket => $sayi ) : ?>
				<div class="prsn-card prsn-stat">
					<div class="prsn-stat__label"><?php echo esc_html( $etiket ); ?></div>
					<div class="prsn-stat__value"><?php echo esc_html( number_format_i18n( $sayi ) ); ?></div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		/**
		 * After the summary figures.
		 *
		 * @param object $ozet Totals: toplam, bekleyen, gonderilen, donusen.
		 */
		do_action( 'prevelstock_admin_report_after_summary', $ozet );

		$rapor = new PREVELSTOCK_Report_Table();
		$rapor->prepare_items();
		?>
		<section class="prsn-card prsn-card--tablo">
			<header class="prsn-card__head">
				<div>
					<h2 class="prsn-card__title"><?php esc_html_e( 'By product and variation', 'prevel-stock-notifier' ); ?></h2>
					<p class="prsn-card__desc"><?php esc_html_e( 'The waiting column shows how much of which product and size to reorder.', 'prevel-stock-notifier' ); ?></p>
				</div>
			</header>
			<div class="prsn-card__body">
				<form method="get">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
					<input type="hidden" name="tab" value="rapor">
					<?php
					if ( isset( $_GET['stok'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
						printf( '<input type="hidden" name="stok" value="%s">', esc_attr( sanitize_key( wp_unslash( $_GET['stok'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					}

					$rapor->views();
					$rapor->search_box( __( 'Search product', 'prevel-stock-notifier' ), 'prevelstock-rapor-search' );
					$rapor->display();
					?>
				</form>
			</div>
		</section>
		<?php
	}

	/* ----- Log ----- */

	/**
	 * Log tab: the latest 200 entries.
	 */
	private static function sekme_log() {
		global $wpdb;

		$log   = PREVELSTOCK_Database::log_tablo();
		$abone = PREVELSTOCK_Database::abone_tablo();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix; every value is prepared or cast.
		$satirlar = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT l.*, a.eposta, a.telefon, a.urun_id FROM {$log} l
			 LEFT JOIN {$abone} a ON a.id = l.abone_id
			 ORDER BY l.id DESC LIMIT 200" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$kanallar = array( 'sistem' => __( 'System', 'prevel-stock-notifier' ) );

		foreach ( PREVELSTOCK_Queue::kanallar() as $ad => $tanim ) {
			$kanallar[ $ad ] = $tanim['ad'];
		}

		// Entries written before a channel was moved out keep a readable name.
		$kanallar += array( 'whatsapp' => 'WhatsApp' );

		/*
		 * Recipient of the entry: the address on the channel it went through (a message sent to a
		 * phone shows the number, not the email of the same alert).
		 */
		$alici = static function ( $s ) {
			if ( 'eposta' !== $s->kanal && ! empty( $s->telefon ) ) {
				$goster = PREVELSTOCK_Phone::goster( $s->telefon );
				return $goster ? $goster : $s->telefon;
			}

			return $s->eposta ? $s->eposta : '#' . $s->abone_id;
		};
		?>
		<section class="prsn-card">
			<header class="prsn-card__head">
				<div>
					<h2 class="prsn-card__title"><?php esc_html_e( 'Latest 200 entries', 'prevel-stock-notifier' ); ?></h2>
				</div>
			</header>
			<div class="prsn-card__body">
				<?php if ( ! $satirlar ) : ?>
					<div class="prsn-empty">
						<p class="prsn-empty__title"><?php esc_html_e( 'Nothing logged yet', 'prevel-stock-notifier' ); ?></p>
						<p class="prsn-empty__text"><?php esc_html_e( 'Every sent notification and every error appears here.', 'prevel-stock-notifier' ); ?></p>
					</div>
				<?php else : ?>
					<div class="prsn-table-wrap">
						<table class="prsn-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Date', 'prevel-stock-notifier' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Channel', 'prevel-stock-notifier' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Recipient', 'prevel-stock-notifier' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Result', 'prevel-stock-notifier' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Message', 'prevel-stock-notifier' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $satirlar as $s ) : ?>
									<tr>
										<td><?php echo esc_html( self::tarih( $s->olusturma ) ); ?></td>
										<td><?php echo esc_html( $kanallar[ $s->kanal ] ?? $s->kanal ); ?></td>
										<td><?php echo esc_html( $alici( $s ) ); ?></td>
										<td>
											<?php if ( $s->basarili ) : ?>
												<span class="prsn-badge prsn-badge--ok"><?php esc_html_e( 'OK', 'prevel-stock-notifier' ); ?></span>
											<?php else : ?>
												<span class="prsn-badge prsn-badge--danger"><?php esc_html_e( 'Failed', 'prevel-stock-notifier' ); ?></span>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( $s->mesaj ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/* ----- Settings ----- */

	/**
	 * Settings tab.
	 */
	private static function sekme_ayarlar() {
		PREVELSTOCK_Settings::kvkk_surumu(); // Shows the consent version new alerts get.
		/*
		 * The form shows the stored values exactly as saved: with WPML/Polylang option
		 * translation, tumu() would return the translation and saving would write it over
		 * the original.
		 */
		$a = array_merge( PREVELSTOCK_Settings::varsayilanlar(), PREVELSTOCK_Settings::ham() );
		?>
		<form method="post" class="prsn-stack">
			<?php wp_nonce_field( 'prevelstock_settings' ); ?>
			<input type="hidden" name="prevelstock_action" value="ayarlar">

			<?php
			self::kart(
				__( 'General', 'prevel-stock-notifier' ),
				'',
				function () use ( $a ) {
					self::alan_secim( 'aktif', __( 'Stock alerts', 'prevel-stock-notifier' ), $a, __( 'Show the button and accept new alerts.', 'prevel-stock-notifier' ) );
					self::alan_secim( 'otomatik_gonderim', __( 'Automatic sending', 'prevel-stock-notifier' ), $a, __( 'Notify customers as soon as the product is back in stock. When off, alerts wait and you send them from the Requests tab.', 'prevel-stock-notifier' ) );
					self::alan_sayi( 'dalga_katsayi', __( 'Wave multiplier', 'prevel-stock-notifier' ), $a, __( 'When fewer items come back than people are waiting, stock × this number of people are notified first. With enough stock everyone is notified at once.', 'prevel-stock-notifier' ) );
					self::alan_sayi( 'dalga_bekleme_saat', __( 'Hours between waves', 'prevel-stock-notifier' ), $a );
					self::alan_sayi( 'azami_bildirim', __( 'Notifications per alert', 'prevel-stock-notifier' ), $a, __( 'A customer who did not buy is notified again at the next restock, up to this many times. 0 means no limit.', 'prevel-stock-notifier' ) );
					self::alan_sayi( 'kisi_limit_adet', __( 'Messages per person', 'prevel-stock-notifier' ), $a );
					self::alan_sayi( 'kisi_limit_saat', __( 'Within (hours)', 'prevel-stock-notifier' ), $a, __( 'Many messages to the same person in a short time annoy customers and lead to spam reports.', 'prevel-stock-notifier' ) );
					self::alan_sayi( 'hiz_eposta', __( 'Emails per minute', 'prevel-stock-notifier' ), $a );
				}
			);

			$v = PREVELSTOCK_Settings::metin_varsayilanlari();

			self::kart(
				__( 'Email', 'prevel-stock-notifier' ),
				__( 'Leave a text empty to use the default, which is translated into the visitor\'s language.', 'prevel-stock-notifier' ),
				function () use ( $a, $v ) {
					self::alan_secim( 'eposta_aktif', __( 'Email notifications', 'prevel-stock-notifier' ), $a );
					self::alan_secim( 'cift_onay', __( 'Double opt-in', 'prevel-stock-notifier' ), $a, __( 'Send a confirmation email first; the alert starts only after the customer clicks the link. Signed-in customers using their own account email are not asked.', 'prevel-stock-notifier' ) );
					self::alan_metin( 'eposta_konu', __( 'Subject', 'prevel-stock-notifier' ), $a, '', $v['eposta_konu'] );
					self::alan_metin( 'eposta_baslik', __( 'Heading', 'prevel-stock-notifier' ), $a, '', $v['eposta_baslik'] );
					self::alan_uzun( 'eposta_govde', __( 'Body', 'prevel-stock-notifier' ), $a, __( 'Placeholders: {product_card} (image, name, price and button) {name} {product} {variation} {price} {product_url} {button} {unsubscribe} {store}', 'prevel-stock-notifier' ), $v['eposta_govde'] );
					self::alan_metin( 'eposta_buton_metin', __( 'Button label', 'prevel-stock-notifier' ), $a, '', $v['eposta_buton_metin'] );
					self::alan_metin( 'eposta_gonderen_ad', __( 'From name', 'prevel-stock-notifier' ), $a, __( 'Empty: the WooCommerce email sender name.', 'prevel-stock-notifier' ) );
					self::alan_metin( 'eposta_gonderen_adres', __( 'From address', 'prevel-stock-notifier' ), $a, __( 'Empty: the WooCommerce email sender address.', 'prevel-stock-notifier' ) );
					self::alan_renk( 'eposta_buton_renk', __( 'Accent colour', 'prevel-stock-notifier' ), $a, __( 'Empty: the WooCommerce email base colour.', 'prevel-stock-notifier' ) );
					self::alan_sayi( 'eposta_logo_en', __( 'Logo width (px)', 'prevel-stock-notifier' ), $a );
				}
			);

			self::kart(
				__( 'Separate SMTP account', 'prevel-stock-notifier' ),
				__( 'Optional. Many mail providers limit daily sending; when stock alerts use up that limit, order emails fail. A separate account keeps them apart.', 'prevel-stock-notifier' ),
				function () use ( $a ) {
					self::alan_secim( 'smtp_aktif', __( 'Use this SMTP account', 'prevel-stock-notifier' ), $a );
					self::alan_metin( 'smtp_host', __( 'Host', 'prevel-stock-notifier' ), $a );
					self::alan_sayi( 'smtp_port', __( 'Port', 'prevel-stock-notifier' ), $a );
					self::alan_metin( 'smtp_guvenlik', __( 'Encryption (tls or ssl)', 'prevel-stock-notifier' ), $a );
					self::alan_metin( 'smtp_kullanici', __( 'Username', 'prevel-stock-notifier' ), $a );
					self::alan_gizli( 'smtp_sifre', __( 'Password', 'prevel-stock-notifier' ), $a );
					self::alan_sayi( 'smtp_uyari_esigi', __( 'Warn above (emails per day)', 'prevel-stock-notifier' ), $a, __( 'Without a separate account, a warning appears once this many alerts were sent in 24 hours. 0 turns it off.', 'prevel-stock-notifier' ) );
				}
			);

			/**
			 * Settings cards of more notification channels, after the email cards.
			 *
			 * @param array $a Stored settings merged with defaults.
			 */
			do_action( 'prevelstock_admin_settings_channels', $a );

			self::kart(
				__( 'Storefront', 'prevel-stock-notifier' ),
				__( 'With nothing chosen the button and the form follow your theme. Changes show in the preview at once and on the store after saving.', 'prevel-stock-notifier' ),
				function () use ( $a, $v ) {
					$onizleme = add_query_arg( 'prevelstock_onizleme', wp_create_nonce( 'prevelstock_onizleme' ), home_url( '/' ) );
					?>
					<div class="prsn-tasarim">
						<div class="prsn-tasarim__alanlar">
							<?php
							self::alan_liste(
								'form_duzen',
								__( 'Form layout', 'prevel-stock-notifier' ),
								$a,
								array(
									'acilir' => __( 'Dialog: opens when the button is clicked', 'prevel-stock-notifier' ),
									'satir'  => __( 'Inline: the form is shown on the product page', 'prevel-stock-notifier' ),
								)
							);
							self::alan_metin( 'buton_metin', __( 'Button label', 'prevel-stock-notifier' ), $a, '', $v['buton_metin'] );
							self::alan_metin( 'buton_alt_metin', __( 'Text under the button', 'prevel-stock-notifier' ), $a, __( 'Empty: the default text.', 'prevel-stock-notifier' ), $v['buton_alt_metin'] );
							self::alan_secim( 'buton_alt_goster', __( 'Show the text under the button', 'prevel-stock-notifier' ), $a );
							self::alan_metin( 'modal_baslik', __( 'Form title', 'prevel-stock-notifier' ), $a, '', $v['modal_baslik'] );
							self::alan_metin( 'form_gonder_metin', __( 'Submit button label', 'prevel-stock-notifier' ), $a, '', $v['form_gonder_metin'] );
							self::alan_secim( 'buton_zil', __( 'Bell icon on the button', 'prevel-stock-notifier' ), $a );
							self::alan_renk( 'buton_zemin', __( 'Button colour', 'prevel-stock-notifier' ), $a, __( "Empty: your theme's button.", 'prevel-stock-notifier' ) );
							self::alan_renk( 'buton_yazi', __( 'Button text colour', 'prevel-stock-notifier' ), $a, __( 'Empty: black or white, whichever reads better.', 'prevel-stock-notifier' ) );
							self::alan_renk( 'buton_zemin_hover', __( 'Button colour on hover', 'prevel-stock-notifier' ), $a, __( 'Empty: a little darker than the button colour.', 'prevel-stock-notifier' ) );
							?>
							<p class="prsn-tasarim__uyari" id="prevelstock-kontrast" role="status" hidden></p>
							<?php
							self::alan_liste(
								'buton_kose_tipi',
								__( 'Corners', 'prevel-stock-notifier' ),
								$a,
								array(
									'tema'     => __( 'From the theme', 'prevel-stock-notifier' ),
									'kare'     => __( 'Square', 'prevel-stock-notifier' ),
									'hafif'    => __( 'Slightly rounded', 'prevel-stock-notifier' ),
									'yuvarlak' => __( 'Rounded', 'prevel-stock-notifier' ),
								)
							);
							self::alan_liste(
								'buton_boyut',
								__( 'Button size', 'prevel-stock-notifier' ),
								$a,
								array(
									'tema'  => __( 'From the theme', 'prevel-stock-notifier' ),
									'kucuk' => __( 'Small', 'prevel-stock-notifier' ),
									'orta'  => __( 'Medium', 'prevel-stock-notifier' ),
									'buyuk' => __( 'Large', 'prevel-stock-notifier' ),
								),
								__( 'Every size keeps a touch area of at least 44 px.', 'prevel-stock-notifier' )
							);
							self::alan_secim( 'buton_tam_genislik', __( 'Full width button', 'prevel-stock-notifier' ), $a );
							self::alan_metin( 'tasarim_sinif', __( 'Custom CSS class', 'prevel-stock-notifier' ), $a, __( "Added to the button and the form, so your theme's CSS can style them.", 'prevel-stock-notifier' ) );
							self::alan_secim( 'zil_aktif', __( 'Bell on out-of-stock swatches', 'prevel-stock-notifier' ), $a, __( 'For Flatsome variation swatches; has no effect with other themes.', 'prevel-stock-notifier' ) );
							?>
						</div>
						<div class="prsn-tasarim__onizleme">
							<p class="prsn-field__label"><?php esc_html_e( 'Preview', 'prevel-stock-notifier' ); ?></p>
							<iframe id="prevelstock-onizleme" src="<?php echo esc_url( $onizleme ); ?>" title="<?php esc_attr_e( 'Preview', 'prevel-stock-notifier' ); ?>" loading="lazy"></iframe>
							<p class="prsn-field__help"><?php esc_html_e( "Drawn with your theme's styles; a page builder or custom CSS on product pages can still change it there.", 'prevel-stock-notifier' ); ?></p>
						</div>
					</div>
					<?php
				}
			);

			self::kart(
				__( 'Consent and tracking', 'prevel-stock-notifier' ),
				'',
				function () use ( $a, $v ) {
					self::alan_uzun( 'kvkk_metin', __( 'Consent text', 'prevel-stock-notifier' ), $a, __( 'A link to your privacy policy is allowed.', 'prevel-stock-notifier' ), $v['kvkk_metin'] );
					self::alan_metin( 'kvkk_surum', __( 'Consent text version', 'prevel-stock-notifier' ), $a, __( 'Increase it when you change the text; every alert stores the version it was given for.', 'prevel-stock-notifier' ) );
					self::alan_secim( 'utm_aktif', __( 'UTM parameters on links', 'prevel-stock-notifier' ), $a, __( 'Visits from notifications appear as their own source in analytics.', 'prevel-stock-notifier' ) );
					self::alan_secim( 'veri_sil_kaldirmada', __( 'Delete data on uninstall', 'prevel-stock-notifier' ), $a, __( 'Remove all alerts, logs and settings when the plugin is deleted.', 'prevel-stock-notifier' ) );
				}
			);

			/**
			 * More settings cards, added by an extension.
			 *
			 * @param array $a Stored settings merged with defaults.
			 */
			do_action( 'prevelstock_admin_settings_sections', $a );
			?>

			<p><button type="submit" class="prsn-btn prsn-btn--primary"><?php esc_html_e( 'Save settings', 'prevel-stock-notifier' ); ?></button></p>
		</form>
		<?php
		if ( ! self::pro_etkin() ) {
			self::pro_karti();
		}
	}

	/**
	 * One quiet card about Stock Notifier Pro under the settings, while Pro is not active.
	 */
	private static function pro_karti() {
		?>
		<section class="prsn-card prsn-pro">
			<header class="prsn-card__head">
				<div>
					<h2 class="prsn-card__title"><?php esc_html_e( 'Pro', 'prevel-stock-notifier' ); ?></h2>
					<p class="prsn-card__desc"><?php esc_html_e( 'Everything on this page stays free. Stock Notifier Pro is a separate add-on for stores that also notify by WhatsApp and want revenue figures.', 'prevel-stock-notifier' ); ?></p>
				</div>
			</header>
			<div class="prsn-card__body">
				<ul class="prsn-pro__list">
					<?php foreach ( self::pro_ozellikleri() as $ozellik ) : ?>
						<li><?php echo esc_html( $ozellik ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<footer class="prsn-card__foot prsn-pro__foot">
				<a class="prsn-btn prsn-btn--primary" href="<?php echo esc_url( self::pro_url( 'settings' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get Pro', 'prevel-stock-notifier' ); ?></a>
				<a class="prsn-pro__link" href="<?php echo esc_url( self::pro_ozellik_url( 'settings' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See all Pro features', 'prevel-stock-notifier' ); ?></a>
			</footer>
		</section>
		<?php
	}

	/**
	 * A settings card.
	 *
	 * @param string   $baslik   Title.
	 * @param string   $aciklama Description.
	 * @param callable $govde    Prints the fields.
	 * @param string   $rozet    Escaped HTML shown at the right of the title (status badge).
	 * @param string   $id       Anchor id of the card.
	 */
	public static function kart( $baslik, $aciklama, $govde, $rozet = '', $id = '' ) {
		?>
		<section class="prsn-card"<?php echo '' !== $id ? ' id="' . esc_attr( $id ) . '"' : ''; ?>>
			<header class="prsn-card__head">
				<div>
					<h2 class="prsn-card__title"><?php echo esc_html( $baslik ); ?></h2>
					<?php if ( '' !== $aciklama ) : ?>
						<p class="prsn-card__desc"><?php echo esc_html( $aciklama ); ?></p>
					<?php endif; ?>
				</div>
				<?php echo $rozet; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?>
			</header>
			<div class="prsn-card__body">
				<?php call_user_func( $govde ); ?>
			</div>
		</section>
		<?php
	}

	/* ----- Field helpers (public, so an extension's settings look the same) ----- */

	/**
	 * One field row.
	 *
	 * @param string $id       Control id.
	 * @param string $etiket   Label.
	 * @param string $icerik   Control HTML (already escaped).
	 * @param string $aciklama Help text.
	 * @param bool   $etiketli Whether the label points at the control.
	 */
	public static function alan_satir( $id, $etiket, $icerik, $aciklama = '', $etiketli = true ) {
		echo '<div class="prsn-field"><div>';

		if ( $etiketli ) {
			echo '<label class="prsn-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $etiket ) . '</label>';
		} else {
			echo '<span class="prsn-field__label">' . esc_html( $etiket ) . '</span>';
		}

		echo '</div><div>' . $icerik; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by the callers.

		if ( '' !== $aciklama ) {
			echo '<p class="prsn-field__help">' . esc_html( $aciklama ) . '</p>';
		}

		echo '</div></div>';
	}

	/**
	 * Text field.
	 *
	 * @param string $ad          Setting key.
	 * @param string $etiket      Label.
	 * @param array  $a           Settings.
	 * @param string $aciklama    Help.
	 * @param string $yer_tutucu  Placeholder (the default text).
	 */
	public static function alan_metin( $ad, $etiket, $a, $aciklama = '', $yer_tutucu = '' ) {
		$id = 'prevelstock-' . $ad;

		self::alan_satir(
			$id,
			$etiket,
			sprintf(
				'<input type="text" class="prsn-input" id="%1$s" name="%2$s" value="%3$s" placeholder="%4$s">',
				esc_attr( $id ),
				esc_attr( $ad ),
				esc_attr( (string) ( $a[ $ad ] ?? '' ) ),
				esc_attr( $yer_tutucu )
			),
			$aciklama
		);
	}

	/**
	 * Number field.
	 *
	 * @param string $ad       Setting key.
	 * @param string $etiket   Label.
	 * @param array  $a        Settings.
	 * @param string $aciklama Help.
	 */
	public static function alan_sayi( $ad, $etiket, $a, $aciklama = '' ) {
		$id = 'prevelstock-' . $ad;

		self::alan_satir(
			$id,
			$etiket,
			sprintf(
				'<input type="number" class="prsn-input prsn-input--sayi" id="%1$s" name="%2$s" value="%3$s" min="0">',
				esc_attr( $id ),
				esc_attr( $ad ),
				esc_attr( (string) ( $a[ $ad ] ?? 0 ) )
			),
			$aciklama
		);
	}

	/**
	 * Textarea.
	 *
	 * @param string $ad         Setting key.
	 * @param string $etiket     Label.
	 * @param array  $a          Settings.
	 * @param string $aciklama   Help.
	 * @param string $yer_tutucu Placeholder (the default text).
	 */
	public static function alan_uzun( $ad, $etiket, $a, $aciklama = '', $yer_tutucu = '' ) {
		$id = 'prevelstock-' . $ad;

		self::alan_satir(
			$id,
			$etiket,
			sprintf(
				'<textarea class="prsn-input" id="%1$s" name="%2$s" rows="7" placeholder="%4$s">%3$s</textarea>',
				esc_attr( $id ),
				esc_attr( $ad ),
				esc_textarea( (string) ( $a[ $ad ] ?? '' ) ),
				esc_attr( $yer_tutucu )
			),
			$aciklama
		);
	}

	/**
	 * Yes/no switch.
	 *
	 * @param string $ad       Setting key.
	 * @param string $etiket   Label.
	 * @param array  $a        Settings.
	 * @param string $aciklama Help.
	 */
	public static function alan_secim( $ad, $etiket, $a, $aciklama = '' ) {
		$id = 'prevelstock-' . $ad;

		self::alan_satir(
			$id,
			$etiket,
			sprintf(
				// The hidden "hayir" says the box was on the form; a key that is not posted at all keeps its saved value.
				'<input type="hidden" name="%2$s" value="hayir"><label class="prsn-toggle" for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="evet"%3$s><span class="prsn-toggle__track" aria-hidden="true"></span><span class="prsn-toggle__on">%4$s</span><span class="prsn-toggle__off">%5$s</span></label>',
				esc_attr( $id ),
				esc_attr( $ad ),
				checked( 'evet', $a[ $ad ] ?? 'hayir', false ),
				esc_html__( 'On', 'prevel-stock-notifier' ),
				esc_html__( 'Off', 'prevel-stock-notifier' )
			),
			$aciklama,
			false
		);
	}

	/**
	 * Drop-down list.
	 *
	 * @param string $ad        Setting key.
	 * @param string $etiket    Label.
	 * @param array  $a         Settings.
	 * @param array  $secenek   value => label.
	 * @param string $aciklama  Help.
	 */
	public static function alan_liste( $ad, $etiket, $a, array $secenek, $aciklama = '' ) {
		$id     = 'prevelstock-' . $ad;
		$deger  = (string) ( $a[ $ad ] ?? '' );
		$ogeler = '';

		foreach ( $secenek as $anahtar => $yazi ) {
			$ogeler .= sprintf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $anahtar ), selected( $deger, (string) $anahtar, false ), esc_html( $yazi ) );
		}

		self::alan_satir(
			$id,
			$etiket,
			sprintf( '<select class="prsn-input" id="%1$s" name="%2$s">%3$s</select>', esc_attr( $id ), esc_attr( $ad ), $ogeler ),
			$aciklama
		);
	}

	/**
	 * Colour picker.
	 *
	 * @param string $ad       Setting key.
	 * @param string $etiket   Label.
	 * @param array  $a        Settings.
	 * @param string $aciklama Help.
	 */
	public static function alan_renk( $ad, $etiket, $a, $aciklama = '' ) {
		$id    = 'prevelstock-' . $ad;
		$deger = (string) ( $a[ $ad ] ?? '' );

		/*
		 * A colour input cannot be empty, so an optional colour (empty = WooCommerce default)
		 * is a text field that accepts #rrggbb.
		 */
		self::alan_satir(
			$id,
			$etiket,
			sprintf(
				'<span class="prsn-renk"><span class="prsn-renk__ornek" style="background:%4$s" aria-hidden="true"></span><input type="text" class="prsn-input prsn-input--renk" id="%1$s" name="%2$s" value="%3$s" pattern="#[0-9a-fA-F]{6}" placeholder="#000000" maxlength="7"></span>',
				esc_attr( $id ),
				esc_attr( $ad ),
				esc_attr( $deger ),
				esc_attr( '' !== $deger ? $deger : 'transparent' )
			),
			$aciklama
		);
	}

	/**
	 * Secret field (never printed back).
	 *
	 * @param string $ad       Setting key.
	 * @param string $etiket   Label.
	 * @param array  $a        Settings.
	 * @param string $aciklama Help.
	 */
	public static function alan_gizli( $ad, $etiket, $a, $aciklama = '' ) {
		$id = 'prevelstock-' . $ad;

		if ( PREVELSTOCK_Settings::sabitle_ezilmis( $ad ) ) {
			self::alan_satir(
				$id,
				$etiket,
				'<code>' . esc_html__( 'Set in wp-config.php', 'prevel-stock-notifier' ) . '</code>',
				__( 'The value comes from a wp-config.php constant; it cannot be changed here and is never written to the database.', 'prevel-stock-notifier' ),
				false
			);
			return;
		}

		$dolu = '' !== (string) ( $a[ $ad ] ?? '' );

		self::alan_satir(
			$id,
			$etiket,
			sprintf(
				'<input type="password" class="prsn-input" id="%1$s" name="%2$s" value="" autocomplete="new-password" placeholder="%3$s">',
				esc_attr( $id ),
				esc_attr( $ad ),
				$dolu ? esc_attr__( 'Saved. Type a new value to change it.', 'prevel-stock-notifier' ) : ''
			),
			$aciklama
		);
	}

	/* ----- Actions ----- */

	/**
	 * Form posts and bulk actions.
	 */
	public static function islemler() {
		if ( ! is_admin() ) {
			return;
		}

		$bizim = isset( $_POST['prevelstock_action'] ) || ( isset( $_POST['kayit'] ) && isset( $_GET['page'] ) && self::SLUG === $_GET['page'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Only tells whether one of our forms was posted; each form is verified below.

		if ( ! current_user_can( self::YETKI ) ) {
			if ( $bizim ) {
				self::yetki_yok();
			}
			return;
		}

		if ( isset( $_GET['prevelstock_bilgi_kapat'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'prevelstock_bilgi_kapat' ) ) {
			update_user_meta( get_current_user_id(), 'prevelstock_wa_bilgi_kapali', 1 );
			wp_safe_redirect( remove_query_arg( array( 'prevelstock_bilgi_kapat', '_wpnonce' ) ) );
			exit;
		}

		if ( isset( $_POST['prevelstock_action'] ) && 'ayarlar' === $_POST['prevelstock_action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next line.
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'prevelstock_settings' ) ) {
				self::suresi_doldu();
			}

			/**
			 * Before the settings form is saved (nonce and capability checked).
			 */
			do_action( 'prevelstock_settings_before_save' );

			self::ayarlari_kaydet();

			/**
			 * Anchor of the page shown after saving, for example "#a-card" (an extension that ran
			 * an action on save points to its own card).
			 *
			 * @param string $capa Anchor, empty for the top of the page.
			 */
			$capa = (string) apply_filters( 'prevelstock_settings_saved_anchor', '' );

			wp_safe_redirect( self::url( 'ayarlar', array( 'kaydedildi' => 1 ) ) . $capa );
			exit;
		}

		if ( isset( $_POST['kayit'] ) && is_array( $_POST['kayit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next line.
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'bulk-' . PREVELSTOCK_List_Table::COGUL ) ) {
				self::suresi_doldu();
			}
			self::toplu_islem();
		}
	}

	/**
	 * Ends a request whose nonce failed (Kalite §12, item 9).
	 *
	 * A failed check must never end silently, nor on WordPress's bare "The link you followed has
	 * expired" page: the screen the form came from is shown again with "This page has expired.
	 * Reload and try again." Callers verify with wp_verify_nonce() themselves, so code checkers
	 * see the verification.
	 */
	public static function suresi_doldu() {
		// Raw: wp_get_referer() returns false when the form posts to its own URL, which ours do.
		$geri = wp_get_raw_referer();

		if ( ! $geri || false === strpos( $geri, 'page=' . self::SLUG ) ) {
			$geri = self::url( '' );
		}

		wp_safe_redirect( add_query_arg( 'prevelstock_suresi', 1, remove_query_arg( array( 'kaydedildi', 'prevelstock_suresi' ), $geri ) ) );
		exit;
	}

	/**
	 * Stops a request from a user who may not change these settings, with a reason.
	 */
	public static function yetki_yok() {
		wp_die(
			esc_html__( 'You are not allowed to change these settings. Ask a store manager or administrator.', 'prevel-stock-notifier' ),
			esc_html__( 'Stock Notifier', 'prevel-stock-notifier' ),
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}

	/**
	 * Saves the settings form.
	 *
	 * Yes/no keys are the ones whose default is 'evet' or 'hayir' (an unticked checkbox is not
	 * posted, so it is saved as 'hayir'). Keys added by an extension follow the same rule.
	 * The setup wizard passes the keys of one step; other settings stay untouched.
	 *
	 * @param array|null $yalniz Only these keys (null: the whole form).
	 */
	public static function ayarlari_kaydet( $yalniz = null ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in islemler().
		$varsayilan = PREVELSTOCK_Settings::varsayilanlar();
		$metinler   = PREVELSTOCK_Settings::metin_varsayilanlari();
		$yeni       = array();

		/**
		 * Settings that are secrets: never printed back; an empty field keeps the saved value.
		 *
		 * @param array $gizli Keys.
		 */
		$gizli = (array) apply_filters( 'prevelstock_secret_settings', array( 'smtp_sifre' ) );

		/**
		 * Settings that keep basic HTML (links, line breaks).
		 *
		 * @param array $html Keys.
		 */
		$html = (array) apply_filters( 'prevelstock_html_settings', array( 'eposta_govde', 'kvkk_metin' ) );

		/**
		 * Settings saved as a URL.
		 *
		 * @param array $adresler Keys.
		 */
		$adresler = (array) apply_filters( 'prevelstock_url_settings', array() );

		if ( is_array( $yalniz ) ) {
			$varsayilan = array_intersect_key( $varsayilan, array_flip( $yalniz ) );
		}

		$secenekler = PREVELSTOCK_Settings::secenekler();
		$renkler    = PREVELSTOCK_Settings::renk_ayarlari();

		foreach ( $varsayilan as $anahtar => $deger ) {
			/*
			 * Yes/no: every box is posted (a hidden "hayir" before it). A key missing from the request was not
			 * on that form (an older settings page, a wizard step): it keeps its saved value, or the default.
			 */
			if ( 'evet' === $deger || 'hayir' === $deger ) {
				if ( isset( $_POST[ $anahtar ] ) ) {
					$yeni[ $anahtar ] = 'evet' === wp_unslash( $_POST[ $anahtar ] ) ? 'evet' : 'hayir'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with a fixed value.
				}
				continue;
			}

			if ( ! isset( $_POST[ $anahtar ] ) ) {
				continue;
			}

			$ham = wp_unslash( $_POST[ $anahtar ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised per type below.
			$ham = is_string( $ham ) ? $ham : '';

			if ( in_array( $anahtar, $gizli, true ) ) {
				if ( '' !== trim( $ham ) ) {
					$yeni[ $anahtar ] = trim( sanitize_text_field( $ham ) );
				}
				continue;
			}

			if ( in_array( $anahtar, $html, true ) ) {
				$yeni[ $anahtar ] = wp_kses_post( $ham );
			} elseif ( is_int( $deger ) ) {
				$yeni[ $anahtar ] = absint( $ham );
			} elseif ( isset( $secenekler[ $anahtar ] ) ) {
				$yeni[ $anahtar ] = in_array( $ham, $secenekler[ $anahtar ], true ) ? $ham : $deger;
			} elseif ( in_array( $anahtar, $renkler, true ) ) {
				// Empty, or anything that is not #rrggbb, means "follow the theme" (the email: WooCommerce's colour).
				$yeni[ $anahtar ] = (string) sanitize_hex_color( trim( $ham ) );
			} elseif ( 'tasarim_sinif' === $anahtar ) {
				$yeni[ $anahtar ] = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $ham ) ) ) );
			} elseif ( 'eposta_gonderen_adres' === $anahtar ) {
				$yeni[ $anahtar ] = sanitize_email( $ham );
			} elseif ( in_array( $anahtar, $adresler, true ) ) {
				$yeni[ $anahtar ] = esc_url_raw( trim( $ham ) );
			} else {
				$yeni[ $anahtar ] = sanitize_text_field( $ham );
			}

			/*
			 * A customer text saved exactly as the current default is stored empty, so it keeps
			 * following the translation instead of freezing one language.
			 */
			if ( isset( $metinler[ $anahtar ] ) && trim( (string) $yeni[ $anahtar ] ) === trim( (string) $metinler[ $anahtar ] ) ) {
				$yeni[ $anahtar ] = '';
			}
		}
		// phpcs:enable

		$ayar = PREVELSTOCK_Settings::kaydet( $yeni );

		/**
		 * After the settings were saved.
		 *
		 * @param array $ayar All settings.
		 */
		do_action( 'prevelstock_settings_saved', $ayar );
	}

	/**
	 * Bulk actions on the requests table.
	 */
	private static function toplu_islem() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in islemler().
		global $wpdb;

		$islem = '';

		foreach ( array( 'action', 'action2' ) as $alan ) {
			if ( ! empty( $_POST[ $alan ] ) && '-1' !== $_POST[ $alan ] ) {
				$islem = sanitize_key( wp_unslash( $_POST[ $alan ] ) );
				break;
			}
		}

		if ( ! $islem ) {
			return;
		}

		$idler = array_filter( array_map( 'absint', (array) wp_unslash( $_POST['kayit'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint.
		// phpcs:enable

		if ( ! $idler ) {
			return;
		}

		$tablo    = PREVELSTOCK_Database::abone_tablo();
		$yer      = implode( ',', array_fill( 0, count( $idler ), '%d' ) );
		$kayitlar = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tablo} WHERE id IN ({$yer})", $idler ) ); // phpcs:ignore WordPress.DB

		$sayac   = 0;
		$atlanan = 0;

		if ( 0 === strpos( $islem, 'gonder_' ) ) {
			// gonder_<channel> sends on that channel; gonder_ikisi on every channel the row has.
			$kanal = substr( $islem, strlen( 'gonder_' ) );
			$kanal = 'ikisi' === $kanal ? '' : $kanal;

			/*
			 * Rows without an address (or consent) on the chosen channel are skipped and counted, not
			 * an error. Manual sending skips the stock and per-person checks: the admin chose these
			 * rows on purpose.
			 */
			if ( '' === $kanal || array_key_exists( $kanal, PREVELSTOCK_Queue::kanallar() ) ) {
				$sayac   = PREVELSTOCK_Queue::kayitlari_kuyrukla( $kayitlar, 0, $kanal, true );
				$atlanan = count( $kayitlar ) - $sayac;
			}
		}

		switch ( $islem ) {
			case 'beklemeye_al':
				foreach ( $idler as $id ) {
					PREVELSTOCK_Subscription::durum( $id, PREVELSTOCK_Subscription::BEKLIYOR, array( 'hata' => '' ) );
					++$sayac;
				}
				break;

			case 'iptal':
				foreach ( $idler as $id ) {
					PREVELSTOCK_Subscription::iptal( $id );
					++$sayac;
				}
				break;

			case 'sil':
				$sayac = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$tablo} WHERE id IN ({$yer})", $idler ) ); // phpcs:ignore WordPress.DB

				// The log has no foreign key; its rows would be left without an owner.
				$log = PREVELSTOCK_Database::log_tablo();
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$log} WHERE abone_id IN ({$yer})", $idler ) ); // phpcs:ignore WordPress.DB
				break;
		}

		set_transient(
			'prevelstock_notice_' . get_current_user_id(),
			array(
				'islem'   => $islem,
				'sayac'   => $sayac,
				'atlanan' => $atlanan,
			),
			60
		);

		wp_safe_redirect( remove_query_arg( array( '_wpnonce', 'action', 'action2' ), wp_get_referer() ? wp_get_referer() : self::url() ) );
		exit;
	}

	/**
	 * Stores upgraded from 1.x, where WhatsApp was part of this plugin: one plain line on this
	 * page only, saying where it went. Nothing was deleted; the settings and alerts are used again
	 * as soon as Stock Notifier Pro 1.1.0 or newer is active.
	 */
	private static function whatsapp_bilgisi() {
		if ( array_key_exists( 'whatsapp', PREVELSTOCK_Queue::kanallar() ) ) {
			return;
		}

		// Pro 1.0.x is active: it predates the move and does not send WhatsApp messages.
		if ( defined( 'PREVELSTOCK_PRO_VERSION' ) && version_compare( PREVELSTOCK_PRO_VERSION, '1.1.0', '<' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Update Prevel Stock Notifier Pro to 1.1.0 or newer to send WhatsApp notifications again. Your WhatsApp settings and alerts are kept.', 'prevel-stock-notifier' ) . '</p></div>';
			return;
		}

		if ( get_user_meta( get_current_user_id(), 'prevelstock_wa_bilgi_kapali', true ) || ! self::whatsapp_verisi_var() ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'WhatsApp notifications are now part of Prevel Stock Notifier Pro. Your WhatsApp settings and alerts are kept.', 'prevel-stock-notifier' ),
			esc_url( wp_nonce_url( add_query_arg( 'prevelstock_bilgi_kapat', 1 ), 'prevelstock_bilgi_kapat' ) ),
			esc_html__( 'Dismiss', 'prevel-stock-notifier' )
		);
	}

	/**
	 * Whether this store used WhatsApp before 2.0.0 (saved settings or alerts with a number).
	 *
	 * @return bool
	 */
	private static function whatsapp_verisi_var() {
		global $wpdb;

		$ham = PREVELSTOCK_Settings::ham();

		if ( 'evet' === ( $ham['wa_aktif'] ?? '' ) || '' !== (string) ( $ham['wa_phone_id'] ?? '' ) ) {
			return true;
		}

		$tablo = PREVELSTOCK_Database::abone_tablo();

		return (bool) $wpdb->get_var( "SELECT 1 FROM {$tablo} WHERE telefon IS NOT NULL AND telefon <> '' LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, no values.
	}

	/**
	 * Notices, on our own screen only.
	 */
	public static function uyarilar() {
		$ekran = get_current_screen();

		if ( ! $ekran || $ekran->id !== self::$hook ) {
			return;
		}

		if ( isset( $_GET['prevelstock_suresi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-error prsn-suresi"><p>' . esc_html__( 'This page has expired. Reload and try again.', 'prevel-stock-notifier' ) . '</p></div>';
		} elseif ( isset( $_GET['kaydedildi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'prevel-stock-notifier' ) . '</p></div>';
		}

		$bilgi = get_transient( 'prevelstock_notice_' . get_current_user_id() );

		if ( $bilgi ) {
			delete_transient( 'prevelstock_notice_' . get_current_user_id() );

			$sayi   = (int) $bilgi['sayac'];
			$kuyruk = isset( $bilgi['islem'] ) && 0 === strpos( (string) $bilgi['islem'], 'gonder' );

			if ( $kuyruk ) {
				/* translators: %d: number of alerts */
				$mesaj = sprintf( _n( '%d alert queued for sending. Delivery takes about a minute.', '%d alerts queued for sending. Delivery takes about a minute.', $sayi, 'prevel-stock-notifier' ), $sayi );
			} else {
				/* translators: %d: number of alerts */
				$mesaj = sprintf( _n( '%d alert updated.', '%d alerts updated.', $sayi, 'prevel-stock-notifier' ), $sayi );
			}

			if ( ! empty( $bilgi['atlanan'] ) ) {
				$atlanan = (int) $bilgi['atlanan'];
				$mesaj  .= ' ' . sprintf(
					/* translators: %d: number of skipped alerts */
					_n( '%d skipped: no address on the chosen channel.', '%d skipped: no address on the chosen channel.', $atlanan, 'prevel-stock-notifier' ),
					$atlanan
				);
			}

			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $mesaj ) . '</p></div>';
		}

		// Without Action Scheduler nothing is sent and no error is visible anywhere else.
		if ( PREVELSTOCK_Settings::acik( 'aktif' ) && ! function_exists( 'as_schedule_single_action' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Action Scheduler is not available, so no notifications can be sent. It ships with WooCommerce; check that WooCommerce is active.', 'prevel-stock-notifier' ) . '</p></div>';
		}

		self::whatsapp_bilgisi();

		/*
		 * The separate SMTP hint appears only above the daily threshold: at low volume the store's
		 * own quota is enough, and a warning on every visit would be ignored on the day it matters.
		 */
		if ( ! PREVELSTOCK_Settings::acik( 'smtp_aktif' ) ) {
			global $wpdb;

			$esik = (int) PREVELSTOCK_Settings::al( 'smtp_uyari_esigi' );

			if ( $esik > 0 ) {
				$tablo = PREVELSTOCK_Database::abone_tablo();

				$gun = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$tablo} WHERE gonderim >= %s AND gonderim_kanal LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - DAY_IN_SECONDS ),
						'%eposta%'
					)
				);

				if ( $gun >= $esik ) {
					printf(
						'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
						esc_html(
							sprintf(
								/* translators: %d: emails sent in the last 24 hours */
								__( '%d alert emails were sent in the last 24 hours through the store\'s own mail account, which order emails also use. A separate SMTP account in Settings keeps order emails safe on busy days.', 'prevel-stock-notifier' ),
								$gun
							)
						)
					);
				}
			}
		}
	}
}
