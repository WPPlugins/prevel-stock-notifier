<?php
/**
 * Phone numbers: international (E.164) normalisation, validation and display.
 *
 * Why this plugin keeps this although it sends email only (it sent WhatsApp messages too before 2.0.0):
 * it matches an order's billing phone to an alert (sales attribution and the "ordered before" score,
 * class-prevelstock-orders.php), identifies a person without an email for the per-person message limit
 * (class-prevelstock-queue.php), finds a duplicate alert for the same number (class-prevelstock-subscription.php),
 * and shows, exports and erases numbers stored by 1.x or an add-on (list table, Log, privacy tools).
 * It sends nothing and calls no outside service.
 *
 * Storage format: E.164 digits WITHOUT the leading plus, e.g. 905337894512 or 4915112345678.
 * This is what the WhatsApp Cloud API expects in its "to" field, and it is the format 0.16.x
 * already stored for Turkish numbers, so existing subscriber rows stay valid unchanged.
 *
 * Accepted input:
 *   - International: "+44 7911 123456", "0044 7911 123456".
 *   - National, together with a country (ISO 3166-1 alpha-2, from the form or the billing address):
 *     "07911 123456" + GB, "0533 789 45 12" + TR.
 *
 * Turkey keeps its stricter mobile rule (WhatsApp only works on mobile numbers, Turkish mobile numbers
 * always start with 5). That rule was learnt on a live store: the old "+90 " pre-fill merged with a
 * typed "905..." into 909053604189, which a loose check accepted.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

class PREVELSTOCK_Phone {

	/**
	 * Country calling codes (ISO 3166-1 alpha-2 => code without plus).
	 *
	 * Derived from WooCommerce i18n/phone.php (11.3.2). North American Numbering Plan
	 * entries are reduced to "1" (the area code is part of the national number there),
	 * Åland, Guernsey, Isle of Man, Jersey and Vatican City to their parent codes.
	 * Embedded so validation does not depend on the WooCommerce version and can be unit tested.
	 */
	// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.Arrays.MultipleStatementAlignment, WordPress.WhiteSpace.OperatorSpacing, NormalizedArrays.Arrays.ArrayBraceSpacing
	const KODLAR = array(
		'AD'=>'376', 'AE'=>'971', 'AF'=>'93', 'AG'=>'1', 'AI'=>'1', 'AL'=>'355', 'AM'=>'374', 'AO'=>'244', 'AR'=>'54', 'AS'=>'1',
		'AT'=>'43', 'AU'=>'61', 'AW'=>'297', 'AX'=>'358', 'AZ'=>'994', 'BA'=>'387', 'BB'=>'1', 'BD'=>'880', 'BE'=>'32', 'BF'=>'226',
		'BG'=>'359', 'BH'=>'973', 'BI'=>'257', 'BJ'=>'229', 'BL'=>'590', 'BM'=>'1', 'BN'=>'673', 'BO'=>'591', 'BQ'=>'599', 'BR'=>'55',
		'BS'=>'1', 'BT'=>'975', 'BW'=>'267', 'BY'=>'375', 'BZ'=>'501', 'CA'=>'1', 'CC'=>'61', 'CD'=>'243', 'CF'=>'236', 'CG'=>'242',
		'CH'=>'41', 'CI'=>'225', 'CK'=>'682', 'CL'=>'56', 'CM'=>'237', 'CN'=>'86', 'CO'=>'57', 'CR'=>'506', 'CU'=>'53', 'CV'=>'238',
		'CW'=>'599', 'CX'=>'61', 'CY'=>'357', 'CZ'=>'420', 'DE'=>'49', 'DJ'=>'253', 'DK'=>'45', 'DM'=>'1', 'DO'=>'1', 'DZ'=>'213',
		'EC'=>'593', 'EE'=>'372', 'EG'=>'20', 'EH'=>'212', 'ER'=>'291', 'ES'=>'34', 'ET'=>'251', 'FI'=>'358', 'FJ'=>'679', 'FK'=>'500',
		'FM'=>'691', 'FO'=>'298', 'FR'=>'33', 'GA'=>'241', 'GB'=>'44', 'GD'=>'1', 'GE'=>'995', 'GF'=>'594', 'GG'=>'44', 'GH'=>'233',
		'GI'=>'350', 'GL'=>'299', 'GM'=>'220', 'GN'=>'224', 'GP'=>'590', 'GQ'=>'240', 'GR'=>'30', 'GT'=>'502', 'GU'=>'1', 'GW'=>'245',
		'GY'=>'592', 'HK'=>'852', 'HN'=>'504', 'HR'=>'385', 'HT'=>'509', 'HU'=>'36', 'ID'=>'62', 'IE'=>'353', 'IL'=>'972', 'IM'=>'44',
		'IN'=>'91', 'IO'=>'246', 'IQ'=>'964', 'IR'=>'98', 'IS'=>'354', 'IT'=>'39', 'JE'=>'44', 'JM'=>'1', 'JO'=>'962', 'JP'=>'81',
		'KE'=>'254', 'KG'=>'996', 'KH'=>'855', 'KI'=>'686', 'KM'=>'269', 'KN'=>'1', 'KP'=>'850', 'KR'=>'82', 'KW'=>'965', 'KY'=>'1',
		'KZ'=>'7', 'LA'=>'856', 'LB'=>'961', 'LC'=>'1', 'LI'=>'423', 'LK'=>'94', 'LR'=>'231', 'LS'=>'266', 'LT'=>'370', 'LU'=>'352',
		'LV'=>'371', 'LY'=>'218', 'MA'=>'212', 'MC'=>'377', 'MD'=>'373', 'ME'=>'382', 'MF'=>'590', 'MG'=>'261', 'MH'=>'692', 'MK'=>'389',
		'ML'=>'223', 'MM'=>'95', 'MN'=>'976', 'MO'=>'853', 'MP'=>'1', 'MQ'=>'596', 'MR'=>'222', 'MS'=>'1', 'MT'=>'356', 'MU'=>'230',
		'MV'=>'960', 'MW'=>'265', 'MX'=>'52', 'MY'=>'60', 'MZ'=>'258', 'NA'=>'264', 'NC'=>'687', 'NE'=>'227', 'NF'=>'672', 'NG'=>'234',
		'NI'=>'505', 'NL'=>'31', 'NO'=>'47', 'NP'=>'977', 'NR'=>'674', 'NU'=>'683', 'NZ'=>'64', 'OM'=>'968', 'PA'=>'507', 'PE'=>'51',
		'PF'=>'689', 'PG'=>'675', 'PH'=>'63', 'PK'=>'92', 'PL'=>'48', 'PM'=>'508', 'PN'=>'870', 'PR'=>'1', 'PS'=>'970', 'PT'=>'351',
		'PW'=>'680', 'PY'=>'595', 'QA'=>'974', 'RE'=>'262', 'RO'=>'40', 'RS'=>'381', 'RU'=>'7', 'RW'=>'250', 'SA'=>'966', 'SB'=>'677',
		'SC'=>'248', 'SD'=>'249', 'SE'=>'46', 'SG'=>'65', 'SH'=>'290', 'SI'=>'386', 'SJ'=>'47', 'SK'=>'421', 'SL'=>'232', 'SM'=>'378',
		'SN'=>'221', 'SO'=>'252', 'SR'=>'597', 'SS'=>'211', 'ST'=>'239', 'SV'=>'503', 'SX'=>'599', 'SY'=>'963', 'SZ'=>'268', 'TC'=>'1',
		'TD'=>'235', 'TG'=>'228', 'TH'=>'66', 'TJ'=>'992', 'TK'=>'690', 'TL'=>'670', 'TM'=>'993', 'TN'=>'216', 'TO'=>'676', 'TR'=>'90',
		'TT'=>'1', 'TV'=>'688', 'TW'=>'886', 'TZ'=>'255', 'UA'=>'380', 'UG'=>'256', 'UM'=>'1', 'US'=>'1', 'UY'=>'598', 'UZ'=>'998',
		'VA'=>'39', 'VC'=>'1', 'VE'=>'58', 'VG'=>'1', 'VI'=>'1', 'VN'=>'84', 'VU'=>'678', 'WF'=>'681', 'WS'=>'685', 'XK'=>'383',
		'YE'=>'967', 'YT'=>'262', 'ZA'=>'27', 'ZM'=>'260', 'ZW'=>'263',
	);
	// phpcs:enable

	/** Countries whose national numbers keep their leading zero in international format. */
	const SIFIR_KORUNUR = array( '39', '378' );

	/** E.164 allows at most 15 digits including the country code. */
	const AZAMI = 15;

	/** Shortest national (significant) number we accept. */
	const ASGARI_ULUSAL = 6;

	/**
	 * Calling code of a country.
	 *
	 * @param string $ulke ISO 3166-1 alpha-2.
	 * @return string Code without plus, or '' when unknown.
	 */
	public static function ulke_kodu( $ulke ) {
		$ulke = strtoupper( trim( (string) $ulke ) );

		return isset( self::KODLAR[ $ulke ] ) ? self::KODLAR[ $ulke ] : '';
	}

	/**
	 * Default country for numbers typed without a country code.
	 *
	 * The store base country, filterable.
	 *
	 * @return string ISO 3166-1 alpha-2 or ''.
	 */
	public static function varsayilan_ulke() {
		$ulke = '';

		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && WC()->countries ) {
			$ulke = (string) WC()->countries->get_base_country();
		}

		/**
		 * Default country for phone numbers typed without a country code.
		 *
		 * @param string $ulke ISO 3166-1 alpha-2.
		 */
		return strtoupper( (string) apply_filters( 'prevelstock_default_phone_country', $ulke ) );
	}

	/**
	 * Splits E.164 digits into country code and national number.
	 *
	 * Country calling codes form a prefix code, so the longest matching prefix (3, 2, then 1 digit)
	 * is the only possible one.
	 *
	 * @param string $rakam Digits only.
	 * @return array{0:string,1:string}|false [ code, national ] or false.
	 */
	public static function kod_ayir( $rakam ) {
		static $kumeler = null;

		if ( null === $kumeler ) {
			$kumeler = array_flip( array_unique( array_values( self::KODLAR ) ) );
		}

		$rakam = (string) $rakam;

		for ( $uzunluk = 3; $uzunluk >= 1; $uzunluk-- ) {
			$aday = substr( $rakam, 0, $uzunluk );

			if ( strlen( $aday ) === $uzunluk && isset( $kumeler[ $aday ] ) ) {
				return array( $aday, (string) substr( $rakam, $uzunluk ) );
			}
		}

		return false;
	}

	/**
	 * Normalises raw input to E.164 digits.
	 *
	 * @param string $ham  Raw input.
	 * @param string $ulke Country of a national number (ISO alpha-2). Empty = store default.
	 * @return string|false E.164 digits without plus, or false when invalid.
	 */
	public static function e164( $ham, $ulke = '' ) {
		$ham = trim( (string) $ham );

		if ( '' === $ham ) {
			return false;
		}

		$rakam = preg_replace( '/\D/', '', $ham );

		if ( '' === $rakam ) {
			return false;
		}

		$uluslararasi = ( '+' === $ham[0] ) || 0 === strpos( $rakam, '00' );

		if ( $uluslararasi ) {
			$parca = self::kod_ayir( ltrim( $rakam, '0' ) );

			if ( false === $parca ) {
				return false;
			}

			list( $kod, $ulusal ) = $parca;

			/*
			 * "+90 0533 ..." is a common way of writing a Turkish number; so is "+44 (0)7911".
			 * Drop a trunk zero after the code, except where it is part of the number.
			 */
			if ( '90' === $kod ) {
				$ulusal = self::turkiye_ayikla( $ulusal );
			} elseif ( ! in_array( $kod, self::SIFIR_KORUNUR, true ) ) {
				$ulusal = ltrim( $ulusal, '0' );
			}

			return false === $ulusal ? false : self::dogrula( $kod, $ulusal );
		}

		$kod = self::ulke_kodu( '' !== (string) $ulke ? $ulke : self::varsayilan_ulke() );

		if ( '' === $kod ) {
			// No country to anchor a national number: accept it only if it already carries a code.
			$parca = self::kod_ayir( $rakam );

			return false === $parca ? false : self::dogrula( $parca[0], $parca[1] );
		}

		if ( '90' === $kod ) {
			$ulusal = self::turkiye_ayikla( $rakam );

			return false === $ulusal ? false : self::dogrula( $kod, $ulusal );
		}

		/*
		 * The number was typed with its country code but without "+" or "00" (4915112345678).
		 * A national number never starts with the country's own code once the trunk zero is gone,
		 * and a code-prefixed number is long, so this is unambiguous enough in practice.
		 */
		if ( 0 === strpos( $rakam, $kod ) && strlen( $rakam ) >= 11 && '0' !== $rakam[0] ) {
			return self::dogrula( $kod, (string) substr( $rakam, strlen( $kod ) ) );
		}

		$ulusal = in_array( $kod, self::SIFIR_KORUNUR, true ) ? $rakam : ltrim( $rakam, '0' );

		return self::dogrula( $kod, $ulusal );
	}

	/**
	 * Turkish input to the 10-digit subscriber number.
	 *
	 * The subscriber number ALWAYS starts with 5. Whatever comes before the first 5 is a prefix
	 * when it consists only of 0 and 9 (0, 90, +90, 0090 and any pre-filled "+90 " combination).
	 * Stripping by length instead produced 909053604189 on a live store (records #39 and #52).
	 *
	 * @param string $rakam Digits only.
	 * @return string|false
	 */
	private static function turkiye_ayikla( $rakam ) {
		$i = strpos( $rakam, '5' );

		if ( false === $i ) {
			return false;
		}

		if ( $i > 0 && preg_match( '/^[09]+$/', substr( $rakam, 0, $i ) ) ) {
			$rakam = substr( $rakam, $i );
		}

		return $rakam;
	}

	/**
	 * Validates a country code + national number pair.
	 *
	 * @param string $kod    Country calling code.
	 * @param string $ulusal National significant number (digits).
	 * @return string|false E.164 digits or false.
	 */
	private static function dogrula( $kod, $ulusal ) {
		$ulusal = (string) $ulusal;

		if ( '' === $kod || ! preg_match( '/^\d+$/', $ulusal ) ) {
			return false;
		}

		if ( strlen( $ulusal ) < self::ASGARI_ULUSAL || strlen( $kod . $ulusal ) > self::AZAMI ) {
			return false;
		}

		// 5555555555 and the like.
		if ( preg_match( '/^(\d)\1+$/', $ulusal ) ) {
			return false;
		}

		/*
		 * Turkey: mobile only. First digit 5, operator prefixes 50 51 53 54 55 56 59
		 * (52, 57 and 58 are not allocated).
		 */
		if ( '90' === $kod && ! preg_match( '/^5[0134569]\d{8}$/', $ulusal ) ) {
			return false;
		}

		return $kod . $ulusal;
	}

	/**
	 * Whether the input is a valid number.
	 *
	 * @param string $ham  Raw input.
	 * @param string $ulke Country of a national number.
	 * @return bool
	 */
	public static function gecerli( $ham, $ulke = '' ) {
		return false !== self::e164( $ham, $ulke );
	}

	/**
	 * Display format: +90 (533) 789 45 12, +44 7911123456.
	 *
	 * @param string $e164 Stored E.164 digits (a leading plus is tolerated).
	 * @return string|false
	 */
	public static function goster( $e164 ) {
		$parca = self::kod_ayir( preg_replace( '/\D/', '', (string) $e164 ) );

		if ( false === $parca || '' === $parca[1] ) {
			return false;
		}

		list( $kod, $n ) = $parca;

		if ( '90' === $kod && 10 === strlen( $n ) ) {
			return sprintf( '+90 (%s) %s %s %s', substr( $n, 0, 3 ), substr( $n, 3, 3 ), substr( $n, 6, 2 ), substr( $n, 8, 2 ) );
		}

		return '+' . $kod . ' ' . $n;
	}

	/**
	 * Masked display: +90 533 *** ** 12.
	 *
	 * @param string $e164 Stored E.164 digits.
	 * @return string
	 */
	public static function maskele( $e164 ) {
		$parca = self::kod_ayir( preg_replace( '/\D/', '', (string) $e164 ) );

		if ( false === $parca || strlen( $parca[1] ) < 5 ) {
			return '-';
		}

		return sprintf( '+%s %s *** ** %s', $parca[0], substr( $parca[1], 0, 3 ), substr( $parca[1], -2 ) );
	}

	/**
	 * Country (ISO) and national part of a stored number, to pre-fill the form.
	 *
	 * Several countries share a code (+1, +7, +44 ...); the preferred country wins when its code
	 * matches, otherwise the first country with that code.
	 *
	 * @param string $e164    Stored E.164 digits.
	 * @param string $tercih  Preferred ISO country (billing or store country).
	 * @return array{ulke:string,numara:string}|false
	 */
	public static function parcala( $e164, $tercih = '' ) {
		$parca = self::kod_ayir( preg_replace( '/\D/', '', (string) $e164 ) );

		if ( false === $parca ) {
			return false;
		}

		$tercih = strtoupper( (string) $tercih );

		if ( '' !== $tercih && self::ulke_kodu( $tercih ) === $parca[0] ) {
			$ulke = $tercih;
		} else {
			$ulke = (string) array_search( $parca[0], self::KODLAR, true );
		}

		return array(
			'ulke'   => $ulke,
			'kod'    => $parca[0],
			'numara' => $parca[1],
		);
	}
}
