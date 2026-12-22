<?php declare(strict_types=1); ?>
<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Your library')); ?></h2>
			<p class="bkc-card__lead"><?php p($l->t('Choose a folder in your Nextcloud Files to index your books. BookCheck never copies your files as a new master.')); ?></p>
		</div>
		<div class="bkc-card__header-actions">
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-add-library"><?php p($l->t('Choose library folder')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-upload-files"><?php p($l->t('Upload books')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-upload-folder"><?php p($l->t('Upload folder')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-scan-library"><?php p($l->t('Scan all')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-calibre-open"><?php p($l->t('Import Calibre library')); ?></button>
			<input id="bkc-upload-input" type="file" multiple hidden accept=".epub,.kepub,.mobi,.azw,.azw3,.fb2,.pdf,.djvu,.cbz,.cbr,.cb7,.txt,.rtf">
			<input id="bkc-upload-folder-input" type="file" webkitdirectory directory multiple hidden>
		</div>
	</div>
	<div class="bkc-card__body">
		<div class="bkc-row bkc-row--wrap">
			<label class="bkc-switch-field"><input id="bkc-upload-review" type="checkbox"><span><?php p($l->t('Review in dock first')); ?></span></label>
			<label class="bkc-field-inline" id="bkc-upload-dock-field" hidden>
				<span class="bkc-field-label"><?php p($l->t('Dock')); ?></span>
				<select id="bkc-upload-dock" class="bkc-input bkc-input-small"></select>
			</label>
		</div>
		<div id="bkc-upload-status" class="bkc-status" role="status" aria-live="polite" tabindex="-1"></div>
		<div id="bkc-upload-results" class="bkc-list"></div>
	</div>
</section>

<section class="bkc-card bkc-filter-panel" aria-labelledby="bkc-books-filter-title">
	<header class="bkc-filter-panel__head">
		<h2 id="bkc-books-filter-title"><?php p($l->t('Filter books')); ?></h2>
		<p class="bkc-filter-panel__intro"><?php p($l->t('Narrow the list by text, author, format or reading status, then apply.')); ?></p>
	</header>
	<div class="bkc-filter-panel__body">
		<form class="bkc-filter-panel__form" id="bkc-books-filter" role="search" aria-label="<?php p($l->t('Filter books')); ?>" novalidate>
			<div class="bkc-filter-grid" role="group" aria-label="<?php p($l->t('Filter options')); ?>">
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-book-search"><?php p($l->t('Search')); ?></label>
					<div class="bkc-filter-field__control">
						<input id="bkc-book-search" class="bkc-input" type="search" name="q" placeholder="<?php p($l->t('Search by title or author')); ?>" autocomplete="off">
					</div>
				</div>
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-filter-author"><?php p($l->t('Author')); ?></label>
					<div class="bkc-filter-field__control">
						<select id="bkc-filter-author" class="bkc-input" name="author">
							<option value=""><?php p($l->t('All authors')); ?></option>
						</select>
					</div>
				</div>
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-filter-format"><?php p($l->t('Format')); ?></label>
					<div class="bkc-filter-field__control">
						<select id="bkc-filter-format" class="bkc-input" name="format">
							<option value=""><?php p($l->t('All formats')); ?></option>
						</select>
					</div>
				</div>
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-filter-status"><?php p($l->t('Reading status')); ?></label>
					<div class="bkc-filter-field__control">
						<select id="bkc-filter-status" class="bkc-input" name="status">
							<option value=""><?php p($l->t('All statuses')); ?></option>
						</select>
					</div>
				</div>
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-filter-series"><?php p($l->t('Series')); ?></label>
					<div class="bkc-filter-field__control">
						<select id="bkc-filter-series" class="bkc-input" name="series">
							<option value=""><?php p($l->t('All series')); ?></option>
						</select>
					</div>
				</div>
				<div class="bkc-filter-field">
					<label class="bkc-filter-field__label" for="bkc-filter-saved"><?php p($l->t('Saved filter')); ?></label>
					<div class="bkc-filter-field__control">
						<select id="bkc-filter-saved" class="bkc-input" name="savedFilter">
							<option value=""><?php p($l->t('No saved filter')); ?></option>
						</select>
					</div>
				</div>
				<div class="bkc-filter-field bkc-filter-field--actions">
					<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Apply')); ?></button>
					<button type="reset" class="bkc-btn bkc-btn--secondary"><?php p($l->t('Clear')); ?></button>
				</div>
			</div>
			<div class="bkc-filter-options">
				<label class="bkc-check" for="bkc-show-hidden">
					<input id="bkc-show-hidden" type="checkbox" name="showHidden" value="1">
					<span><?php p($l->t('Show removed books')); ?></span>
				</label>
				<label class="bkc-check" for="bkc-attention">
					<input id="bkc-attention" type="checkbox" name="attention" value="1">
					<span><?php p($l->t('Needs attention (metadata problems)')); ?></span>
				</label>
				<div class="bkc-filter-options__saved">
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-save-filter"><?php p($l->t('Save current filter')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-find-duplicates"><?php p($l->t('Find duplicates')); ?></button>
					<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-delete-filter" hidden><?php p($l->t('Delete saved filter')); ?></button>
				</div>
			</div>
		</form>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__body">
		<div class="bkc-list-head">
			<h2 class="bkc-list-head__title"><?php p($l->t('Books')); ?></h2>
			<span class="bkc-list-head__count" id="bkc-books-count"></span>
			<div class="bkc-list-head__actions">
				<label class="bkc-field-inline" for="bkc-select-all">
					<input id="bkc-select-all" type="checkbox">
					<span><?php p($l->t('Select all')); ?></span>
				</label>
			</div>
		</div>
		<div id="bkc-bulk-bar" class="bkc-bulk-bar" hidden>
			<span class="bkc-bulk-bar__count" id="bkc-bulk-count" aria-live="polite"></span>
			<div class="bkc-row">
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-bulk-add-collection"><?php p($l->t('Add to collection')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-bulk-rescan"><?php p($l->t('Rescan metadata')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-bulk-edit-metadata"><?php p($l->t('Edit metadata')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-bulk-hide"><?php p($l->t('Remove from BookCheck')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-bulk-restore"><?php p($l->t('Restore')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-bulk-clear"><?php p($l->t('Clear selection')); ?></button>
			</div>
		</div>
		<div id="bkc-library-status" class="bkc-status" role="status" aria-live="polite" tabindex="-1"></div>
		<div id="bkc-books-loading" class="bkc-loading"><?php p($l->t('Loading books…')); ?></div>
		<div id="bkc-books-empty" class="bkc-empty-state" hidden>
			<h3 class="bkc-empty-state__title"><?php p($l->t('No books yet')); ?></h3>
			<p class="bkc-empty-state__text"><?php p($l->t('Choose a library folder that contains EPUB, PDF, or comic files. BookCheck will index the files you already have access to.')); ?></p>
		</div>
		<div id="bkc-books-error" class="bkc-empty" hidden>
			<h3><?php p($l->t('Could not load books')); ?></h3>
			<p id="bkc-books-error-message"><?php p($l->t('Something went wrong. Your files are safe.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-books-retry"><?php p($l->t('Try again')); ?></button>
		</div>
		<div id="bkc-books-list" class="bkc-book-grid" role="list" aria-label="<?php p($l->t('Books')); ?>"></div>
		<div class="bkc-row bkc-row--end">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-books-more" hidden><?php p($l->t('Load more books')); ?></button>
		</div>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Library folders')); ?></h2>
		</div>
	</div>
	<div class="bkc-card__body">
		<div id="bkc-libraries-list" class="bkc-list"></div>
	</div>
</section>

<dialog id="bkc-add-library-dialog" class="bkc-dialog" aria-labelledby="bkc-add-library-title" aria-describedby="bkc-add-library-text">
	<form method="dialog" class="bkc-dialog__form" id="bkc-add-library-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-add-library-title"><?php p($l->t('Add a library folder')); ?></h2>
			<button type="button" class="bkc-dialog__close" id="bkc-add-library-close" aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-add-library-text"><?php p($l->t('Pick a folder from your Nextcloud Files. BookCheck indexes the books inside it and keeps your files exactly where they are.')); ?></p>
			<div class="bkc-field">
				<span class="bkc-field-label" id="bkc-library-folder-label"><?php p($l->t('Library folder')); ?></span>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-pick-folder" aria-describedby="bkc-picked-folder bkc-library-path-error"><?php p($l->t('Choose folder')); ?></button>
				<p class="bkc-muted" id="bkc-picked-folder"><?php p($l->t('No folder chosen yet.')); ?></p>
				<span class="bkc-field-error" id="bkc-library-path-error" aria-live="polite"></span>
			</div>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Name (optional)')); ?></span>
				<input id="bkc-library-name" name="name" class="bkc-input" type="text" placeholder="<?php p($l->t('My books')); ?>" autocomplete="off">
			</label>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-add-library-cancel"><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Add library')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-save-filter-dialog" class="bkc-dialog" aria-labelledby="bkc-save-filter-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-save-filter-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-save-filter-title"><?php p($l->t('Save current filter')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Name')); ?></span>
				<input id="bkc-save-filter-name" name="name" class="bkc-input" type="text" required maxlength="255" placeholder="<?php p($l->t('e.g. Unread sci-fi')); ?>">
			</label>
			<div id="bkc-save-filter-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save filter')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-remove-library-dialog" class="bkc-dialog" aria-labelledby="bkc-remove-library-title">	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-remove-library-title"><?php p($l->t('Remove library?')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-remove-library-text"><?php p($l->t('BookCheck stops indexing this folder. Your files in Nextcloud are not deleted.')); ?></p>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep library')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-remove-library-confirm"><?php p($l->t('Remove library')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-bulk-collection-dialog" class="bkc-dialog" aria-labelledby="bkc-bulk-collection-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-bulk-collection-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-bulk-collection-title"><?php p($l->t('Add to collection')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Collection')); ?></span>
				<select id="bkc-bulk-collection-select" class="bkc-input"></select>
			</label>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Add')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-bulk-hide-dialog" class="bkc-dialog" aria-labelledby="bkc-bulk-hide-title">
	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-bulk-hide-title"><?php p($l->t('Remove from BookCheck?')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('The books leave your BookCheck library. Your files in Nextcloud are not deleted, and a later scan can add them back.')); ?></p>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep books')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-bulk-hide-confirm"><?php p($l->t('Remove')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-bulk-edit-dialog" class="bkc-dialog bkc-dialog--wide" aria-labelledby="bkc-bulk-edit-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-bulk-edit-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-bulk-edit-title"><?php p($l->t('Edit metadata')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('Apply changes to every selected book. Leave a field empty to keep it unchanged.')); ?></p>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Reading status')); ?></span>
				<select id="bkc-edit-status" class="bkc-input">
					<option value=""><?php p($l->t('Keep unchanged')); ?></option>
				</select>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Add author')); ?></span>
				<input id="bkc-edit-add-author" class="bkc-input" type="text" maxlength="255" autocomplete="off">
			</label>
			<div class="bkc-row">
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Author to replace')); ?></span>
					<input id="bkc-edit-author-from" class="bkc-input" type="text" maxlength="255" autocomplete="off">
				</label>
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('New author')); ?></span>
					<input id="bkc-edit-author-to" class="bkc-input" type="text" maxlength="255" autocomplete="off">
				</label>
			</div>
			<div class="bkc-row">
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Find in title')); ?></span>
					<input id="bkc-edit-title-find" class="bkc-input" type="text" maxlength="255" autocomplete="off">
				</label>
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Replace in title')); ?></span>
					<input id="bkc-edit-title-replace" class="bkc-input" type="text" maxlength="255" autocomplete="off">
				</label>
			</div>
			<div id="bkc-bulk-edit-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Apply')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-duplicates-dialog" class="bkc-dialog bkc-dialog--wide" aria-labelledby="bkc-duplicates-title">
	<div class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-duplicates-title"><?php p($l->t('Possible duplicates')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('Records that look like the same book or edition. Check the evidence, open them to compare, or merge them into one record. Your files are never deleted.')); ?></p>
			<div id="bkc-duplicates-status" class="bkc-status" role="status" aria-live="polite"></div>
			<div id="bkc-duplicates-loading" class="bkc-loading"><?php p($l->t('Looking for duplicates…')); ?></div>
			<div id="bkc-duplicates-empty" class="bkc-empty-state" hidden>
				<h3 class="bkc-empty-state__title"><?php p($l->t('No possible duplicates found')); ?></h3>
				<p class="bkc-empty-state__text"><?php p($l->t('Every book in your library has a distinct title and author.')); ?></p>
			</div>
			<div id="bkc-duplicates-list" class="bkc-list"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Close')); ?></button>
		</div>
	</div>
</dialog>

<dialog id="bkc-merge-dialog" class="bkc-dialog bkc-dialog--wide" aria-labelledby="bkc-merge-title" aria-describedby="bkc-merge-text">
	<form method="dialog" class="bkc-dialog__form" id="bkc-merge-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-merge-title"><?php p($l->t('Merge duplicate records')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-merge-text"><?php p($l->t('Choose the record to keep. Formats, notes, reading progress, sessions and collection entries from the other records move into it, then the other records are removed from BookCheck. Your files in Nextcloud are never deleted.')); ?></p>
			<fieldset class="bkc-field bkc-merge-fieldset">
				<legend class="bkc-field-label"><?php p($l->t('Keep this record')); ?></legend>
				<div id="bkc-merge-choices" class="bkc-merge-choices" role="radiogroup"></div>
			</fieldset>
			<div id="bkc-merge-preview" class="bkc-merge-preview" role="status" aria-live="polite"></div>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Type MERGE to confirm')); ?></span>
				<input id="bkc-merge-confirm" class="bkc-input" type="text" autocomplete="off" spellcheck="false" placeholder="MERGE" aria-describedby="bkc-merge-error">
				<span id="bkc-merge-error" class="bkc-field-error" aria-live="polite"></span>
			</label>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--danger" id="bkc-merge-submit"><?php p($l->t('Merge records')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-calibre-dialog" class="bkc-dialog" aria-labelledby="bkc-calibre-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-calibre-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-calibre-title"><?php p($l->t('Import a Calibre library')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-muted"><?php p($l->t('BookCheck only reads the Calibre folder and copies books into your library. Nothing in the Calibre library is changed, moved or deleted.')); ?></p>
			<div class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Calibre library folder')); ?></span>
				<div class="bkc-row">
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-calibre-pick"><?php p($l->t('Choose folder')); ?></button>
					<span id="bkc-calibre-folder" class="bkc-muted"><?php p($l->t('No folder chosen')); ?></span>
				</div>
			</div>
			<label class="bkc-field"><span class="bkc-field-label"><?php p($l->t('Import into library')); ?></span>
				<select id="bkc-calibre-library" class="bkc-input"></select>
			</label>
			<div class="bkc-row">
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-calibre-preview"><?php p($l->t('Preview')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-calibre-start" disabled><?php p($l->t('Start import')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-calibre-continue" hidden><?php p($l->t('Continue import')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-calibre-cancel" hidden><?php p($l->t('Cancel import')); ?></button>
			</div>
			<div id="bkc-calibre-status" class="bkc-status" role="status" aria-live="polite"></div>
			<div id="bkc-calibre-report" class="bkc-list"></div>
		</div>
	</form>
</dialog>
