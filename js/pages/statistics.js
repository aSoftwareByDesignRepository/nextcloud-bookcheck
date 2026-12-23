(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var cardsEl = document.getElementById('bkc-stat-cards');
	if (!cardsEl) return;

	function t(s) { return B.t(s); }
	function $(id) { return document.getElementById(id); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	function fmtMinutes(seconds) { var m = Math.round((Number(seconds) || 0) / 60); return m + ' ' + t('min'); }
	function fmtDate(ts) {
		try { return new Date(ts * 1000).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' }); }
		catch (e) { return new Date(ts * 1000).toLocaleString(); }
	}
	var state = { pendingDelete: null, books: [] };

	/* ---------------- summary ---------------- */

	async function loadSummary() {
		B.show('bkc-stats-loading', true);
		B.show('bkc-stats-error', false);
		try {
			var data = await B.api('/api/v1/stats/summary');
			var s = data.summary || {};
			renderSummary(s);
			B.show('bkc-stats-loading', false);
		} catch (e) {
			B.show('bkc-stats-loading', false);
			B.setText('bkc-stats-error-message', e.message || t('Something went wrong. Try again.'));
			B.show('bkc-stats-error', true);
		}
	}

	function stat(value, label) {
		return B.el('div', { className: 'bkc-stat-tile', role: 'listitem' }, [
			B.el('div', { className: 'bkc-stat-tile__label', text: label }),
			B.el('div', { className: 'bkc-stat-tile__value', text: String(value) })
		]);
	}

	function renderSummary(s) {
		cardsEl.innerHTML = '';
		cardsEl.setAttribute('role', 'list');
		cardsEl.appendChild(stat((Number(s.todayMinutes) || 0) + ' / ' + (Number(s.dailyMinutesGoal) || 0), t('Minutes today / goal')));
		cardsEl.appendChild(stat(Number(s.streak) || 0, t('Day streak')));
		cardsEl.appendChild(stat(Number(s.booksInProgress) || 0, t('Books in progress')));
		cardsEl.appendChild(stat((Number(s.booksFinishedThisYear) || 0) + ' / ' + (Number(s.annualBooksGoal) || 0), t('Books finished this year')));
		cardsEl.appendChild(stat(fmtMinutes(s.totalSeconds365), t('Read in the last year')));
		cardsEl.appendChild(stat(Number(s.diversityScore) || 0, t('Diversity score')));

		var heatmap = $('bkc-heatmap');
		heatmap.innerHTML = '';
		var months = {};
		(s.heatmap || []).forEach(function (day) {
			var minutes = (Number(day.seconds) || 0) / 60;
			var level = minutes <= 0 ? 0 : minutes < 15 ? 1 : minutes < 30 ? 2 : minutes < 60 ? 3 : 4;
			var cell = B.el('span', { className: 'bkc-heatmap-day', title: day.day + ' · ' + fmtMinutes(day.seconds) });
			cell.setAttribute('data-level', String(level));
			cell.setAttribute('aria-hidden', 'true');
			heatmap.appendChild(cell);
			var key = String(day.day || '').slice(0, 7);
			if (!months[key]) months[key] = { seconds: 0, days: 0 };
			months[key].seconds += Number(day.seconds) || 0;
			if ((Number(day.seconds) || 0) > 0) months[key].days += 1;
		});
		// AC-10-4: the visible heatmap is decorative; this table is the
		// accessible alternative (same data, per month).
		var tbody = $('bkc-heatmap-table-body');
		if (tbody) {
			tbody.innerHTML = '';
			Object.keys(months).sort().forEach(function (key) {
				var label = key;
				try { label = new Date(key + '-01T00:00:00').toLocaleDateString(undefined, { year: 'numeric', month: 'long' }); } catch (e) { /* keep key */ }
				var tr = B.el('tr', {}, [
					B.el('th', { scope: 'row', text: label }),
					B.el('td', { 'data-cell': t('Time read'), text: fmtMinutes(months[key].seconds) }),
					B.el('td', { 'data-cell': t('Days with reading'), text: String(months[key].days) })
				]);
				tbody.appendChild(tr);
			});
		}

		var rhythm = s.rhythm || [];
		var names = [t('Sunday'), t('Monday'), t('Tuesday'), t('Wednesday'), t('Thursday'), t('Friday'), t('Saturday')];
		var best = 0;
		for (var i = 1; i < rhythm.length; i++) { if ((rhythm[i] || 0) > (rhythm[best] || 0)) best = i; }
		$('bkc-rhythm').textContent = (rhythm[best] || 0) > 0 ? t('You read most on') + ' ' + names[best] + '.' : '';
	}

	/* ---------------- goals ---------------- */

	async function loadGoals() {
		try {
			var data = await B.api('/api/v1/stats/goals');
			var g = data.goals || {};
			$('bkc-goal-minutes').value = g.dailyMinutes || 0;
			$('bkc-goal-pages').value = g.dailyPages || 0;
			$('bkc-goal-books').value = g.annualBooks || 0;
		} catch (e) { /* goals are optional */ }
	}

	$('bkc-goals-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var status = $('bkc-goals-status');
		status.textContent = t('Saving…');
		try {
			await B.api('/api/v1/stats/goals', { method: 'PUT', body: {
				dailyMinutes: parseInt($('bkc-goal-minutes').value, 10) || 0,
				dailyPages: parseInt($('bkc-goal-pages').value, 10) || 0,
				annualBooks: parseInt($('bkc-goal-books').value, 10) || 0
			} });
			status.textContent = t('Goals saved.');
			await loadSummary();
		} catch (e) { status.textContent = e.message || t('Could not save goals.'); }
	});

	/* ---------------- log ---------------- */

	async function loadLog() {
		var list = $('bkc-log-list');
		list.innerHTML = '';
		try {
			var data = await B.api('/api/v1/stats/log?limit=100');
			var sessions = data.sessions || [];
			B.show('bkc-log-empty', sessions.length === 0);
			sessions.forEach(function (s) { list.appendChild(sessionRow(s)); });
		} catch (e) {
			toast('error', e.message);
		}
	}

	function sessionRow(s) {
		return B.el('div', { className: 'bkc-item-row', role: 'listitem' }, [
			B.el('div', {}, [
				B.el('strong', { text: s.bookTitle || t('Book') }),
				B.el('div', { className: 'bkc-muted', text: fmtDate(s.startedAt) + ' · ' + fmtMinutes(s.seconds) })
			]),
			B.el('button', {
				type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'),
				onClick: function () { state.pendingDelete = s.id; $('bkc-delete-session-dialog').showModal(); }
			})
		]);
	}

	$('bkc-delete-session-confirm')?.addEventListener('click', async function () {
		var id = state.pendingDelete;
		$('bkc-delete-session-dialog').close();
		if (!id) return;
		try {
			await B.api('/api/v1/stats/log/' + id, { method: 'DELETE' });
			toast('success', t('Session deleted.'));
			await Promise.all([loadLog(), loadSummary()]);
			var heading = $('bkc-log-heading');
			if (heading) { heading.focus(); }
		} catch (e) { toast('error', e.message); }
		state.pendingDelete = null;
	});

	async function loadBooksForSelect() {
		try {
			var data = await B.api('/api/v1/books?limit=200');
			state.books = data.books || [];
		} catch (e) { state.books = []; }
	}

	$('bkc-add-session')?.addEventListener('click', async function () {
		await loadBooksForSelect();
		var select = $('bkc-session-book');
		select.innerHTML = '';
		if (!state.books.length) {
			select.appendChild(B.el('option', { value: '', text: t('Add a book to your library first.') }));
		} else {
			state.books.forEach(function (b) { select.appendChild(B.el('option', { value: String(b.id), text: b.title || t('Untitled') })); });
		}
		var now = new Date();
		now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
		$('bkc-session-started').value = now.toISOString().slice(0, 16);
		$('bkc-session-minutes').value = '30';
		$('bkc-session-error').textContent = '';
		$('bkc-session-dialog').showModal();
	});

	$('bkc-log-empty-cta')?.addEventListener('click', function () {
		$('bkc-add-session')?.click();
	});

	$('bkc-session-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var bookId = parseInt($('bkc-session-book').value, 10) || 0;
		var minutes = parseInt($('bkc-session-minutes').value, 10) || 0;
		var started = $('bkc-session-started').value;
		if (!bookId) { $('bkc-session-error').textContent = t('Choose a book.'); return; }
		if (minutes < 1) { $('bkc-session-error').textContent = t('Enter at least one minute.'); return; }
		var startedAt = Math.floor(new Date(started).getTime() / 1000) || Math.floor(Date.now() / 1000);
		try {
			await B.api('/api/v1/stats/log', { method: 'POST', body: { bookId: bookId, startedAt: startedAt, seconds: minutes * 60 } });
			$('bkc-session-dialog').close();
			toast('success', t('Session added.'));
			await Promise.all([loadLog(), loadSummary()]);
		} catch (e) { $('bkc-session-error').textContent = e.message || t('Could not save the session.'); }
	});

	$('bkc-export-log')?.addEventListener('click', function () {
		var format = $('bkc-log-export-format').value;
		B.download(OC.generateUrl('/apps/bookcheck/api/v1/stats/export?format=' + encodeURIComponent(format)), 'reading-log.' + format)
			.catch(function (e) { toast('error', e.message); });
	});

	/* ---------------- year in review ---------------- */

	$('bkc-review-year').value = String(new Date().getFullYear());
	$('bkc-review-load')?.addEventListener('click', async function () {
		var year = parseInt($('bkc-review-year').value, 10);
		var result = $('bkc-review-result');
		result.innerHTML = '';
		try {
			var data = await B.api('/api/v1/stats/year/' + year);
			var r = data.review || {};
			var summary = r.summary || {};
			var yearStats = B.el('div', { className: 'bkc-stat-strip', role: 'list' });
			yearStats.appendChild(stat(Number(summary.minutes) || 0, t('Minutes read')));
			yearStats.appendChild(stat(Number(summary.daysRead) || 0, t('Days with reading')));
			yearStats.appendChild(stat(Number(summary.booksFinished) || 0, t('Books finished')));
			result.appendChild(yearStats);
			var rawMonths = r.months || [];
			var months = [];
			if (Array.isArray(rawMonths)) {
				// 12 values, January first; tolerate a legacy 1-based 13-item list.
				months = rawMonths.length === 13 ? rawMonths.slice(1) : rawMonths;
			} else {
				for (var m = 1; m <= 12; m++) { months.push(Number(rawMonths[m] || rawMonths[String(m)] || 0)); }
			}
			while (months.length < 12) { months.push(0); }
			var max = Math.max.apply(null, months.concat([1]));
			var monthNames = [t('January'), t('February'), t('March'), t('April'), t('May'), t('June'), t('July'), t('August'), t('September'), t('October'), t('November'), t('December')];
			var bars = B.el('div', { className: 'bkc-months' });
			months.forEach(function (seconds, i) {
				var level = seconds > 0 ? Math.max(1, Math.min(10, Math.round((seconds / max) * 10))) : 0;
				bars.appendChild(B.el('div', { className: 'bkc-month' }, [
					B.el('div', { className: 'bkc-month-bar', 'data-level': String(level) }),
					B.el('span', { className: 'bkc-month-label', text: monthNames[i] })
				]));
			});
			result.appendChild(bars);
			if (r.bestDay) result.appendChild(B.el('p', { className: 'bkc-muted', text: t('Best day:') + ' ' + r.bestDay + ' · ' + fmtMinutes(r.bestDaySeconds) }));
		} catch (e) {
			result.appendChild(B.el('p', { className: 'bkc-muted', text: e.message || t('Could not load the year review.') }));
		}
	});

	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	loadSummary();
	loadGoals();
	loadLog();
})();
