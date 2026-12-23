/**
 * Prevel Stock Notifier: settings preview page.
 *
 * The settings screen sends its unsaved design settings with postMessage; this page applies them to
 * the real button and form box, the same classes and CSS variables PREVELSTOCK_Frontend::tasarim()
 * prints on the storefront. Messages are taken only from the admin's own origin.
 */
(function () {
	'use strict';

	var cfg = window.prevelStockOnizleme || {},
		belge = document.documentElement;

	function hex(renk) {
		return /^#[0-9a-f]{6}$/i.test(renk || '') ? renk.toLowerCase() : '';
	}

	function kanallar(renk) {
		return [1, 3, 5].map(function (i) {
			return parseInt(renk.substr(i, 2), 16);
		});
	}

	function parlaklik(renk) {
		var a = [0.2126, 0.7152, 0.0722];

		return kanallar(renk).reduce(function (t, k, i) {
			var c = k / 255;
			return t + a[i] * (c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
		}, 0);
	}

	function kontrast(x, y) {
		var a = parlaklik(x),
			b = parlaklik(y);

		return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
	}

	function koyulastir(renk) {
		return '#' + kanallar(renk).map(function (k) {
			return ('0' + Math.round(k * 0.88).toString(16)).slice(-2);
		}).join('');
	}

	function siniflar(liste) {
		return liste.filter(Boolean).join(' ');
	}

	function uygula(d) {
		var btn = document.querySelector('.prevelstock-btn'),
			kutu = document.querySelector('.prevelstock-modal'),
			gonder = document.querySelector('.prevelstock-gonder'),
			zemin = hex(d.zemin),
			ortak = [],
			ozel = String(d.sinif || '').split(/\s+/).filter(function (s) {
				return /^[A-Za-z0-9_-]+$/.test(s);
			}),
			kose = ['kare', 'hafif', 'yuvarlak'].indexOf(d.kose) > -1 ? 'prevelstock-kose-' + d.kose : '',
			boyut = ['kucuk', 'orta', 'buyuk'].indexOf(d.boyut) > -1 ? 'prevelstock-boyut-' + d.boyut : '',
			not, ikon, metin;

		if (!btn || !kutu || !gonder) {
			return;
		}

		['--prevelstock-btn-bg', '--prevelstock-btn-fg', '--prevelstock-btn-bg-hover', '--prevelstock-btn-width'].forEach(function (ad) {
			belge.style.removeProperty(ad);
		});

		if (zemin) {
			belge.style.setProperty('--prevelstock-btn-bg', zemin);
			belge.style.setProperty('--prevelstock-btn-fg', hex(d.yazi) || (kontrast(zemin, '#ffffff') >= kontrast(zemin, '#1d1d1f') ? '#ffffff' : '#1d1d1f'));
			belge.style.setProperty('--prevelstock-btn-bg-hover', hex(d.hover) || koyulastir(zemin));
			ortak.push('prevelstock-renk');
		} else {
			ortak.push('button', 'alt', 'wp-element-button');
		}

		if (!d.genislik) {
			belge.style.setProperty('--prevelstock-btn-width', 'auto');
		}

		btn.className = siniflar(['prevelstock-btn'].concat(ortak, [kose, boyut], ozel));
		gonder.className = siniflar(['prevelstock-gonder'].concat(ortak, [kose]));
		kutu.className = siniflar(['prevelstock-modal', kose].concat(ozel, [d.duzen === 'satir' ? 'prevelstock-satir' : '']));
		document.body.classList.toggle('prevelstock-onizleme-satir', d.duzen === 'satir');

		// Texts: an empty field shows the default (the admin sends the placeholder then).
		metin = btn.querySelector('.prevelstock-btn-metin');
		if (metin) {
			metin.textContent = d.metin || '';
		}

		ikon = btn.querySelector('.prevelstock-bell-ikon');
		if (d.zil && !ikon && cfg.zil) {
			ikon = document.createElement('span');
			ikon.className = 'prevelstock-bell-ikon';
			ikon.innerHTML = cfg.zil;
			btn.insertBefore(ikon, btn.firstChild);
		} else if (!d.zil && ikon) {
			ikon.parentNode.removeChild(ikon);
		}

		not = btn.nextElementSibling && btn.nextElementSibling.classList.contains('prevelstock-not') ? btn.nextElementSibling : null;
		if (!not) {
			not = document.createElement('p');
			not.className = 'prevelstock-not';
			btn.parentNode.insertBefore(not, btn.nextSibling);
		}
		not.textContent = d.altMetin || '';
		not.hidden = !d.altGoster || !d.altMetin || d.altMetin.trim() === '-';

		kutu.querySelector('h3').textContent = d.baslik || '';
		gonder.textContent = d.gonder || '';
	}

	window.addEventListener('message', function (e) {
		if (!cfg.koken || e.origin !== cfg.koken || !e.data || e.data.tip !== 'prevelstock-onizleme') {
			return;
		}

		uygula(e.data.ayar || {});
	});

	// Tell the settings screen the page is ready for the first message.
	if (window.parent && window.parent !== window && cfg.koken) {
		window.parent.postMessage({ tip: 'prevelstock-onizleme-hazir' }, cfg.koken);
	}
})();
