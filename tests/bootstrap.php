<?php

declare(strict_types=1);

$candidates = [];
$nextcloudRoot = getenv('NEXTCLOUD_ROOT') ?: '';
if ($nextcloudRoot !== '') {
	$candidates[] = rtrim($nextcloudRoot, '/\\') . '/lib/base.php';
}
$candidates[] = __DIR__ . '/../../../lib/base.php';
$candidates[] = __DIR__ . '/../../lib/base.php';

$base = null;
foreach ($candidates as $candidate) {
	if (is_file($candidate)) { $base = $candidate; break; }
}
if ($base !== null) {
	try {
		require_once $base;
		if (class_exists(\OC_App::class)) { \OC_App::loadApp('bookcheck'); }
	} catch (\Throwable $e) {
		// Pure unit tests can run without a booted Nextcloud instance.
	}
}

$autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoload)) {
	require_once $autoload;
}

if (!class_exists(\Test\TestCase::class) && class_exists(\PHPUnit\Framework\TestCase::class)) {
	class_alias(\PHPUnit\Framework\TestCase::class, 'Test\\TestCase');
}

spl_autoload_register(static function (string $class): void {
	$prefix = 'OCA\\BookCheck\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}
	$relative = substr($class, strlen($prefix));
	$path = __DIR__ . '/../lib/' . str_replace('\\', '/', $relative) . '.php';
	if (is_file($path)) {
		require_once $path;
	}
});
