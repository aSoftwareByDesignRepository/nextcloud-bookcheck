<?php

declare(strict_types=1);

namespace OCA\BookCheck\Integration;

use OCP\Server;

class SiblingFacadeLocator
{
	public function get(string $facadeClass): ?object
	{
		try {
			if (!class_exists($facadeClass)) {
				return null;
			}
			$facade = Server::get($facadeClass);
			return is_object($facade) ? $facade : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
