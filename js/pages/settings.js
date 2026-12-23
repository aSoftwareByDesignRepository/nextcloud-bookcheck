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

	var accessUsers, accessGroups, accessManagers, accessAdmins;

	async function loadAccess() {
		if (!accessUsers) {
			accessUsers = new ChipInput($('bkc-access-users'), 'user', []);
			accessGroups = new ChipInput($('bkc-access-groups'), 'group', []);
			accessManagers = new ChipInput($('bkc-access-managers'), 'user', []);
			accessAdmins = new ChipInput($('bkc-access-admins'), 'user', []);
		}
		try {
			var data = await B.api('/api/v1/admin/access');
			var a = data.access || {};
			$('bkc-access-mode').value = a.mode || 'open';
			accessUsers = new ChipInput($('bkc-access-users'), 'user', a.allowedUserIds || []);
			accessGroups = new ChipInput($('bkc-access-groups'), 'group', a.allowedGroupIds || []);
			accessManagers = new ChipInput($('bkc-access-managers'), 'user', a.libraryManagerUserIds || []);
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
					libraryManagerUserIds: accessManagers.getIds(),
					appAdminUserIds: accessAdmins.getIds()
				} });
				status('bkc-access-status', t('Saved.'));
				toast('success', t('Access settings saved.'));
			} catch (e) { status('bkc-access-status', e.message || t('Could not save.')); }
		});
		loadAccess();
	}

	/* ================= Library Dock ================= */

	if ($('bkc-dock-settings-form')) {
		var dockPicked = null;
		var dockList = [];
		function dockStatus(text) { status('bkc-dock-settings-status', text || ''); }
		async function loadDocks() {
			try { dockList = (await B.api('/api/v1/docks')).docks || []; } catch (e) { dockList = []; }
			var list = $('bkc-dock-settings-list');
			list.innerHTML = '';
			B.show('bkc-dock-settings-empty', dockList.length === 0);
			dockList.forEach(function (dock) {
				list.appendChild(B.el('div', { className: 'bkc-item-row', role: 'listitem' }, [
					B.el('div', { className: 'bkc-item-row__main' }, [
						B.el('strong', { text: dock.name }),
						B.el('div', { className: 'bkc-muted', text: t('Library') + ' #' + dock.libraryId + ' · ' + t('Threshold') + ' ' + dock.confidenceThreshold + '%' })
					]),
					B.el('div', { className: 'bkc-item-row__actions' }, [
						B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Scan now'), onClick: async function () {
							try {
								var r = await B.api('/api/v1/docks/' + dock.id + '/scan', { method: 'POST' });
								dockStatus(t('Scanned') + ' ' + r.scan.scanned + ' · ' + t('filed') + ' ' + r.scan.filed);
							} catch (e) { dockStatus(e.message || t('The scan failed.')); }
						} }),
						B.el('a', { className: 'bkc-btn bkc-btn--secondary', href: OC.generateUrl('/apps/bookcheck/dock'), text: t('Open dock') })
					])
				]));
			});
		}
		(async function () {
			try {
				var data = await B.api('/api/v1/libraries');
				var select = $('bkc-dock-target-library');
				select.innerHTML = '';
				(data.libraries || []).forEach(function (lib) { select.appendChild(B.el('option', { value: String(lib.id), text: lib.name })); });
			} catch (e) { /* empty */ }
			await loadDocks();
		})();
		$('bkc-dock-pick-folder').addEventListener('click', async function () {
			if (!window.CheckFilesPicker) { dockStatus(t('The folder picker is not available. Reload the page and try again.')); return; }
			try {
				var picked = await window.CheckFilesPicker.pickFile({ appId: 'bookcheck', title: t('Choose a folder'), mimeTypes: ['httpd/unix-directory'] });
				if (!picked) return;
				dockPicked = picked;
				$('bkc-dock-folder').textContent = picked.path || picked.name || ('#' + picked.fileId);
			} catch (e) { dockStatus(t('Could not open the folder picker. Try again.')); }
		});
		$('bkc-dock-settings-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			if (!dockPicked) { dockStatus(t('Choose a dock folder first.')); return; }
			dockStatus(t('Saving…'));
			try {
				await B.api('/api/v1/docks', { method: 'POST', body: {
					rootFileId: dockPicked.fileId,
					libraryId: parseInt($('bkc-dock-target-library').value, 10) || 0,
					enabled: true,
					confidenceThreshold: parseInt($('bkc-dock-threshold').value, 10) || 85,
					metadataMode: $('bkc-dock-metadata-mode').value,
					autoFile: $('bkc-dock-auto-file').checked,
					keepOriginal: $('bkc-dock-keep-original').checked
				} });
				dockStatus(t('Saved.'));
				dockPicked = null;
				$('bkc-dock-folder').textContent = t('No folder chosen');
				await loadDocks();
			} catch (e) { dockStatus(e.message || t('Could not save.')); }
		});
	}

	/* ================= Email ================= */

	if ($('bkc-email-provider-form')) {
		function emailStatus(id, text) { status(id, text || ''); }
		function row(title, meta, actions) {
			return B.el('div', { className: 'bkc-item-row', role: 'listitem' }, [
				B.el('div', { className: 'bkc-item-row__main' }, [
					B.el('strong', { text: title }),
					B.el('div', { className: 'bkc-muted', text: meta })
				]),
				B.el('div', { className: 'bkc-item-row__actions' }, actions || [])
			]);
		}
		async function loadProviders() {
			var data = await B.api('/api/v1/email/providers');
			var host = $('bkc-email-providers');
			host.innerHTML = '';
			(data.providers || []).forEach(function (provider) {
				var actions = [];
				if (!provider.isDefault) {
					actions.push(B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Make default'), onClick: async function () {
						await B.api('/api/v1/email/providers/' + provider.id + '/default', { method: 'POST' });
						await loadProviders();
					} }));
				}
				actions.push(B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'), onClick: async function () {
					await B.api('/api/v1/email/providers/' + provider.id, { method: 'DELETE' });
					await loadProviders();
				} }));
				host.appendChild(row(provider.name + (provider.isDefault ? ' · ' + t('Default') : ''), provider.fromAddress + ' · ' + provider.host + ':' + provider.port + ' · ' + (provider.hasPassword ? t('Password saved') : t('No password')), actions));
			});
			updateSenderHint(data.providers || []);
		}
		function updateSenderHint(providers) {
			var hint = $('bkc-email-send-hint');
			if (!hint) return;
			var def = providers.filter(function (p) { return p.isDefault; })[0] || providers[0];
			hint.textContent = def
				? t('Sender:') + ' ' + def.fromAddress + ' · ' + t('One attachment, up to 50 MB. For Kindle, add the sender to your Amazon approved sender list.')
				: t('Add a mail identity before sending.');
		}
		async function loadRecipients() {
			var data = await B.api('/api/v1/email/recipients');
			var host = $('bkc-email-recipients');
			var select = $('bkc-email-send-recipient');
			host.innerHTML = '';
			if (select) select.innerHTML = '';
			(data.recipients || []).forEach(function (recipient) {
				host.appendChild(row(recipient.name, recipient.email + ' · ' + (recipient.deviceType === 'kindle' ? t('Kindle') : t('Any email address')), [
					B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'), onClick: async function () {
						await B.api('/api/v1/email/recipients/' + recipient.id, { method: 'DELETE' });
						await loadRecipients();
					} })
				]));
				if (select) select.appendChild(B.el('option', { value: String(recipient.id), text: recipient.name + ' <' + recipient.email + '>' }));
			});
		}
		async function loadHistory() {
			var data = await B.api('/api/v1/email/history?limit=25');
			var host = $('bkc-email-history');
			host.innerHTML = '';
			(data.sends || []).forEach(function (send) {
				var statusText = send.status === 'sent' ? t('Sent (mail server accepted)') : send.status === 'failed' ? t('Failed') : t('Pending');
				var actions = [];
				if (send.status === 'failed' || send.status === 'sent') {
					actions.push(B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--secondary', text: t('Resend'), onClick: async function () {
						await B.api('/api/v1/email/history/' + send.id + '/resend', { method: 'POST' });
						await loadHistory();
					} }));
				}
				host.appendChild(row(send.toAddress, statusText + ' · ' + send.subject + (send.errorCode ? ' · ' + send.errorCode : ''), actions));
			});
		}
		async function loadSendBooks() {
			try {
				var data = await B.api('/api/v1/books?limit=200');
				var select = $('bkc-email-send-book');
				select.innerHTML = '';
				(data.books || []).forEach(function (b) { select.appendChild(B.el('option', { value: String(b.id), text: b.title })); });
			} catch (e) { /* empty */ }
		}
		$('bkc-email-provider-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			emailStatus('bkc-email-provider-status', t('Saving…'));
			try {
				await B.api('/api/v1/email/providers', { method: 'POST', body: {
					name: $('bkc-provider-name').value,
					fromName: $('bkc-provider-from-name').value,
					fromAddress: $('bkc-provider-from-address').value,
					host: $('bkc-provider-host').value,
					port: parseInt($('bkc-provider-port').value, 10) || 587,
					secure: $('bkc-provider-secure').value,
					username: $('bkc-provider-username').value,
					password: $('bkc-provider-password').value
				} });
				$('bkc-provider-password').value = '';
				emailStatus('bkc-email-provider-status', t('Saved.'));
				await loadProviders();
			} catch (e) { emailStatus('bkc-email-provider-status', e.message || t('Could not save.')); }
		});
		$('bkc-email-recipient-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			emailStatus('bkc-email-recipient-status', t('Saving…'));
			try {
				await B.api('/api/v1/email/recipients', { method: 'POST', body: {
					name: $('bkc-recipient-name').value,
					email: $('bkc-recipient-email').value,
					deviceType: $('bkc-recipient-device').value,
					preferredFormat: $('bkc-recipient-format').value
				} });
				$('bkc-recipient-name').value = '';
				$('bkc-recipient-email').value = '';
				emailStatus('bkc-email-recipient-status', t('Saved.'));
				await loadRecipients();
			} catch (e) { emailStatus('bkc-email-recipient-status', e.message || t('Could not save.')); }
		});
		$('bkc-email-send-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			emailStatus('bkc-email-send-status', t('Sending…'));
			try {
				var data = await B.api('/api/v1/email/send', { method: 'POST', body: {
					bookId: parseInt($('bkc-email-send-book').value, 10) || 0,
					recipientId: parseInt($('bkc-email-send-recipient').value, 10) || 0
				} });
				var send = data.send || {};
				emailStatus('bkc-email-send-status', send.status === 'sent' ? t('Sent (mail server accepted)') : send.status === 'failed' ? t('Failed') + (send.errorCode ? ': ' + send.errorCode : '') : t('Pending'));
				await loadHistory();
			} catch (e) { emailStatus('bkc-email-send-status', e.message || t('Could not send.')); }
		});
		(async function () {
			try { await loadProviders(); } catch (e) { /* empty */ }
			try { await loadRecipients(); } catch (e) { /* empty */ }
			try { await loadHistory(); } catch (e) { /* empty */ }
			await loadSendBooks();
		})();
	}

	/* ================= Email groups / templates / preferences ================= */

	if ($('bkc-email-group-form')) {
		async function loadGroups() {
			var data = await B.api('/api/v1/email/groups');
			var host = $('bkc-email-groups');
			host.innerHTML = '';
			(data.groups || []).forEach(function (group) {
				host.appendChild(B.el('div', { className: 'bkc-item-row', role: 'listitem' }, [
					B.el('div', { className: 'bkc-item-row__main' }, [
						B.el('strong', { text: group.name }),
						B.el('div', { className: 'bkc-muted', text: t('Members') + ': ' + (group.recipientIds || []).length })
					]),
					B.el('div', { className: 'bkc-item-row__actions' }, [
						B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'), onClick: async function () {
							await B.api('/api/v1/email/groups/' + group.id, { method: 'DELETE' });
							await loadGroups();
						} })
					])
				]));
			});
		}
		async function fillGroupMembers() {
			var data = await B.api('/api/v1/email/recipients');
			var select = $('bkc-group-members');
			select.innerHTML = '';
			(data.recipients || []).forEach(function (r) { select.appendChild(B.el('option', { value: String(r.id), text: r.name + ' <' + r.email + '>' })); });
		}
		$('bkc-email-group-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-email-group-status', t('Saving…'));
			try {
				var selected = Array.prototype.slice.call($('bkc-group-members').selectedOptions).map(function (o) { return parseInt(o.value, 10); });
				await B.api('/api/v1/email/groups', { method: 'POST', body: { name: $('bkc-group-name').value, recipientIds: selected } });
				$('bkc-group-name').value = '';
				status('bkc-email-group-status', t('Saved.'));
				await loadGroups();
			} catch (e) { status('bkc-email-group-status', e.message || t('Could not save.')); }
		});
		(async function () { try { await fillGroupMembers(); await loadGroups(); } catch (e) { /* empty */ } })();
	}

	if ($('bkc-email-template-form')) {
		async function loadTemplates() {
			var data = await B.api('/api/v1/email/templates');
			var host = $('bkc-email-templates');
			host.innerHTML = '';
			(data.templates || []).forEach(function (tpl) {
				host.appendChild(B.el('div', { className: 'bkc-item-row', role: 'listitem' }, [
					B.el('div', { className: 'bkc-item-row__main' }, [
						B.el('strong', { text: tpl.name + (tpl.isSystem ? ' · ' + t('Built-in') : '') }),
						B.el('div', { className: 'bkc-muted', text: tpl.subject })
					]),
					B.el('div', { className: 'bkc-item-row__actions' }, tpl.isSystem ? [] : [
						B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--danger', text: t('Delete'), onClick: async function () {
							await B.api('/api/v1/email/templates/' + tpl.id, { method: 'DELETE' });
							await loadTemplates();
						} })
					])
				]));
			});
			var templateSelect = $('bkc-email-pref-template');
			if (templateSelect) {
				var current = templateSelect.value;
				templateSelect.innerHTML = '';
				(data.templates || []).forEach(function (tpl) { templateSelect.appendChild(B.el('option', { value: String(tpl.id), text: tpl.name })); });
				if (current) templateSelect.value = current;
			}
		}
		$('bkc-email-template-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-email-template-status', t('Saving…'));
			try {
				await B.api('/api/v1/email/templates', { method: 'POST', body: {
					name: $('bkc-template-name').value, subject: $('bkc-template-subject').value, body: $('bkc-template-body').value
				} });
				$('bkc-template-name').value = '';
				status('bkc-email-template-status', t('Saved.'));
				await loadTemplates();
			} catch (e) { status('bkc-email-template-status', e.message || t('Could not save.')); }
		});
		window.bkcReloadTemplates = loadTemplates;
		(async function () { try { await loadTemplates(); } catch (e) { /* empty */ } })();
	}

	if ($('bkc-email-prefs-form')) {
		async function loadPrefs() {
			var prefs = (await B.api('/api/v1/email/preferences')).preferences || {};
			var recipients = (await B.api('/api/v1/email/recipients')).recipients || [];
			var select = $('bkc-email-pref-recipient');
			select.innerHTML = '';
			recipients.forEach(function (r) { select.appendChild(B.el('option', { value: String(r.id), text: r.name })); });
			if (prefs.defaultRecipientId) select.value = String(prefs.defaultRecipientId);
			var templates = (await B.api('/api/v1/email/templates')).templates || [];
			var templateSelect = $('bkc-email-pref-template');
			templateSelect.innerHTML = '';
			templates.forEach(function (tpl) { templateSelect.appendChild(B.el('option', { value: String(tpl.id), text: tpl.name })); });
			if (prefs.defaultTemplateId) templateSelect.value = String(prefs.defaultTemplateId);
		}
		$('bkc-email-prefs-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-email-prefs-status', t('Saving…'));
			try {
				await B.api('/api/v1/email/preferences', { method: 'PUT', body: {
					defaultRecipientId: parseInt($('bkc-email-pref-recipient').value, 10) || null,
					defaultTemplateId: parseInt($('bkc-email-pref-template').value, 10) || null
				} });
				status('bkc-email-prefs-status', t('Saved.'));
			} catch (e) { status('bkc-email-prefs-status', e.message || t('Could not save.')); }
		});
		(async function () { try { await loadPrefs(); } catch (e) { /* empty */ } })();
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

	/* ================= Kobo ================= */

	if ($('bkc-kobo-device-form')) {
		var koboRenameId = 0;
		function koboPrefs(prefs) {
			$('bkc-kobo-sync-enabled').checked = !!prefs.syncEnabled;
			$('bkc-kobo-two-way').checked = !!prefs.twoWayProgress;
			$('bkc-kobo-highlights').checked = !!prefs.syncHighlights;
			$('bkc-kobo-convert').checked = !!prefs.convertKepub;
			$('bkc-kobo-hyphenation').checked = !!prefs.forceHyphenation;
			$('bkc-kobo-reading-threshold').value = prefs.markReadingThreshold;
			$('bkc-kobo-finished-threshold').value = prefs.markFinishedThreshold;
			$('bkc-kobo-kepub-limit').value = prefs.kepubLimitMb;
		}

		function renderKoboDevices(devices) {
			var host = $('bkc-kobo-devices');
			host.innerHTML = '';
			if (!devices.length) {
				host.appendChild(B.el('p', { className: 'bkc-muted', text: t('No Kobo devices yet.') }));
				return;
			}
			devices.forEach(function (device) {
				var lastSync = device.lastSyncAt ? new Date(device.lastSyncAt * 1000).toLocaleString() : t('Never');
				var row = B.el('div', { className: 'bkc-list__row', role: 'listitem' }, [
					B.el('span', { className: 'bkc-list__main' }, [
						B.el('strong', { text: device.name }),
						B.el('span', { className: 'bkc-muted', text: ' ' + t('Last sync') + ': ' + lastSync })
					])
				]);
				if (device.revoked) {
					row.appendChild(B.el('span', { className: 'bkc-badge bkc-badge--neutral', text: t('Revoked') }));
				} else {
					var rename = B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--secondary bkc-btn--small', text: t('Rename') });
					rename.addEventListener('click', function () {
						koboRenameId = device.id;
						$('bkc-kobo-rename-name').value = device.name;
						$('bkc-kobo-rename-dialog').showModal();
						$('bkc-kobo-rename-name').focus();
					});
					var revoke = B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--danger bkc-btn--small', text: t('Revoke') });
					revoke.addEventListener('click', async function () {
						try {
							await B.api('/api/v1/kobo/devices/' + device.id, { method: 'DELETE' });
							await loadKobo();
							status('bkc-kobo-device-status', t('Device revoked. It stops syncing immediately.'));
						} catch (e) { status('bkc-kobo-device-status', e.message || t('Could not save.')); }
					});
					row.appendChild(rename);
					row.appendChild(revoke);
				}
				host.appendChild(row);
			});
		}

		async function loadActivity() {
			var failures = $('bkc-kobo-failures-only').checked ? '?failures=1' : '';
			try {
				var data = await B.api('/api/v1/kobo/activity' + failures);
				var body = $('bkc-kobo-activity');
				body.innerHTML = '';
				(data.activity || []).forEach(function (entry) {
					var tr = B.el('tr');
					tr.appendChild(B.el('td', { 'data-cell': t('Time'), text: new Date(entry.createdAt * 1000).toLocaleString() }));
					tr.appendChild(B.el('td', { 'data-cell': t('Device'), text: entry.deviceName || '—' }));
					tr.appendChild(B.el('td', { 'data-cell': t('Event'), text: entry.eventType }));
					tr.appendChild(B.el('td', { 'data-cell': t('Result'), text: entry.result === 'failure' ? t('Failure') : t('Success') }));
					tr.appendChild(B.el('td', { 'data-cell': t('Detail'), text: entry.errorClass || '—' }));
					body.appendChild(tr);
				});
				if (!body.children.length) {
					var tr = B.el('tr');
					tr.appendChild(B.el('td', { colSpan: 5, className: 'bkc-muted', text: t('No activity yet.') }));
					body.appendChild(tr);
				}
				status('bkc-kobo-activity-status', '');
			} catch (e) { status('bkc-kobo-activity-status', e.message || t('Could not load.')); }
		}

		async function loadKobo() {
			try {
				var data = await B.api('/api/v1/kobo/devices');
				renderKoboDevices(data.devices || []);
				koboPrefs(data.preferences || {});
				await loadActivity();
			} catch (e) {
				status('bkc-kobo-device-status', e.message || t('Could not load.'));
			}
		}

		$('bkc-kobo-device-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-kobo-device-status', t('Adding…'));
			try {
				var data = await B.api('/api/v1/kobo/devices', { method: 'POST', body: { name: $('bkc-kobo-device-name').value.trim() } });
				$('bkc-kobo-device-name').value = '';
				$('bkc-kobo-sync-url').value = data.syncUrl;
				$('bkc-kobo-endpoint-hint').textContent = data.syncUrl;
				$('bkc-kobo-token').hidden = false;
				$('bkc-kobo-sync-url').focus();
				$('bkc-kobo-sync-url').select();
				renderKoboDevices(data.devices || []);
				status('bkc-kobo-device-status', t('Device added. Copy the URL now; it will not be shown again.'));
			} catch (e) { status('bkc-kobo-device-status', e.message || t('Could not save.')); }
		});

		$('bkc-kobo-rename-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			try {
				await B.api('/api/v1/kobo/devices/' + koboRenameId, { method: 'PUT', body: { name: $('bkc-kobo-rename-name').value.trim() } });
				$('bkc-kobo-rename-dialog').close();
				await loadKobo();
			} catch (e) { status('bkc-kobo-device-status', e.message || t('Could not save.')); }
		});

		$('bkc-kobo-copy-url').addEventListener('click', async function () {
			var value = $('bkc-kobo-sync-url').value;
			try {
				await navigator.clipboard.writeText(value);
				status('bkc-kobo-device-status', t('Copied.'));
			} catch (e) {
				$('bkc-kobo-sync-url').select();
				status('bkc-kobo-device-status', t('Could not copy. Select the URL and copy it manually.'));
			}
		});

		$('bkc-kobo-prefs-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-kobo-prefs-status', t('Saving…'));
			try {
				var data = await B.api('/api/v1/kobo/preferences', { method: 'PUT', body: {
					syncEnabled: $('bkc-kobo-sync-enabled').checked,
					twoWayProgress: $('bkc-kobo-two-way').checked,
					syncHighlights: $('bkc-kobo-highlights').checked,
					convertKepub: $('bkc-kobo-convert').checked,
					forceHyphenation: $('bkc-kobo-hyphenation').checked,
					markReadingThreshold: parseFloat($('bkc-kobo-reading-threshold').value) || 0,
					markFinishedThreshold: parseFloat($('bkc-kobo-finished-threshold').value) || 95,
					kepubLimitMb: parseInt($('bkc-kobo-kepub-limit').value, 10) || 50
				} });
				koboPrefs(data.preferences || {});
				status('bkc-kobo-prefs-status', t('Saved.'));
			} catch (e) { status('bkc-kobo-prefs-status', e.message || t('Could not save.')); }
		});

		$('bkc-kobo-refresh-activity').addEventListener('click', loadActivity);
		$('bkc-kobo-failures-only').addEventListener('change', loadActivity);
		loadKobo();
	}

	/* ================= KOReader ================= */

	if ($('bkc-koreader-device-form')) {
		function krPrefs(prefs) {
			$('bkc-koreader-sync-enabled').checked = !!prefs.syncEnabled;
			$('bkc-koreader-two-way').checked = !!prefs.twoWayProgress;
			$('bkc-koreader-highlights').checked = !!prefs.syncHighlights;
		}

		function renderKrDevices(devices) {
			var host = $('bkc-koreader-devices');
			host.innerHTML = '';
			if (!devices.length) {
				host.appendChild(B.el('p', { className: 'bkc-muted', text: t('No KOReader devices yet.') }));
				return;
			}
			devices.forEach(function (device) {
				var lastSync = device.lastSyncAt ? new Date(device.lastSyncAt * 1000).toLocaleString() : t('Never');
				var row = B.el('div', { className: 'bkc-list__row', role: 'listitem' }, [
					B.el('span', { className: 'bkc-list__main' }, [
						B.el('strong', { text: device.name }),
						B.el('span', { className: 'bkc-muted', text: ' ' + t('Last sync') + ': ' + lastSync + (device.pluginVersion ? ' · ' + t('Plugin') + ' ' + device.pluginVersion : '') })
					])
				]);
				if (device.revoked) {
					row.appendChild(B.el('span', { className: 'bkc-badge bkc-badge--neutral', text: t('Revoked') }));
				} else {
					var revoke = B.el('button', { type: 'button', className: 'bkc-btn bkc-btn--danger bkc-btn--small', text: t('Revoke') });
					revoke.addEventListener('click', async function () {
						try {
							await B.api('/api/v1/koreader/devices/' + device.id, { method: 'DELETE' });
							await loadKr();
							status('bkc-koreader-device-status', t('Device revoked. It stops syncing immediately.'));
						} catch (e) { status('bkc-koreader-device-status', e.message || t('Could not save.')); }
					});
					row.appendChild(revoke);
				}
				host.appendChild(row);
			});
		}

		function renderKrSummary(summary) {
			var host = $('bkc-koreader-summary');
			host.innerHTML = '';
			[
				[t('Matched books'), summary.matchedBooks || 0],
				[t('Stale positions'), summary.staleBooks || 0],
				[t('Pending deletes'), summary.pendingDeletes || 0]
			].forEach(function (entry) {
				host.appendChild(B.el('span', { className: 'bkc-badge bkc-badge--neutral', text: entry[0] + ': ' + entry[1] }));
			});
		}

		async function loadKr() {
			try {
				var data = await B.api('/api/v1/koreader/devices');
				renderKrDevices(data.devices || []);
				krPrefs(data.preferences || {});
				renderKrSummary(data.summary || {});
			} catch (e) {
				status('bkc-koreader-device-status', e.message || t('Could not load.'));
			}
		}

		$('bkc-koreader-device-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-koreader-device-status', t('Adding…'));
			try {
				var data = await B.api('/api/v1/koreader/devices', { method: 'POST', body: { name: $('bkc-koreader-device-name').value.trim() } });
				$('bkc-koreader-device-name').value = '';
				$('bkc-koreader-credential-value').value = data.credential;
				$('bkc-koreader-credential').hidden = false;
				$('bkc-koreader-credential-value').focus();
				$('bkc-koreader-credential-value').select();
				renderKrDevices(data.devices || []);
				status('bkc-koreader-device-status', t('Sync password created. Copy it now; it will not be shown again.'));
			} catch (e) { status('bkc-koreader-device-status', e.message || t('Could not save.')); }
		});

		$('bkc-koreader-prefs-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-koreader-prefs-status', t('Saving…'));
			try {
				var data = await B.api('/api/v1/koreader/preferences', { method: 'PUT', body: {
					syncEnabled: $('bkc-koreader-sync-enabled').checked,
					twoWayProgress: $('bkc-koreader-two-way').checked,
					syncHighlights: $('bkc-koreader-highlights').checked
				} });
				krPrefs(data.preferences || {});
				status('bkc-koreader-prefs-status', t('Saved.'));
			} catch (e) { status('bkc-koreader-prefs-status', e.message || t('Could not save.')); }
		});

		loadKr();
	}

	/* ================= Hardcover ================= */

	if ($('bkc-hardcover-token-form')) {
		var hcPreview = null;

		function hcFill(settings) {
			$('bkc-hardcover-enabled').checked = !!settings.enabled;
			$('bkc-hardcover-scope').value = settings.scope || 'all';
			$('bkc-hardcover-privacy').value = settings.privacy || 'private';
			$('bkc-hardcover-trigger-status').checked = !!(settings.triggers || {}).status;
			$('bkc-hardcover-trigger-progress').checked = !!(settings.triggers || {}).progress;
			$('bkc-hardcover-trigger-rating').checked = !!(settings.triggers || {}).rating;
			$('bkc-hardcover-token-state').textContent = settings.hasToken
				? (settings.tokenValid ? t('A token is saved and was validated.') : t('A token is saved but not validated yet.'))
				: t('No token saved.');
		}

		function hcSummary(settings) {
			var host = $('bkc-hardcover-summary');
			host.innerHTML = '';
			var queue = settings.queue || {};
			[
				[t('Matched books'), settings.matchedBooks || 0],
				[t('Queued'), (queue.pending || 0)],
				[t('Failed'), (queue.failed || 0)],
				[t('Last sync'), settings.lastSyncAt ? new Date(settings.lastSyncAt * 1000).toLocaleString() : t('Never')]
			].forEach(function (entry) {
				host.appendChild(B.el('span', { className: 'bkc-badge bkc-badge--neutral', text: entry[0] + ': ' + entry[1] }));
			});
		}

		async function loadHc() {
			try {
				var data = await B.api('/api/v1/hardcover');
				hcFill(data.settings || {});
				hcSummary(data.settings || {});
			} catch (e) { status('bkc-hardcover-token-status', e.message || t('Could not load.')); }
		}

		$('bkc-hardcover-token-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			var token = $('bkc-hardcover-token').value.trim();
			if (!token) { status('bkc-hardcover-token-status', t('Enter a token first.')); return; }
			status('bkc-hardcover-token-status', t('Saving…'));
			try {
				var data = await B.api('/api/v1/hardcover/settings', { method: 'PUT', body: { token: token } });
				$('bkc-hardcover-token').value = '';
				hcFill(data.settings || {});
				status('bkc-hardcover-token-status', t('Saved. Test the connection to validate it.'));
			} catch (e) { status('bkc-hardcover-token-status', e.message || t('Could not save.')); }
		});

		$('bkc-hardcover-validate').addEventListener('click', async function () {
			status('bkc-hardcover-token-status', t('Testing…'));
			try {
				var data = await B.api('/api/v1/hardcover/validate', { method: 'POST' });
				status('bkc-hardcover-token-status', data.ok ? t('Connection works.') : t('The token was rejected.'));
				await loadHc();
			} catch (e) { status('bkc-hardcover-token-status', e.message || t('The token was rejected.')); }
		});

		$('bkc-hardcover-settings-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-hardcover-settings-status', t('Saving…'));
			try {
				var data = await B.api('/api/v1/hardcover/settings', { method: 'PUT', body: {
					enabled: $('bkc-hardcover-enabled').checked,
					scope: $('bkc-hardcover-scope').value,
					privacy: $('bkc-hardcover-privacy').value,
					triggers: {
						status: $('bkc-hardcover-trigger-status').checked,
						progress: $('bkc-hardcover-trigger-progress').checked,
						rating: $('bkc-hardcover-trigger-rating').checked
					}
				} });
				hcFill(data.settings || {});
				status('bkc-hardcover-settings-status', t('Saved.'));
			} catch (e) { status('bkc-hardcover-settings-status', e.message || t('Could not save.')); }
		});

		$('bkc-hardcover-sync-now').addEventListener('click', async function () {
			status('bkc-hardcover-settings-status', t('Syncing…'));
			try {
				var data = await B.api('/api/v1/hardcover/sync', { method: 'POST' });
				hcSummary(data.summary || {});
				status('bkc-hardcover-settings-status', t('Sync finished.') + ' ' + t('Queued') + ': ' + (data.enqueued || 0) + ', ' + t('Sent') + ': ' + (data.sent || 0));
			} catch (e) { status('bkc-hardcover-settings-status', e.message || t('Could not sync.')); }
		});

		function hcRenderPreview(preview) {
			var host = $('bkc-hardcover-preview');
			host.innerHTML = '';
			hcPreview = preview;
			var any = false;
			[['ready', t('Ready')], ['review', t('Review')], ['conflicts', t('Conflicts')], ['unmatched', t('Unmatched')], ['skipped', t('Skipped')]].forEach(function (pair) {
				var key = pair[0];
				var items = preview[key] || [];
				var section = B.el('section', { className: 'bkc-card bkc-card--nested' }, [
					B.el('h3', { className: 'bkc-card__title', text: pair[1] + ' (' + items.length + ')' })
				]);
				if (!items.length) {
					section.appendChild(B.el('p', { className: 'bkc-muted', text: t('Nothing here.') }));
				}
				items.forEach(function (item) {
					var label = B.el('label', { className: 'bkc-field-inline' });
					if (key === 'ready' || key === 'review') {
						var box = B.el('input', { type: 'checkbox', value: String(item.hardcoverId || '') });
						box.addEventListener('change', hcUpdateImportButton);
						label.appendChild(box);
						any = true;
					}
					label.appendChild(document.createTextNode(' ' + (item.title || '') + ' → ' + (item.localStatus || t('no local match')) + ' / ' + (item.remoteStatus || '')));
					section.appendChild(label);
				});
				host.appendChild(section);
			});
			$('bkc-hardcover-import').disabled = !any;
		}

		function hcUpdateImportButton() {
			var boxes = $('bkc-hardcover-preview').querySelectorAll('input[type="checkbox"]:checked');
			$('bkc-hardcover-import').disabled = boxes.length === 0;
		}

		$('bkc-hardcover-preview').addEventListener('click', async function () {
			status('bkc-hardcover-preview-status', t('Loading preview…'));
			try {
				var data = await B.api('/api/v1/hardcover/pull/preview', { method: 'POST' });
				hcRenderPreview(data.preview || {});
				status('bkc-hardcover-preview-status', t('Preview loaded. Nothing was changed.'));
			} catch (e) { status('bkc-hardcover-preview-status', e.message || t('Could not load the preview.')); }
		});

		$('bkc-hardcover-import').addEventListener('click', async function () {
			var ids = [];
			$('bkc-hardcover-preview').querySelectorAll('input[type="checkbox"]:checked').forEach(function (box) { ids.push(parseInt(box.value, 10)); });
			if (!ids.length) return;
			status('bkc-hardcover-preview-status', t('Importing…'));
			try {
				var data = await B.api('/api/v1/hardcover/pull/import', { method: 'POST', body: { hardcoverIds: ids, importProgress: $('bkc-hardcover-import-progress').checked } });
				status('bkc-hardcover-preview-status', t('Imported') + ': ' + data.result.imported + ', ' + t('Skipped') + ': ' + data.result.skipped);
				await loadHc();
			} catch (e) { status('bkc-hardcover-preview-status', e.message || t('Could not import.')); }
		});

		loadHc();
	}

	/* ================= AI ================= */

	if ($('bkc-ai-admin-form')) {
		async function loadAi() {
			try {
				var data = await B.api('/api/v1/settings/ai');
				var s = data.settings || {};
				$('bkc-ai-enabled').checked = !!s.ai_enabled;
				$('bkc-ai-budget').value = s.ai_monthly_budget_milli;
				$('bkc-ai-allowance').value = s.ai_reader_allowance_milli;
				$('bkc-ai-cost').value = s.ai_cost_per_1k_milli;
			} catch (e) { status('bkc-ai-admin-status', e.message || t('Could not load.')); }
			try {
				var availability = await B.api('/api/v1/ai/availability');
				var ack = (availability.availability || {}).ack || {};
				$('bkc-ai-ack-status').textContent = ack.acknowledged
					? t('Notice acknowledged') + ': ' + (ack.version || '') + ' (' + (ack.acknowledgedBy || '') + ')'
					: t('The current notice is not acknowledged yet. AI features stay off.');
			} catch (e) { /* the notice line stays empty */ }
			try {
				var features = await B.api('/api/v1/ai/features');
				var f = features.features || {};
				$('bkc-ai-feature-guide').checked = !!f.guide;
				$('bkc-ai-feature-constellations').checked = !!f.constellations;
				$('bkc-ai-feature-recap').checked = !!f.recap;
				$('bkc-ai-feature-ask').checked = !!f.ask;
				$('bkc-ai-feature-photo').checked = !!f.photoScan;
			} catch (e) { /* switches keep their defaults */ }
			try {
				var usage = await B.api('/api/v1/ai/usage');
				var host = $('bkc-ai-usage');
				host.innerHTML = '';
				var budget = usage.budget || {};
				host.appendChild(B.el('p', { className: 'bkc-muted', text: t('Server budget') + ': ' + (budget.serverUsedMilli || 0) + ' / ' + (budget.monthlyBudgetMilli || 0) + ' · ' + t('Your allowance') + ': ' + (budget.userUsedMilli || 0) + ' / ' + (budget.readerAllowanceMilli || 0) }));
				(usage.usage || []).forEach(function (row) {
					host.appendChild(B.el('div', { className: 'bkc-list__row', role: 'listitem', text: row.month + ' · ' + row.feature + ' · ' + row.requests + ' · ' + row.costMilli }));
				});
				if (!(usage.usage || []).length) {
					host.appendChild(B.el('p', { className: 'bkc-muted', text: t('No AI usage yet.') }));
				}
			} catch (e) { /* usage is optional */ }
		}

		$('bkc-ai-admin-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-ai-admin-status', t('Saving…'));
			try {
				await B.api('/api/v1/settings/ai', { method: 'PUT', body: {
					ai_enabled: $('bkc-ai-enabled').checked,
					ai_monthly_budget_milli: parseInt($('bkc-ai-budget').value, 10) || 0,
					ai_reader_allowance_milli: parseInt($('bkc-ai-allowance').value, 10) || 0,
					ai_cost_per_1k_milli: parseInt($('bkc-ai-cost').value, 10) || 2
				} });
				status('bkc-ai-admin-status', t('Saved.'));
			} catch (e) { status('bkc-ai-admin-status', e.message || t('Could not save.')); }
		});

		$('bkc-ai-acknowledge').addEventListener('click', async function () {
			status('bkc-ai-ack-feedback', t('Saving…'));
			try {
				await B.api('/api/v1/ai/acknowledge', { method: 'POST' });
				status('bkc-ai-ack-feedback', t('Notice acknowledged.'));
				await loadAi();
			} catch (e) { status('bkc-ai-ack-feedback', e.message || t('Could not save.')); }
		});

		$('bkc-ai-features-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-ai-features-status', t('Saving…'));
			try {
				await B.api('/api/v1/ai/features', { method: 'PUT', body: {
					guide: $('bkc-ai-feature-guide').checked,
					constellations: $('bkc-ai-feature-constellations').checked,
					recap: $('bkc-ai-feature-recap').checked,
					ask: $('bkc-ai-feature-ask').checked,
					photoScan: $('bkc-ai-feature-photo').checked
				} });
				status('bkc-ai-features-status', t('Saved.'));
			} catch (e) { status('bkc-ai-features-status', e.message || t('Could not save.')); }
		});

		loadAi();
	}

	/* ================= Text-to-speech ================= */

	if ($('bkc-tts-admin-form')) {
		function fillTtsVoices(voices, selected) {
			var select = $('bkc-tts-voice');
			select.innerHTML = '';
			(voices || []).forEach(function (voice) {
				var option = B.el('option', { value: voice.id, text: voice.name || voice.id });
				if (voice.id === selected) option.selected = true;
				select.appendChild(option);
			});
		}

		async function loadTts() {
			try {
				var admin = await B.api('/api/v1/tts/admin');
				var s = admin.settings || {};
				$('bkc-tts-enabled').checked = !!s.enabled;
				$('bkc-tts-provider-url').value = s.providerUrl || '';
				$('bkc-tts-model').value = s.model || '';
				$('bkc-tts-voices').value = (s.voices || []).map(function (v) { return v.id; }).join(', ');
				$('bkc-tts-default-voice').value = s.defaultVoice || '';
				$('bkc-tts-timeout').value = s.timeoutSeconds || 30;
				$('bkc-tts-char-cap').value = s.monthlyCharCap || 0;
				$('bkc-tts-key-state').textContent = s.hasApiKey ? t('An API key is saved. Leave empty to keep it.') : t('No API key saved.');
			} catch (e) { status('bkc-tts-admin-status', e.message || t('Could not load.')); }
			try {
				var availability = await B.api('/api/v1/tts/availability');
				var a = availability.availability || {};
				fillTtsVoices(a.voices || [], (a.preferences || {}).voice);
				$('bkc-tts-speed').value = (a.preferences || {}).speed || 1;
				status('bkc-tts-admin-status', a.tts ? t('Text-to-speech is available.') : t('No TTS provider is available yet.'));
			} catch (e) { /* voices stay empty */ }
		}

		$('bkc-tts-admin-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-tts-admin-status', t('Saving…'));
			try {
				var voices = $('bkc-tts-voices').value.split(',').map(function (id) { return id.trim(); }).filter(Boolean).map(function (id) { return { id: id, name: id }; });
				await B.api('/api/v1/tts/admin', { method: 'PUT', body: {
					enabled: $('bkc-tts-enabled').checked,
					providerUrl: $('bkc-tts-provider-url').value.trim(),
					apiKey: $('bkc-tts-api-key').value,
					model: $('bkc-tts-model').value.trim(),
					voices: voices,
					defaultVoice: $('bkc-tts-default-voice').value.trim(),
					timeoutSeconds: parseInt($('bkc-tts-timeout').value, 10) || 30,
					monthlyCharCap: parseInt($('bkc-tts-char-cap').value, 10) || 0
				} });
				$('bkc-tts-api-key').value = '';
				status('bkc-tts-admin-status', t('Saved.'));
				await loadTts();
			} catch (e) { status('bkc-tts-admin-status', e.message || t('Could not save.')); }
		});

		$('bkc-tts-user-form').addEventListener('submit', async function (ev) {
			ev.preventDefault();
			status('bkc-tts-user-status', t('Saving…'));
			try {
				await B.api('/api/v1/tts/preferences', { method: 'PUT', body: {
					voice: $('bkc-tts-voice').value,
					speed: parseFloat($('bkc-tts-speed').value) || 1
				} });
				status('bkc-tts-user-status', t('Saved.'));
			} catch (e) { status('bkc-tts-user-status', e.message || t('Could not save.')); }
		});

		loadTts();
	}

})();
