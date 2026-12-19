<?php declare(strict_types=1); $isAppAdmin = !empty($_['isAppAdmin']); ?>
<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Book requests')); ?></h2>
			<p class="bkc-card__lead"><?php p($l->t('Ask for a book you are missing and follow its progress. Requests work without any external source: a moderator can fulfill one from your library.')); ?></p>
		</div>
		<div class="bkc-card__header-actions">
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-new-request"><?php p($l->t('New request')); ?></button>
		</div>
	</div>
</section>

<section class="bkc-card bkc-filter-panel" aria-labelledby="bkc-requests-filter-title">
	<header class="bkc-filter-panel__head">
		<h2 id="bkc-requests-filter-title"><?php p($l->t('Filter requests')); ?></h2>
		<p class="bkc-filter-panel__intro"><?php p($l->t('Choose a status and whose requests to show, then apply.')); ?></p>
	</header>
	<div class="bkc-filter-panel__body">
		<form class="bkc-filter-panel__form" id="bkc-requests-filter" role="search" aria-label="<?php p($l->t('Filter requests')); ?>">
			<div class="bkc-filter-grid">
				<label class="bkc-filter-field">
					<span class="bkc-filter-field__label"><?php p($l->t('Status')); ?></span>
					<select id="bkc-requests-state" class="bkc-input">
						<option value=""><?php p($l->t('All statuses')); ?></option>
					</select>
				</label>
				<?php if ($isAppAdmin): ?>
				<label class="bkc-filter-field">
					<span class="bkc-filter-field__label"><?php p($l->t('Who')); ?></span>
					<select id="bkc-requests-scope" class="bkc-input">
						<option value="mine"><?php p($l->t('My requests')); ?></option>
						<option value="all"><?php p($l->t('All requests')); ?></option>
					</select>
				</label>
				<?php endif; ?>
				<div class="bkc-filter-field bkc-filter-field--actions">
					<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Apply')); ?></button>
					<button type="reset" class="bkc-btn bkc-btn--secondary"><?php p($l->t('Clear')); ?></button>
				</div>
			</div>
		</form>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__body">
		<div id="bkc-requests-status" class="bkc-status" role="status" aria-live="polite" tabindex="-1"></div>
		<div id="bkc-requests-loading" class="bkc-loading"><?php p($l->t('Loading requests…')); ?></div>
		<div id="bkc-requests-empty" class="bkc-empty-state" hidden>
			<h3 class="bkc-empty-state__title"><?php p($l->t('No requests yet')); ?></h3>
			<p class="bkc-empty-state__text"><?php p($l->t('When you ask for a book, it shows up here with its progress.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-new-request-empty"><?php p($l->t('New request')); ?></button>
		</div>
		<div id="bkc-requests-error" class="bkc-empty" hidden>
			<h3><?php p($l->t('Could not load requests')); ?></h3>
			<p id="bkc-requests-error-message"><?php p($l->t('Something went wrong. Try again.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-requests-retry"><?php p($l->t('Try again')); ?></button>
		</div>
		<div id="bkc-requests-list" class="bkc-list" role="list"></div>
	</div>
</section>

<dialog id="bkc-request-create-dialog" class="bkc-dialog" aria-labelledby="bkc-request-create-title" aria-describedby="bkc-request-create-text">
	<form method="dialog" class="bkc-dialog__form" id="bkc-request-create-form" novalidate>
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-request-create-title"><?php p($l->t('New book request')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-request-create-text"><?php p($l->t('Only the title is required. More details help a moderator find the right edition.')); ?></p>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Title')); ?></span>
				<input id="bkc-request-title" name="title" class="bkc-input" type="text" required maxlength="255" autocomplete="off">
				<span class="bkc-field-error" id="bkc-request-title-error" aria-live="polite"></span>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Author (optional)')); ?></span>
				<input id="bkc-request-author" name="author" class="bkc-input" type="text" maxlength="255" autocomplete="off">
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('ISBN or ASIN (optional)')); ?></span>
				<input id="bkc-request-isbn" name="isbn" class="bkc-input" type="text" maxlength="32" autocomplete="off" inputmode="numeric">
			</label>
			<div class="bkc-row">
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Format')); ?></span>
					<select id="bkc-request-medium" name="medium" class="bkc-input">
						<option value="ebook"><?php p($l->t('E-book')); ?></option>
						<option value="audiobook"><?php p($l->t('Audiobook')); ?></option>
					</select>
				</label>
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Language')); ?></span>
					<input id="bkc-request-language" name="language" class="bkc-input bkc-input-small" type="text" maxlength="16" value="en" autocomplete="off">
				</label>
			</div>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Note (optional)')); ?></span>
				<textarea id="bkc-request-note" name="note" class="bkc-input" rows="3" maxlength="2000"></textarea>
			</label>
			<div id="bkc-request-create-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Send request')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-request-confirm-dialog" class="bkc-dialog" aria-labelledby="bkc-request-confirm-title" aria-describedby="bkc-request-confirm-text">
	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-request-confirm-title"><?php p($l->t('Please confirm')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-request-confirm-text"></p>
			<div id="bkc-request-confirm-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-request-confirm-ok"><?php p($l->t('Confirm')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-request-fulfill-dialog" class="bkc-dialog" aria-labelledby="bkc-request-fulfill-title" aria-describedby="bkc-request-fulfill-text">
	<form method="dialog" class="bkc-dialog__form" id="bkc-request-fulfill-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-request-fulfill-title"><?php p($l->t('Fulfill this request')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-request-fulfill-text"><?php p($l->t('Choose the book in your library that fulfills this request. The request closes as available.')); ?></p>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Book')); ?></span>
				<select id="bkc-request-fulfill-book" class="bkc-input"></select>
			</label>
			<div id="bkc-request-fulfill-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Mark as available')); ?></button>
		</div>
	</form>
</dialog>
