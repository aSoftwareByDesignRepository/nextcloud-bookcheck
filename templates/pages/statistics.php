<?php declare(strict_types=1); ?>
<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Reading over time')); ?></h2>
		</div>
	</div>
	<div class="bkc-card__body">
		<div id="bkc-stats-status" class="bkc-status" role="status" aria-live="polite"></div>
		<div id="bkc-stats-loading" class="bkc-loading"><?php p($l->t('Loading statistics…')); ?></div>
		<div id="bkc-stats-error" class="bkc-empty" hidden>
			<h3><?php p($l->t('Could not load statistics')); ?></h3>
			<p id="bkc-stats-error-message"><?php p($l->t('Something went wrong. Try again.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-stats-retry"><?php p($l->t('Try again')); ?></button>
		</div>
		<div id="bkc-stats-summary">
			<div class="bkc-stat-strip" id="bkc-stat-cards"></div>
			<h3 class="bkc-card__title"><?php p($l->t('Last 12 months')); ?></h3>
			<div class="bkc-heatmap" id="bkc-heatmap" aria-hidden="true"></div>
			<table class="bkc-table bkc-table--cards" id="bkc-heatmap-table">
				<caption class="bkc-muted"><?php p($l->t('Reading activity per month (table view)')); ?></caption>
				<thead>
					<tr>
						<th scope="col"><?php p($l->t('Month')); ?></th>
						<th scope="col"><?php p($l->t('Time read')); ?></th>
						<th scope="col"><?php p($l->t('Days with reading')); ?></th>
					</tr>
				</thead>
				<tbody id="bkc-heatmap-table-body"></tbody>
			</table>
			<p class="bkc-muted" id="bkc-rhythm"></p>
		</div>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Goals')); ?></h2>
		</div>
	</div>
	<div class="bkc-card__body">
		<form id="bkc-goals-form" class="bkc-form">
			<div class="bkc-row">
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Minutes per day')); ?></span>
					<input id="bkc-goal-minutes" class="bkc-input bkc-input-small" type="number" min="0" max="1440" inputmode="numeric">
				</label>
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Pages per day')); ?></span>
					<input id="bkc-goal-pages" class="bkc-input bkc-input-small" type="number" min="0" max="10000" inputmode="numeric">
				</label>
				<label class="bkc-field-inline">
					<span class="bkc-field-label"><?php p($l->t('Books per year')); ?></span>
					<input id="bkc-goal-books" class="bkc-input bkc-input-small" type="number" min="0" max="10000" inputmode="numeric">
				</label>
				<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save goals')); ?></button>
			</div>
			<div id="bkc-goals-status" class="bkc-status" role="status" aria-live="polite"></div>
		</form>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title" id="bkc-log-heading" tabindex="-1"><?php p($l->t('Reading log')); ?></h2>
		</div>
		<div class="bkc-card__header-actions">
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-add-session"><?php p($l->t('Add session')); ?></button>
			<label class="bkc-field-inline">
				<span class="bkc-sr-only"><?php p($l->t('Export format')); ?></span>
				<select id="bkc-log-export-format" class="bkc-input bkc-input-small">
					<option value="csv">CSV</option>
					<option value="json">JSON</option>
				</select>
			</label>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-export-log"><?php p($l->t('Export')); ?></button>
		</div>
	</div>
	<div class="bkc-card__body">
		<div id="bkc-log-empty" class="bkc-empty" hidden>
			<h3><?php p($l->t('No reading sessions yet')); ?></h3>
			<p><?php p($l->t('Time you spend reading is logged here automatically. You can also add a session by hand.')); ?></p>
			<button type="button" class="bkc-btn bkc-btn--primary" id="bkc-log-empty-cta"><?php p($l->t('Add your first session')); ?></button>
		</div>
		<div id="bkc-log-list" class="bkc-list" role="list"></div>
	</div>
</section>

<section class="bkc-card">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<h2 class="bkc-card__title"><?php p($l->t('Year in review')) ?></h2>
		</div>
		<div class="bkc-card__header-actions">
			<label class="bkc-field-inline">
				<span class="bkc-sr-only"><?php p($l->t('Year')); ?></span>
				<input id="bkc-review-year" class="bkc-input bkc-input-small" type="number" min="1970" max="3000" inputmode="numeric">
			</label>
			<button type="button" class="bkc-btn bkc-btn--secondary" id="bkc-review-load"><?php p($l->t('Show')); ?></button>
		</div>
	</div>
	<div class="bkc-card__body">
		<div id="bkc-review-result" class="bkc-list"></div>
	</div>
</section>

<dialog id="bkc-session-dialog" class="bkc-dialog" aria-labelledby="bkc-session-title">
	<form method="dialog" class="bkc-dialog__form" id="bkc-session-form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-session-title"><?php p($l->t('Add reading session')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Book')); ?></span>
				<select id="bkc-session-book" name="bookId" class="bkc-input"></select>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Started')); ?></span>
				<input id="bkc-session-started" name="startedAt" class="bkc-input" type="datetime-local" required>
			</label>
			<label class="bkc-field">
				<span class="bkc-field-label"><?php p($l->t('Minutes')); ?></span>
				<input id="bkc-session-minutes" name="seconds" class="bkc-input" type="number" min="1" max="1440" inputmode="numeric" required>
			</label>
			<div id="bkc-session-error" class="bkc-field-error" aria-live="polite"></div>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Cancel')); ?></button>
			<button type="submit" class="bkc-btn bkc-btn--primary"><?php p($l->t('Save session')); ?></button>
		</div>
	</form>
</dialog>

<dialog id="bkc-delete-session-dialog" class="bkc-dialog" aria-labelledby="bkc-delete-session-title">
	<form method="dialog" class="bkc-dialog__form">
		<div class="bkc-dialog__head">
			<h2 class="bkc-dialog__title" id="bkc-delete-session-title"><?php p($l->t('Delete this session?')); ?></h2>
			<button type="button" class="bkc-dialog__close" data-bkc-close aria-label="<?php p($l->t('Close')); ?>">&times;</button>
		</div>
		<div class="bkc-dialog__body">
			<p class="bkc-dialog__text"><?php p($l->t('The session is removed from your reading log and statistics.')); ?></p>
		</div>
		<div class="bkc-dialog__actions">
			<button type="button" class="bkc-btn bkc-btn--secondary" data-bkc-close><?php p($l->t('Keep')); ?></button>
			<button type="button" class="bkc-btn bkc-btn--danger" id="bkc-delete-session-confirm"><?php p($l->t('Delete')); ?></button>
		</div>
	</form>
</dialog>
