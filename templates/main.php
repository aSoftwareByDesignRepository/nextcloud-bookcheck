<?php
declare(strict_types=1);

/**
 * BookCheck page shell.
 * Shared component: apps/_shared/check-shell (synced page-start/page-end).
 *
 * @var array $_ @var \OCP\IL10N $l
 */

$pageTemplate = (string)($_['pageTemplate'] ?? 'library');
?>
<?php include __DIR__ . '/common/page-start.php'; ?>
<?php
$pageFile = __DIR__ . '/pages/' . basename($pageTemplate) . '.php';
if (is_file($pageFile)) {
	include $pageFile;
} else {
	?>
	<section class="bkc-card">
		<h2 class="bkc-card__title"><?php p($l->t('Page not found')); ?></h2>
		<p class="bkc-muted"><?php p($l->t('This page is not available.')); ?></p>
	</section>
	<?php
}
?>
<?php include __DIR__ . '/common/page-end.php'; ?>
