/* Tradu switcher: accessible disclosure dropdown + optional language suggestion banner. */
(function () {
	'use strict';

	function close(btn) {
		var list = document.getElementById(btn.getAttribute('aria-controls'));
		btn.setAttribute('aria-expanded', 'false');
		if (list) { list.hidden = true; }
	}

	function open(btn, focusFirst) {
		var list = document.getElementById(btn.getAttribute('aria-controls'));
		btn.setAttribute('aria-expanded', 'true');
		if (list) {
			list.hidden = false;
			if (focusFirst) {
				var a = list.querySelector('[aria-current] , a');
				if (a) { a.focus(); }
			}
		}
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest && e.target.closest('.tdp-switcher .tdp-toggle');
		document.querySelectorAll('.tdp-switcher .tdp-toggle[aria-expanded="true"]').forEach(function (b) {
			if (b !== btn) { close(b); }
		});
		if (btn) {
			if (btn.getAttribute('aria-expanded') === 'true') { close(btn); } else { open(btn, false); }
		}
	});

	document.addEventListener('keydown', function (e) {
		var sw = e.target.closest && e.target.closest('.tdp-style-dropdown');
		if (!sw) { return; }
		var btn = sw.querySelector('.tdp-toggle');
		var links = Array.prototype.slice.call(sw.querySelectorAll('.tdp-list a'));
		var i = links.indexOf(document.activeElement);
		if (e.key === 'Escape') { close(btn); btn.focus(); e.preventDefault(); }
		else if (e.key === 'ArrowDown') {
			e.preventDefault();
			if (btn.getAttribute('aria-expanded') !== 'true') { open(btn, true); return; }
			(links[i + 1] || links[0]).focus();
		} else if (e.key === 'ArrowUp') {
			e.preventDefault();
			(links[i - 1] || links[links.length - 1]).focus();
		} else if (e.key === 'Tab' && i === links.length - 1 && !e.shiftKey) { close(btn); }
	});

	/* Suggestion banner: never redirects, never runs for bots (JS only), remembers dismissal. */
	var d = window.tradupressDetect;
	if (!d || !d.langs) { return; }
	try { if (localStorage.getItem('tradupress_banner_dismissed')) { return; } } catch (err) { /* private mode */ }
	var prefs = (navigator.languages || [navigator.language || '']).map(function (l) { return String(l).toLowerCase(); });
	var match = null;
	prefs.some(function (p) {
		return d.langs.some(function (l) {
			var tag = l.tag.toLowerCase();
			if (p === tag || p.split('-')[0] === tag.split('-')[0]) { match = l; return true; }
			return false;
		});
	});
	if (!match || match.code === d.current) { return; }
	var bar = document.createElement('div');
	bar.className = 'tdp-banner';
	bar.setAttribute('role', 'region');
	bar.setAttribute('aria-label', d.label || 'Language');
	bar.setAttribute('translate', 'no');
	bar.setAttribute('lang', match.tag);
	var link = document.createElement('a');
	link.href = match.url;
	link.textContent = match.name;
	link.setAttribute('hreflang', match.tag);
	var txt = document.createElement('span');
	txt.appendChild(document.createTextNode('🌐 '));
	txt.appendChild(link);
	var x = document.createElement('button');
	x.type = 'button';
	x.textContent = '✕';
	x.setAttribute('aria-label', d.dismiss || 'Dismiss');
	x.addEventListener('click', function () {
		bar.remove();
		try { localStorage.setItem('tradupress_banner_dismissed', '1'); } catch (err) { /* ignore */ }
	});
	bar.appendChild(txt);
	bar.appendChild(x);
	document.body.appendChild(bar);
})();
