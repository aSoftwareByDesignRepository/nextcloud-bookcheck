<?php declare(strict_types=1); $bookId = (int)($_['bookId'] ?? 0); ?>
<section class="bkc-reader" data-book-id="<?php echo $bookId; ?>" aria-label="<?php p($l->t('Book reader')); ?>">
	<div class="bkc-reader-toolbar">
		<a class="bkc-btn bkc-btn--flat bkc-reader-toolbar__back" id="bkc-reader-back" href="<?php p(\OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('bookcheck.page.book', ['bookId' => $bookId])); ?>">
			<span aria-hidden="true">←</span> <?php p($l->t('Back')); ?>
		</a>
		<div class="bkc-reader-title" id="bkc-reader-title" aria-live="polite"><?php p($l->t('Loading…')); ?></div>
		<div class="bkc-reader-controls" id="bkc-reader-epub-controls">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-prev"><span aria-hidden="true">‹</span> <?php p($l->t('Previous')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-toc-toggle" aria-expanded="false" aria-controls="bkc-reader-toc"><?php p($l->t('Contents')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-next"><?php p($l->t('Next')); ?> <span aria-hidden="true">›</span></button>
		</div>
		<div class="bkc-reader-toolbar__end">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-display" aria-haspopup="dialog"><?php p($l->t('Display')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-focus" aria-pressed="false"><?php p($l->t('Full page')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-add-note"><?php p($l->t('Add note')); ?></button>
		</div>
	</div>
	<div class="bkc-reader-progress" id="bkc-reader-progress">
		<span class="bkc-reader-progress__text" id="bkc-reader-progress-text"></span>
		<progress class="bkc-reader-progress__track" id="bkc-reader-progress-bar" max="100" value="0" aria-labelledby="bkc-reader-progress-text"></progress>
	</div>

	<div id="bkc-reader-status" class="bkc-status" role="status" aria-live="polite"></div>

	<div id="bkc-reader-conflict" class="bkc-callout bkc-callout--warning" hidden>
		<p><?php p($l->t('Your reading position changed on another device.')); ?></p>
		<div class="bkc-row">
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-reader-use-server"><?php p($l->t('Use the other device’s position')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-keep-device"><?php p($l->t('Keep reading here')); ?></button>
		</div>
	</div>

	<div id="bkc-reader-error" class="bkc-empty" hidden>
		<h2><?php p($l->t('Could not open this book')); ?></h2>
		<p id="bkc-reader-error-message"><?php p($l->t('You can download the file or try again.')); ?></p>
		<div class="bkc-row">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-retry"><?php p($l->t('Try again')); ?></button>
			<a class="bkc-btn bkc-btn--secondary" id="bkc-reader-download" href="#"><?php p($l->t('Download')); ?></a>
		</div>
	</div>

	<div class="bkc-reader-body">
		<nav id="bkc-reader-toc" class="bkc-reader-toc" aria-label="<?php p($l->t('Contents')); ?>" hidden>
			<h2 class="bkc-reader-toc-title"><?php p($l->t('Contents')); ?></h2>
			<ol id="bkc-reader-toc-list" class="bkc-reader-toc-list"></ol>
			<p class="bkc-reader-toc-hint bkc-muted"><?php p($l->t('Arrow keys turn chapters · T toggles this panel · F toggles full page.')); ?></p>
		</nav>
		<div class="bkc-reader-frame-wrap" id="bkc-reader-frame-wrap">
			<div id="bkc-reader-loading" class="bkc-loading"><?php p($l->t('Loading chapter…')); ?></div>
			<iframe id="bkc-reader-frame" class="bkc-reader-frame" title="<?php p($l->t('Book chapter')); ?>" sandbox="" hidden></iframe>
		</div>
	</div>

	<div id="bkc-comic" class="bkc-comic" hidden>
		<div class="bkc-comic-controls">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-comic-prev"><?php p($l->t('Previous')); ?></button>
			<label class="bkc-field-inline" for="bkc-comic-page"><?php p($l->t('Page')); ?>
				<input id="bkc-comic-page" class="bkc-input bkc-input-small" type="number" min="1" value="1">
				<?php p($l->t('of')); ?> <span id="bkc-comic-total">0</span>
			</label>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-comic-next"><?php p($l->t('Next')); ?></button>
			<label class="bkc-field-inline"><input type="checkbox" id="bkc-comic-rtl"> <?php p($l->t('Right to left')); ?></label>
			<label class="bkc-field-inline"><input type="checkbox" id="bkc-comic-spread"> <?php p($l->t('Two pages')); ?></label>
			<label class="bkc-field-inline" for="bkc-comic-fit"><?php p($l->t('Zoom')); ?>
				<select id="bkc-comic-fit" class="bkc-input">
					<option value="width"><?php p($l->t('Fit width')); ?></option>
					<option value="height"><?php p($l->t('Fit height')); ?></option>
					<option value="page"><?php p($l->t('Whole page')); ?></option>
				</select>
			</label>
		</div>
		<div id="bkc-comic-pages" class="bkc-comic-pages" aria-live="polite"></div>
	</div>

	<div id="bkc-reader-fallback" class="bkc-empty" hidden>
		<h2 id="bkc-reader-fallback-title"><?php p($l->t('This format opens in your e-reader app')); ?></h3>
		<p id="bkc-reader-fallback-text"><?php p($l->t('BookCheck can store and stream this file, but the in-app reader for it is not available yet. Download it and open it in your e-reader app.')); ?></p>
		<a class="bkc-btn bkc-btn--primary" id="bkc-reader-fallback-download" href="#"><?php p($l->t('Download file')); ?></a>
	</div>
</section>

<dialog id="bkc-reader-display-dialog" class="bkc-dialog" aria-labelledby="bkc-reader-display-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-reader-display-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-reader-display-title"><?php p($l->t('Display')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Theme')); ?></span>
				<select id="bkc-reader-theme" class="bkc-input">
					<option value="light"><?php p($l->t('Light')); ?></option>
					<option value="sepia"><?php p($l->t('Sepia')); ?></option>
					<option value="dark"><?php p($l->t('Dark')); ?></option>
				</select>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Text size')); ?>: <output id="bkc-reader-font-size-value" for="bkc-reader-font-size">18</output> px</span>
				<input id="bkc-reader-font-size" class="bkc-input" type="range" min="14" max="28" step="1" value="18">
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Line height')); ?>: <output id="bkc-reader-line-height-value" for="bkc-reader-line-height">1.6</output></span>
				<input id="bkc-reader-line-height" class="bkc-input" type="range" min="1.2" max="2" step="0.1" value="1.6">
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Font')); ?></span>
				<select id="bkc-reader-font-family" class="bkc-input">
					<option value="serif"><?php p($l->t('Serif')); ?></option>
					<option value="sans"><?php p($l->t('Sans serif')); ?></option>
					<option value="dyslexic"><?php p($l->t('Dyslexia friendly')); ?></option>
				</select>
			</label>
			<label class="bkc-field-inline">
				<input id="bkc-reader-justify" type="checkbox">
				<span><?php p($l->t('Justify text')); ?></span>
			</label>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-reader-display-reset"><?php p($l->t('Reset')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--primary" data-bkc-close><?php p($l->t('Done')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-reader-note-dialog" class="bkc-dialog" aria-labelledby="bkc-reader-note-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-reader-note-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-reader-note-title"><?php p($l->t('Add a note')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Selected text (optional)')); ?></span>
				<textarea id="bkc-reader-note-quote" name="quote" class="bkc-input" rows="2" maxlength="10000"></textarea>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Your note')); ?></span>
				<textarea id="bkc-reader-note-text" name="note" class="bkc-input" rows="3" maxlength="20000"></textarea>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Color')); ?></span>
				<select id="bkc-reader-note-color" class="bkc-input">
					<option value="yellow"><?php p($l->t('Yellow')); ?></option>
					<option value="green"><?php p($l->t('Green')); ?></option>
					<option value="blue"><?php p($l->t('Blue')); ?></option>
					<option value="pink"><?php p($l->t('Pink')); ?></option>
				</select>
			</label>
			<div id="bkc-reader-note-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save note')); ?></button>
		</div>
	</form>
</dialog>
