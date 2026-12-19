(function () {
	'use strict';
	var B = window.BKC; if (!B) return;

	function t(s) { return B.t(s); }
	function $(id) { return document.getElementById(id); }
	function toast(kind, msg) { if (window.BKCToasts && window.BKCToasts[kind]) window.BKCToasts[kind](msg); }
	function status(id, msg) { var n = $(id); if (n) n.textContent = msg || ''; }

	document.querySelectorAll('[data-bkc-close]').forEach(function (btn) {
		btn.addEventListener('click', function () { var d = btn.closest('dialog'); if (d && d.open) d.close(); });
	});

	/* ================= Directory chip input ================= */

	function ChipInput(root, kind, initial) {
		this.root = root;
		this.kind = kind;
		this.ids = (initial || []).slice();
		this.labels = {};
		(this.ids || []).forEach(function (id) { this.labels[id] = id; }, this);
		this.render();
	}
	ChipInput.prototype.getIds = function () { return this.ids.slice(); };
	ChipInput.prototype.render = function () {
		var self = this;
		this.root.innerHTML = '';
		var chips = B.el('div', { className: 'bkc-picker__chips' });
		this.ids.forEach(function (id) {
			chips.appendChild(B.el('span', { className: 'bkc-chip' }, [
				B.el('span', { className: 'bkc-chip__label', text: self.labels[id] || id }),
				B.el('button', {
					type: 'button', className: 'bkc-chip__remove', 'aria-label': t('Remove') + ' ' + (self.labels[id] || id),
					text: '\u00d7',
					onClick: function () { self.ids = self.ids.filter(function (x) { return x !== id; }); self.render(); }
				})
			]));
		});
		this.root.appendChild(chips);
		var inputId = this.root.id + '-search';
		var resultsId = this.root.id + '-results';
		var input = B.el('input', {
			id: inputId, className: 'bkc-input', type: 'text', role: 'combobox', autocomplete: 'off',
			'aria-expanded': 'false', 'aria-autocomplete': 'list', 'aria-controls': resultsId,
			'aria-label': this.kind === 'group' ? t('Search groups') : t('Search people'),
			placeholder: this.kind === 'group' ? t('Search groups…') : t('Search people…')
		});
		var results = B.el('div', { id: resultsId, className: 'bkc-picker__results', role: 'listbox', 'aria-label': t('Search results'), hidden: true });
		var timer = null;
		var seq = 0;
		var items = [];
		var active = -1;
		function close() { results.innerHTML = ''; results.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }
		function choose(item) {
			if (self.ids.indexOf(item.id) === -1) { self.ids.push(item.id); self.labels[item.id] = item.label; }
			input.value = '';
			close();
			self.render();
			self.root.querySelector('input').focus();
		}
		function row(text, cls) { return B.el('div', { className: 'bkc-picker__result ' + (cls || ''), role: 'option', text: text }); }
		function draw() {
			results.innerHTML = '';
			results.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			if (!items.length) { results.appendChild(row(t('No matches found.'), 'bkc-picker__empty')); return; }
			items.forEach(function (item, i) {
				var r = row(item.label + ' (' + item.id + ')', i === active ? 'is-active' : '');
				r.setAttribute('aria-selected', i === active ? 'true' : 'false');
				r.addEventListener('mousedown', function (ev) { ev.preventDefault(); choose(item); });
				results.appendChild(r);
			});
		}
		input.addEventListener('input', function () {
			var q = input.value.trim();
			clearTimeout(timer);
			if (!q) { seq++; items = []; close(); return; }
			timer = setTimeout(async function () {
				var my = ++seq;
				results.innerHTML = '';
				results.hidden = false;
				input.setAttribute('aria-expanded', 'true');
				results.appendChild(row(t('Searching…'), 'bkc-picker__empty'));
				try {
					var path = self.kind === 'group' ? '/api/v1/admin/groups?q=' : '/api/v1/admin/users?q=';
					var data = await B.api(path + encodeURIComponent(q));
					if (my !== seq) return;
					var rows = (self.kind === 'group' ? data.groups : data.users) || [];
					items = rows.map(function (r) { return { id: r.id, label: r.label || r.id }; });
					active = items.length ? 0 : -1;
					draw();
				} catch (e) {
					if (my !== seq) return;
					items = [];
					results.innerHTML = '';
					results.hidden = false;
					results.appendChild(row(t('Could not search. Try again.'), 'bkc-picker__empty'));
				}
			}, 250);
		});
		input.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape') { close(); return; }
			if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
				if (!items.length) return;
				ev.preventDefault();
				active = (active + (ev.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
				draw();
				return;
			}
			if (ev.key === 'Enter') {
				ev.preventDefault();
				if (items.length) choose(items[Math.max(0, active)]);
			}
		});
		input.addEventListener('blur', function () { setTimeout(close, 120); });
		this.root.appendChild(input);
		this.root.appendChild(results);
	};

	/* ================= Access ================= */

	var accessUsers, accessGroups, accessAdmins;

	async function loadAccess() {
		if (!accessUsers) {
			accessUsers = new ChipInput($('bkc-access-users'), 'user', []);
			accessGroups = new ChipInput($('bkc-access-groups'), 'group', []);
			accessAdmins = new ChipInput($('bkc-access-admins'), 'user', []);
		}
		try {
			var data = await B.api('/api/v1/admin/access');
			var a = data.access || {};
			$('bkc-access-mode').value = a.mode || 'open';
			accessUsers = new ChipInput($('bkc-access-users'), 'user', a.allowedUserIds || []);
			accessGroups = new ChipInput($('bkc-access-groups'), 'group', a.allowedGroupIds || []);
			accessAdmins = new ChipInput($('bkc-access-admins'), 'user', a.appAdminUserIds || []);
			syncAccessMode();
		} catch (e) { status('bkc-access-status', t('Could not load access settings:') + ' ' + e.message); }
	}

	function syncAccessMode() {
		var open = $('bkc-access-mode').value === 'open';
		var users = $('bkc-access-users-field');
		var groups = $('bkc-access-groups-field');
		if (users) { users.hidden = open; }
		if (groups) { groups.hidden = open; }
	}

	if ($('bkc-access-form')) {
		$('bkc-access-mode').addEventListener('change', syncAccessMode);
		$('bkc-access-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-access-status', t('Saving…'));
			try {
				await B.api('/api/v1/admin/access', { method: 'PUT', body: {
					mode: $('bkc-access-mode').value,
					allowedUserIds: accessUsers.getIds(),
					allowedGroupIds: accessGroups.getIds(),
					appAdminUserIds: accessAdmins.getIds()
				} });
				status('bkc-access-status', t('Saved.'));
				toast('success', t('Access settings saved.'));
			} catch (e) { status('bkc-access-status', e.message || t('Could not save.')); }
		});
		loadAccess();
	}

	/* ================= Reading ================= */

	if ($('bkc-reading-prefs-form')) {
		(async function () {
			try {
				var data = await B.api('/api/v1/preferences/reader');
				var p = data.preferences || {};
				$('bkc-pref-theme').value = p.theme || 'light';
				$('bkc-pref-font-size').value = p.fontSize || 18;
				$('bkc-pref-line-height').value = p.lineHeight || 1.6;
				$('bkc-pref-font-family').value = p.fontFamily || 'serif';
				$('bkc-pref-justify').checked = !!p.justify;
			} catch (e) { /* defaults stay */ }
		})();
		$('bkc-reading-prefs-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-reading-prefs-status', t('Saving…'));
			try {
				await B.api('/api/v1/preferences/reader', { method: 'PUT', body: {
					theme: $('bkc-pref-theme').value,
					fontSize: parseInt($('bkc-pref-font-size').value, 10) || 18,
					lineHeight: parseFloat($('bkc-pref-line-height').value) || 1.6,
					fontFamily: $('bkc-pref-font-family').value,
					justify: $('bkc-pref-justify').checked
				} });
				status('bkc-reading-prefs-status', t('Saved.'));
			} catch (e) { status('bkc-reading-prefs-status', e.message || t('Could not save.')); }
		});
	}

	if ($('bkc-reading-thresholds-form')) {
		(async function () {
			try {
				var data = await B.api('/api/v1/settings/reading');
				var s = data.settings || {};
				$('bkc-threshold-started').value = s.reading_threshold_percent ?? 1;
				$('bkc-threshold-finished').value = s.finished_threshold_percent ?? 95;
			} catch (e) { /* defaults stay */ }
		})();
		$('bkc-reading-thresholds-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-reading-thresholds-status', t('Saving…'));
			try {
				await B.api('/api/v1/settings/reading', { method: 'PUT', body: {
					reading_threshold_percent: parseInt($('bkc-threshold-started').value, 10) || 0,
					finished_threshold_percent: parseInt($('bkc-threshold-finished').value, 10) || 0
				} });
				status('bkc-reading-thresholds-status', t('Saved.'));
			} catch (e) { status('bkc-reading-thresholds-status', e.message || t('Could not save.')); }
		});
	}

	/* ================= Toggle forms ================= */

	function bindToggleForm(opts) {
		var form = $(opts.form);
		if (!form) return;
		(async function () {
			try {
				var data = await B.api('/api/v1/settings/' + opts.section);
				var s = data.settings || {};
				$(opts.checkbox).checked = !!s[opts.key];
			} catch (e) { /* default off */ }
		})();
		form.addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status(opts.status, t('Saving…'));
			var body = {};
			body[opts.key] = $(opts.checkbox).checked;
			try {
				await B.api('/api/v1/settings/' + opts.section, { method: 'PUT', body: body });
				status(opts.status, t('Saved.'));
				toast('success', t('Settings saved.'));
			} catch (e) { status(opts.status, e.message || t('Could not save.')); }
		});
	}

	bindToggleForm({ form: 'bkc-sharing-form', section: 'sharing', key: 'collection_sharing_enabled', checkbox: 'bkc-sharing-enabled', status: 'bkc-sharing-status' });
	bindToggleForm({ form: 'bkc-opds-form', section: 'opds', key: 'opds_enabled', checkbox: 'bkc-opds-enabled', status: 'bkc-opds-status' });

	/* ================= Conversion ================= */

	if ($('bkc-conversion-form')) {
		(async function () {
			try {
				var data = await B.api('/api/v1/settings/conversion');
				var s = data.settings || {};
				$('bkc-conversion-enabled').checked = !!s.conversion_enabled;
				$('bkc-converter-path').value = s.converter_binary_path || '';
				$('bkc-comic-extractor-path').value = s.comic_extractor_path || '';
				$('bkc-conversion-timeout').value = s.conversion_timeout_seconds || 300;
				$('bkc-conversion-max-source').value = s.conversion_max_source_mb || 200;
				$('bkc-conversion-cache').value = s.conversion_cache_gb || 5;
			} catch (e) { /* defaults stay */ }
		})();
		$('bkc-conversion-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-conversion-status', t('Saving…'));
			try {
				await B.api('/api/v1/settings/conversion', { method: 'PUT', body: {
					conversion_enabled: $('bkc-conversion-enabled').checked,
					converter_binary_path: $('bkc-converter-path').value.trim(),
					comic_extractor_path: $('bkc-comic-extractor-path').value.trim(),
					conversion_timeout_seconds: parseInt($('bkc-conversion-timeout').value, 10) || 300,
					conversion_max_source_mb: parseInt($('bkc-conversion-max-source').value, 10) || 200,
					conversion_cache_gb: parseInt($('bkc-conversion-cache').value, 10) || 5
				} });
				status('bkc-conversion-status', t('Saved.'));
			} catch (e) { status('bkc-conversion-status', e.message || t('Could not save.')); }
		});
		$('bkc-conversion-probe')?.addEventListener('click', async function () {
			status('bkc-conversion-status', t('Testing converter…'));
			try {
				var data = await B.api('/api/v1/admin/conversion/probe', { method: 'POST' });
				status('bkc-conversion-status', data.ok ? t('Converter works.') + ' ' + (data.engineVersion || '') : t('Converter not available.'));
			} catch (e) { status('bkc-conversion-status', e.message || t('Converter not available.')); }
		});
	}

	/* ================= Privacy ================= */

	if ($('bkc-export-data')) {
		$('bkc-export-data').addEventListener('click', function () {
			status('bkc-export-status', t('Preparing your export…'));
			B.download(OC.generateUrl('/apps/bookcheck/api/v1/user/export'), 'bookcheck-export.zip')
				.then(function () { status('bkc-export-status', t('Export downloaded.')); })
				.catch(function (e) { status('bkc-export-status', e.message || t('Could not create the export.')); });
		});
	}

	if ($('bkc-erase-data')) {
		$('bkc-erase-data').addEventListener('click', function () {
			$('bkc-erase-confirm').value = '';
			$('bkc-erase-error').textContent = '';
			$('bkc-erase-dialog').showModal();
			$('bkc-erase-confirm').focus();
		});
		$('bkc-erase-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			var confirmation = $('bkc-erase-confirm').value.trim();
			if (confirmation !== 'ERASE') { $('bkc-erase-error').textContent = t('Type ERASE exactly to confirm.'); return; }
			try {
				await B.api('/api/v1/user/erase', { method: 'POST', body: { confirm: 'ERASE' } });
				$('bkc-erase-dialog').close();
				toast('success', t('Your BookCheck data was erased. Your files in Nextcloud are untouched.'));
			} catch (e) { $('bkc-erase-error').textContent = e.message || t('Could not erase the data. Nothing was deleted.'); }
		});
	}

})();
