// @ts-check
/**
 * FM-01/FM-24: persona × config matrix.
 *
 * Each persona gets a real login and asserts the exact surface set it may reach:
 * reader/manager never see admin settings or admin APIs; only a content-level
 * role (manager) adds the dock manager queue. Absence is asserted in the DOM and
 * on the endpoint, never merely hidden by CSS.
 *
 * Credentials come from the environment (disposable users, never committed):
 *   NC_E2E_USER / NC_E2E_PASS                     app admin
 *   NC_E2E_USER_READER / NC_E2E_PASS_READER
 *   NC_E2E_USER_MANAGER / NC_E2E_PASS_MANAGER
 */
const { test, expect } = require('@playwright/test');

function persona(prefix) {
	const user = process.env[`NC_E2E_USER${prefix}`] || (prefix ? '' : process.env.NC_E2E_USER);
	const pass = process.env[`NC_E2E_PASS${prefix}`] || (prefix ? '' : process.env.NC_E2E_PASS);
	if (!user || !pass) {
		throw new Error(`NC_E2E_USER${prefix} / NC_E2E_PASS${prefix} are required`);
	}
	return { user, pass };
}

async function login(page, { user, pass }) {
	await page.goto('/index.php/login', { waitUntil: 'networkidle' });
	const userInput = page.locator('#user, input[name="user"], input[type="text"]').first();
	const passInput = page.locator('#password, input[name="password"], input[type="password"]').first();
	await userInput.waitFor({ state: 'visible', timeout: 30_000 });
	await userInput.fill(user);
	await passInput.fill(pass);
	await page.getByRole('button', { name: /log in|anmelden/i }).or(page.locator('input[type="submit"]')).first().click();
	await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
}

async function api(page, path) {
	// Session-cookie requests need the CSRF token even for GET.
	const requesttoken = await page.evaluate(() => (window.OC && OC.requestToken) || '');
	const response = await page.request.get(path, { headers: { requesttoken } });
	let body = null;
	try { body = await response.json(); } catch (e) { body = null; }
	return { status: response.status(), body };
}

async function settingsNavHrefs(page) {
	await page.goto('/apps/bookcheck/settings/reading');
	await page.waitForLoadState('networkidle');
	return page.locator('.bkc-settings-nav__link').evaluateAll((links) => links.map((l) => l.getAttribute('href')));
}

test.describe('persona matrix', () => {
	test('reader: no admin surface, no manager queue, email send allowed', async ({ page }) => {
		await login(page, persona('_READER'));
		const hrefs = await settingsNavHrefs(page);
		expect(hrefs.some((h) => h && h.includes('/settings/access')), 'access topic is admin-only').toBe(false);
		const accessPage = await page.goto('/apps/bookcheck/settings/access');
		expect(accessPage && accessPage.status()).toBe(200);
		expect(await page.locator('#bkc-access-form').count(), 'admin form absent from the DOM').toBe(0);
		expect(await page.locator('text=Admin access required').count()).toBeGreaterThan(0);
		const adminApi = await api(page, '/apps/bookcheck/api/v1/admin/access');
		expect(adminApi.status, 'endpoint refuses too').toBe(403);
		const permission = await api(page, '/apps/bookcheck/api/v1/email/permission');
		expect(permission.body.canSend).toBe(true);
		expect(permission.body.isAdmin).toBe(false);
		await page.goto('/apps/bookcheck/dock');
		await page.waitForLoadState('networkidle');
		expect(await page.locator('#bkc-dock-manager-toggle').count(), 'reader has no manager queue').toBe(0);
	});

	test('manager: still no admin surface, but has the dock manager queue', async ({ page }) => {
		await login(page, persona('_MANAGER'));
		const hrefs = await settingsNavHrefs(page);
		expect(hrefs.some((h) => h && h.includes('/settings/access'))).toBe(false);
		const adminApi = await api(page, '/apps/bookcheck/api/v1/admin/access');
		expect(adminApi.status).toBe(403);
		const permission = await api(page, '/apps/bookcheck/api/v1/email/permission');
		expect(permission.body.isAdmin).toBe(false);
		await page.goto('/apps/bookcheck/dock');
		await page.waitForLoadState('networkidle');
		expect(await page.locator('#bkc-dock-manager-toggle').count(), 'manager queue is rendered for managers').toBe(1);
	});

	test('app admin: full settings surface and admin API', async ({ page }) => {
		await login(page, persona(''));
		const hrefs = await settingsNavHrefs(page);
		expect(hrefs.some((h) => h && h.includes('/settings/access'))).toBe(true);
		await page.goto('/apps/bookcheck/settings/access');
		await page.waitForLoadState('networkidle');
		expect(await page.locator('#bkc-access-form').count()).toBe(1);
		const adminApi = await api(page, '/apps/bookcheck/api/v1/admin/access');
		expect(adminApi.status).toBe(200);
		const permission = await api(page, '/apps/bookcheck/api/v1/email/permission');
		expect(permission.body.isAdmin).toBe(true);
	});
});
