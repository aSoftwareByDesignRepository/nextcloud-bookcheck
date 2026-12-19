<?php declare(strict_types=1);
/**
 * Get the App — official BookCheck Mobile companion.
 *
 * @var array $_ @var \OCP\IL10N $l
 */
use OCA\BookCheck\Service\IconCatalog;

$listed = !empty($_['listed']);
$playStoreUrl = (string)($_['playStoreUrl'] ?? '');
$appsPageUrl = (string)($_['appsPageUrl'] ?? '');
if ($playStoreUrl !== '' && !str_starts_with($playStoreUrl, 'https://play.google.com/')) {
	$playStoreUrl = '';
}
if ($appsPageUrl !== '' && !str_starts_with($appsPageUrl, 'https://')) {
	$appsPageUrl = '';
}
$features = [
	['icon' => 'library', 'title' => $l->t('Your whole library'), 'hint' => $l->t('Browse every book you can access in Nextcloud, with covers and metadata.')],
	['icon' => 'play', 'title' => $l->t('Read offline'), 'hint' => $l->t('Download books and keep reading without a connection.')],
	['icon' => 'repeat', 'title' => $l->t('Progress that stays in sync'), 'hint' => $l->t('Your position, highlights and notes sync safely between web and mobile.')],
	['icon' => 'upload', 'title' => $l->t('Upload from your phone'), 'hint' => $l->t('Send ebooks straight into your library folder.')],
	['icon' => 'inbox', 'title' => $l->t('Requests and dock'), 'hint' => $l->t('Ask for books and review incoming files on the go.')],
	['icon' => 'lock', 'title' => $l->t('Your server, your account'), 'hint' => $l->t('Signs in with Nextcloud Login Flow. Your password is never stored in the app.')],
];
?>
<section class="bkc-card bkc-get-app">
	<div class="bkc-card__header">
		<div class="bkc-card__header-text">
			<p class="bkc-get-app__eyebrow"><?php p($l->t('Official companion app')); ?></p>
			<h2 class="bkc-card__title"><?php p($l->t('BookCheck Mobile')); ?></h2>
			<p class="bkc-card__lead"><?php p($l->t('Read your Nextcloud library offline, keep your progress in sync, and upload books from your phone. The web app stays free.')); ?></p>
		</div>
	</div>
	<div class="bkc-card__body">
		<?php if ($listed && $playStoreUrl !== ''): ?>
			<div class="bkc-row">
				<a class="bkc-btn bkc-btn--primary bkc-get-app__store" href="<?php p($playStoreUrl); ?>" target="_blank" rel="noopener noreferrer">
					<span class="bkc-get-app__store-icon" aria-hidden="true"><?php print_unescaped(IconCatalog::render('download')); ?></span>
					<?php p($l->t('Get it on Google Play')); ?>
					<span class="bkc-sr-only"><?php p($l->t('(opens in a new tab)')); ?></span>
				</a>
			</div>
			<p class="bkc-muted"><?php p($l->t('One-time purchase in the store. The price for your country is shown on the listing. No organisation seat licence.')); ?></p>
		<?php else: ?>
			<div class="bkc-callout bkc-callout--info">
				<p class="bkc-callout__title"><?php p($l->t('Not in the stores yet')); ?></p>
				<p><?php p($l->t('The Android and iOS apps are not published yet. This page will link the official listings when they are. Everything on this server already works in the web app, for free.')); ?></p>
			</div>
			<p class="bkc-muted"><?php p($l->t('When the companion is published it is a one-time purchase. Prices are set per country by the store, never by this server.')); ?></p>
		<?php endif; ?>

		<h3 class="bkc-card__title bkc-get-app__section-title"><?php p($l->t('What the app does')); ?></h3>
		<ul class="bkc-get-app__features">
			<?php foreach ($features as $feature): ?>
				<li class="bkc-get-app__feature">
					<span class="bkc-get-app__icon" aria-hidden="true"><?php print_unescaped(IconCatalog::render((string)$feature['icon'])); ?></span>
					<span class="bkc-get-app__feature-copy">
						<span class="bkc-get-app__feature-title"><?php p((string)$feature['title']); ?></span>
						<span class="bkc-get-app__feature-hint"><?php p((string)$feature['hint']); ?></span>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>

		<?php if ($appsPageUrl !== ''): ?>
			<div class="bkc-row">
				<a class="bkc-btn bkc-btn--secondary" href="<?php p($appsPageUrl); ?>" target="_blank" rel="noopener noreferrer">
					<?php p($l->t('All apps by Software by Design')); ?>
					<span class="bkc-sr-only"><?php p($l->t('(opens in a new tab)')); ?></span>
				</a>
			</div>
		<?php endif; ?>
	</div>
</section>
