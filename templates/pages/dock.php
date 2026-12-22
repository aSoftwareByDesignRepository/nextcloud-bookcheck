<?php declare(strict_types=1); ?>
<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Library Dock')); ?></h2>
		</div>
		<div class="bkc-card__header-actions">
			<label class="bkc-field-inline">
				<span class="bkc-sr-only"><?php p($l->t('Dock')); ?></span>
				<select id="bkc-dock-select" class="bkc-input bkc-input-small"></select>
			</label>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-dock-scan"><?php p($l->t('Scan now')); ?></button>
			<?php if (!empty($_['isManager'])): ?>
				<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-dock-manager-toggle" aria-pressed="false"><?php p($l->t('Manager queue')); ?></button>
			<?php endif; ?>
		</div>
	</div>
	<div class="bkc-card__body">
		<div class="bkc-row bkc-row--wrap">
			<label class="bkc-field-inline">
				<span class="bkc-field-label"><?php p($l->t('Search')); ?></span>
				<input id="bkc-dock-search" class="bkc-input bkc-input-small" type="search" autocomplete="off">
			</label>
			<div class="bkc-mode-bar" id="bkc-dock-tabs" role="tablist" aria-label="<?php p($l->t('Dock status')); ?>">
				<button type="button" class="bkc-chip is-active" role="tab" aria-selected="true" data-status="all"><?php p($l->t('All')); ?></button>
				<button type="button" class="bkc-chip" role="tab" aria-selected="false" data-status="hold"><?php p($l->t('On hold')); ?></button>
				<button type="button" class="bkc-chip" role="tab" aria-selected="false" data-status="ready"><?php p($l->t('Ready')); ?></button>
				<button type="button" class="bkc-chip" role="tab" aria-selected="false" data-status="error"><?php p($l->t('Error')); ?></button>
				<button type="button" class="bkc-chip" role="tab" aria-selected="false" data-status="filed"><?php p($l->t('Filed')); ?></button>
			</div>
		</div>
		<div id="bkc-dock-status" class="bkc-status" role="status" aria-live="polite"></div>
		<div id="bkc-dock-empty" class="bkc-empty" hidden>
			<h3 id="bkc-dock-empty-title"><?php p($l->t('Nothing in the dock')); ?></h3>
			<p id="bkc-dock-empty-text"><?php p($l->t('Drop book files into the dock folder and scan, or set up a dock first.')); ?></p>
			<a class="bkc-btn bkc-btn--secondary" id="bkc-dock-empty-link" href="<?php echo htmlspecialchars(\OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('bookcheck.page.settings', ['section' => 'dock']), ENT_QUOTES, 'UTF-8'); ?>"><?php p($l->t('Open dock settings')); ?></a>
		</div>
		<div id="bkc-dock-error" class="bkc-empty" hidden>
			<h3><?php p($l->t('Could not load the dock')); ?></h3>
			<p id="bkc-dock-error-message"><?php p($l->t('Something went wrong. Try again.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-dock-retry"><?php p($l->t('Try again')); ?></button>
		</div>
		<div id="bkc-dock-items" class="bkc-list" role="list"></div>
	</div>
</section>

<dialog id="bkc-resolve-dialog" class="bkc-dialog" aria-labelledby="bkc-resolve-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-resolve-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-resolve-title"><?php p($l->t('Resolve duplicate')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text" id="bkc-resolve-book"></p>
			<fieldset class="bkc-fieldset">
				<legend class="bkc-field-label"><?php p($l->t('What should happen with this file?')); ?></legend>
				<label class="bkc-field-inline"><input type="radio" name="bkc-resolution" value="add_format" checked> <?php p($l->t('Add as another format of the matched book')); ?></label>
				<label class="bkc-field-inline"><input type="radio" name="bkc-resolution" value="keep_both"> <?php p($l->t('Keep both as separate books')); ?></label>
				<label class="bkc-field-inline"><input type="radio" name="bkc-resolution" value="open"> <?php p($l->t('Open the matched book')); ?></label>
				<label class="bkc-field-inline"><input type="radio" name="bkc-resolution" value="discard"> <?php p($l->t('Discard this dock item')); ?></label>
			</fieldset>
			<div id="bkc-resolve-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Apply')); ?></button>
		</div>
	</form>
</dialog>
