<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Authenticated API caller identity and granted roles.
 */
#[Exclude]
final readonly class ApiUser
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $id,
        public array $roles,
    ) {
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    public function isAdmin(): bool
    {
        return in_array('ROLE_ADMIN', $this->roles, true);
    }
}
