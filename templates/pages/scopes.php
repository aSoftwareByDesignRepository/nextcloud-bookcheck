<?php declare(strict_types=1); ?>
<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Smart scopes')); ?></h2>
			<p class="bkc-card__lead"><?php p($l->t('A smart scope is a saved filter that stays live: new books that match appear automatically.')); ?></p>
		</div>
		<div class="bkc-card__header-actions">
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-new-scope"><?php p($l->t('New smart scope')); ?></button>
		</div>
	</div>
	<div class="bkc-card__body">
		<div id="bkc-scopes-status" class="bkc-status" role="status" aria-live="polite" tabindex="-1"></div>
		<div id="bkc-scopes-loading" class="bkc-loading"><?php p($l->t('Loading smart scopes…')); ?></div>
		<div id="bkc-scopes-empty" class="bkc-empty-state" hidden>
			<h3 class="bkc-empty-state__title"><?php p($l->t('No smart scopes yet')); ?></h3>
			<p class="bkc-empty-state__text"><?php p($l->t('Create one to keep a shelf like “unread science fiction” or “finished this year” up to date.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-new-scope-empty"><?php p($l->t('New smart scope')); ?></button>
		</div>
		<div id="bkc-scopes-error" class="bkc-empty" hidden>
			<h3><?php p($l->t('Could not load smart scopes')); ?></h3>
			<p id="bkc-scopes-error-message"><?php p($l->t('Something went wrong. Try again.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-scopes-retry"><?php p($l->t('Try again')); ?></button>
		</div>
		<div id="bkc-scopes-list" class="bkc-list" role="list"></div>
	</div>
</section>

<dialog id="bkc-scope-dialog" class="bkc-dialog bkc-dialog--wide" aria-labelledby="bkc-scope-dialog-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-scope-form" novalidate>
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-scope-dialog-title"><?php p($l->t('New smart scope')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Name')); ?></span>
				<input id="bkc-scope-name" class="bkc-input" type="text" required maxlength="255" autocomplete="off">
				<span class="bkc-field-error" id="bkc-scope-name-error" aria-live="polite"></span>
			</label>
			<div class="bkc-row">
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Books must match')); ?></span>
					<select id="bkc-scope-match" class="bkc-input">
						<option value="all"><?php p($l->t('All groups')); ?></option>
						<option value="any"><?php p($l->t('Any group')); ?></option>
					</select>
				</label>
			</div>
			<div id="bkc-scope-groups" class="bkc-scope-groups"></div>
			<div class="bkc-row">
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-scope-add-group"><?php p($l->t('Add group')); ?></button>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-scope-preview"><?php p($l->t('Preview')); ?></button>
			</div>
			<div id="bkc-scope-preview-result" class="bkc-scope-preview" role="status" aria-live="polite"></div>
			<div id="bkc-scope-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save smart scope')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-scope-delete-dialog" class="bkc-dialog" aria-labelledby="bkc-scope-delete-title" aria-describedby="bkc-scope-delete-text">
	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-scope-delete-title"><?php p($l->t('Delete this smart scope?')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-scope-delete-text"><?php p($l->t('The saved filter is removed. Your books are not touched.')); ?></p>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-scope-delete-confirm"><?php p($l->t('Delete')); ?></button>
		</div>
	</form>
</dialog>
