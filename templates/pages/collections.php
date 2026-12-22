<?php declare(strict_types=1); ?>
<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Collections')); ?></h2>
			<p class="bkc-card__lead"><?php p($l->t('Group books the way you think about them. Shared collections show only what each person can already access.')); ?></p>
		</div>
		<div class="bkc-card__header-actions">
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-new-collection"><?php p($l->t('New collection')); ?></button>
		</div>
	</div>
	<div class="bkc-card__body">
		<div id="bkc-collections-status" class="bkc-status" role="status" aria-live="polite"></div>
		<div id="bkc-collections-loading" class="bkc-loading"><?php p($l->t('Loading collections…')); ?></div>
		<div id="bkc-collections-empty" class="bkc-empty" hidden>
			<h3><?php p($l->t('No collections yet')); ?></h3>
			<p><?php p($l->t('Create a shelf for a series, a course, or a reading list.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-new-collection-empty"><?php p($l->t('New collection')); ?></button>
		</div>
		<div id="bkc-collections-error" class="bkc-empty" hidden>
			<h3><?php p($l->t('Could not load collections')); ?></h3>
			<p id="bkc-collections-error-message"><?php p($l->t('Something went wrong. Try again.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collections-retry"><?php p($l->t('Try again')); ?></button>
		</div>
		<div id="bkc-collections-list" class="bkc-collection-grid"></div>
	</div>
</section>

<section class="bkc-card" id="bkc-collection-detail" hidden aria-labelledby="bkc-collection-name">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title" id="bkc-collection-name" tabindex="-1"></h2>
			<p class="bkc-card__lead" id="bkc-collection-description"></p>
			<div class="bkc-row" id="bkc-collection-badges"></div>
		</div>
		<div class="bkc-card__header-actions">
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-collection-add-books"><?php p($l->t('Add books')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collection-edit"><?php p($l->t('Edit')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collection-visibility"><?php p($l->t('Share')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collection-kobo" aria-pressed="false"><?php p($l->t('Sync to Kobo')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collection-transfer"><?php p($l->t('Transfer')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-collection-delete"><?php p($l->t('Delete')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collection-leave"><?php p($l->t('Leave')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collection-close"><?php p($l->t('Close')); ?></button>
		</div>
	</div>
	<div class="bkc-card__body">
		<h3 class="bkc-card__title"><?php p($l->t('Books')); ?></h3>
		<div id="bkc-collection-items-empty" class="bkc-empty" hidden>
			<p><?php p($l->t('No books in this collection yet. Add books from a book’s details page.')); ?></p>
		</div>
		<div id="bkc-collection-items" class="bkc-list"></div>

		<div id="bkc-collection-grants-section" hidden>
			<div class="bkc-list-head">
				<h3 class="bkc-list-head__title"><?php p($l->t('Shared with')); ?></h3>
				<div class="bkc-list-head__actions">
					<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-collection-add-grant"><?php p($l->t('Share with people or groups')); ?></button>
				</div>
			</div>
			<div id="bkc-collection-grants-disabled" class="bkc-muted" hidden><?php p($l->t('Collection sharing is turned off on this server.')); ?></div>
			<div id="bkc-collection-grants" class="bkc-list"></div>
		</div>
	</div>
</section>

<dialog id="bkc-collection-create-dialog" class="bkc-dialog" aria-labelledby="bkc-collection-create-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-collection-create-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-collection-create-title"><?php p($l->t('New collection')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Name')); ?></span>
				<input id="bkc-collection-new-name" name="name" class="bkc-input" type="text" required maxlength="255">
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Description (optional)')); ?></span>
				<textarea id="bkc-collection-new-description" name="description" class="bkc-input" rows="3" maxlength="2000"></textarea>
			</label>
			<div id="bkc-collection-create-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Create')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-collection-edit-dialog" class="bkc-dialog" aria-labelledby="bkc-collection-edit-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-collection-edit-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-collection-edit-title"><?php p($l->t('Edit collection')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Name')); ?></span>
				<input id="bkc-collection-edit-name" name="name" class="bkc-input" type="text" required maxlength="255">
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Description (optional)')); ?></span>
				<textarea id="bkc-collection-edit-description" name="description" class="bkc-input" rows="3" maxlength="2000"></textarea>
			</label>
			<div id="bkc-collection-edit-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-collection-grant-dialog" class="bkc-dialog" aria-labelledby="bkc-collection-grant-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-collection-grant-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-collection-grant-title"><?php p($l->t('Share collection')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<div class="bkc-field">
				<label class="bkc-field-label" for="bkc-grant-search"><?php p($l->t('Person or group')); ?></label>
				<input id="bkc-grant-search" class="bkc-input" type="text" role="combobox" aria-expanded="false" aria-controls="bkc-grant-results" aria-autocomplete="list" autocomplete="off">
				<div id="bkc-grant-results" class="bkc-picker__results" role="listbox" aria-label="<?php p($l->t('Search results')); ?>"></div>
				<div id="bkc-grant-selected" class="bkc-muted"></div>
			</div>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Role')); ?></span>
				<select id="bkc-grant-role" name="role" class="bkc-input">
					<option value="viewer"><?php p($l->t('Viewer — can see the shelf')); ?></option>
					<option value="curator"><?php p($l->t('Curator — can add and edit books')); ?></option>
				</select>
			</label>
			<div id="bkc-grant-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Share')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-collection-transfer-dialog" class="bkc-dialog" aria-labelledby="bkc-collection-transfer-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-collection-transfer-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-collection-transfer-title"><?php p($l->t('Transfer ownership')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('The new owner manages this collection. You lose owner rights immediately.')); ?></p>
			<div class="bkc-field">
				<label class="bkc-field-label" for="bkc-transfer-search"><?php p($l->t('New owner')); ?></label>
				<input id="bkc-transfer-search" class="bkc-input" type="text" role="combobox" aria-expanded="false" aria-controls="bkc-transfer-results" aria-autocomplete="list" autocomplete="off">
				<div id="bkc-transfer-results" class="bkc-picker__results" role="listbox" aria-label="<?php p($l->t('Search results')); ?>"></div>
				<div id="bkc-transfer-selected" class="bkc-muted"></div>
			</div>
			<div id="bkc-transfer-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--danger"><?php p($l->t('Transfer ownership')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-collection-delete-dialog" class="bkc-dialog" aria-labelledby="bkc-collection-delete-title">
	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-collection-delete-title"><?php p($l->t('Delete this collection?')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('The shelf and its sharing grants are removed. Books and files in Nextcloud are not deleted.')); ?></p>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-collection-delete-confirm"><?php p($l->t('Delete')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-collection-add-books-dialog" class="bkc-dialog bkc-dialog--wide" aria-labelledby="bkc-collection-add-books-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-collection-add-books-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-collection-add-books-title"><?php p($l->t('Add books to this collection')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('Only books you can access are listed. Adding a book shares its shelf entry, never the file.')); ?></p>
			<div id="bkc-collection-add-books-list" class="bkc-list" role="list"></div>
			<div id="bkc-collection-add-books-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary" id="bkc-collection-add-books-submit"><?php p($l->t('Add selected')); ?></button>
		</div>
	</form>
</dialog>
