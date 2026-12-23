/**
 * Prevel Stock Notifier: storefront behaviour.
 *
 * Events are delegated from document: the WooCommerce variation form and theme
 * swatches are redrawn over AJAX, and listeners bound to the elements themselves
 * would be lost on the first redraw.
 */
(function ($) {
	'use strict';

	if (typeof window.prevelStock === 'undefined') {
		return;
	}

	var ps = window.prevelStock,
		metin = ps.metin || {},
		$katman;

	/* ----- Form box: a dialog, or inline on the product page (setting "Form layout") ----- */

	function kutuAl() {
		return $('.prevelstock-modal').first();
	}

	// Fills the form for a product without showing it.
	function formuHazirla(urunId, varyasyonId, urunAdi) {
		var $kutu = kutuAl(),
			$form = $kutu.find('.prevelstock-form'),
			$gonder = $form.find('.prevelstock-gonder'),
			kullanici = ps.kullanici || {};

		$form.find('[name="urun_id"]').val(urunId || 0);
		$form.find('[name="varyasyon_id"]').val(varyasyonId || 0);
		$kutu.find('.prevelstock-urun').text(urunAdi || '');

		$form.show();
		$kutu.find('.prevelstock-basarili').attr('hidden', true);
		$kutu.find('.prevelstock-uyari').removeClass('gorunur').text('');
		$gonder.prop('disabled', false).text(metin.gonder || $gonder.text());

		if (kullanici.eposta && !$form.find('[name="eposta"]').val()) {
			$form.find('[name="eposta"]').val(kullanici.eposta);
		}

		// Extensions fill their own fields (for example a known phone number).
		$(document).trigger('prevelstock:acildi', [$form]);

		return $form;
	}

	function satirIci() {
		return kutuAl().hasClass('prevelstock-satir');
	}

	function modalAc(urunId, varyasyonId, urunAdi) {
		$katman = $katman && $katman.length ? $katman : $('#prevelstock-katman');

		if (!kutuAl().length) {
			return;
		}

		var $form = formuHazirla(urunId, varyasyonId, urunAdi);

		if (satirIci()) {
			// Inline: the form is already on the page (a swatch bell was clicked).
			kutuAl()[0].scrollIntoView({ block: 'nearest' });
			$form.find('[name="eposta"]').trigger('focus');
			return;
		}

		$katman.addClass('acik').attr('aria-hidden', 'false');

		setTimeout(function () {
			$form.find('[name="eposta"]').trigger('focus');
		}, 40);
	}

	function modalKapat() {
		if ($katman && $katman.length) {
			$katman.removeClass('acik').attr('aria-hidden', 'true');
		}
	}

	// Inline layout: the box takes the place of the button.
	function satiraKoy($btn, urunAdi) {
		var $kutu = kutuAl(),
			$not = $btn.next('.prevelstock-not');

		if (!$kutu.length || !$btn.length) {
			return;
		}

		$kutu.addClass('prevelstock-satir').removeAttr('role aria-modal');
		$btn.hide();
		$not.hide();
		$kutu.insertAfter($not.length ? $not : $btn);

		formuHazirla(
			parseInt($btn.data('urun'), 10) || seciliUrunId(),
			parseInt($btn.data('varyasyon'), 10) || 0,
			urunAdi || ''
		);
	}

	// Back into the hidden dialog wrapper, before the variation box around it is removed.
	function satirdanAl() {
		var $kutu = kutuAl();

		$katman = $katman && $katman.length ? $katman : $('#prevelstock-katman');

		if ($kutu.length && $katman.length && !$kutu.parent().is($katman)) {
			$kutu.removeClass('prevelstock-satir').attr({ role: 'dialog', 'aria-modal': 'true' }).appendTo($katman);
		}
	}

	/* ----- Product helpers ----- */

	function urunAdiAl() {
		var $b = $('.product_title, .entry-title').first();

		return $b.length ? $.trim($b.text()) : '';
	}

	function seciliUrunId() {
		var $f = $('form.variations_form').first();

		if ($f.length && $f.data('product_id')) {
			return parseInt($f.data('product_id'), 10);
		}

		var $inp = $('[name="add-to-cart"]').first();

		if ($inp.length && $inp.val()) {
			return parseInt($inp.val(), 10);
		}

		var $btn = $('.prevelstock-btn').first();

		return $btn.length ? parseInt($btn.data('urun'), 10) || 0 : 0;
	}

	function esit(a, b) {
		return String(a).toLowerCase() === String(b).toLowerCase();
	}

	/*
	 * Which variation does a click on an out-of-stock swatch mean?
	 *
	 * The swatch fixes one attribute; the others come from what the customer has
	 * already chosen in the form. A variation is a match when every attribute it
	 * names agrees ("any" always agrees). Exactly one match gives its id; none or
	 * several give 0, which subscribes to the whole product: never the wrong
	 * variation (on products with two or more attributes, picking the first
	 * variation that shares the value used to subscribe to the wrong size).
	 */
	function varyasyonBul($form, ozellik, deger) {
		var veri = $form.data('product_variations'),
			secim = {},
			adaylar = [];

		if (!$.isArray(veri) || !deger) {
			return 0;
		}

		$form.find('select[name^="attribute_"]').each(function () {
			secim[this.name] = $(this).val() || '';
		});

		if (!ozellik) {
			// No attribute name on the swatch: the select whose options contain the value.
			var bulunan = [];

			$form.find('select[name^="attribute_"]').each(function () {
				var ad = this.name;

				$(this).find('option').each(function () {
					if (this.value && esit(this.value, deger)) {
						bulunan.push(ad);
						return false;
					}
				});
			});

			if (bulunan.length !== 1) {
				return 0;
			}

			ozellik = bulunan[0];
		}

		secim[ozellik] = String(deger);

		$.each(veri, function (i, v) {
			var uyar = true;

			$.each(v.attributes || {}, function (ad, val) {
				if (val === '' || val === null) {
					return;
				}

				if (!secim[ad] || !esit(secim[ad], val)) {
					uyar = false;
					return false;
				}
			});

			if (uyar) {
				adaylar.push(v.variation_id);
			}
		});

		return adaylar.length === 1 ? parseInt(adaylar[0], 10) || 0 : 0;
	}

	/* ----- Bell badge: click on an out-of-stock swatch ----- */

	$(document).on('click', '.prevelstock-bell .ux-swatch.disabled', function (e) {
		e.preventDefault();
		e.stopPropagation();

		var $sw = $(this),
			etiket = $sw.data('name') || $sw.attr('title') || $sw.data('value') || '',
			deger = $sw.data('value'),
			$form = $sw.closest('form.variations_form'),
			ozellik = $sw.closest('[data-attribute_name]').data('attribute_name') || '',
			varyasyonId;

		if (!$form.length) {
			$form = $sw.closest('.product').find('form.variations_form').first();
		}

		varyasyonId = $form.length ? varyasyonBul($form, ozellik, deger) : 0;

		modalAc(seciliUrunId(), varyasyonId, urunAdiAl() + (etiket ? ' - ' + etiket : ''));
	});

	/* ----- Back-in-stock button ----- */

	$(document).on('click', '.prevelstock-btn', function (e) {
		e.preventDefault();

		var $b = $(this);

		modalAc(
			parseInt($b.data('urun'), 10) || seciliUrunId(),
			parseInt($b.data('varyasyon'), 10) || 0,
			urunAdiAl()
		);
	});

	/* ----- Show the button when the chosen variation is out of stock ----- */

	$(document).on('found_variation', 'form.variations_form', function (event, variation) {
		var $form = $(this),
			$kutu = $form.find('.prevelstock-varyasyon');

		if (variation.is_in_stock) {
			satirdanAl();
			$kutu.remove();
			return;
		}

		if (!$kutu.length) {
			$kutu = $('<div class="prevelstock-varyasyon"></div>').html(ps.butonHtml || '');
			$form.append($kutu);
		}

		var $btn = $kutu.find('.prevelstock-btn')
			.data('urun', $form.data('product_id'))
			.data('varyasyon', variation.variation_id);

		if (ps.duzen === 'satir') {
			satiraKoy($btn, urunAdiAl());
		}
	});

	$(document).on('reset_data', 'form.variations_form', function () {
		satirdanAl();
		$(this).find('.prevelstock-varyasyon').remove();
	});

	/* ----- Modal events ----- */

	$(document).on('click', '.prevelstock-kapat', modalKapat);

	$(document).on('click', '.prevelstock-katman', function (e) {
		if (e.target === this) {
			modalKapat();
		}
	});

	$(document).on('keydown', function (e) {
		if (e.key === 'Escape') {
			modalKapat();
		}
	});

	/* ----- Submit ----- */

	$(document).on('submit', '.prevelstock-form', function (e) {
		e.preventDefault();

		var $f = $(this),
			$btn = $f.find('.prevelstock-gonder'),
			$u = $f.find('.prevelstock-uyari'),
			$eposta = $f.find('[name="eposta"]'),
			eposta = $.trim($eposta.val() || ''),
			ekIletisim = $f.find('[data-prevelstock-iletisim]').filter(function () {
				return $.trim($(this).val() || '') !== '';
			}).length > 0,
			sonuc = { hata: '', $alan: null };

		function hata(mesaj) {
			$u.text(mesaj).addClass('gorunur');
		}

		$u.removeClass('gorunur').text('');

		// An email address, or another contact field an extension added, is enough.
		if (!eposta && !ekIletisim) {
			hata(metin.iletisim_gerekli);
			$eposta.trigger('focus');
			return;
		}

		// Extensions check their own fields: set sonuc.hata (and sonuc.$alan to focus it).
		$(document).trigger('prevelstock:dogrula', [$f, sonuc]);

		if (sonuc.hata) {
			hata(sonuc.hata);
			if (sonuc.$alan && sonuc.$alan.length) {
				sonuc.$alan.trigger('focus');
			}
			return;
		}

		if (!$f.find('[name="kvkk"]').is(':checked')) {
			hata(metin.onay_gerekli);
			return;
		}

		$btn.prop('disabled', true).text(metin.gonderiliyor);

		function veri() {
			var v = {
				action: 'prevelstock_subscribe',
				nonce: ps.nonce,
				urun_id: $f.find('[name="urun_id"]').val(),
				varyasyon_id: $f.find('[name="varyasyon_id"]').val(),
				eposta: eposta,
				dil: ps.dil || '',
				kvkk: 1
			};

			// Fields added by extensions travel with the form.
			$f.find('[data-prevelstock-ek]').each(function () {
				if (this.name && !Object.prototype.hasOwnProperty.call(v, this.name)) {
					v[this.name] = $.trim($(this).val() || '');
				}
			});

			return v;
		}

		function basarili(yanit) {
			$f.hide();
			$f.closest('.prevelstock-modal')
				.find('.prevelstock-basarili').removeAttr('hidden')
				.find('.prevelstock-basarili-metin').text(yanit.data.message || yanit.data.mesaj);
		}

		function bitir(mesaj) {
			hata(mesaj);
			$btn.prop('disabled', false).text(metin.gonder || $btn.text());
		}

		/*
		 * A page served from a cache can carry an expired nonce (both can live
		 * 24 hours). The server answers with code "nonce" or HTTP 403; a fresh
		 * nonce is fetched and the request repeated once.
		 */
		function gonder(tekrarHakki) {
			$.post(ps.ajax, veri()).done(function (yanit) {
				if (yanit && yanit.success) {
					basarili(yanit);
					return;
				}

				if (tekrarHakki && yanit && yanit.data && yanit.data.kod === 'nonce') {
					tazele();
					return;
				}

				// JSON errors carry data.message (data.mesaj before 0.17.1); anything else shows the generic text.
				var d = yanit && yanit.data ? yanit.data : {};
				bitir(d.message || d.mesaj || metin.hata);
			}).fail(function (xhr) {
				if (tekrarHakki && xhr && xhr.status === 403) {
					tazele();
					return;
				}

				bitir(metin.baglanti);
			});
		}

		function tazele() {
			$.post(ps.ajax, { action: 'prevelstock_nonce' })
				.done(function (y) {
					if (y && y.success && y.data && y.data.nonce) {
						ps.nonce = y.data.nonce;
						gonder(false);
						return;
					}

					bitir(metin.yenile);
				})
				.fail(function () {
					bitir(metin.baglanti);
				});
		}

		gonder(true);
	});

	$(function () {
		if (ps.zil) {
			$('body').addClass('prevelstock-bell');
		}

		// Inline layout on a page with one button (a product page); with several buttons (shortcodes) the dialog stays.
		var $butonlar = $('.prevelstock-btn');

		if (ps.duzen === 'satir' && $butonlar.length === 1) {
			satiraKoy($butonlar.first(), urunAdiAl());
		}
	});
})(jQuery);
