// @ts-check
/** BookCheck e2e config. Credentials come from the environment (never the repo). */
const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
	testDir: '.',
	timeout: 180_000,
	expect: { timeout: 15_000 },
	fullyParallel: false,
	workers: 1,
	reporter: [['list']],
	use: {
		baseURL: process.env.NC_BASE_URL || 'http://localhost:8081',
		// Shared workstation: the cached browser build may not match this
		// Playwright version (sibling agents reinstall/clean the cache).
		// Point at a working binary instead of re-downloading.
		launchOptions: process.env.E2E_CHROMIUM_EXECUTABLE
			? { executablePath: process.env.E2E_CHROMIUM_EXECUTABLE }
			: {},
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		colorScheme: 'light',
	},
	projects: [
		{ name: 'chromium', use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 900 } } },
	],
});
