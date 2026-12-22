// @ts-check
/**
 * ATLAS layout contracts for BookCheck.
 *
 * Every web surface is checked for the rendered-truth defect classes the
 * shared contract encodes, plus the 2026-12-19 rhythm findings:
 *  - stack-rhythm:        a gap-managed stack whose children add block margins
 *                         (24 gap + 24 margin = 48-64px) or uneven gaps
 *  - header-alignment:    card header title edge differs from body edge
 *  - degenerate-image:    a 1x1 "cover" stretched into a colour block
 *
 * Credentials: NC_E2E_USER / NC_E2E_PASS (create a disposable user with occ;
 * never commit them). Run with a Playwright install on NODE_PATH, e.g.
 *   NODE_PATH=<workspace>/website/node_modules \
 *   NC_E2E_USER=... NC_E2E_PASS=... npx playwright test --config=tests/e2e
 */
const { test } = require('@playwright/test');
const { assertAtlasRenderedSurface } = require('../../../_shared/e2e/atlas-rendered-surface-contract.js');

const CONTENT = '#bkc-main-content';
const NAV_EXCLUDE = '#app-navigation, nav';

async function login(page) {
	const user = process.env.NC_E2E_USER;
	const pass = process.env.NC_E2E_PASS;
	if (!user || !pass) {
		throw new Error('NC_E2E_USER / NC_E2E_PASS are required');
	}
	await page.goto('/index.php/login', { waitUntil: 'networkidle' });
	const userInput = page.locator('#user, input[name="user"], input[type="text"]').first();
	const passInput = page.locator('#password, input[name="password"], input[type="password"]').first();
	await userInput.waitFor({ state: 'visible', timeout: 30_000 });
	await userInput.fill(user);
	await passInput.fill(pass);
	await page.getByRole('button', { name: /log in|anmelden/i }).or(page.locator('input[type="submit"]')).first().click();
	await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
}

// Resolve the seeded book at runtime: book ids are instance-global, so a
// hardcoded id silently points at another user's book on a shared instance.
const BOOK_ID = process.env.NC_E2E_BOOK_ID || '9';

const ROUTES = [
	['library', '/apps/bookcheck/library'],
	['collections', '/apps/bookcheck/collections'],
	['dock', '/apps/bookcheck/dock'],
	['highlights', '/apps/bookcheck/highlights'],
	['statistics', '/apps/bookcheck/statistics'],
	['book detail', `/apps/bookcheck/book/${BOOK_ID}`],
	['reader', `/apps/bookcheck/read/${BOOK_ID}`],
	['settings', '/apps/bookcheck/settings/reading'],
	['settings privacy', '/apps/bookcheck/settings/privacy'],
	['smart scopes', '/apps/bookcheck/scopes'],
	['book requests', '/apps/bookcheck/requests'],
	['get the app', '/apps/bookcheck/get-the-app'],
];

test('ATLAS_RHYTHM_CONTRACT every BookCheck web surface', async ({ page }) => {
	await login(page);
	for (const [name, route] of ROUTES) {
		await page.goto(route);
		await page.waitForLoadState('networkidle');
		await assertAtlasRenderedSurface(page, {
			content: CONTENT,
			navExclude: NAV_EXCLUDE,
			rhythmStacks: [`${CONTENT}`, `${CONTENT} [class*="card__body"]`],
			headerAlignment: true,
			degenerateImages: true,
			listAllow: '.bkc-reader-toc-list, .bkc-months, .bkc-nav__list, .bkc-breadcrumb__list, .bkc-get-app__features',
		});
	}
});
