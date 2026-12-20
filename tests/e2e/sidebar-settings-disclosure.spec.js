// @ts-check
/**
 * Sidebar settings disclosure user journey.
 *
 * Contract:
 *  - one native <details>/<summary> row (not a JS-made button), styled as a
 *    normal nav row: >=44 px target, chevron pinned to the trailing edge
 *  - collapsed on ordinary pages, open on the current settings page with the
 *    active topic marked
 *  - keyboard toggles (Enter / Space), pointer toggles
 *  - mobile drawer: toggles, no horizontal overflow
 *  - no axe-core violations in the sidebar (WCAG 2.1 A/AA)
 *
 * Credentials: NC_E2E_USER / NC_E2E_PASS (disposable user, never committed).
 * Run with NODE_PATH pointing at the workspace node_modules, e.g.
 *   NODE_PATH=<workspace>/website/node_modules \
 *   NC_E2E_USER=... NC_E2E_PASS=... npx playwright test --config=tests/e2e \
 *     tests/e2e/sidebar-settings-disclosure.spec.js
 */
const { test, expect } = require('@playwright/test');

async function login(page) {
	const user = process.env.NC_E2E_USER;
	const pass = process.env.NC_E2E_PASS;
	if (!user || !pass) {
		throw new Error('NC_E2E_USER / NC_E2E_PASS are required');
	}
	await page.goto('/index.php/login', { waitUntil: 'domcontentloaded' });
	const userInput = page.locator('#user, input[name="user"], input[type="text"]').first();
	const passInput = page.locator('#password, input[name="password"], input[type="password"]').first();
	await userInput.waitFor({ state: 'visible', timeout: 30_000 });
	await userInput.fill(user);
	await passInput.fill(pass);
	await page.getByRole('button', { name: /log in|anmelden/i }).or(page.locator('input[type="submit"]')).first().click();
	await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
}

function disclosure(page) {
	return page.locator('#app-navigation .bkc-nav__disclosure');
}

test.describe('sidebar settings disclosure', () => {
	test.beforeEach(async ({ page }) => {
		await login(page);
	});

	test('collapsed by default, toggles by keyboard and pointer, keeps every entry', async ({ page }) => {
		await page.goto('/apps/bookcheck/library');
		const details = disclosure(page);
		const summary = details.locator('summary');
		const list = details.locator('.bkc-nav__list');

		await expect(summary).toBeVisible();
		expect(await details.evaluate((d) => d.open)).toBe(false);
		await expect(list).toBeHidden();

		const box = await summary.boundingBox();
		expect(box?.height ?? 0).toBeGreaterThanOrEqual(44);

		// The chevron is the last thing in the row, on the trailing edge.
		const chevron = summary.locator('.bkc-nav__disclosure-chevron');
		await expect(chevron).toHaveAttribute('aria-hidden', 'true');
		const rowBox = await summary.boundingBox();
		const chevBox = await chevron.boundingBox();
		expect(chevBox.x + chevBox.width).toBeGreaterThan(rowBox.x + rowBox.width * 0.8);

		await summary.focus();
		await page.keyboard.press('Shift+Tab');
		await page.keyboard.press('Tab');
		const outline = await summary.evaluate((el) => {
			const s = getComputedStyle(el);
			return { width: s.outlineWidth, style: s.outlineStyle };
		});
		expect(outline.style).not.toBe('none');
		expect(parseFloat(outline.width)).toBeGreaterThanOrEqual(2);
		await page.keyboard.press('Enter');
		await expect.poll(() => details.evaluate((d) => d.open)).toBe(true);
		await expect(list).toBeVisible();
		expect(await details.locator('.bkc-nav__list a').count()).toBeGreaterThanOrEqual(3);

		await page.keyboard.press('Space');
		await expect.poll(() => details.evaluate((d) => d.open)).toBe(false);

		await summary.click();
		await expect.poll(() => details.evaluate((d) => d.open)).toBe(true);
	});

	test('opens automatically on a settings page and marks the current topic', async ({ page }) => {
		await page.goto('/apps/bookcheck/settings/privacy');
		const details = disclosure(page);
		await expect.poll(() => details.evaluate((d) => d.open)).toBe(true);
		const current = details.locator('a[aria-current="page"]');
		await expect(current).toBeVisible();
		await expect(current).toContainText(/Privacy|Privatsphäre/i);
	});

	test('works in the mobile drawer without horizontal overflow', async ({ page }) => {
		await page.setViewportSize({ width: 375, height: 800 });
		await page.goto('/apps/bookcheck/library');
		const toggle = page.locator('[data-bkc-nav-toggle]').first();
		await expect(toggle).toBeVisible();
		await toggle.click();
		const nav = page.locator('#app-navigation');
		await expect(nav).toHaveClass(/bkc-nav--open/);

		const details = disclosure(page);
		await details.locator('summary').click();
		await expect.poll(() => details.evaluate((d) => d.open)).toBe(true);

		// The first child must land inside the scrollport, not below the
		// pinned footer: expanding a row at the bottom must show a result.
		const firstChildVisible = await page.evaluate(() => {
			const body = document.querySelector('#app-navigation .bkc-nav__body');
			const first = document.querySelector('#app-navigation .bkc-nav__disclosure .bkc-nav__item a');
			if (!body || !first) {
				return false;
			}
			const b = body.getBoundingClientRect();
			const f = first.getBoundingClientRect();
			return f.top < b.bottom && f.bottom > b.top;
		});
		expect(firstChildVisible).toBe(true);

		const overflow = await page.evaluate(() => {
			const body = document.querySelector('#app-navigation .bkc-nav__body');
			return body ? body.scrollWidth - body.clientWidth : 0;
		});
		expect(overflow).toBeLessThanOrEqual(1);
	});

	test('has no axe violations in the sidebar (light and dark)', async ({ page }) => {
		await page.goto('/apps/bookcheck/settings/reading');
		await page.addScriptTag({ path: require.resolve('axe-core') });
		const audit = () =>
			page.evaluate(async () => {
				const result = await window.axe.run('#app-navigation', {
					runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] },
				});
				return result.violations.map((v) => ({
					id: v.id,
					impact: v.impact,
					nodes: v.nodes.map((n) => n.target),
				}));
			});
		expect(await audit()).toEqual([]);
		await page.evaluate(() => {
			document.body.removeAttribute('data-theme-default');
			document.body.removeAttribute('data-themes');
			document.body.setAttribute('data-theme-dark', '');
		});
		expect(await audit()).toEqual([]);
	});
});
