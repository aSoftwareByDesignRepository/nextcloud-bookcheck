<?php
/**
 * FM-20 public story-guide snapshot. Guest surface: no login, no scripts,
 * no book content, no user identity. Token-bearing URL is never rendered.
 *
 * @var array $_ @var \OCP\IL10N $l
 */
style('bookcheck', 'app');
$guide = is_array($_['guide'] ?? null) ? $_['guide'] : [];
$title = (string)($_['title'] ?? '');
$authors = is_array($_['authors'] ?? null) ? $_['authors'] : [];
$expiresAt = (int)($_['expiresAt'] ?? 0);
$percent = (float)($guide['percent'] ?? 0);
$groups = [
	'characters' => $l->t('Characters'),
	'places' => $l->t('Places'),
	'terms' => $l->t('Terms'),
];
?>
<div id="app-content" class="bkc-app bkc-guest">
	<main id="bkc-main-content" class="bkc-main bkc-main--guest">
		<article class="bkc-card bkc-guide-share" aria-labelledby="bkc-guide-title">
			<p class="bkc-muted"><?php p($l->t('Shared story guide')); ?></p>
			<h1 id="bkc-guide-title" class="bkc-card__title"><?php p($title); ?></h1>
			<?php if ($authors !== []): ?>
				<p class="bkc-muted"><?php p(implode(', ', array_map('strval', $authors))); ?></p>
			<?php endif; ?>
			<p class="bkc-muted"><?php p($l->t('A read-only snapshot up to %s%% of the book. It contains short summaries and notes, not the book text.', [(string)round($percent)])); ?></p>
			<?php foreach ($groups as $key => $label): ?>
				<?php if (($guide[$key] ?? []) !== []): ?>
					<section class="bkc-guide-share__section" aria-labelledby="bkc-guide-<?php p($key); ?>">
						<h2 id="bkc-guide-<?php p($key); ?>" class="bkc-card__title"><?php p($label); ?></h2>
						<dl class="bkc-guide-share__list">
							<?php foreach ($guide[$key] as $entry): ?>
								<dt><?php p((string)($entry['name'] ?? '')); ?></dt>
								<dd><?php p((string)($entry['description'] ?? '')); ?></dd>
							<?php endforeach; ?>
						</dl>
					</section>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php if (($guide['relationships'] ?? []) !== []): ?>
				<section class="bkc-guide-share__section" aria-labelledby="bkc-guide-relationships">
					<h2 id="bkc-guide-relationships" class="bkc-card__title"><?php p($l->t('Relationships')); ?></h2>
					<ul class="bkc-guide-share__list">
						<?php foreach ($guide['relationships'] as $relation): ?>
							<li><?php p((string)($relation['from'] ?? '') . ' – ' . (string)($relation['to'] ?? '') . ': ' . (string)($relation['description'] ?? '')); ?></li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>
			<?php if (($guide['chapterSummaries'] ?? []) !== []): ?>
				<section class="bkc-guide-share__section" aria-labelledby="bkc-guide-chapters">
					<h2 id="bkc-guide-chapters" class="bkc-card__title"><?php p($l->t('Chapter summaries')); ?></h2>
					<ol class="bkc-guide-share__list">
						<?php foreach ($guide['chapterSummaries'] as $summary): ?>
							<li><?php p((string)($summary['summary'] ?? '')); ?></li>
						<?php endforeach; ?>
					</ol>
				</section>
			<?php endif; ?>
			<?php if (($guide['chapterFacts'] ?? []) !== []): ?>
				<section class="bkc-guide-share__section" aria-labelledby="bkc-guide-facts">
					<h2 id="bkc-guide-facts" class="bkc-card__title"><?php p($l->t('What changed')); ?></h2>
					<?php foreach ($guide['chapterFacts'] as $entry): ?>
						<?php if (($entry['facts'] ?? []) !== []): ?>
							<ul class="bkc-guide-share__list">
								<?php foreach ($entry['facts'] as $fact): ?>
									<li><?php p((string)$fact); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					<?php endforeach; ?>
				</section>
			<?php endif; ?>
			<footer class="bkc-guide-share__footer">
				<p class="bkc-muted"><?php p($l->t('Shared by a BookCheck reader. No account or reader identity is shown.')); ?></p>
				<p class="bkc-muted"><?php p($l->t('This guide is copyrighted with the book. Do not redistribute it.')); ?></p>
				<?php if ($expiresAt > 0): ?>
					<p class="bkc-muted"><?php p($l->t('This link expires on %s.', [date('Y-m-d', $expiresAt)])); ?></p>
				<?php endif; ?>
			</footer>
		</article>
	</main>
</div>
