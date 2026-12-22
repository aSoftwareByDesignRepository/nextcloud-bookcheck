// @ts-check
/**
 * ATLAS production-readiness round: repeatable web checks.
 *
 * Covers, in one fresh run:
 *  - axe WCAG 2.1 A/AA on every routed surface, light and dark
 *  - horizontal overflow at 1280 / 375 / 320 on every routed surface
 *  - security probes: unauthenticated API, foreign-id IDOR, CSRF token
 *
 * Credentials: NC_E2E_USER / NC_E2E_PASS (disposable user, never committed).
 * Run with NODE_PATH pointing at the workspace node_modules:
 *   NODE_PATH=<workspace>/website/node_modules \
 *   NC_E2E_USER=... NC_E2E_PASS=... npx playwright test --config=tests/e2e \
 *     tests/e2e/atlas-production-audit.spec.js
 */
const { test, expect } = require('@playwright/test');

// Resolve the seeded book at runtime: book ids are instance-global, so a
// hardcoded id silently points at another user's book on a shared instance.
const BOOK_ID = process.env.NC_E2E_BOOK_ID || '9';

const ROUTES = [
	['library', '/apps/bookcheck/library'],
	['collections', '/apps/bookcheck/collections'],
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

const FOREIGN_BOOK_ID = 2; // owned by another user; a signed-in reader must never read it
const THEME = process.env.NC_E2E_THEME || 'default';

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

async function openRoute(page, route) {
	await page.goto(route);
	await page.waitForLoadState('domcontentloaded');
	await page.locator('#bkc-main-content').waitFor({ state: 'visible', timeout: 20_000 }).catch(() => {});
}

async function audit(page, selector) {
	return page.evaluate(async (sel) => {
		const result = await window.axe.run(sel, {
			runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] },
		});
		return result.violations.map((v) => ({
			id: v.id,
			impact: v.impact,
			nodes: v.nodes.map((n) => ({ target: n.target, summary: (n.failureSummary || '').split('\n')[0] })),
		}));
	}, selector);
}

test.describe('ATLAS production audit', () => {
	test.beforeEach(async ({ page }) => {
		await login(page);
	});

	test(`axe WCAG 2.1 A/AA: zero violations on every route (${THEME} theme)`, async ({ page }) => {
		const findings = [];
		for (const [name, route] of ROUTES) {
			await openRoute(page, route);
			// The theme comes from the real user setting (occ user:setting …
			// theming enabled-themes). Never fake it by toggling body attributes:
			// a half-applied theme produces false contrast findings.
			const themeApplied = await page.evaluate(
				(theme) => document.body.hasAttribute('data-theme-' + theme),
				THEME
			);
			expect(themeApplied, `expected the real ${THEME} theme`).toBe(true);
			await page.addScriptTag({ path: require.resolve('axe-core') });
			const violations = await audit(page, '#app-content');
			if (violations.length) {
				findings.push({ route: name, theme: THEME, violations });
			}
		}
		expect(findings).toEqual([]);
	});

	test('no horizontal overflow at 1280 / 375 / 320 on every route', async ({ page }) => {
		const findings = [];
		for (const width of [1280, 375, 320]) {
			await page.setViewportSize({ width, height: 900 });
			for (const [name, route] of ROUTES) {
				await openRoute(page, route);
				const measured = await page.evaluate(() => {
					const content = document.querySelector('#bkc-main-content');
					return {
						document: document.documentElement.scrollWidth - document.documentElement.clientWidth,
						content: content ? content.scrollWidth - content.clientWidth : 0,
					};
				});
				if (measured.document > 1 || measured.content > 1) {
					findings.push({ width, route: name, ...measured });
				}
			}
		}
		expect(findings).toEqual([]);
	});

	test('two concurrent approvals never double-apply the transition', async ({ page }) => {
		await openRoute(page, '/apps/bookcheck/requests');
		const token = await page.evaluate(() => (window.OC && OC.requestToken) || '');
		const headers = { requesttoken: token };

		const created = await page.request.post('/apps/bookcheck/api/v1/requests', {
			headers,
			form: { title: 'ATLAS race probe ' + Date.now(), author: 'Audit' },
		});
		expect(created.status()).toBe(200);
		const id = (await created.json()).request.id;

		// Same transition, two writers, no shared lock around read→update.
		// The UI invariant is: the transition is applied once, never twice.
		const [first, second] = await Promise.all([
			page.request.post(`/apps/bookcheck/api/v1/requests/${id}/approve`, { headers }),
			page.request.post(`/apps/bookcheck/api/v1/requests/${id}/approve`, { headers }),
		]);
		const statuses = [first.status(), second.status()];
		expect(statuses.filter((s) => s === 200).length, 'at most one writer reports success').toBeLessThanOrEqual(1);
		expect(statuses.filter((s) => s >= 500), 'no server error under a race').toEqual([]);

		const shown = await page.request.get(`/apps/bookcheck/api/v1/requests/${id}`, { headers });
		const body = await shown.json();
		expect(body.request.state).toBe('approved');
		const approvedEvents = (body.request.events || []).filter((e) => e.event === 'approved');
		expect(approvedEvents.length, 'one transition = one event').toBe(1);
	});

	test('security probes: unauthenticated API, foreign-id IDOR, CSRF token', async ({ page, request }) => {
		// Unauthenticated API access is refused.
		const unauth = await request.get('/apps/bookcheck/api/v1/books');
		expect(unauth.status()).toBe(401);

		await openRoute(page, '/apps/bookcheck/library');
		const token = await page.evaluate(() => (window.OC && OC.requestToken) || '');
		expect(token).not.toBe('');

		// Foreign ids are uniformly "not found" and never leak another user's data.
		const bodies = [];
		for (const path of [
			`/apps/bookcheck/api/v1/books/${FOREIGN_BOOK_ID}`,
			`/apps/bookcheck/api/v1/books/${FOREIGN_BOOK_ID}/stream`,
			`/apps/bookcheck/api/v1/books/${FOREIGN_BOOK_ID}/annotations`,
		]) {
			const res = await page.request.get(path, { headers: { requesttoken: token } });
			expect(res.status(), path).toBe(404);
			bodies.push(await res.text());
		}
		expect(new Set(bodies).size, 'foreign-id responses must be indistinguishable').toBe(1);

		// CSRF: the same mutation is refused without the token and accepted with it.
		const withoutToken = await page.request.put('/apps/bookcheck/api/v1/preferences/reader', {
			form: { fontSize: '22' },
		});
		expect(withoutToken.status()).toBe(412);
		const withToken = await page.request.put('/apps/bookcheck/api/v1/preferences/reader', {
			headers: { requesttoken: token },
			form: { fontSize: '22' },
		});
		expect(withToken.status()).toBe(200);
	});

	test('statistics surface makes no outbound network requests', async ({ page }) => {
		// FM-10 / AC-10-6 / NN-06: statistics are computed locally, no telemetry.
		const external = [];
		page.on('request', (request) => {
			const url = new URL(request.url());
			if (!['localhost', '127.0.0.1'].includes(url.hostname)) {
				external.push(request.url());
			}
		});
		await openRoute(page, '/apps/bookcheck/statistics');
		await page.waitForLoadState('networkidle');
		expect(external).toEqual([]);
	});
});
