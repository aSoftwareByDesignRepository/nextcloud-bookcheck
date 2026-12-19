(function () {
	'use strict';
	var B = window.BKC; if (!B) return;
	var listEl = document.getElementById('bkc-scopes-list');
	if (!listEl) return;

	function t(s) { return B.t(s); }
	function $(id) { return document.getElementById(id); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	function openDialog(id) { var d = $(id); if (d && d.showModal) d.showModal(); }
	function closeDialog(id) { var d = $(id); if (d && d.open) d.close(); }
	function setStatus(msg) { var n = $('bkc-scopes-status'); if (n) n.textContent = msg || ''; }
	function focusStatus() { var n = $('bkc-scopes-status'); if (n && typeof n.focus === 'function') n.focus(); }
	function readError(err) { return err && err.message ? err.message : t('Something went wrong.'); }

	var FIELDS = [
		{ id: 'title', label: 'Title', ops: ['contains', 'is', 'isNot'], type: 'text' },
		{ id: 'author', label: 'Author', ops: ['contains', 'is', 'isNot'], type: 'text' },
		{ id: 'format', label: 'Format', ops: ['is', 'isNot'], type: 'text' },
		{ id: 'status', label: 'Reading status', ops: ['is', 'isNot'], type: 'status' },
		{ id: 'library', label: 'Library', ops: ['is', 'isNot'], type: 'library' },
		{ id: 'language', label: 'Language', ops: ['is', 'contains'], type: 'text' },
		{ id: 'year', label: 'Published year', ops: ['is', 'gte', 'lte', 'between'], type: 'number' },
		{ id: 'issueYear', label: 'Magazine issue year', ops: ['is', 'gte', 'lte', 'between'], type: 'number' },
		{ id: 'progress', label: 'Progress percent', ops: ['is', 'gt', 'gte', 'lt', 'lte', 'between'], type: 'number' },
		{ id: 'pageCount', label: 'Page count', ops: ['is', 'gt', 'gte', 'lt', 'lte', 'between'], type: 'number' },
		{ id: 'addedDays', label: 'Added to library', ops: ['inLastDays'], type: 'days' },
		{ id: 'started', label: 'Started reading on', ops: ['gte', 'lte', 'between'], type: 'date' },
		{ id: 'finished', label: 'Finished reading on', ops: ['gte', 'lte', 'between'], type: 'date' }
	];
	var OP_LABEL = {
		is: 'is', isNot: 'is not', contains: 'contains', gt: 'is greater than', gte: 'is at least',
		lt: 'is less than', lte: 'is at most', between: 'is between', inLastDays: 'in the last (days)'
	};

	var state = { scopes: [], editingId: null, groups: [], match: 'all', libraries: [], pendingDelete: null };

	function fieldDef(id) { return FIELDS.filter(function (f) { return f.id === id; })[0] || FIELDS[0]; }
	function emptyRule() { return { field: 'title', op: 'contains', value: '' }; }
	function emptyGroup() { return { match: 'all', rules: [emptyRule()] }; }

	/* ---------------- list ---------------- */

	async function load() {
		B.show('bkc-scopes-loading', true);
		B.show('bkc-scopes-empty', false);
		B.show('bkc-scopes-error', false);
		listEl.innerHTML = '';
		try {
			var data = await B.api('/api/v1/scopes');
			state.scopes = data.scopes || [];
			B.show('bkc-scopes-loading', false);
			B.show('bkc-scopes-empty', state.scopes.length === 0);
			state.scopes.forEach(function (s) { listEl.appendChild(scopeCard(s)); });
		} catch (e) {
			B.show('bkc-scopes-loading', false);
			B.setText('bkc-scopes-error-message', readError(e));
			B.show('bkc-scopes-error', true);
		}
	}

	function ruleCount(scope) {
		var groups = scope.rules && scope.rules.groups ? scope.rules.groups : [];
		return groups.reduce(function (sum, g) { return sum + ((g.rules || []).length); }, 0);
	}

	function scopeCard(scope) {
		var results = B.el('div', { className: 'bkc-list bkc-scope-results', hidden: true });
		var toggle = B.el('button', {
			type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Show books'), 'aria-expanded': 'false',
			onClick: async function () {
				var open = results.hidden;
				results.hidden = !open;
				toggle.textContent = open ? t('Hide books') : t('Show books');
				toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
				if (open) { await loadResults(scope, results); }
			}
		});
		return B.el('div', { className: 'bkc-list-item', role: 'listitem' }, [
			B.el('div', { className: 'bkc-row' }, [
				B.el('strong', { text: scope.name }),
				B.badge(B.plural('%n rule', '%n rules', ruleCount(scope)), 'neutral')
			]),
			B.el('div', { className: 'bkc-row' }, [
				toggle,
				B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Edit'), onClick: function () { openBuilder(scope); } }),
				B.el('button', {
					type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'),
					onClick: function () { state.pendingDelete = scope.id; openDialog('bkc-scope-delete-dialog'); }
				})
			]),
			results
		]);
	}

	async function loadResults(scope, host) {
		host.innerHTML = '';
		host.appendChild(B.el('p', { className: 'bkc-muted', text: t('Loading…') }));
		try {
			var data = await B.api('/api/v1/scopes/' + scope.id + '/results?limit=100');
			host.innerHTML = '';
			if (!data.total) { host.appendChild(B.el('p', { className: 'bkc-muted', text: t('No books match this scope right now.') })); return; }
			host.appendChild(B.el('p', { className: 'bkc-muted', text: B.plural('%n book matches', '%n books match', data.total) }));
			(data.books || []).forEach(function (b) {
				host.appendChild(B.el('div', { className: 'bkc-item-row' }, [
					B.el('div', {}, [
						B.el('a', { href: OC.generateUrl('/apps/bookcheck/book/' + b.id), text: b.title || t('Untitled') }),
						B.el('div', { className: 'bkc-muted', text: (b.authors || []).join(', ') || String(b.format || '').toUpperCase() })
					])
				]));
			});
		} catch (e) {
			host.innerHTML = '';
			host.appendChild(B.el('p', { className: 'bkc-muted', text: readError(e) }));
		}
	}

	/* ---------------- builder ---------------- */

	function rulesDocument() {
		return {
			match: state.match,
			groups: state.groups.map(function (g) {
				return {
					match: g.match,
					rules: g.rules.map(function (r) {
						var value = r.value;
						if (fieldDef(r.field).type === 'number' || fieldDef(r.field).type === 'days') {
							if (r.op === 'between' && Array.isArray(value)) { value = [Number(value[0]) || 0, Number(value[1]) || 0]; }
							else if (r.op !== 'inLastDays') { value = Number(value) || 0; }
							else { value = Number(value) || 0; }
						}
						if (fieldDef(r.field).type === 'date') {
							if (r.op === 'between' && Array.isArray(value)) {
								value = [dateToTs(value[0]), dateToTs(value[1])];
							} else {
								value = dateToTs(value);
							}
						}
						return { field: r.field, op: r.op, value: value };
					})
				};
			})
		};
	}

	function dateToTs(v) {
		if (!v) { return 0; }
		var d = new Date(v + 'T00:00:00');
		return isNaN(d.getTime()) ? 0 : Math.floor(d.getTime() / 1000);
	}
	function tsToDate(ts) {
		var n = Number(ts);
		if (!n) { return ''; }
		var d = new Date(n * 1000);
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
	}

	function openBuilder(scope) {
		state.editingId = scope ? scope.id : null;
		$('bkc-scope-dialog-title').textContent = scope ? t('Edit smart scope') : t('New smart scope');
		$('bkc-scope-name').value = scope ? scope.name : '';
		$('bkc-scope-name-error').textContent = '';
		$('bkc-scope-error').textContent = '';
		$('bkc-scope-preview-result').textContent = '';
		var rules = scope && scope.rules ? scope.rules : null;
		state.match = rules && rules.match === 'any' ? 'any' : 'all';
		$('bkc-scope-match').value = state.match;
		state.groups = [];
		if (rules && Array.isArray(rules.groups) && rules.groups.length) {
			state.groups = rules.groups.map(function (g) {
				return {
					match: g.match === 'any' ? 'any' : 'all',
					rules: (g.rules || []).map(function (r) {
						var def = fieldDef(r.field);
						var value = r.value;
						if (def.type === 'date') { value = Array.isArray(value) ? value.map(tsToDate) : tsToDate(value); }
						return { field: r.field, op: r.op, value: value };
					})
				};
			});
		}
		if (!state.groups.length) { state.groups = [emptyGroup()]; }
		openDialog('bkc-scope-dialog');
		renderGroups();
	}

	function validateRules() {
		for (var gi = 0; gi < state.groups.length; gi++) {
			var rules = state.groups[gi].rules;
			for (var ri = 0; ri < rules.length; ri++) {
				var value = rules[ri].value;
				var ok = Array.isArray(value)
					? value.every(function (v) { return String(v).trim() !== ''; })
					: String(value).trim() !== '';
				if (!ok) {
					$('bkc-scope-error').textContent = t('Fill in a value for every rule.');
					focusRule(gi, ri, 'value');
					return false;
				}
			}
		}
		$('bkc-scope-error').textContent = '';
		return true;
	}

	async function loadLibraries() {
		try { var data = await B.api('/api/v1/libraries'); state.libraries = data.libraries || []; } catch (e) { state.libraries = []; }
	}

	function renderGroups() {
		var host = $('bkc-scope-groups');
		host.innerHTML = '';
		state.groups.forEach(function (group, gi) {
			var rulesHost = B.el('div', { className: 'bkc-scope-rules' });
			var groupEl = B.el('fieldset', { className: 'bkc-scope-group' }, [
				B.el('legend', { className: 'bkc-scope-group__legend' }, [
					B.el('span', { text: t('Group') + ' ' + (gi + 1) }),
					B.el('select', {
						className: 'bkc-input bkc-input-small', 'aria-label': t('This group matches'),
						onChange: function (ev) { group.match = ev.target.value; }
					}, [
						B.el('option', { value: 'all', text: t('all rules'), selected: group.match === 'all' ? 'selected' : null }),
						B.el('option', { value: 'any', text: t('any rule'), selected: group.match === 'any' ? 'selected' : null })
					]),
					state.groups.length > 1 ? B.el('button', {
						type: 'button', className: 'bkc-btn bkc-btn--danger bkc-btn--sm', text: t('Remove group'),
						onClick: function () { state.groups.splice(gi, 1); renderGroups(); }
					}) : null
				]),
				rulesHost,
				B.el('button', {
					type: 'button', className: 'bkc-btn bkc-btn--secondary bkc-btn--sm', text: t('Add rule'),
					onClick: function () { group.rules.push(emptyRule()); renderGroups(); }
				})
			]);
			group.rules.forEach(function (rule, ri) { rulesHost.appendChild(ruleRow(group, rule, gi, ri)); });
			host.appendChild(groupEl);
		});
	}

	function ruleRow(group, rule, gi, ri) {
		var def = fieldDef(rule.field);
		var fieldSelect = B.el('select', {
			className: 'bkc-input', 'aria-label': t('Field'),
			onChange: function (ev) {
				rule.field = ev.target.value;
				var next = fieldDef(rule.field);
				if (next.ops.indexOf(rule.op) === -1) { rule.op = next.ops[0]; }
				rule.value = next.ops[0] === 'between' ? ['', ''] : '';
				renderGroups();
				focusRule(gi, ri, 'value');
			}
		});
		FIELDS.forEach(function (f) {
			fieldSelect.appendChild(B.el('option', { value: f.id, text: t(f.label), selected: f.id === rule.field ? 'selected' : null }));
		});
		var opSelect = B.el('select', {
			className: 'bkc-input', 'aria-label': t('Condition'),
			onChange: function (ev) {
				rule.op = ev.target.value;
				rule.value = rule.op === 'between' ? ['', ''] : '';
				renderGroups();
				focusRule(gi, ri, 'value');
			}
		});
		def.ops.forEach(function (op) {
			opSelect.appendChild(B.el('option', { value: op, text: t(OP_LABEL[op] || op), selected: op === rule.op ? 'selected' : null }));
		});
		var valueNodes = valueControls(rule, def);
		return B.el('div', { className: 'bkc-scope-rule', 'data-rule': gi + ':' + ri }, [
			fieldSelect,
			opSelect
		].concat(valueNodes).concat([
			B.el('button', {
				type: 'button', className: 'bkc-btn bkc-btn--danger bkc-btn--sm', text: t('Remove'),
				onClick: function () { group.rules.splice(ri, 1); if (!group.rules.length) { group.rules.push(emptyRule()); } renderGroups(); }
			})
		]));
	}

	function focusRule(gi, ri, which) {
		var row = document.querySelector('[data-rule="' + gi + ':' + ri + '"]');
		if (!row) return;
		var target = row.querySelector(which === 'value' ? '.bkc-scope-value' : 'select');
		if (target) target.focus();
	}

	function valueControls(rule, def) {
		var out = [];
		if (rule.op === 'between') {
			if (!Array.isArray(rule.value)) { rule.value = ['', '']; }
			out.push(valueInput(rule, def, 0, t('from')));
			out.push(valueInput(rule, def, 1, t('to')));
			return out;
		}
		out.push(valueInput(rule, def, null, ''));
		return out;
	}

	function valueInput(rule, def, index, label) {
		var common = {
			className: 'bkc-input bkc-scope-value',
			'aria-label': label ? t(def.label) + ' ' + label : t(def.label)
		};
		var node;
		if (def.type === 'status') {
			var statuses = (B.boot && B.boot.readingStatuses) || [];
			node = B.el('select', common);
			statuses.forEach(function (s) {
				node.appendChild(B.el('option', { value: s, text: B.statusLabel(s) }));
			});
		} else if (def.type === 'library') {
			node = B.el('select', common);
			node.appendChild(B.el('option', { value: '', text: t('Choose a library') }));
			state.libraries.forEach(function (lib) { node.appendChild(B.el('option', { value: String(lib.id), text: lib.name || t('Library') })); });
		} else if (def.type === 'date') {
			node = B.el('input', Object.assign({ type: 'date' }, common));
		} else if (def.type === 'number' || def.type === 'days') {
			node = B.el('input', Object.assign({ type: 'number', step: '1', inputmode: 'numeric' }, common));
		} else {
			node = B.el('input', Object.assign({ type: 'text', autocomplete: 'off' }, common));
		}
		var current = index === null ? rule.value : (Array.isArray(rule.value) ? rule.value[index] : '');
		node.value = current === undefined || current === null ? '' : String(current);
		node.addEventListener('input', function (ev) {
			var v = ev.target.value;
			if (index === null) { rule.value = v; }
			else { if (!Array.isArray(rule.value)) { rule.value = ['', '']; } rule.value[index] = v; }
		});
		node.addEventListener('change', function (ev) {
			var v = ev.target.value;
			if (index === null) { rule.value = v; }
			else { if (!Array.isArray(rule.value)) { rule.value = ['', '']; } rule.value[index] = v; }
		});
		return node;
	}

	/* ---------------- preview / save ---------------- */

	$('bkc-scope-preview')?.addEventListener('click', async function () {
		if (!validateRules()) { return; }
		var out = $('bkc-scope-preview-result');
		out.textContent = t('Checking…');
		try {
			var data = await B.api('/api/v1/scopes/preview', { method: 'POST', body: { rules: rulesDocument() } });
			out.innerHTML = '';
			out.appendChild(B.el('p', { text: B.plural('%n book matches', '%n books match', data.total || 0) }));
			(data.books || []).slice(0, 10).forEach(function (b) {
				out.appendChild(B.el('div', { className: 'bkc-muted', text: (b.title || t('Untitled')) + ((b.authors || []).length ? ' · ' + b.authors.join(', ') : '') }));
			});
		} catch (e) {
			out.textContent = readError(e);
		}
	});

	$('bkc-scope-form')?.addEventListener('submit', async function (ev) {
		ev.preventDefault();
		var name = $('bkc-scope-name').value.trim();
		if (!name) { $('bkc-scope-name-error').textContent = t('Give the smart scope a name.'); $('bkc-scope-name').focus(); return; }
		$('bkc-scope-name-error').textContent = '';
		if (!validateRules()) { return; }
		$('bkc-scope-error').textContent = '';
		try {
			var body = { name: name, rules: rulesDocument() };
			if (state.editingId) {
				await B.api('/api/v1/scopes/' + state.editingId, { method: 'PUT', body: body });
			} else {
				await B.api('/api/v1/scopes', { method: 'POST', body: body });
			}
			closeDialog('bkc-scope-dialog');
			toast('success', state.editingId ? t('Smart scope saved.') : t('Smart scope created.'));
			await load();
			focusStatus();
		} catch (e) {
			$('bkc-scope-error').textContent = readError(e);
		}
	});

	/* ---------------- delete ---------------- */

	$('bkc-scope-delete-confirm')?.addEventListener('click', async function () {
		var id = state.pendingDelete;
		closeDialog('bkc-scope-delete-dialog');
		if (!id) return;
		try {
			await B.api('/api/v1/scopes/' + id, { method: 'DELETE' });
			toast('success', t('Smart scope deleted.'));
			await load();
			focusStatus();
		} catch (e) { toast('error', readError(e)); }
		state.pendingDelete = null;
	});

	/* ---------------- wiring ---------------- */

	$('bkc-new-scope')?.addEventListener('click', function () { openBuilder(null); });
	$('bkc-new-scope-empty')?.addEventListener('click', function () { openBuilder(null); });
	$('bkc-scopes-retry')?.addEventListener('click', load);
	$('bkc-scope-add-group')?.addEventListener('click', function () {
		if (state.groups.length >= 5) { $('bkc-scope-error').textContent = t('At most five groups are allowed.'); return; }
		state.groups.push(emptyGroup());
		renderGroups();
	});
	$('bkc-scope-match')?.addEventListener('change', function (ev) { state.match = ev.target.value; });
	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	loadLibraries();
	load();
})();
