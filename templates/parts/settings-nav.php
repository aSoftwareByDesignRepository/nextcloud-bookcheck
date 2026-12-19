<?php
/**
 * In-page settings sub-navigation (family pattern: BudgetCheck/DeskCheck
 * parity). The sidebar collapses below 1024 px, so topics must also be
 * reachable inside the page. Labels and URLs come from PageController.
 *
 * @var array $_ @var \OCP\IL10N $l
 */
$bkcNavLabels = (array)($_['settingsSectionLabels'] ?? []);
$bkcNavUrls = (array)(($_['urls']['settingsSections'] ?? []) ?: []);
$bkcRequested = (string)($_['settingsSection'] ?? '');
if ($bkcNavLabels === []) {
	return;
}
?>
<nav class="bkc-settings-nav" aria-label="<?php p($l->t('Settings pages')); ?>">
	<?php foreach ($bkcNavLabels as $sectionId => $sectionLabel):
		$sectionId = (string)$sectionId;
		$href = (string)($bkcNavUrls[$sectionId] ?? '');
		if ($href === '' || $href === '#') {
			continue;
		}
		$active = $bkcRequested === $sectionId;
		?>
		<a class="bkc-settings-nav__link<?php echo $active ? ' is-active' : ''; ?>"
			href="<?php p($href); ?>"
			<?php if ($active): ?>aria-current="page"<?php endif; ?>>
			<?php p((string)$sectionLabel); ?>
		</a>
	<?php endforeach; ?>
</nav>
