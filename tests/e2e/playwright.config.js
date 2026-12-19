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
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		colorScheme: 'light',
	},
	projects: [
		{ name: 'chromium', use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 900 } } },
	],
});
