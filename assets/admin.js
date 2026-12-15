/* Tradu admin: inline editing, scans, queue runner, engine test. */
(function () {
	'use strict';
	var A = window.tradupressAdmin;
	if (!A) { return; }

	function api(path, body) {
		return fetch(A.rest + path, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': A.nonce },
			body: JSON.stringify(body || {})
		}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.message || ('HTTP ' + r.status)); } return j; }); });
	}

	function fmt(t) { var a = Array.prototype.slice.call(arguments, 1); return String(t).replace(/%(\d)\$s/g, function (m, n) { return a[n - 1]; }); }
	function num(n) { return Number(n).toLocaleString(); }

	var form = document.getElementById('tdp-strings-form');
	var lang = form ? form.getAttribute('data-lang') : '';

	/* System report: a click selects all of it, ready to copy. */
	document.addEventListener('click', function (e) {
		if (e.target && e.target.classList && e.target.classList.contains('tdp-select-all')) { e.target.select(); }
	});

	/* Inline edit in the list table. */
	document.addEventListener('click', function (e) {
		var save = e.target.closest('.tdp-save');
		var mt = e.target.closest('.tdp-mt');
		if (!save && !mt) { return; }
		e.preventDefault();
		var box = e.target.closest('.tdp-inline');
		var id = parseInt(box.getAttribute('data-id'), 10);
		var msg = box.querySelector('.tdp-msg');
		var ta = box.querySelector('textarea');
		msg.textContent = A.i18n.working;
		var p = save
			? api('/translation', { id: id, lang: lang, translation: ta.value, status: 3 }).then(function (r) { ta.value = r.translation; })
			: api('/machine', { ids: [id], lang: lang }).then(function (r) { var t = r.translations[id]; if (t) { ta.value = t.translation; } });
		p.then(function () {
			msg.textContent = A.i18n.saved;
			var row = box.closest('tr');
			var badge = row && row.querySelector('.tdp-badge');
			if (badge) {
				var kind = ta.value ? (save ? 'reviewed' : 'machine') : 'none';
				badge.className = 'tdp-badge ' + kind;
				badge.textContent = A.i18n.badges[kind];
			}
		}).catch(function (err) { msg.textContent = err.message; msg.classList.add('tdp-err'); });
	});
	document.addEventListener('keydown', function (e) {
		if (e.target.classList && e.target.classList.contains('tdp-ta') && e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
			e.preventDefault();
			e.target.closest('.tdp-inline').querySelector('.tdp-save').click();
		}
	});

	var progress = document.getElementById('tdp-progress');

	/* Scan all content. */
	var scan = document.getElementById('tdp-scan');
	if (scan) {
		scan.addEventListener('click', function () {
			scan.disabled = true;
			var total = 0;
			(function step(offset) {
				api('/scan', { offset: offset }).then(function (r) {
					total += r.strings;
					progress.textContent = fmt(A.i18n.scanning, num(offset + r.posts), num(total));
					if (r.next) { step(r.next); } else { progress.textContent = fmt(A.i18n.scanDone, num(total)); setTimeout(function () { location.reload(); }, 900); }
				}).catch(function (e) { progress.textContent = e.message; scan.disabled = false; });
			})(0);
		});
	}

	/* Translate whole site (background job): start, progress, pause / resume / stop. */
	var job = document.getElementById('tdp-job');
	if (job) {
		var dur = function (s) { var h = Math.floor(s / 3600), m = Math.max(1, Math.round((s % 3600) / 60)); return (h ? h + ' ' + A.i18n.hours + ' ' : '') + m + ' ' + A.i18n.minutes; };
		var timer = null;
		var render = function (p) {
			var active = p.state === 'running' || p.state === 'paused';
			job.querySelector('.tdp-job-start').hidden = active;
			job.querySelector('.tdp-job-run').hidden = !active;
			job.querySelector('.tdp-job-done').hidden = p.state !== 'done';
			job.querySelector('[data-job="pause"]').hidden = p.state !== 'running';
			job.querySelector('[data-job="resume"]').hidden = p.state !== 'paused';
			var box = job.querySelector('.tdp-job-langs');
			box.textContent = '';
			Object.keys(p.langs || {}).forEach(function (code) {
				var l = p.langs[code], total = l.words_done + l.words_left;
				var row = document.createElement('div');
				row.className = 'tdp-job-lang-row';
				var bar = document.createElement('progress');
				bar.max = Math.max(1, total);
				bar.value = l.words_done;
				var txt = document.createElement('span');
				txt.textContent = fmt(A.i18n.jobLang, l.name, num(l.words_done), num(l.words_left));
				row.appendChild(bar);
				row.appendChild(txt);
				box.appendChild(row);
			});
			var skip = job.querySelector('.tdp-job-skip');
			skip.hidden = !(p.skipped && p.skipped.length);
			skip.textContent = skip.hidden ? '' : fmt(A.i18n.jobSkip, p.skipped.join(', '));
			job.querySelector('.tdp-job-wait').textContent = p.waiting ? p.waiting.text : '';
			job.querySelector('.tdp-job-eta').textContent = p.eta ? fmt(A.i18n.jobEta, dur(p.eta)) : '';
			clearTimeout(timer);
			if (active) { timer = setTimeout(poll, 10000); }
		};
		var poll = function () {
			fetch(A.rest + '/site-job', { credentials: 'same-origin', headers: { 'X-WP-Nonce': A.nonce } })
				.then(function (r) { return r.json(); }).then(render).catch(function () { timer = setTimeout(poll, 30000); });
		};
		job.addEventListener('click', function (e) {
			var b = e.target.closest('[data-job]');
			if (!b) { return; }
			var action = b.getAttribute('data-job');
			if (action === 'stop' && !window.confirm(A.i18n.jobStop)) { return; }
			var body = { action: action };
			if (action === 'start') {
				body.langs = Array.prototype.map.call(job.querySelectorAll('.tdp-job-lang:checked'), function (c) { return c.value; });
			}
			b.disabled = true;
			api('/site-job', body).then(render).catch(function (err) { job.querySelector('.tdp-job-wait').textContent = err.message; })
				.then(function () { b.disabled = false; });
		});
		try { render(JSON.parse(job.getAttribute('data-progress'))); } catch (err) { poll(); }
	}

	/* Engine test. */
	var test = document.getElementById('tdp-test-engine');
	if (test) {
		test.addEventListener('click', function () {
			var out = document.getElementById('tdp-test-result');
			var sel = document.getElementById('tdp-engine');
			out.textContent = A.i18n.working;
			api('/test-engine', { engine: sel ? sel.value : '' }).then(function (r) {
				out.textContent = '✔ ' + r.lang.toUpperCase() + ': ' + r.translation;
			}).catch(function (e) { out.textContent = '✖ ' + e.message; });
		});
	}

	/* Language filter in settings. */
	var lf = document.querySelector('.tdp-lang-filter');
	if (lf) {
		lf.addEventListener('input', function () {
			var q = lf.value.toLowerCase();
			document.querySelectorAll('.tdp-lang').forEach(function (l) {
				l.style.display = !q || l.getAttribute('data-name').indexOf(q) !== -1 ? '' : 'none';
			});
		});
	}
})();
