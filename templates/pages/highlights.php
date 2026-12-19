<?php declare(strict_types=1); ?>
<section class="bkc-card bkc-filter-panel" aria-labelledby="bkc-notes-filter-title">
	<header class="bkc-filter-panel__head">
		<h2 id="bkc-notes-filter-title"><?php p($l->t('Filter notes')); ?></h2>
		<p class="bkc-filter-panel__intro"><?php p($l->t('Narrow by book title, note text or kind.')); ?></p>
	</header>
	<div class="bkc-filter-panel__body">
		<form class="bkc-filter-panel__form" id="bkc-annotations-filter-form" role="search" aria-label="<?php p($l->t('Filter notes')); ?>" novalidate>
			<div class="bkc-filter-grid bkc-filter-grid--search" role="group" aria-label="<?php p($l->t('Filter options')); ?>">
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-annotations-filter"><?php p($l->t('Search')); ?></label>
					<div class="bkc-filter-field__control">
						<input id="bkc-annotations-filter" class="bkc-input" type="search" name="q" placeholder="<?php p($l->t('Filter by book or text')); ?>" autocomplete="off">
					</div>
				</div>
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-annotations-kind"><?php p($l->t('Kind')); ?></label>
					<div class="bkc-filter-field__control">
						<select id="bkc-annotations-kind" class="bkc-input" name="kind">
							<option value=""><?php p($l->t('All kinds')); ?></option>
							<option value="highlight"><?php p($l->t('Highlight')); ?></option>
							<option value="note"><?php p($l->t('Note')); ?></option>
							<option value="bookmark"><?php p($l->t('Bookmark')); ?></option>
						</select>
					</div>
				</div>
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-annotations-book"><?php p($l->t('Book')); ?></label>
					<div class="bkc-filter-field__control">
						<select id="bkc-annotations-book" class="bkc-input" name="bookId">
							<option value=""><?php p($l->t('All books')); ?></option>
						</select>
					</div>
				</div>
				<div class="bkc-filter-field bkc-filter-field--actions">
					<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Apply')); ?></button>
					<button type="reset" class="bkc-btn bkc-btn--secondary"><?php p($l->t('Clear')); ?></button>
				</div>
			</div>
		</form>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Highlights and notes')); ?></h2>
		</div>
		<div class="bkc-card__header-actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-import-clippings"><?php p($l->t('Import Kindle clippings')); ?></button>
		</div>
	</div>
	<div class="bkc-card__body">
	<div id="bkc-all-annotations-status" class="bkc-status" role="status" aria-live="polite"></div>
	<div id="bkc-all-annotations-loading" class="bkc-loading"><?php p($l->t('Loading notes…')); ?></div>
	<div id="bkc-all-annotations-empty" class="bkc-empty" hidden>
		<h3><?php p($l->t('No notes yet')); ?></h3>
		<p><?php p($l->t('Notes and highlights you save while reading will show up here.')); ?></p>
	</div>
	<div id="bkc-all-annotations-error" class="bkc-empty" hidden>
		<h3><?php p($l->t('Could not load notes')); ?></h3>
		<p id="bkc-all-annotations-error-message"><?php p($l->t('Something went wrong. Try again.')); ?></p>
		<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-all-annotations-retry"><?php p($l->t('Try again')); ?></button>
	</div>
	<div id="bkc-all-annotations-list" class="bkc-list" role="list"></div>
	</div>
</section>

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

<dialog id="bkc-clippings-dialog" class="bkc-dialog bkc-dialog--wide" aria-labelledby="bkc-clippings-title" aria-describedby="bkc-clippings-text">
	<form method="dialog" class="bkc-dialog__form" id="bkc-clippings-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-clippings-title"><?php p($l->t('Import Kindle clippings')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-clippings-text"><?php p($l->t('Choose the My Clippings.txt file from your Kindle. BookCheck matches the entries to your books, previews what will be imported, and never changes the file.')); ?></p>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('My Clippings.txt')); ?></span>
				<input id="bkc-clippings-file" class="bkc-input" type="file" accept=".txt,text/plain">
			</label>
			<label class="bkc-field-inline">
				<input id="bkc-clippings-reimport" type="checkbox">
				<span><?php p($l->t('Re-import clippings I deleted before')); ?></span>
			</label>
			<div class="bkc-row">
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-clippings-preview"><?php p($l->t('Preview')); ?></button>
				<button type="submit" class="bkc-btn bkc-btn--primary" id="bkc-clippings-commit" disabled><?php p($l->t('Import')); ?></button>
			</div>
			<div id="bkc-clippings-status" class="bkc-status" role="status" aria-live="polite"></div>
			<div id="bkc-clippings-preview-result" class="bkc-list"></div>
			<div id="bkc-clippings-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Close')); ?></button>
		</div>
	</form>
</dialog>
