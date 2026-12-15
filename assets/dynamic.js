/* Tradu: translate text that appears after page load (AJAX, popups, live search…). */
(function () {
	'use strict';
	var C = window.tradupressDynamic;
	if (!C || !window.MutationObserver || !window.fetch) { return; }
	// Parts of the page that are never touched: what the site excludes from translation, and
	// everything a person types in (editable areas). A selector the browser does not accept
	// is left out on its own, so that it cannot switch the others off.
	var skipSel = (C.skip || []).filter(function (s) {
		try { document.documentElement.matches(s); return true; } catch (e) { return false; }
	}).join(',');
	var cache = Object.create(null);   // original text -> translation (or '' = none)
	var pending = new Map();           // original text -> [nodes]
	var timer = null;
	var ATTRS = ['placeholder', 'title', 'aria-label', 'alt'];

	function norm(s) { return s.replace(/[ \t\n\r\f]+/g, ' ').trim(); }
	function hasLetters(s) { return /[^\s\d\W_]|[À-￿]/.test(s); }
	function skipped(el) {
		return !!(skipSel && el && el.closest && el.closest(skipSel));
	}

	function want(text, target) {
		var n = norm(text);
		if (n.length < 2 || n.length > 2000 || !hasLetters(n)) { return; }
		if (n in cache) { apply(target, n, cache[n]); return; }
		if (!pending.has(n)) { pending.set(n, []); }
		pending.get(n).push(target);
		if (!timer) { timer = setTimeout(flush, 250); }
	}

	function apply(target, n, tr) {
		if (!tr) { return; }
		if (target.node.nodeType === 3) {
			var v = target.node.nodeValue;
			if (norm(v) === n) {
				var lead = v.match(/^\s*/)[0], trail = v.match(/\s*$/)[0];
				target.node.nodeValue = lead + tr + trail;
				target.node.__tdp = true;
			}
		} else if (target.attr && norm(target.node.getAttribute(target.attr) || '') === n) {
			target.node.setAttribute(target.attr, tr);
		}
	}

	function flush() {
		timer = null;
		var batch = Array.from(pending.keys()).slice(0, 100);
		if (!batch.length) { return; }
		var jobs = batch.map(function (k) { var j = pending.get(k); pending.delete(k); return [k, j]; });
		// The lookup is public and read-only: it is asked without the visitor's login.
		fetch(C.endpoint, {
			method: 'POST', credentials: 'omit',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ lang: C.lang, texts: batch })
		}).then(function (r) { return r.ok ? r.json() : { t: {} }; }).then(function (d) {
			var t = (d && d.t) || {};
			var unknown = [];
			jobs.forEach(function (j) {
				cache[j[0]] = t[j[0]] || '';
				if (!cache[j[0]]) { unknown.push(j[0]); }
				j[1].forEach(function (target) { apply(target, j[0], cache[j[0]]); });
			});
			learn(unknown);
		}).catch(function () { jobs.forEach(function (j) { cache[j[0]] = ''; }); });
		if (pending.size) { timer = setTimeout(flush, 250); }
	}

	// Only for a logged-in translator, while the site has "Learn dynamic text" switched on:
	// text without a translation is sent to be saved, so that it can be translated.
	function learn(texts) {
		if (!C.learn || !C.nonce || !texts.length) { return; }
		fetch(C.learn, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce },
			body: JSON.stringify({ lang: C.lang, texts: texts, page: C.page, post: C.post })
		}).catch(function () {});
	}

	function scan(root) {
		if (root.nodeType === 3) {
			if (!root.__tdp && root.parentElement && !skipped(root.parentElement)) { want(root.nodeValue, { node: root }); }
			return;
		}
		if (root.nodeType !== 1 || skipped(root)) { return; }
		ATTRS.forEach(function (a) { if (root.hasAttribute(a)) { want(root.getAttribute(a), { node: root, attr: a }); } });
		var w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT, null);
		var n;
		while ((n = w.nextNode())) {
			if (n.nodeType === 1) {
				if (skipped(n)) { continue; }
				ATTRS.forEach(function (a) { if (n.hasAttribute(a)) { want(n.getAttribute(a), { node: n, attr: a }); } });
			} else if (!n.__tdp && n.parentElement && !skipped(n.parentElement)) {
				want(n.nodeValue, { node: n });
			}
		}
	}

	// Only content added or changed AFTER load: the server already translated the initial HTML.
	new MutationObserver(function (muts) {
		muts.forEach(function (m) {
			if (m.type === 'characterData') { if (!m.target.__tdp) { scan(m.target); } return; }
			m.addedNodes.forEach(scan);
		});
	}).observe(document.documentElement, { childList: true, subtree: true, characterData: true });
})();
