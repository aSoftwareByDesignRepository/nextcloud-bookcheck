<?php declare(strict_types=1);
$section = (string)($_['settingsSection'] ?? 'library');
$isAdmin = !empty($_['isAppAdmin']);
$accessDenied = !empty($_['accessDenied']);
$unavailable = [
	'dock' => ['title' => $l->t('Library Dock'), 'text' => $l->t('The Library Dock reviews incoming files before they join a library. It is not available in this build yet.')],
	'metadata' => ['title' => $l->t('Metadata'), 'text' => $l->t('Metadata providers and match rules are not available in this build yet. Book metadata is read from the files themselves.')],
	'kobo' => ['title' => $l->t('Kobo'), 'text' => $l->t('Kobo sync is not available in this build yet.')],
	'koreader' => ['title' => $l->t('KOReader'), 'text' => $l->t('KOReader sync is not available in this build yet.')],
	'hardcover' => ['title' => $l->t('Hardcover'), 'text' => $l->t('Hardcover sync is not available in this build yet.')],
	'email' => ['title' => $l->t('Email'), 'text' => $l->t('Sending books by email is not available in this build yet. The send preflight is implemented; email delivery providers are not configured.')],
	'requests' => ['title' => $l->t('Book requests'), 'text' => $l->t('Request sources and download clients are admin-only and off by default. The request queue itself works from the Book requests page.')],
	'ai' => ['title' => $l->t('AI'), 'text' => $l->t('AI story guides and summaries are not available in this build yet. They require a Nextcloud TaskProcessing provider.')],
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
<?php elseif ($section === 'privacy'): ?>
	<section class="bkc-card">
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
				<span class="bkc-field-label"><?php p($l->t('App admins')); ?></span>
				<div id="bkc-access-admins" class="bkc-picker" data-kind="user"></div>
			</div>
			<div class="bkc-row"><button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save access settings')); ?></button></div>
			<div id="bkc-access-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</section>
<?php else: ?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($unavailable[$section]['title'] ?? $l->t('Settings')); ?></h2>
		<p class="bkc-muted"><?php p($unavailable[$section]['text'] ?? $l->t('This section is not available in this build yet.')); ?></p>
	</section>
<?php endif; ?>
