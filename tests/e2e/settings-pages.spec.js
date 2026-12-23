// @ts-check
/**
 * FM-23 / AC-23-7: every settings topic is a real page - one active chip,
 * keyboard reachable, no horizontal overflow at 320 px.
 *
 * Credentials: NC_E2E_USER / NC_E2E_PASS (disposable admin user).
 */
const { test, expect } = require('@playwright/test');

const CONTENT = '#bkc-main-content';

async function login(page) {
	const user = process.env.NC_E2E_USER;
	const pass = process.env.NC_E2E_PASS;
	if (!user || !pass) throw new Error('NC_E2E_USER / NC_E2E_PASS are required');
	await page.goto('/index.php/login', { waitUntil: 'networkidle' });
	const userInput = page.locator('#user, input[name="user"], input[type="text"]').first();
	const passInput = page.locator('#password, input[name="password"], input[type="password"]').first();
	await userInput.waitFor({ state: 'visible', timeout: 30_000 });
	await userInput.fill(user);
	await passInput.fill(pass);
	await page.getByRole('button', { name: /log in|anmelden/i }).or(page.locator('input[type="submit"]')).first().click();
	await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
}

test('every settings topic renders as one active page at 320px', async ({ page }) => {
	const consoleErrors = [];
	page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
	await login(page);

	await page.goto('/apps/bookcheck/settings/reading');
	await page.waitForLoadState('networkidle');
	const hrefs = await page.locator('.bkc-settings-nav__link').evaluateAll((links) => links.map((l) => l.getAttribute('href')).filter(Boolean));
	expect(hrefs.length, 'the settings nav is roster-driven').toBeGreaterThan(5);

	await page.setViewportSize({ width: 320, height: 800 });
	for (const href of hrefs) {
		await page.goto(href);
		await page.waitForLoadState('networkidle');
		const overflow = await page.evaluate(() => {
			const content = document.querySelector('#bkc-main-content');
			return Math.max(
				document.documentElement.scrollWidth - document.documentElement.clientWidth,
				content ? content.scrollWidth - content.clientWidth : 0,
			);
		});
		expect(overflow, `320px overflow on ${href}`).toBeLessThanOrEqual(1);
		const active = await page.locator('.bkc-settings-nav__link.is-active').count();
		expect(active, `exactly one active topic on ${href}`).toBe(1);
		await expect(page.locator(CONTENT)).toBeVisible();
	}

	// Keyboard: the first topic is reachable and Enter navigates (desktop).
	await page.setViewportSize({ width: 1280, height: 900 });
	await page.goto('/apps/bookcheck/settings/reading');
	await page.waitForLoadState('networkidle');
	const first = page.locator('.bkc-settings-nav__link:not(.is-active)').first();
	await first.focus();
	await expect(first).toBeFocused();
	const href = await first.getAttribute('href');
	expect(href).toBeTruthy();
	await first.press('Enter');
	await page.waitForURL((url) => url.pathname.includes(href), { timeout: 15_000 });
	expect(consoleErrors).toEqual([]);
});

/**
 * AC-15-8: the Kindle guidance in the email settings must actually render the
 * provider sender address and the attachment limit - not merely exist in the
 * markup as an empty paragraph filled by JS.
 */
test('email settings render the sender hint and the 50 MB guidance', async ({ page }) => {
	await login(page);
	const requesttoken = await page.evaluate(() => (window.OC && OC.requestToken) || '');
	// Idempotent setup: a duplicate identity answers 422 on a rerun, which is fine.
	await page.request.post('/apps/bookcheck/api/v1/email/providers', {
		headers: { requesttoken },
		form: { name: 'E2E sender', host: 'mailhog', port: '1025', secure: 'none', fromName: 'E2E', fromAddress: 'hint@example.test' },
	});
	await page.goto('/apps/bookcheck/settings/email');
	await page.waitForLoadState('networkidle');
	const hint = page.locator('#bkc-email-send-hint');
	// An identity may already exist from an earlier run, so assert the rendered
	// contract (sender address present + size guidance) rather than one address.
	await expect(hint).toContainText('Sender:');
	await expect(hint).toContainText('50 MB');
	await expect(hint).toHaveText(/Sender: \S+@\S+ · One attachment, up to 50 MB/);
});
