<?php
/**
 * E-posta gönderimi.
 *
 * WooCommerce'in kendi e-posta şablonuna (başlık + logo + altbilgi) sarılır;
 * böylece bildirim, mağazanın diğer maillerinden görsel olarak kopmaz ve
 * ayrıca logo/renk ayarları tek yerden yönetilmiş olur.
 *
 * SMTP: eklentinin kendi SMTP ayarı varsa YALNIZCA bu maillere uygulanır.
 * Sitenin genel mail yapılandırmasına (WP Mail SMTP vb.) dokunulmaz. Sebep:
 * çoğu mağaza Gmail/Workspace kullanır ve günlük kotası sipariş mailleriyle
 * ortaktır; bildirimler kotayı tüketirse sipariş mailleri gitmez.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Email {

	/** @var bool Şu an bu eklentinin maili gönderiliyor mu (phpmailer_init için). */
	private static $bizim_mail = false;

	/**
	 * Kancaları bağla.
	 */
	public static function baslat() {
		add_action( 'phpmailer_init', array( __CLASS__, 'smtp_uygula' ), 999 );
		add_filter( 'woocommerce_email_styles', array( __CLASS__, 'eposta_stili' ), 20 );
	}

	/**
	 * Yalnızca bu eklentinin maillerine ek CSS.
	 *
	 * WooCommerce e-posta başlığındaki logoyu tam genişlikte basar; mağaza
	 * logosu geniş olduğunda mailin üçte biri logoyla dolar. Burada yalnızca
	 * BİZİM mailimizde logo küçültülür — sipariş maillerine dokunulmaz.
	 *
	 * @param string $css Mevcut CSS.
	 * @return string
	 */
	public static function eposta_stili( $css ) {
		if ( ! self::$bizim_mail ) {
			return $css;
		}

		$logo_en = max( 60, (int) PREVELSTOCK_Settings::al( 'eposta_logo_en' ) );

		return $css . '
			#template_header_image img { width: ' . $logo_en . 'px; max-width: ' . $logo_en . 'px; height: auto; margin-bottom: 6px; }
			#template_header h1 { font-size: 22px; }
			.prevelstock-card { border: 1px solid #e4e4e8; border-radius: 8px; }
			.prevelstock-card-ad { font-size: 16px; font-weight: 700; color: #1c1c1f; line-height: 1.35; }
			.prevelstock-card-varyant { font-size: 13px; color: #6b6b73; }
			.prevelstock-price { font-size: 20px; font-weight: 700; color: ' . self::vurgu_rengi() . '; }
			.prevelstock-old-price { font-size: 13px; color: #9a9aa2; text-decoration: line-through; }
			.prevelstock-btn a { background: ' . self::vurgu_rengi() . '; color: #ffffff; text-decoration: none; font-weight: 700; }
			.prevelstock-small { font-size: 12px; color: #8a8a92; }
		';
	}

	/**
	 * E-postadaki vurgu rengi (buton, fiyat).
	 *
	 * Varsayılan olarak mağazanın WooCommerce e-posta vurgu rengi kullanılır —
	 * marka rengini iki ayrı yerde tanımlatmamak için. Ayarlardan ezilebilir.
	 *
	 * @return string
	 */
	public static function vurgu_rengi() {
		$ozel = sanitize_hex_color( (string) PREVELSTOCK_Settings::al( 'eposta_buton_renk' ) );

		if ( $ozel ) {
			return $ozel;
		}

		$woo = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color' ) );

		return $woo ? $woo : '#d52b1e';
	}

	/**
	 * Bildirim maili gönderir.
	 *
	 * @param object $kayit Abone satırı.
	 * @return bool
	 */
	public static function gonder( $kayit ) {
		// An alert saved with a phone number only has no email address.
		if ( empty( $kayit->eposta ) ) {
			return false;
		}

		$urun = wc_get_product( $kayit->urun_id );

		if ( ! $urun ) {
			PREVELSTOCK_Subscription::log( $kayit->id, 'eposta', false, __( 'Product not found.', 'prevel-stock-notifier' ) );
			return false;
		}

		// Written in the language the customer subscribed in (sending runs in the background, in the site language).
		$dil_degisti = self::dile_gec( $kayit );

		$degerler = self::degiskenler( $kayit, $urun );

		$konu   = wp_strip_all_tags( self::degistir( PREVELSTOCK_Settings::metin( 'eposta_konu' ), $degerler ) );
		$baslik = wp_strip_all_tags( self::degistir( PREVELSTOCK_Settings::metin( 'eposta_baslik' ), $degerler ) );
		$govde  = self::degistir( PREVELSTOCK_Settings::metin( 'eposta_govde' ), $degerler );

		$govde = wpautop( wp_kses_post( $govde ) );

		/*
		 * Bayrak sar()'DAN ÖNCE kaldırılır.
		 *
		 * sar() içinde WooCommerce'in style_inline() çağrısı çalışır ve o da
		 * woocommerce_email_styles filtresini tetikler. Bayrak sonra set
		 * edilirse eklentinin CSS'i (logo genişliği, vurgu rengi) hiç
		 * uygulanmaz — sessiz bir hata, çünkü mail yine gider, sadece
		 * yanlış görünür.
		 */
		self::$bizim_mail = true;

		$html = self::sar( $baslik, $govde );

		$basliklar = array( 'Content-Type: text/html; charset=UTF-8' );

		$gonderen_ad    = trim( (string) PREVELSTOCK_Settings::al( 'eposta_gonderen_ad' ) );
		$gonderen_adres = trim( (string) PREVELSTOCK_Settings::al( 'eposta_gonderen_adres' ) );

		if ( $gonderen_ad && $gonderen_adres && is_email( $gonderen_adres ) ) {
			$basliklar[] = sprintf( 'From: %s <%s>', $gonderen_ad, $gonderen_adres );
		}

		/*
		 * List-Unsubscribe: Gmail/Outlook'un "abonelikten çık" butonunu açar.
		 * Kullanıcının spam yerine tek tıkla çıkabilmesi, gönderen itibarını
		 * (deliverability) doğrudan iyileştirir.
		 */
		$basliklar[] = 'List-Unsubscribe: <' . PREVELSTOCK_Link::birak( $kayit ) . '>';
		$basliklar[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';

		$ok = wp_mail( $kayit->eposta, $konu, $html, $basliklar );

		self::$bizim_mail = false;

		if ( $dil_degisti ) {
			restore_previous_locale();
		}

		PREVELSTOCK_Subscription::log(
			$kayit->id,
			'eposta',
			$ok,
			$ok ? '' : __( 'wp_mail returned failure.', 'prevel-stock-notifier' )
		);

		return (bool) $ok;
	}

	/**
	 * Switches to the subscriber's language, if it is installed.
	 *
	 * @param object $kayit Subscriber row.
	 * @return bool Whether the locale was switched (call restore_previous_locale() after).
	 */
	private static function dile_gec( $kayit ) {
		$dil = isset( $kayit->dil ) ? (string) $kayit->dil : '';

		if ( '' === $dil || determine_locale() === $dil ) {
			return false;
		}

		return (bool) switch_to_locale( $dil );
	}

	/**
	 * Double opt-in confirmation email.
	 *
	 * @param int $abone_id Subscriber row id.
	 * @return bool
	 */
	public static function onay_gonder( $abone_id ) {
		global $wpdb;

		$tablo = PREVELSTOCK_Database::abone_tablo();
		$kayit = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tablo} WHERE id = %d", $abone_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		if ( ! $kayit || empty( $kayit->eposta ) ) {
			return false;
		}

		$dil_degisti = self::dile_gec( $kayit );
		$urun_adi    = PREVELSTOCK_Link::urun_adi( $kayit, 120 );
		$link        = PREVELSTOCK_Link::onay( $kayit );

		/* translators: %s: product name */
		$konu   = sprintf( __( 'Please confirm your stock alert for %s', 'prevel-stock-notifier' ), $urun_adi );
		$baslik = __( 'Confirm your alert', 'prevel-stock-notifier' );
		$govde  = '<p>' . sprintf(
			/* translators: %s: product name */
			esc_html__( 'You asked to be notified when %s is back in stock. Please confirm your email address so we can send you the alert.', 'prevel-stock-notifier' ),
			'<strong>' . esc_html( $urun_adi ) . '</strong>'
		) . '</p>'
			. sprintf(
				'<p><a href="%s" style="display:inline-block;background:%s;color:#ffffff;padding:12px 22px;text-decoration:none;border-radius:6px;font-weight:700">%s</a></p>',
				esc_url( $link ),
				esc_attr( self::vurgu_rengi() ),
				esc_html__( 'Confirm my alert', 'prevel-stock-notifier' )
			)
			. '<p class="prevelstock-small">' . esc_html__( 'If you did not ask for this, ignore this email; no alert will be sent.', 'prevel-stock-notifier' ) . '</p>';

		self::$bizim_mail = true;

		$html      = self::sar( $baslik, $govde );
		$basliklar = array( 'Content-Type: text/html; charset=UTF-8' );

		$gonderen_ad    = trim( (string) PREVELSTOCK_Settings::al( 'eposta_gonderen_ad' ) );
		$gonderen_adres = trim( (string) PREVELSTOCK_Settings::al( 'eposta_gonderen_adres' ) );

		if ( $gonderen_ad && $gonderen_adres && is_email( $gonderen_adres ) ) {
			$basliklar[] = sprintf( 'From: %s <%s>', $gonderen_ad, $gonderen_adres );
		}

		$ok = wp_mail( $kayit->eposta, $konu, $html, $basliklar );

		self::$bizim_mail = false;

		if ( $dil_degisti ) {
			restore_previous_locale();
		}

		PREVELSTOCK_Subscription::log(
			$kayit->id,
			'eposta',
			$ok,
			$ok ? __( 'Confirmation email sent.', 'prevel-stock-notifier' ) : __( 'Confirmation email could not be sent.', 'prevel-stock-notifier' )
		);

		return (bool) $ok;
	}

	/**
	 * Şablon değişkenleri.
	 *
	 * @param object     $kayit Abone satırı.
	 * @param WC_Product $urun  Ürün.
	 * @return array
	 */
	private static function degiskenler( $kayit, $urun ) {
		$link = PREVELSTOCK_Link::urun( $kayit, 'mail' );

		$buton = sprintf(
			'<p><a href="%s" style="display:inline-block;background:%s;color:#ffffff;padding:12px 22px;text-decoration:none;border-radius:6px;font-weight:700">%s</a></p>',
			esc_url( $link ),
			esc_attr( self::vurgu_rengi() ),
			esc_html( PREVELSTOCK_Settings::metin( 'eposta_buton_metin' ) )
		);

		$birak = sprintf(
			'<a href="%s">%s</a>',
			esc_url( PREVELSTOCK_Link::birak( $kayit ) ),
			/* translators: Link text that replaces {unsubscribe} in the email body: "You can stop these alerts {unsubscribe}." */
			esc_html__( 'here', 'prevel-stock-notifier' )
		);

		$ad = self::ad_bul( $kayit );

		// The variation's own price: a size can cost more than the parent's "from" price.
		$hedef = ! empty( $kayit->varyasyon_id ) ? wc_get_product( $kayit->varyasyon_id ) : null;
		$hedef = $hedef ? $hedef : $urun;

		$degerler = array(
			/* translators: Stands in for {name} in the email greeting "Hi {name}," when the customer's name is unknown, as in "Hi there,". Use a polite generic form of address (for example "valued customer"), not a word meaning "in that place". */
			'name'         => $ad ? $ad : __( 'there', 'prevel-stock-notifier' ),
			'product'      => PREVELSTOCK_Link::urun_adi( $kayit, 120 ),
			'variation'    => (string) $kayit->varyant_etiket,
			'price'        => wp_strip_all_tags( wc_price( wc_get_price_to_display( $hedef ) ) ),
			'product_url'  => esc_url( $link ),
			'product_card' => self::urun_karti( $kayit, $urun, $link ),
			'button'       => $buton,
			'unsubscribe'  => $birak,
			'store'        => get_bloginfo( 'name' ),
		);

		/*
		 * 0.16.x placeholders (Turkish names) keep working, so saved templates on existing stores
		 * render exactly as before.
		 */
		$eski = array(
			'ad'           => 'name',
			'urun'         => 'product',
			'beden'        => 'variation',
			'fiyat'        => 'price',
			'urun_linki'   => 'product_url',
			'urun_karti'   => 'product_card',
			'buton'        => 'button',
			'takibi_birak' => 'unsubscribe',
			'magaza'       => 'store',
		);

		$sonuc = array();

		foreach ( $degerler as $ad_ => $deger ) {
			$sonuc[ '{' . $ad_ . '}' ] = $deger;
		}

		foreach ( $eski as $eski_ad => $yeni_ad ) {
			$sonuc[ '{' . $eski_ad . '}' ] = $degerler[ $yeni_ad ];
		}

		return $sonuc;
	}

	/**
	 * Selamlamada kullanılacak ad.
	 *
	 * Ad, MAİLİN GİTTİĞİ ADRESTEN türetilir; kaydı açan oturumdan değil.
	 * Aksi hâlde biri kendi hesabıyla giriş yapmışken forma başkasının
	 * adresini yazdığında, mail o kişiye gidip oturum sahibinin adıyla
	 * selamlıyor (canlıda yaşandı: Hasan'a giden mail "Merhaba Sinan" dedi).
	 *
	 * Sıra: kaydın kullanıcısı (adres gerçekten onunsa) → o adrese ait WP
	 * kullanıcısı → o adresle verilmiş son siparişin fatura adı → boş.
	 * Son adım misafir aboneleri de isimle selamlamayı sağlar.
	 *
	 * @param object $kayit Abone satırı.
	 * @return string Boşsa çağıran taraf "değerli müşterimiz"e düşer.
	 */
	private static function ad_bul( $kayit ) {
		$eposta = strtolower( trim( (string) $kayit->eposta ) );

		if ( ! empty( $kayit->kullanici_id ) ) {
			$kullanici = get_userdata( $kayit->kullanici_id );

			// Adres o kullanıcıya ait değilse adını KULLANMA.
			if ( $kullanici && ( '' === $eposta || strtolower( $kullanici->user_email ) === $eposta ) ) {
				$ad = self::ad_duzelt( $kullanici->first_name );

				if ( '' !== $ad ) {
					return $ad;
				}
			}
		}

		if ( '' === $eposta ) {
			return '';
		}

		$kullanici = get_user_by( 'email', $eposta );

		if ( $kullanici ) {
			foreach ( array( $kullanici->first_name, get_user_meta( $kullanici->ID, 'billing_first_name', true ) ) as $aday ) {
				$aday = self::ad_duzelt( $aday );

				if ( '' !== $aday ) {
					return $aday;
				}
			}
		}

		// Misafir: o adresle verilmiş son siparişin fatura adı.
		$siparisler = wc_get_orders(
			array(
				'limit'         => 1,
				'billing_email' => $eposta,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'return'        => 'ids',
			)
		);

		if ( $siparisler ) {
			$siparis = wc_get_order( $siparisler[0] );

			if ( $siparis ) {
				$ad = self::ad_duzelt( $siparis->get_billing_first_name() );

				if ( '' !== $ad ) {
					return $ad;
				}
			}
		}

		return '';
	}

	/**
	 * Selamlamada kullanılacak adı düzeltir.
	 *
	 * Müşteriler fatura adını sık sık tamamen BÜYÜK harfle yazıyor; selamlama
	 * o hâliyle bağırıyor ("Merhaba UĞUR BURAK,"). Yalnızca metnin TAMAMI
	 * büyükse düzeltiriz — müşteri kendi yazımını seçtiyse ona karışmayız.
	 *
	 * Türkçe i/ı ayrımı elle yapılır: PHP'nin varsayılan Unicode eşlemesi
	 * I harfini "i"ye çevirir, oysa Türkçede "ı" olmalıdır (IŞIL → Işıl).
	 *
	 * @param string $ad Ham ad.
	 * @return string
	 */
	private static function ad_duzelt( $ad ) {
		$ad = trim( preg_replace( '/\s+/u', ' ', (string) $ad ) );

		if ( '' === $ad ) {
			return '';
		}

		// Küçük harf varsa kullanıcının yazımına dokunma.
		if ( mb_strtoupper( $ad, 'UTF-8' ) !== $ad ) {
			return $ad;
		}

		// The dotted/dotless i rule only applies to Turkish (and Azerbaijani) names; MIKE must stay Mike.
		$turkce   = (bool) preg_match( '/^(tr|az)/', determine_locale() ) || (bool) preg_match( '/[İıŞşĞğ]/u', $ad );
		$kucuk    = mb_strtolower(
			$turkce ? strtr(
				$ad,
				array(
					'I' => 'ı',
					'İ' => 'i',
				)
			) : $ad,
			'UTF-8'
		);
		$parcalar = explode( ' ', $kucuk );

		foreach ( $parcalar as $i => $parca ) {
			if ( '' === $parca ) {
				continue;
			}

			$ilk = mb_substr( $parca, 0, 1, 'UTF-8' );
			$ilk = $turkce ? strtr(
				$ilk,
				array(
					'i' => 'İ',
					'ı' => 'I',
				)
			) : $ilk;

			$parcalar[ $i ] = mb_strtoupper( $ilk, 'UTF-8' ) . mb_substr( $parca, 1, null, 'UTF-8' );
		}

		return implode( ' ', $parcalar );
	}

	/**
	 * Ürün kartı: görsel + ad + varyasyon + fiyat + buton.
	 *
	 * Tablo düzeni bilinçli — e-posta istemcilerinin (özellikle Outlook'un
	 * Word motoru) flexbox ve modern CSS desteği yoktur. Satır içi stiller de
	 * aynı sebeple: birçok istemci <style> bloğunu atar.
	 *
	 * @param object     $kayit Abone satırı.
	 * @param WC_Product $urun  Ürün.
	 * @param string     $link  Ürün bağlantısı.
	 * @return string
	 */
	private static function urun_karti( $kayit, $urun, $link ) {
		$hedef = $kayit->varyasyon_id ? wc_get_product( $kayit->varyasyon_id ) : $urun;
		$hedef = $hedef ? $hedef : $urun;

		// Görsel: önce varyasyonun kendi görseli, yoksa ürünün.
		$gorsel_id  = $hedef->get_image_id() ? $hedef->get_image_id() : $urun->get_image_id();
		$gorsel_url = $gorsel_id ? wp_get_attachment_image_url( $gorsel_id, 'woocommerce_thumbnail' ) : '';

		if ( ! $gorsel_url && function_exists( 'wc_placeholder_img_src' ) ) {
			$gorsel_url = wc_placeholder_img_src( 'woocommerce_thumbnail' );
		}

		$fiyat     = wc_get_price_to_display( $hedef );
		$normal    = $hedef->get_regular_price() ? wc_get_price_to_display( $hedef, array( 'price' => $hedef->get_regular_price() ) ) : 0;
		$indirimli = $hedef->is_on_sale() && $normal && $normal > $fiyat;

		$fiyat_html = '<span class="prevelstock-price" style="font-size:20px;font-weight:700;color:' . self::vurgu_rengi() . '">' . wp_strip_all_tags( wc_price( $fiyat ) ) . '</span>';

		if ( $indirimli ) {
			$fiyat_html = '<span class="prevelstock-old-price" style="font-size:13px;color:#9a9aa2;text-decoration:line-through">'
				. wp_strip_all_tags( wc_price( $normal ) ) . '</span>&nbsp;&nbsp;' . $fiyat_html;
		}

		$varyant = $kayit->varyant_etiket
			? '<div class="prevelstock-card-varyant" style="font-size:13px;color:#6b6b73;padding-top:3px">' . esc_html( $kayit->varyant_etiket ) . '</div>'
			: '';

		$gorsel_hucre = $gorsel_url
			? '<td width="132" valign="top" style="padding:0 16px 0 0">
					<a href="' . esc_url( $link ) . '" style="text-decoration:none">
						<img src="' . esc_url( $gorsel_url ) . '" alt="" width="120"
							 style="width:120px;max-width:120px;height:auto;display:block;border:1px solid #ececf0;border-radius:6px" />
					</a>
			   </td>'
			: '';

		return '
		<table class="prevelstock-card" role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"
			   style="border:1px solid #e4e4e8;border-radius:8px;margin:6px 0 18px">
			<tr>
				<td style="padding:16px">
					<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
						<tr>
							' . $gorsel_hucre . '
							<td valign="top">
								<a href="' . esc_url( $link ) . '" style="text-decoration:none;color:#1c1c1f">
									<span class="prevelstock-card-ad" style="font-size:16px;font-weight:700;color:#1c1c1f;line-height:1.35">'
										. esc_html( $urun->get_name() ) . '</span>
								</a>
								' . $varyant . '
								<div style="padding-top:9px">' . $fiyat_html . '</div>
								<div class="prevelstock-btn" style="padding-top:14px">
									<a href="' . esc_url( $link ) . '"
									   style="display:inline-block;background:' . esc_attr( self::vurgu_rengi() ) . ';color:#ffffff;padding:11px 20px;
											  text-decoration:none;border-radius:6px;font-weight:700;font-size:14px">'
										. esc_html( PREVELSTOCK_Settings::metin( 'eposta_buton_metin' ) ) . '</a>
								</div>
							</td>
						</tr>
					</table>
				</td>
			</tr>
		</table>';
	}

	/**
	 * Değişkenleri yerine koyar.
	 *
	 * @param string $metin    Şablon.
	 * @param array  $degerler Değişkenler.
	 * @return string
	 */
	private static function degistir( $metin, array $degerler ) {
		return strtr( $metin, $degerler );
	}

	/**
	 * WooCommerce e-posta şablonuna sarar (başlık, logo, altbilgi, CSS satır içi).
	 *
	 * @param string $baslik Başlık.
	 * @param string $govde  Gövde HTML.
	 * @return string
	 */
	private static function sar( $baslik, $govde ) {
		if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return $govde;
		}

		$mailer = WC()->mailer();
		$html   = $mailer->wrap_message( $baslik, $govde );

		/*
		 * style_inline() WC_Emails'te DEĞİL, WC_Email örneklerindedir.
		 *
		 * WC()->mailer() bir WC_Emails döndürür ve onda bu metot yoktur.
		 * Önceki method_exists() kontrolü bu yüzden sessizce başarısız
		 * oluyordu: mail yine gidiyordu ama WooCommerce'in e-posta CSS'i hiç
		 * uygulanmadığı için logo doğal boyutunda basılıyordu. Bu yüzden
		 * kayıtlı bir WC_Email örneği üzerinden çağırıyoruz.
		 */
		$eposta = self::wc_eposta_ornegi();

		/**
		 * Whether WooCommerce inlines the email CSS (Emogrifier, needs libxml).
		 *
		 * @param bool $inline True to inline.
		 */
		if ( $eposta && apply_filters( 'prevelstock_email_inline_css', true ) ) {
			$html = $eposta->style_inline( $html );
		}

		return $html;
	}

	/**
	 * style_inline() çağırabilmek için kayıtlı bir WC_Email örneği verir.
	 *
	 * Yeni bir WC_Email üretmek yerine WooCommerce'in kendi örneklerinden
	 * birini kullanıyoruz; böylece kurucunun yan etkileri tekrarlanmaz.
	 *
	 * @return WC_Email|false
	 */
	private static function wc_eposta_ornegi() {
		static $ornek = null;

		if ( null !== $ornek ) {
			return $ornek;
		}

		$ornek = false;
		$liste = WC()->mailer()->get_emails();

		if ( is_array( $liste ) ) {
			foreach ( $liste as $eposta ) {
				if ( $eposta instanceof WC_Email && method_exists( $eposta, 'style_inline' ) ) {
					$ornek = $eposta;
					break;
				}
			}
		}

		return $ornek;
	}

	/**
	 * Eklentiye özel SMTP'yi YALNIZCA bu eklentinin maillerine uygular.
	 *
	 * @param PHPMailer $phpmailer PHPMailer nesnesi.
	 */
	public static function smtp_uygula( $phpmailer ) {
		if ( ! self::$bizim_mail || ! PREVELSTOCK_Settings::acik( 'smtp_aktif' ) ) {
			return;
		}

		$host = trim( (string) PREVELSTOCK_Settings::al( 'smtp_host' ) );

		if ( '' === $host ) {
			return;
		}

		$phpmailer->isSMTP();
		$phpmailer->Host       = $host;
		$phpmailer->Port       = (int) PREVELSTOCK_Settings::al( 'smtp_port' );
		$phpmailer->SMTPSecure = (string) PREVELSTOCK_Settings::al( 'smtp_guvenlik' );

		$kullanici = trim( (string) PREVELSTOCK_Settings::al( 'smtp_kullanici' ) );
		$sifre     = (string) PREVELSTOCK_Settings::al( 'smtp_sifre' );

		if ( '' !== $kullanici ) {
			$phpmailer->SMTPAuth = true;
			$phpmailer->Username = $kullanici;
			$phpmailer->Password = $sifre;
		}
	}
}
