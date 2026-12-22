// @ts-check
/**
 * FM-15: the book-page send dialog works end to end (real SMTP via the
 * workspace MailHog sink). Creates its own mail identity + recipient through
 * the API first, so it is repeatable on a disposable user.
 *
 * Credentials: NC_E2E_USER / NC_E2E_PASS.
 */
const { test, expect } = require('@playwright/test');

const BOOK_ID = process.env.NC_E2E_BOOK_ID || '46';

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

test('book-page send dialog delivers through the configured SMTP sink', async ({ page }) => {
	await login(page);
	await page.goto('/apps/bookcheck/library');
	await page.waitForLoadState('networkidle');
	const requesttoken = await page.evaluate(() => (window.OC && OC.requestToken) || '');
	const headers = { requesttoken };

	// Idempotent setup: duplicate rows return 422, which is fine for a rerun.
	await page.request.post('/apps/bookcheck/api/v1/email/providers', {
		headers,
		form: { name: 'E2E sender', host: 'mailhog', port: '1025', secure: 'none', fromName: 'E2E', fromAddress: 'e2e@example.test' },
	});
	await page.request.post('/apps/bookcheck/api/v1/email/recipients', {
		headers,
		form: { name: 'E2E recipient', email: 'e2e@example.test', deviceType: 'generic' },
	});

	await page.goto(`/apps/bookcheck/book/${BOOK_ID}`);
	await page.waitForLoadState('networkidle');
	const open = page.locator('#bkc-book-send-email');
	await expect(open).toBeVisible();
	await open.click();
	await expect(page.locator('#bkc-send-email-dialog')).toBeVisible();
	const options = page.locator('#bkc-send-email-recipient option');
	expect(await options.count()).toBeGreaterThan(0);
	const emptyState = await page.locator('#bkc-send-email-empty').isVisible();
	expect(emptyState, 'no dead end when a recipient exists').toBe(false);
	await page.locator('#bkc-send-email-submit').click();
	await expect(page.locator('#bkc-send-email-status')).toHaveText(/Sent|Pending|Failed/, { timeout: 30_000 });
	const status = await page.locator('#bkc-send-email-status').textContent();
	expect(status).toContain('Sent');
});
