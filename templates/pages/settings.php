<?php declare(strict_types=1);
$section = (string)($_['settingsSection'] ?? 'library');
$isAdmin = !empty($_['isAppAdmin']);
$accessDenied = !empty($_['accessDenied']);
$unavailable = [
	'metadata' => ['title' => $l->t('Metadata'), 'text' => $l->t('Metadata providers and match rules are not available in this build yet. Book metadata is read from the files themselves.')],
	'requests' => ['title' => $l->t('Book requests'), 'text' => $l->t('Request sources and download clients are admin-only and off by default. The request queue itself works from the Book requests page.')],
	'agent' => ['title' => $l->t('AI access (MCP)'), 'text' => $l->t('Agent access is not available in this build yet.')],
];
?>
<?php if ($accessDenied): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Admin access required')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('This settings section is only available to BookCheck app admins.')); ?></p>
	</section>
<?php else: ?>
	<?php include __DIR__ . '/../parts/settings-nav.php'; ?>
<?php endif; ?>
<?php if ($accessDenied): ?>
<?php elseif ($section === 'reading'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Reader defaults')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('These preferences apply to your account on web and companion.')); ?></p>
		<form id="bkc-reading-prefs-form" class="bkc-form">
			<div class="bkc-row">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Theme')); ?></span>
					<select id="bkc-pref-theme" name="theme" class="bkc-input">
						<option value="light"><?php p($l->t('Light')); ?></option>
						<option value="sepia"><?php p($l->t('Sepia')); ?></option>
						<option value="dark"><?php p($l->t('Dark')); ?></option>
					</select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Font size')); ?></span>
					<input id="bkc-pref-font-size" name="fontSize" class="bkc-input bkc-input-small" type="number" min="12" max="36" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Line height')); ?></span>
					<input id="bkc-pref-line-height" name="lineHeight" class="bkc-input bkc-input-small" type="number" min="1" max="2.5" step="0.1" inputmode="decimal">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Font')); ?></span>
					<select id="bkc-pref-font-family" name="fontFamily" class="bkc-input">
						<option value="serif"><?php p($l->t('Serif')); ?></option>
						<option value="sans"><?php p($l->t('Sans serif')); ?></option>
					</select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Justify text')); ?></span>
					<input id="bkc-pref-justify" name="justify" type="checkbox">
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save preferences')); ?></button></div>
			<div id="bkc-reading-prefs-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<?php if ($isAdmin): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Completion thresholds')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('When reading counts as started or finished for LearnCheck completion proof.')); ?></p>
		<form id="bkc-reading-thresholds-form" class="bkc-form">
			<div class="bkc-row">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Started at (percent)')); ?></span>
					<input id="bkc-threshold-started" class="bkc-input bkc-input-small" type="number" min="0" max="100" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Finished at (percent)')); ?></span>
					<input id="bkc-threshold-finished" class="bkc-input bkc-input-small" type="number" min="0" max="100" inputmode="numeric">
				</label>
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save thresholds')); ?></button>
			</div>
			<div id="bkc-reading-thresholds-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<?php endif; ?>
<?php elseif ($section === 'library'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Library folders')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Library folders are managed from the Library page. Scanning reads file metadata and never changes your source files.')); ?></p>
		<p><a class="bkc-btn bkc-btn--primary" href="<?php echo htmlspecialchars(\OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('bookcheck.page.library'), ENT_QUOTES, 'UTF-8'); ?>"><?php p($l->t('Open library')); ?></a></p>
	</section>
<?php elseif ($section === 'dock'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Library Dock')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Review files dropped into a dock folder before they join a library. The dock folder must not be inside the library folder.')); ?></p>
		<div id="bkc-dock-settings-list" class="bkc-list" role="list"></div>
		<div id="bkc-dock-settings-empty" class="bkc-empty" hidden>
			<p><?php p($l->t('No dock yet. Choose a folder and a library below.')); ?></p>
		</div>
		<form id="bkc-dock-settings-form" class="bkc-form">
			<div class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Dock folder')); ?></span>
				<div class="bkc-row">
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-dock-pick-folder"><?php p($l->t('Choose folder')); ?></button>
					<span id="bkc-dock-folder" class="bkc-muted"><?php p($l->t('No folder chosen')); ?></span>
				</div>
			</div>
			<label class="bkc-field"><span class="bkc-field-label"><?php p($l->t('Target library')); ?></span>
				<select id="bkc-dock-target-library" class="bkc-input"></select>
			</label>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Confidence threshold')); ?></span>
					<input id="bkc-dock-threshold" class="bkc-input bkc-input-small" type="number" min="50" max="100" value="85" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Metadata mode')); ?></span>
					<select id="bkc-dock-metadata-mode" class="bkc-input">
						<option value="safe_merge"><?php p($l->t('Safe merge')); ?></option>
						<option value="fetched_only"><?php p($l->t('Fetched only')); ?></option>
						<option value="embedded_only"><?php p($l->t('Embedded only')); ?></option>
					</select>
				</label>
				<label class="bkc-switch-field"><input id="bkc-dock-auto-file" type="checkbox"><span><?php p($l->t('Auto-file ready matches')); ?></span></label>
				<label class="bkc-switch-field"><input id="bkc-dock-keep-original" type="checkbox" checked><span><?php p($l->t('Keep the original file')); ?></span></label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Create dock')); ?></button></div>
			<div id="bkc-dock-settings-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
<?php elseif ($section === 'privacy'): ?>	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Your data')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('BookCheck keeps your reading progress, notes, collections and settings. Your book files stay in Nextcloud Files and are never copied into the app database.')); ?></p>
		<div class="bkc-row">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-export-data"><?php p($l->t('Download my BookCheck data')); ?></button>
		</div>
		<div id="bkc-export-status" class="bkc-status" role="status" aria-live="polite"></div>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Erase my BookCheck data')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('This removes your progress, notes, collections, requests and settings from BookCheck. Your book files in Nextcloud are not deleted. This cannot be undone.')); ?></p>
		<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-erase-data"><?php p($l->t('Erase my data…')); ?></button>
	</section>
	<dialog id="bkc-erase-dialog" class="bkc-dialog" aria-labelledby="bkc-erase-title" aria-describedby="bkc-erase-text">
		<form method="dialog" class="bkc-dialog__form" id="bkc-erase-form">
			<div class="bkc-dialog__head">
				<h2 class="bkc-dialog__title" id="bkc-erase-title"><?php p($l->t('Erase your BookCheck data?')); ?></h2>
				<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
			</div>
			<div class="bkc-dialog__body">
				<p class="bkc-dialog__text" id="bkc-erase-text"><?php p($l->t('Everything BookCheck stores about you is deleted. Your files in Nextcloud stay untouched. Type ERASE to confirm.')); ?></p>
				<label class="bkc-field">
					<span class="bkc-field-label"><?php p($l->t('Confirmation')); ?></span>
					<input id="bkc-erase-confirm" class="bkc-input" type="text" autocomplete="off" spellcheck="false" placeholder="ERASE">
				</label>
				<div id="bkc-erase-error" class="bkc-field-error" aria-live="polite"></div>
			</div>
			<div class="bkc-dialog__actions">
				<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep my data')); ?></button>
				<button type="submit" class="bkc-btn bkc-btn--danger"><?php p($l->t('Erase everything')); ?></button>
			</div>
		</form>
	</dialog>
<?php elseif ($section === 'sharing'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Collection sharing')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('When this is on, users can share collections with people and groups. Sharing only ever shares the shelf, never the book files or anyone’s private reading data.')); ?></p>
		<form id="bkc-sharing-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-sharing-enabled">
				<input id="bkc-sharing-enabled" type="checkbox">
				<span><?php p($l->t('Allow collection sharing')); ?></span>
			</label>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button></div>
			<div id="bkc-sharing-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
<?php elseif ($section === 'email'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Mail identity')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('The SMTP transport is configured on the Nextcloud server. This identity sets the sender and keeps its password write-only.')); ?></p>
		<div id="bkc-email-providers" class="bkc-list" role="list"></div>
		<form id="bkc-email-provider-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Name')); ?></span>
					<input id="bkc-provider-name" class="bkc-input" type="text" required maxlength="255">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Sender name')); ?></span>
					<input id="bkc-provider-from-name" class="bkc-input" type="text" maxlength="255">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Sender address')); ?></span>
					<input id="bkc-provider-from-address" class="bkc-input" type="email" required>
				</label>
			</div>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('SMTP host')); ?></span>
					<input id="bkc-provider-host" class="bkc-input" type="text" required>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Port')); ?></span>
					<input id="bkc-provider-port" class="bkc-input bkc-input-small" type="number" min="1" max="65535" value="587" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Security')); ?></span>
					<select id="bkc-provider-secure" class="bkc-input">
						<option value="starttls">STARTTLS</option>
						<option value="ssl">SSL/TLS</option>
						<option value="none"><?php p($l->t('None')); ?></option>
					</select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Username')); ?></span>
					<input id="bkc-provider-username" class="bkc-input" type="text" autocomplete="off">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Password')); ?></span>
					<input id="bkc-provider-password" class="bkc-input" type="password" autocomplete="new-password">
					<span class="bkc-muted"><?php p($l->t('Leave empty to keep the saved password.')); ?></span>
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save identity')); ?></button></div>
			<div id="bkc-email-provider-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Recipients')); ?></h2>
		<div id="bkc-email-recipients" class="bkc-list" role="list"></div>
		<form id="bkc-email-recipient-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Name')); ?></span>
					<input id="bkc-recipient-name" class="bkc-input" type="text" required maxlength="255">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Email address')); ?></span>
					<input id="bkc-recipient-email" class="bkc-input" type="email" required>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Device')); ?></span>
					<select id="bkc-recipient-device" class="bkc-input">
						<option value="kindle"><?php p($l->t('Kindle')); ?></option>
						<option value="generic"><?php p($l->t('Any email address')); ?></option>
					</select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Preferred format')); ?></span>
					<select id="bkc-recipient-format" class="bkc-input">
						<option value=""><?php p($l->t('Automatic')); ?></option>
						<option value="epub">EPUB</option>
						<option value="pdf">PDF</option>
					</select>
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Add recipient')); ?></button></div>
			<div id="bkc-email-recipient-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<?php if (!empty($_['mailCanSend'])): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Send a book')); ?></h2>
		<form id="bkc-email-send-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Book')); ?></span>
					<select id="bkc-email-send-book" class="bkc-input"></select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Recipient')); ?></span>
					<select id="bkc-email-send-recipient" class="bkc-input"></select>
				</label>
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Send')); ?></button>
			</div>
			<p id="bkc-email-send-hint" class="bkc-muted"></p>
			<div id="bkc-email-send-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<?php endif; ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Recipient groups')); ?></h2>
		<div id="bkc-email-groups" class="bkc-list" role="list"></div>
		<form id="bkc-email-group-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Group name')); ?></span>
					<input id="bkc-group-name" class="bkc-input" type="text" required maxlength="255">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Members')); ?></span>
					<select id="bkc-group-members" class="bkc-input" multiple></select>
				</label>
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Add group')); ?></button>
			</div>
			<div id="bkc-email-group-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Email templates')); ?></h2>
		<div id="bkc-email-templates" class="bkc-list" role="list"></div>
		<form id="bkc-email-template-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Template name')); ?></span>
					<input id="bkc-template-name" class="bkc-input" type="text" required maxlength="255">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Subject')); ?></span>
					<input id="bkc-template-subject" class="bkc-input" type="text" required value="Your book: {{title}}">
				</label>
			</div>
			<label class="bkc-field"><span class="bkc-field-label"><?php p($l->t('Message')); ?></span>
				<textarea id="bkc-template-body" class="bkc-input" rows="3" required>Hello,

{{title}} by {{authors}} is attached.

Sent from BookCheck.</textarea>
				<span class="bkc-muted"><?php p($l->t('Variables:') . ' {{title}} {{authors}} {{series}} {{format}} {{publisher}} {{publishedYear}} {{isbn}} {{language}} {{senderName}}'); ?></span>
			</label>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Add template')); ?></button></div>
			<div id="bkc-email-template-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Email preferences')); ?></h2>
		<form id="bkc-email-prefs-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Default recipient')); ?></span>
					<select id="bkc-email-pref-recipient" class="bkc-input"></select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Default template')); ?></span>
					<select id="bkc-email-pref-template" class="bkc-input"></select>
				</label>
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save preferences')); ?></button>
			</div>
			<div id="bkc-email-prefs-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Send history')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Sent means the mail server accepted the message. Amazon delivery is not confirmed by BookCheck.')); ?></p>
		<div id="bkc-email-history" class="bkc-list" role="list"></div>
	</section>
<?php elseif ($section === 'opds'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('OPDS catalog')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('OPDS lets e-reader apps browse and download your books with an app password. It is off by default.')); ?></p>
		<form id="bkc-opds-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-opds-enabled">
				<input id="bkc-opds-enabled" type="checkbox">
				<span><?php p($l->t('Enable the OPDS catalog')); ?></span>
			</label>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button></div>
			<div id="bkc-opds-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
		<p class="bkc-muted"><?php p($l->t('Catalog address:') . ' ' . $_['urls']['home'] . 'opds/'); ?></p>
	</section>
<?php elseif ($section === 'conversion'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Ebook conversion')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('EPUB to KEPUB always works. Converting between other formats needs a local ebook-convert binary on this server and stays off until you enable it. The original file is never changed.')); ?></p>
		<form id="bkc-conversion-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-conversion-enabled">
				<input id="bkc-conversion-enabled" type="checkbox">
				<span><?php p($l->t('Allow conversion with the local converter')); ?></span>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Converter binary path')); ?></span>
				<input id="bkc-converter-path" class="bkc-input" type="text" placeholder="/usr/bin/ebook-convert" autocomplete="off" spellcheck="false">
				<span class="bkc-muted"><?php p($l->t('The binary must be executable by the web server user. Leave empty to use the server default.')); ?></span>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Comic extractor path (7z)')); ?></span>
				<input id="bkc-comic-extractor-path" class="bkc-input" type="text" placeholder="/usr/bin/7z" autocomplete="off" spellcheck="false">
				<span class="bkc-muted"><?php p($l->t('Optional. A 7z binary that can read RAR and 7z archives lets CBR and CB7 comics open in the reader. Without it those formats offer a download.')); ?></span>
			</label>
			<div class="bkc-row">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Timeout (seconds)')); ?></span>
					<input id="bkc-conversion-timeout" class="bkc-input bkc-input-small" type="number" min="30" max="1800" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Max source size (MB)')); ?></span>
					<input id="bkc-conversion-max-source" class="bkc-input bkc-input-small" type="number" min="1" max="4096" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Cache limit (GB)')); ?></span>
					<input id="bkc-conversion-cache" class="bkc-input bkc-input-small" type="number" min="1" max="100" inputmode="numeric">
				</label>
			</div>
			<div class="bkc-row">
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-conversion-probe"><?php p($l->t('Test converter')); ?></button>
			</div>
			<div id="bkc-conversion-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
<?php elseif ($section === 'access'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Access')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Choose who can use BookCheck. Admins always have access.')); ?></p>
		<form id="bkc-access-form" class="bkc-form">
			<label class="bkc-field"><span class="bkc-field-label"><?php p($l->t('Access mode')); ?></span>
				<select id="bkc-access-mode" class="bkc-input">
					<option value="open"><?php p($l->t('Open to all users')); ?></option>
					<option value="restricted"><?php p($l->t('Restricted to selected users and groups')); ?></option>
				</select>
				<span class="bkc-muted" id="bkc-access-mode-hint"><?php p($l->t('Open mode lets every user in. The lists below only apply in restricted mode.')); ?></span>
			</label>
			<div class="bkc-field" id="bkc-access-users-field">
				<span class="bkc-field-label"><?php p($l->t('Allowed users')); ?></span>
				<div id="bkc-access-users" class="bkc-picker" data-kind="user"></div>
			</div>
			<div class="bkc-field" id="bkc-access-groups-field">
				<span class="bkc-field-label"><?php p($l->t('Allowed groups')); ?></span>
				<div id="bkc-access-groups" class="bkc-picker" data-kind="group"></div>
			</div>
			<div class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Library managers')); ?></span>
				<div id="bkc-access-managers" class="bkc-picker" data-kind="user"></div>
				<span class="bkc-muted"><?php p($l->t('Library managers review book requests and resolve dock items. They cannot change server settings.')); ?></span>
			</div>
			<div class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('App admins')); ?></span>
				<div id="bkc-access-admins" class="bkc-picker" data-kind="user"></div>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save access settings')); ?></button></div>
			<div id="bkc-access-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
<?php elseif ($section === 'ai'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('AI features')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('BookCheck uses the AI providers configured in Nextcloud TaskProcessing. It never stores provider credentials.')); ?></p>
		<form id="bkc-ai-admin-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-ai-enabled">
				<input id="bkc-ai-enabled" type="checkbox">
				<span><?php p($l->t('Enable server AI')); ?></span>
			</label>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Monthly server budget (milli-units)')); ?></span>
					<input id="bkc-ai-budget" class="bkc-input bkc-input-small" type="number" min="0" max="1000000" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Per-reader monthly allowance (milli-units)')); ?></span>
					<input id="bkc-ai-allowance" class="bkc-input bkc-input-small" type="number" min="0" max="1000000" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Cost per 1,000 tokens (milli-units)')); ?></span>
					<input id="bkc-ai-cost" class="bkc-input bkc-input-small" type="number" min="1" max="1000" inputmode="numeric">
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button></div>
			<div id="bkc-ai-admin-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Data protection notice')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Before readers can use AI features, an administrator must acknowledge the current data-protection notice. Book text excerpts are sent to the configured TaskProcessing provider only after a reader consents.')); ?></p>
		<p id="bkc-ai-ack-status" class="bkc-muted"></p>
		<div class="bkc-row"><button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-ai-acknowledge"><?php p($l->t('Acknowledge notice')); ?></button></div>
		<div id="bkc-ai-ack-feedback" class="bkc-status" role="status" aria-live="polite"></div>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Feature switches')); ?></h2>
		<form id="bkc-ai-features-form" class="bkc-form">
			<label class="bkc-switch-field"><input id="bkc-ai-feature-guide" type="checkbox"> <span><?php p($l->t('Story guides')); ?></span></label>
			<label class="bkc-switch-field"><input id="bkc-ai-feature-constellations" type="checkbox"> <span><?php p($l->t('Constellations and sky')); ?></span></label>
			<label class="bkc-switch-field"><input id="bkc-ai-feature-recap" type="checkbox"> <span><?php p($l->t('Recaps')); ?></span></label>
			<label class="bkc-switch-field"><input id="bkc-ai-feature-ask" type="checkbox"> <span><?php p($l->t('Ask about the story so far')); ?></span></label>
			<label class="bkc-switch-field"><input id="bkc-ai-feature-photo" type="checkbox"> <span><?php p($l->t('Photo scans (companion camera)')); ?></span></label>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button></div>
			<div id="bkc-ai-features-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Text-to-speech')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Voices come from Nextcloud TaskProcessing or an OpenAI-compatible TTS endpoint. The API key is write-only.')); ?></p>
		<form id="bkc-tts-admin-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-tts-enabled">
				<input id="bkc-tts-enabled" type="checkbox">
				<span><?php p($l->t('Enable server text-to-speech')); ?></span>
			</label>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Provider URL')); ?></span>
					<input id="bkc-tts-provider-url" class="bkc-input" type="url" placeholder="https://tts.example.org/v1" autocomplete="off" spellcheck="false">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('API key')); ?></span>
					<input id="bkc-tts-api-key" class="bkc-input" type="password" autocomplete="new-password">
					<span class="bkc-muted" id="bkc-tts-key-state"></span>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Model')); ?></span>
					<input id="bkc-tts-model" class="bkc-input" type="text" maxlength="128" autocomplete="off">
				</label>
			</div>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Voices (comma-separated ids)')); ?></span>
					<input id="bkc-tts-voices" class="bkc-input" type="text" autocomplete="off">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Default voice')); ?></span>
					<input id="bkc-tts-default-voice" class="bkc-input" type="text" maxlength="64">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Timeout (seconds)')); ?></span>
					<input id="bkc-tts-timeout" class="bkc-input bkc-input-small" type="number" min="5" max="300" inputmode="numeric">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Monthly character cap')); ?></span>
					<input id="bkc-tts-char-cap" class="bkc-input bkc-input-small" type="number" min="0" max="100000000" inputmode="numeric">
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button></div>
			<div id="bkc-tts-admin-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
		<form id="bkc-tts-user-form" class="bkc-form">
			<h3 class="bkc-card__title"><?php p($l->t('Your voice')); ?></h3>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Voice')); ?></span>
					<select id="bkc-tts-voice" class="bkc-input"></select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Speed')); ?></span>
					<input id="bkc-tts-speed" class="bkc-input bkc-input-small" type="number" min="0.5" max="4" step="0.1" inputmode="decimal">
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--secondary"><?php p($l->t('Save preferences')); ?></button></div>
			<div id="bkc-tts-user-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Usage this month')); ?></h2>
		<div id="bkc-ai-usage" class="bkc-list" role="list"></div>
	</section>
<?php elseif ($section === 'hardcover'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Hardcover sync')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Paste a Hardcover API token. It is stored encrypted and never shown again; only the last validation result is kept.')); ?></p>
		<form id="bkc-hardcover-token-form" class="bkc-form">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('API token')); ?></span>
				<input id="bkc-hardcover-token" class="bkc-input" type="password" autocomplete="off" spellcheck="false">
				<span class="bkc-muted" id="bkc-hardcover-token-state"></span>
			</label>
			<div class="bkc-row">
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save token')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-hardcover-validate"><?php p($l->t('Test connection')); ?></button>
			</div>
			<div id="bkc-hardcover-token-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Sync behaviour')); ?></h2>
		<form id="bkc-hardcover-settings-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-hardcover-enabled">
				<input id="bkc-hardcover-enabled" type="checkbox">
				<span><?php p($l->t('Enable Hardcover sync')); ?></span>
			</label>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Books to sync')); ?></span>
					<select id="bkc-hardcover-scope" class="bkc-input">
						<option value="all"><?php p($l->t('All eligible books')); ?></option>
						<option value="selected"><?php p($l->t('Selected books only')); ?></option>
					</select>
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Privacy')); ?></span>
					<select id="bkc-hardcover-privacy" class="bkc-input">
						<option value="public"><?php p($l->t('Public')); ?></option>
						<option value="followers"><?php p($l->t('Followers only')); ?></option>
						<option value="private"><?php p($l->t('Private')); ?></option>
					</select>
				</label>
			</div>
			<fieldset class="bkc-field">
				<legend class="bkc-field-label"><?php p($l->t('Sync when')); ?></legend>
				<label class="bkc-field-inline"><input id="bkc-hardcover-trigger-status" type="checkbox"> <?php p($l->t('Status changes')); ?></label>
				<label class="bkc-field-inline"><input id="bkc-hardcover-trigger-progress" type="checkbox"> <?php p($l->t('Progress changes')); ?></label>
				<label class="bkc-field-inline"><input id="bkc-hardcover-trigger-rating" type="checkbox"> <?php p($l->t('Rating changes')); ?></label>
			</fieldset>
			<div class="bkc-row">
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save settings')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-hardcover-sync-now"><?php p($l->t('Sync now')); ?></button>
			</div>
			<div id="bkc-hardcover-settings-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
		<div id="bkc-hardcover-summary" class="bkc-row bkc-row--wrap"></div>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Import from Hardcover')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Preview first: nothing is written until you choose what to import. Existing statuses are never overwritten.')); ?></p>
		<div class="bkc-row">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-hardcover-preview"><?php p($l->t('Preview')); ?></button>
			<label class="bkc-field-inline"><input id="bkc-hardcover-import-progress" type="checkbox"> <?php p($l->t('Import progress too')); ?></label>
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-hardcover-import" disabled><?php p($l->t('Import selected')); ?></button>
		</div>
		<div id="bkc-hardcover-preview-status" class="bkc-status" role="status" aria-live="polite"></div>
		<div id="bkc-hardcover-preview"></div>
	</section>
<?php elseif ($section === 'koreader'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('KOReader devices')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Install the BookCheck plugin in KOReader, then enter the server URL, your Nextcloud user name and a sync password created here. The password is shown once and stored only hashed.')); ?></p>
		<div id="bkc-koreader-devices" class="bkc-list" role="list"></div>
		<form id="bkc-koreader-device-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Device name')); ?></span>
					<input id="bkc-koreader-device-name" class="bkc-input" type="text" maxlength="255" placeholder="<?php p($l->t('My e-reader')); ?>">
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Create sync password')); ?></button></div>
			<div id="bkc-koreader-device-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
		<div id="bkc-koreader-credential" class="bkc-card bkc-card--nested" hidden>
			<h3 class="bkc-card__title"><?php p($l->t('Sync password (shown once)')); ?></h3>
			<p class="bkc-muted"><?php p($l->t('Enter this password in the BookCheck plugin on the device together with your Nextcloud user name. It cannot be shown again.')); ?></p>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Sync password')); ?></span>
				<input id="bkc-koreader-credential-value" class="bkc-input" type="text" readonly spellcheck="false">
			</label>
		</div>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('KOReader sync preferences')); ?></h2>
		<form id="bkc-koreader-prefs-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-koreader-sync-enabled">
				<input id="bkc-koreader-sync-enabled" type="checkbox">
				<span><?php p($l->t('Allow KOReader devices to sync')); ?></span>
			</label>
			<label class="bkc-switch-field" for="bkc-koreader-two-way">
				<input id="bkc-koreader-two-way" type="checkbox">
				<span><?php p($l->t('Two-way reading progress')); ?></span>
			</label>
			<label class="bkc-switch-field" for="bkc-koreader-highlights">
				<input id="bkc-koreader-highlights" type="checkbox">
				<span><?php p($l->t('Sync highlights and notes')); ?></span>
			</label>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save preferences')); ?></button></div>
			<div id="bkc-koreader-prefs-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('KOReader plugin and sync state')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Matched books, stale positions and deletes waiting for a device acknowledgement.')); ?></p>
		<div id="bkc-koreader-summary" class="bkc-row bkc-row--wrap"></div>
		<div class="bkc-row"><a class="bkc-btn bkc-btn--secondary" id="bkc-koreader-plugin" href="<?php echo htmlspecialchars(\OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('bookcheck.koreaderAdmin.plugin'), ENT_QUOTES, 'UTF-8'); ?>"><?php p($l->t('Download the KOReader plugin')); ?></a></div>
	</section>
<?php elseif ($section === 'kobo'): ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Kobo devices')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('Pair a Kobo e-reader by setting its sync URL (api_endpoint) in .kobo/Kobo/Kobo eReader.conf. The URL contains a one-time token: it is shown once and stored only hashed. Revoking a device stops it immediately.')); ?></p>
		<div id="bkc-kobo-devices" class="bkc-list" role="list"></div>
		<form id="bkc-kobo-device-form" class="bkc-form">
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Device name')); ?></span>
					<input id="bkc-kobo-device-name" class="bkc-input" type="text" maxlength="255" placeholder="<?php p($l->t('My Kobo')); ?>">
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Add device')); ?></button></div>
			<div id="bkc-kobo-device-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
		<dialog id="bkc-kobo-rename-dialog" class="bkc-dialog">
			<form id="bkc-kobo-rename-form" class="bkc-form">
				<h3 class="bkc-card__title"><?php p($l->t('Rename device')); ?></h3>
				<label class="bkc-field"><span class="bkc-field-label"><?php p($l->t('Device name')); ?></span>
					<input id="bkc-kobo-rename-name" class="bkc-input" type="text" maxlength="255" required>
				</label>
				<div class="bkc-row">
					<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
				</div>
			</form>
		</dialog>
		<div id="bkc-kobo-token" class="bkc-card bkc-card--nested" hidden>
			<h3 class="bkc-card__title"><?php p($l->t('Sync URL (shown once)')); ?></h3>
			<p class="bkc-muted"><?php p($l->t('Copy this URL into the Kobo configuration below. It cannot be shown again; create a new device if you lose it.')); ?></p>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Sync URL')); ?></span>
				<input id="bkc-kobo-sync-url" class="bkc-input" type="text" readonly spellcheck="false">
			</label>
			<div class="bkc-row"><button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-kobo-copy-url"><?php p($l->t('Copy URL')); ?></button></div>
			<pre class="bkc-code">[ApplicationPreferences]
api_endpoint=<span id="bkc-kobo-endpoint-hint"></span></pre>
		</div>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Kobo sync preferences')); ?></h2>
		<form id="bkc-kobo-prefs-form" class="bkc-form">
			<label class="bkc-switch-field" for="bkc-kobo-sync-enabled">
				<input id="bkc-kobo-sync-enabled" type="checkbox">
				<span><?php p($l->t('Allow Kobo devices to sync')); ?></span>
			</label>
			<label class="bkc-switch-field" for="bkc-kobo-two-way">
				<input id="bkc-kobo-two-way" type="checkbox">
				<span><?php p($l->t('Two-way reading progress (forces KEPUB delivery)')); ?></span>
			</label>
			<label class="bkc-switch-field" for="bkc-kobo-highlights">
				<input id="bkc-kobo-highlights" type="checkbox">
				<span><?php p($l->t('Send BookCheck highlights to Kobo')); ?></span>
			</label>
			<label class="bkc-switch-field" for="bkc-kobo-convert">
				<input id="bkc-kobo-convert" type="checkbox">
				<span><?php p($l->t('Convert EPUB to KEPUB')); ?></span>
			</label>
			<label class="bkc-switch-field" for="bkc-kobo-hyphenation">
				<input id="bkc-kobo-hyphenation" type="checkbox">
				<span><?php p($l->t('Force hyphenation in KEPUB')); ?></span>
			</label>
			<div class="bkc-row bkc-row--wrap">
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Reading threshold (percent)')); ?></span>
					<input id="bkc-kobo-reading-threshold" class="bkc-input bkc-input-small" type="number" min="0" max="99" step="0.5" inputmode="decimal">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('Finished threshold (percent)')); ?></span>
					<input id="bkc-kobo-finished-threshold" class="bkc-input bkc-input-small" type="number" min="1" max="100" step="0.5" inputmode="decimal">
				</label>
				<label class="bkc-field-inline"><span class="bkc-field-label"><?php p($l->t('KEPUB conversion limit (MB)')); ?></span>
					<input id="bkc-kobo-kepub-limit" class="bkc-input bkc-input-small" type="number" min="1" max="500" inputmode="numeric">
				</label>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save preferences')); ?></button></div>
			<div id="bkc-kobo-prefs-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Kobo activity')); ?></h2>
		<div class="bkc-row bkc-row--wrap">
			<label class="bkc-field-inline"><input id="bkc-kobo-failures-only" type="checkbox"> <?php p($l->t('Failures only')); ?></label>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-kobo-refresh-activity"><?php p($l->t('Refresh')); ?></button>
		</div>
		<div class="bkc-table-wrap">
			<table class="bkc-table bkc-table--cards" id="bkc-kobo-activity-table">
				<caption class="bkc-muted"><?php p($l->t('Recent Kobo sync activity')); ?></caption>
				<thead><tr>
					<th scope="col"><?php p($l->t('Time')); ?></th>
					<th scope="col"><?php p($l->t('Device')); ?></th>
					<th scope="col"><?php p($l->t('Event')); ?></th>
					<th scope="col"><?php p($l->t('Result')); ?></th>
					<th scope="col"><?php p($l->t('Detail')); ?></th>
				</tr></thead>
				<tbody id="bkc-kobo-activity"></tbody>
			</table>
		</div>
		<div id="bkc-kobo-activity-status" class="bkc-status" role="status" aria-live="polite"></div>
	</section>
<?php else: ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($unavailable[$section]['title'] ?? $l->t('Settings')); ?></h2>
		<p class="bkc-muted"><?php p($unavailable[$section]['text'] ?? $l->t('This section is not available in this build yet.')); ?></p>
	</section>
<?php endif; ?>
