<?php declare(strict_types=1); $bookId = (int)($_['bookId'] ?? 0); ?>
<section class="bkc-card">
	<div id="bkc-book-status" class="bkc-status" role="status" aria-live="polite" tabindex="-1"></div>
	<div id="bkc-book-loading" class="bkc-loading"><?php p($l->t('Loading book…')); ?></div>
	<div id="bkc-book-error" class="bkc-empty" hidden>
		<h2><?php p($l->t('Could not load this book')); ?></h2>
		<p id="bkc-book-error-message"><?php p($l->t('The book may have been moved or you may no longer have access.')); ?></p>
		<a class="bkc-btn bkc-btn--secondary" href="<?php p(\OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('bookcheck.page.library')); ?>" id="bkc-book-back"><?php p($l->t('Back to library')); ?></a>
	</div>
	<div id="bkc-book-detail" class="bkc-book-hero" hidden>
		<div class="bkc-book-hero__cover" id="bkc-book-cover-wrap">
			<img id="bkc-book-cover" alt="">
			<div class="bkc-book-hero__cover-fallback" id="bkc-book-cover-fallback" hidden aria-hidden="true">
				<?php print_unescaped(\OCA\BookCheck\Service\IconCatalog::render('book', 'bkc-book-hero__cover-icon')); ?>
			</div>
		</div>
		<div class="bkc-book-hero__info">
			<h2 id="bkc-book-title" class="bkc-book-hero__title"></h2>
			<p id="bkc-book-series" class="bkc-book-hero__series" hidden></p>
			<p id="bkc-book-authors" class="bkc-muted"></p>
			<div id="bkc-book-badges" class="bkc-row"></div>
			<div class="bkc-book-hero__progress">
				<p id="bkc-book-progress" class="bkc-muted"></p>
				<progress id="bkc-book-progress-bar" max="100" value="0" aria-labelledby="bkc-book-progress"></progress>
			</div>
			<label class="bkc-field-inline" for="bkc-book-status-select">
				<span class="bkc-field-label"><?php p($l->t('Reading status')); ?></span>
				<select id="bkc-book-status-select" class="bkc-input"></select>
			</label>
			<div class="bkc-book-actions">
				<div class="bkc-row">
					<a id="bkc-book-read" class="bkc-btn bkc-btn--primary" href="#"><?php p($l->t('Read')); ?></a>
					<a id="bkc-book-download" class="bkc-btn bkc-btn--secondary" href="#"><?php p($l->t('Download')); ?></a>
					<a id="bkc-book-open-files" class="bkc-btn bkc-btn--secondary" href="#" target="_blank" rel="noopener"><?php p($l->t('Open in Files')); ?></a>
				</div>
				<div class="bkc-row">
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-book-add-collection"><?php p($l->t('Add to collection')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-book-send-email"><?php p($l->t('Send by email')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-book-change-cover"><?php p($l->t('Change cover')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-book-remove-cover" hidden><?php p($l->t('Remove custom cover')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-book-edit"><?php p($l->t('Edit details')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-book-remove"><?php p($l->t('Remove from BookCheck')); ?></button>
				</div>
			</div>
		</div>
	</div>
</section>

<section class="bkc-card" id="bkc-book-about-card" hidden>
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('About this book')); ?></h2>
		</div>
	</div>
	<div class="bkc-card__body">
		<p id="bkc-book-description" class="bkc-book-description"></p>
		<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-book-description-more" hidden><?php p($l->t('Show more')); ?></button>
	</div>
</section>

<section class="bkc-card" id="bkc-book-details-card" hidden>
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Details')); ?></h2>
		</div>
	</div>
	<div class="bkc-card__body">
		<dl class="bkc-dl" id="bkc-book-meta"></dl>
		<div id="bkc-book-identifiers" hidden>
			<h3 class="bkc-card__title"><?php p($l->t('Identifiers')); ?></h3>
			<div class="bkc-row" id="bkc-book-identifiers-list"></div>
		</div>
		<div id="bkc-book-formats" hidden>
			<h3 class="bkc-card__title"><?php p($l->t('Formats')); ?></h3>
			<div class="bkc-row" id="bkc-book-formats-list"></div>
		</div>
	</div>
</section>

<section class="bkc-card" id="bkc-conversion-card" hidden>
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Convert a copy')); ?></h2>
		</div>
	</div>
	<div class="bkc-card__body">
		<p class="bkc-muted"><?php p($l->t('The original file is never changed. Converted files are kept as a derived copy.')); ?></p>
		<div class="bkc-row">
			<label class="bkc-field-inline">
				<span class="bkc-field-label"><?php p($l->t('Target format')); ?></span>
				<select id="bkc-conversion-target" class="bkc-input"></select>
			</label>
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-conversion-start"><?php p($l->t('Convert')); ?></button>
		</div>
		<div id="bkc-conversion-status" class="bkc-status" role="status" aria-live="polite"></div>
		<div id="bkc-conversion-jobs" class="bkc-list" role="list"></div>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title" id="bkc-annotations-heading" tabindex="-1"><?php p($l->t('Highlights and notes')); ?></h2>
		</div>
		<div class="bkc-card__header-actions">
			<label class="bkc-field-inline">
				<span class="bkc-sr-only"><?php p($l->t('Export format')); ?></span>
				<select id="bkc-export-format" class="bkc-input bkc-input-small">
					<option value="md">Markdown</option>
					<option value="csv">CSV</option>
					<option value="json">JSON</option>
				</select>
			</label>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-export-annotations"><?php p($l->t('Export notes')); ?></button>
		</div>
	</div>
	<div class="bkc-card__body">
		<div id="bkc-annotations-empty" class="bkc-empty" hidden>
			<h3><?php p($l->t('No notes yet')); ?></h3>
			<p><?php p($l->t('Highlights and notes you add while reading will appear here.')); ?></p>
		</div>
		<div id="bkc-annotations-list" class="bkc-list" role="list"></div>
	</div>
</section>

<dialog id="bkc-collection-dialog" class="bkc-dialog" aria-labelledby="bkc-collection-dialog-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-collection-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-collection-dialog-title"><?php p($l->t('Add to collection')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Collection')); ?></span>
				<select id="bkc-collection-select" class="bkc-input"></select>
			</label>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Add')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-delete-annotation-dialog" class="bkc-dialog" aria-labelledby="bkc-delete-annotation-title">
	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-delete-annotation-title"><?php p($l->t('Delete this note?')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('This removes the highlight or note from your account. This cannot be undone.')); ?></p>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-delete-annotation-confirm"><?php p($l->t('Delete')); ?></button>
		</div>
	</form>
</dialog>


<dialog id="bkc-book-edit-dialog" class="bkc-dialog" aria-labelledby="bkc-book-edit-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-book-edit-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-book-edit-title"><?php p($l->t('Edit book details')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Title')); ?></span>
				<input id="bkc-book-edit-title-input" class="bkc-input" type="text" name="title" required maxlength="512">
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Authors (comma separated)')); ?></span>
				<input id="bkc-book-edit-authors" class="bkc-input" type="text" name="authors">
			</label>
			<p class="bkc-muted"><?php p($l->t('This changes how the book appears in BookCheck. The file in Nextcloud is not modified.')); ?></p>
			<div id="bkc-book-edit-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-book-remove-dialog" class="bkc-dialog" aria-labelledby="bkc-book-remove-title">
	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-book-remove-title"><?php p($l->t('Remove from BookCheck?')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('The book leaves your BookCheck library. Your file in Nextcloud is not deleted, and a later scan can add it back.')); ?></p>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep book')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-book-remove-confirm"><?php p($l->t('Remove')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-send-email-dialog" class="bkc-dialog" aria-labelledby="bkc-send-email-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-send-email-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-send-email-title"><?php p($l->t('Send this book by email')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field"><span class="bkc-field-label"><?php p($l->t('Recipient')); ?></span>
				<select id="bkc-send-email-recipient" class="bkc-input"></select>
			</label>
			<p id="bkc-send-email-hint" class="bkc-muted"></p>
			<div id="bkc-send-email-empty" class="bkc-empty" hidden>
				<p><?php p($l->t('No recipient yet. Add one in the email settings.')); ?></p>
				<a class="bkc-btn bkc-btn--secondary" href="<?php echo htmlspecialchars(\OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('bookcheck.page.settings', ['section' => 'email']), ENT_QUOTES, 'UTF-8'); ?>"><?php p($l->t('Open email settings')); ?></a>
			</div>
			<div id="bkc-send-email-status" class="bkc-status" role="status" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary" id="bkc-send-email-submit"><?php p($l->t('Send')); ?></button>
		</div>
	</form>
</dialog>
