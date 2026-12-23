/**
 * Prevel Stock Notifier: settings screen, storefront design.
 *
 * Sends the unsaved design settings to the preview frame (postMessage to the storefront origin),
 * shows the colour samples and warns when the button colours are hard to read together.
 */
(function () {
	'use strict';

	var cfg = window.prevelStockAyarlar || {},
		cerceve = document.getElementById('prevelstock-onizleme'),
		uyari = document.getElementById('prevelstock-kontrast'),
		ALANLAR = ['form_duzen', 'buton_metin', 'buton_alt_metin', 'buton_alt_goster', 'modal_baslik', 'form_gonder_metin', 'buton_zil', 'buton_zemin', 'buton_yazi', 'buton_zemin_hover', 'buton_kose_tipi', 'buton_boyut', 'buton_tam_genislik', 'tasarim_sinif'];

	if (!cerceve) {
		return;
	}

	function alan(ad) {
		return document.getElementById('prevelstock-' + ad);
	}

	function deger(ad) {
		var a = alan(ad);

		if (!a) {
			return '';
		}

		if (a.type === 'checkbox') {
			return a.checked;
		}

		// An empty text field means the default text, shown as the placeholder.
		return a.value.trim() !== '' ? a.value.trim() : (a.placeholder && a.type === 'text' && !a.classList.contains('prsn-input--renk') ? a.placeholder : '');
	}

	function hex(renk) {
		return /^#[0-9a-f]{6}$/i.test(renk || '') ? renk.toLowerCase() : '';
	}

	function parlaklik(renk) {
		var a = [0.2126, 0.7152, 0.0722];

		return [1, 3, 5].reduce(function (t, i, n) {
			var c = parseInt(renk.substr(i, 2), 16) / 255;
			return t + a[n] * (c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
		}, 0);
	}

	function kontrast(x, y) {
		var a = parlaklik(x),
			b = parlaklik(y);

		return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
	}

	function durum() {
		return {
			duzen: deger('form_duzen'),
			metin: deger('buton_metin'),
			altMetin: deger('buton_alt_metin'),
			altGoster: deger('buton_alt_goster'),
			baslik: deger('modal_baslik'),
			gonder: deger('form_gonder_metin'),
			zil: deger('buton_zil'),
			zemin: deger('buton_zemin'),
			yazi: deger('buton_yazi'),
			hover: deger('buton_zemin_hover'),
			kose: deger('buton_kose_tipi'),
			boyut: deger('buton_boyut'),
			genislik: deger('buton_tam_genislik'),
			sinif: deger('tasarim_sinif')
		};
	}

	function ornekleriGuncelle() {
		document.querySelectorAll('.prsn-input--renk').forEach(function (g) {
			var ornek = g.parentNode.querySelector('.prsn-renk__ornek');

			if (ornek) {
				ornek.style.background = hex(g.value.trim()) || 'transparent';
			}
		});
	}

	function kontrastiDenetle(d) {
		var z = hex(d.zemin),
			y = hex(d.yazi),
			oran;

		if (!uyari) {
			return;
		}

		oran = z && y ? kontrast(z, y) : 21;
		uyari.hidden = oran >= 4.5;
		uyari.textContent = oran >= 4.5 ? '' : String(cfg.kontrast || '').replace('%s', oran.toFixed(1));
	}

	function gonder() {
		var d = durum();

		ornekleriGuncelle();
		kontrastiDenetle(d);

		if (cfg.koken && cerceve.contentWindow) {
			cerceve.contentWindow.postMessage({ tip: 'prevelstock-onizleme', ayar: d }, cfg.koken);
		}
	}

	ALANLAR.forEach(function (ad) {
		var a = alan(ad);

		if (a) {
			a.addEventListener('input', gonder);
			a.addEventListener('change', gonder);
		}
	});

	// The preview page says when it is ready; the frame's load event is a fallback.
	window.addEventListener('message', function (e) {
		if (e.origin === cfg.koken && e.data && e.data.tip === 'prevelstock-onizleme-hazir') {
			gonder();
		}
	});
	cerceve.addEventListener('load', gonder);

	gonder();
})();
