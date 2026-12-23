<?php
/**
 * Notification links, built in one place so every channel uses the same product link.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Link {

	/**
	 * Ürün bağlantısı: varyasyon önseçili + takip tokenı + izleme parametreleri.
	 *
	 * @param object $kayit Abone satırı.
	 * @param string $kanal mail, or the short key of another channel (its UTM source is the
	 *                      utm_source_<key> setting).
	 * @return string Tam URL.
	 */
	public static function urun( $kayit, $kanal = 'mail' ) {
		$link = get_permalink( $kayit->urun_id );

		if ( ! $link ) {
			return home_url( '/' );
		}

		$arg = array();

		// Varyasyonu önseç: ?attribute_pa_beden=xl
		if ( $kayit->varyasyon_id ) {
			$varyasyon = wc_get_product( $kayit->varyasyon_id );

			if ( $varyasyon && is_a( $varyasyon, 'WC_Product_Variation' ) ) {
				foreach ( $varyasyon->get_variation_attributes() as $ad => $deger ) {
					if ( '' !== $deger ) {
						$arg[ $ad ] = $deger;
					}
				}
			}
		}

		$kanal        = '' !== sanitize_key( $kanal ) ? sanitize_key( $kanal ) : 'mail';
		$arg['takip'] = $kayit->token;
		$arg['k']     = $kanal;

		if ( PREVELSTOCK_Settings::acik( 'utm_aktif' ) ) {
			$arg['utm_source']   = (string) PREVELSTOCK_Settings::al( 'utm_source_' . $kanal, $kanal );
			$arg['utm_medium']   = PREVELSTOCK_Settings::al( 'utm_medium' );
			$arg['utm_campaign'] = PREVELSTOCK_Settings::al( 'utm_kampanya_onek', 'stock-' ) . $kayit->urun_id;
		}

		return add_query_arg( array_map( 'rawurlencode', $arg ), $link );
	}

	/**
	 * Takibi bırakma bağlantısı.
	 *
	 * @param object $kayit Abone satırı.
	 * @return string
	 */
	public static function birak( $kayit ) {
		return add_query_arg(
			array(
				'prevelstock_unsub' => $kayit->token,
			),
			home_url( '/' )
		);
	}

	/**
	 * Double opt-in confirmation link.
	 *
	 * @param object $kayit Subscriber row.
	 * @return string
	 */
	public static function onay( $kayit ) {
		return add_query_arg( array( 'prevelstock_confirm' => $kayit->token ), home_url( '/' ) );
	}

	/**
	 * Bildirimde gösterilecek ürün adı: "Ürün Adı — Beden XL"
	 *
	 * Uzun ürün adları mesajı şişirmesin diye kırpılır.
	 *
	 * @param object $kayit  Abone satırı.
	 * @param int    $azami  Azami karakter.
	 * @return string
	 */
	public static function urun_adi( $kayit, $azami = 80 ) {
		$urun = wc_get_product( $kayit->urun_id );
		$ad   = $urun ? $urun->get_name() : __( 'Product', 'prevel-stock-notifier' );

		// Kısmi SELECT ile gelen satırlarda bu sütun olmayabilir; PHP 8'de
		// tanımsız özelliğe erişim uyarı üretir ve log'u kirletir.
		if ( ! empty( $kayit->varyant_etiket ) ) {
			$ad .= ' - ' . $kayit->varyant_etiket;
		}

		$ad = wp_strip_all_tags( $ad );
		$ad = preg_replace( '/\s+/', ' ', $ad );

		if ( mb_strlen( $ad ) > $azami ) {
			$ad = mb_substr( $ad, 0, $azami - 1 ) . '…';
		}

		return trim( $ad );
	}
}
