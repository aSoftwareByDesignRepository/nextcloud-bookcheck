<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

/**
 * FM-27: single source of truth for collection roles/principal types,
 * shared by UI serializers and server validators.
 */
final class CollectionRoleCatalog
{
	public const OWNER = 'owner';
	public const CURATOR = 'curator';
	public const VIEWER = 'viewer';

	public const PRINCIPAL_USER = 'user';
	public const PRINCIPAL_GROUP = 'group';
	public const PRINCIPAL_CIRCLE = 'circle';

	/** Roles an owner may grant (owner itself is never grantable). */
	public const GRANTABLE_ROLES = [self::CURATOR, self::VIEWER];

	public const ROLES = [self::OWNER, self::CURATOR, self::VIEWER];

	/** Roles allowed to mutate collection metadata/membership. */
	public const EDIT_ROLES = [self::OWNER, self::CURATOR];

	/** Roles allowed to read a collection. */
	public const READ_ROLES = [self::OWNER, self::CURATOR, self::VIEWER];

	public static function isGrantable(string $role): bool
	{
		return in_array($role, self::GRANTABLE_ROLES, true);
	}

	/** @return list<string> */
	public static function all(): array
	{
		return self::ROLES;
	}

	/** Higher wins when resolving multiple grants. */
	public static function rank(string $role): int
	{
		return match ($role) {
			self::OWNER => 3,
			self::CURATOR => 2,
			self::VIEWER => 1,
			default => 0,
		};
	}
}
