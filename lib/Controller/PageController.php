<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\LibraryService;
use OCA\BookCheck\Service\SettingsSectionCatalog;
use OCA\BookCheck\Service\SettingsService;
use OCA\BookCheck\Support\MobileAppLinks;
use OCA\BookCheck\Support\AssetRegistrar;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OC\Security\CSP\ContentSecurityPolicyNonceManager;

class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private IURLGenerator $urlGenerator,
		private IFactory $l10nFactory,
		private AccessControlService $access,
		private SettingsService $settings,
		private LibraryService $libraries,
		private BookService $books,
		private IInitialState $initialState,
		private IConfig $config,
		private SettingsSectionCatalog $settingsSections,
		private MobileAppLinks $mobileAppLinks,
		private \OCA\BookCheck\Service\MailPermissionService $mailPermissions,
		private ContentSecurityPolicyNonceManager $nonceManager,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		return $this->library();
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function library(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('library', $l->t('Library'), 'library', $l->t('Your books, in one calm place.'), [
			'view' => 'library',
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function book(int $bookId): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('book', $l->t('Book'), 'book', '', ['view' => 'book', 'bookId' => $bookId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function reader(int $bookId): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('reader', $l->t('Read'), 'reader', '', ['view' => 'reader', 'bookId' => $bookId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function collections(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('collections', $l->t('Collections'), 'collections', $l->t('Group books the way you think about them.'), ['view' => 'collections']);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dock(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		$uid = (string)($this->userId ?? '');
		return $this->page('dock', $l->t('Library Dock'), 'dock', $l->t('Review incoming books before they join a library.'), ['view' => 'dock'], [
			'isManager' => $uid !== '' && $this->access->canManageLibrary($uid),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function collection(int $collectionId): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('collections', $l->t('Collections'), 'collections', $l->t('Group books the way you think about them.'), ['view' => 'collections', 'collectionId' => $collectionId]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function scopes(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('scopes', $l->t('Smart scopes'), 'scopes', $l->t('Saved filters that stay up to date.'), ['view' => 'scopes']);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function requests(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('requests', $l->t('Book requests'), 'requests', $l->t('Ask for books and follow their progress.'), ['view' => 'requests']);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function highlights(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('highlights', $l->t('Highlights'), 'highlights', $l->t('Your notes and highlights, in one place.'), ['view' => 'highlights']);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function statistics(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('statistics', $l->t('Statistics'), 'statistics', $l->t('See your reading over time.'), ['view' => 'statistics']);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getTheApp(): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		return $this->page('get-the-app', $l->t('Get the App'), 'get-the-app', $l->t('Official companion app'), [], [
			'listed' => $this->mobileAppLinks->playListed(),
			'playStoreUrl' => (string)($this->mobileAppLinks->playStoreUrl() ?? ''),
			'appsPageUrl' => $this->mobileAppLinks->appsPageUrl($l->getLanguageCode()),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(string $section): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		if (!$this->settingsSections->isSection($section)) {
			$section = SettingsSectionCatalog::DEFAULT_SECTION;
		}
		$uid = (string)($this->userId ?? '');
		$isAppAdmin = $uid !== '' && $this->access->isAppAdmin($uid);
		if ($this->settingsSections->requiresAdmin($section) && !$isAppAdmin) {
			return $this->page('settings', $l->t('Settings'), 'settings', '', ['view' => 'settings', 'section' => $section], [
				'settingsSection' => $section,
				'isAppAdmin' => false,
				'accessDenied' => true,
			]);
		}
		return $this->page('settings', $l->t('Settings'), 'settings', $this->settingsSections->help($l, $section), ['view' => 'settings', 'section' => $section], [
			'settingsSection' => $section,
			'isAppAdmin' => $isAppAdmin,
			'mailCanSend' => $uid !== '' && $this->mailPermissions->canSend($uid),
		]);
	}

	/**
	 * Shared page builder: every page route funnels through here so the
	 * check-shell chrome, navigation and boot state never diverge.
	 *
	 * @param array<string,mixed> $boot
	 * @param array<string,mixed> $templateParams
	 */
	private function page(string $pageId, string $title, string $template, string $help, array $boot = [], array $templateParams = []): TemplateResponse {
		$l = $this->l10nFactory->get(Application::APP_ID);
		$pageScript = basename($template);
		AssetRegistrar::register(is_file(__DIR__ . '/../../js/pages/' . $pageScript . '.js') ? $pageScript : '');

		$uid = (string)($this->userId ?? '');
		$isAppAdmin = $uid !== '' && $this->access->isAppAdmin($uid);
		$settingsSection = (string)($boot['section'] ?? '');

		$nav = [
			['label' => $l->t('Library'), 'items' => [
				$this->navItem('library', $l->t('Library'), $l->t('Browse and read your books'), $this->urlGenerator->linkToRoute('bookcheck.page.library'), 'library', $pageId === 'library'),
				$this->navItem('dock', $l->t('Library Dock'), $l->t('Review incoming books'), $this->urlGenerator->linkToRoute('bookcheck.page.dock'), 'inbox', $pageId === 'dock'),
				$this->navItem('collections', $l->t('Collections'), $l->t('Shelves and saved groups'), $this->urlGenerator->linkToRoute('bookcheck.page.collections'), 'layers', $pageId === 'collections'),
				$this->navItem('scopes', $l->t('Smart scopes'), $l->t('Saved live filters'), $this->urlGenerator->linkToRoute('bookcheck.page.scopes'), 'filter', $pageId === 'scopes'),
				$this->navItem('highlights', $l->t('Highlights'), $l->t('Notes and highlights'), $this->urlGenerator->linkToRoute('bookcheck.page.highlights'), 'marker', $pageId === 'highlights'),
				$this->navItem('statistics', $l->t('Statistics'), $l->t('Reading over time'), $this->urlGenerator->linkToRoute('bookcheck.page.statistics'), 'reports', $pageId === 'statistics'),
			]],
			['label' => $l->t('Discover'), 'items' => [
				$this->navItem('requests', $l->t('Book requests'), $l->t('Ask for books'), $this->urlGenerator->linkToRoute('bookcheck.page.requests'), 'inbox', $pageId === 'requests'),
			]],
			['label' => $l->t('Account'), 'items' => [
				$this->navItem('get-the-app', $l->t('Get the App'), $l->t('The mobile companion'), $this->urlGenerator->linkToRoute('bookcheck.page.getTheApp'), 'download', $pageId === 'get-the-app'),
			]],
		];

		$settingsNav = [];
		foreach (SettingsSectionCatalog::SECTIONS as $sectionId) {
			if ($this->settingsSections->requiresAdmin($sectionId) && !$isAppAdmin) {
				continue;
			}
			$settingsNav[] = $this->navItem(
				'settings-' . $sectionId,
				$this->settingsSections->navLabel($l, $sectionId),
				'',
				$this->urlGenerator->linkToRoute('bookcheck.page.settings', ['section' => $sectionId]),
				$this->settingsSections->icon($sectionId),
				$pageId === 'settings' && $settingsSection === $sectionId
			);
		}

		$pageIcons = [
			'library' => 'library',
			'book' => 'file-text',
			'reader' => 'play',
			'collections' => 'layers',
			'scopes' => 'filter',
			'highlights' => 'marker',
			'statistics' => 'reports',
			'requests' => 'inbox',
			'get-the-app' => 'download',
			'settings' => 'settings',
		];

		$payload = array_merge([
			'page' => $pageId,
			'view' => $pageId,
			'title' => $title,
			'userId' => $uid,
			'isAppAdmin' => $isAppAdmin,
			'canManage' => $isAppAdmin,
			'readingStatuses' => \OCA\BookCheck\Util\ReadingStatus::ALL,
			'requestStates' => \OCA\BookCheck\Util\RequestStateMachine::STATES,
			'readerFormats' => \OCA\BookCheck\Util\ReaderFormat::MODES,
			'baseUrl' => $this->urlGenerator->linkToRoute('bookcheck.page.index'),
		], $boot);
		$this->initialState->provideInitialState('boot', $payload);

		$timezone = $this->config->getUserValue($uid, 'core', 'timezone', '');
		if ($timezone === '') {
			$timezone = date_default_timezone_get();
		}

		$topicLabels = [];
		foreach (SettingsSectionCatalog::SECTIONS as $sectionId) {
			if ($this->settingsSections->requiresAdmin($sectionId) && !$isAppAdmin) {
				continue;
			}
			$topicLabels[$sectionId] = $this->settingsSections->label($l, $sectionId);
		}
		$topicUrls = [];
		foreach (array_keys($topicLabels) as $topicId) {
			$topicUrls[$topicId] = $this->urlGenerator->linkToRoute('bookcheck.page.settings', ['section' => $topicId]);
		}

		return new TemplateResponse(Application::APP_ID, 'main', array_merge([
			'pageId' => $pageId,
			'pageTemplate' => $template,
			'pageTitle' => $title,
			'pageHelp' => $help,
			'pageIcon' => $pageIcons[$pageId] ?? 'layout-grid',
			'roleLabel' => $isAppAdmin ? $l->t('App admin') : $l->t('Reader'),
			'brandIcon' => 'library',
			'brandTitle' => $l->t('BookCheck'),
			'brandSubtitle' => $l->t('Your reading hub'),
			'navGroups' => $nav,
			'settingsNav' => $settingsNav,
			'urls' => [
				'home' => $this->urlGenerator->linkToRoute('bookcheck.page.index'),
				'settingsSections' => $topicUrls,
			],
			'settingsSectionLabels' => $topicLabels,
			'clientHints' => [
				'locale' => $l->getLocaleCode(),
				'htmlLang' => str_replace('_', '-', $l->getLanguageCode()),
				'timezone' => $timezone,
			],
			'settingsSection' => $settingsSection,
			'isAppAdmin' => $isAppAdmin,
			'bookId' => $boot['bookId'] ?? null,
			// Shell chrome data: the inline nav scripts bind the CSP nonce,
			// and the glossary/page-action slots stay empty until a page fills them.
			'cspNonce' => $this->nonceManager->getNonce(),
			'glossary' => [],
			'pageActions' => [],
			'footerPartial' => is_file(__DIR__ . '/../../templates/parts/feedback-nav-footer.php')
				? __DIR__ . '/../../templates/parts/feedback-nav-footer.php'
				: null,
		], $templateParams));
	}

	/** @return array<string,mixed> */
	private function navItem(string $id, string $label, string $hint, string $href, string $icon, bool $active): array {
		return ['id' => $id, 'label' => $label, 'hint' => $hint, 'href' => $href, 'icon' => $icon, 'active' => $active];
	}
}
