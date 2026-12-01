<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Parses configured static API tokens and validates Bearer Authorization headers in constant time.
 */
final class ApiTokenAuthenticator
{
    /**
     * @var list<array{token: string, user: ApiUser}>
     */
    private array $entries = [];

    public function __construct(string $apiTokens)
    {
        foreach (explode(',', $apiTokens) as $rawEntry) {
            $entry = trim($rawEntry);
            if ($entry === '') {
                continue;
            }

            $parts = explode(':', $entry, 3);
            if (count($parts) !== 3) {
                continue;
            }

            [$token, $userId, $rolesRaw] = array_map('trim', $parts);
            if ($token === '' || $userId === '' || $rolesRaw === '') {
                continue;
            }

            $roles = array_values(array_filter(
                array_map('trim', explode('|', $rolesRaw)),
                static fn (string $role): bool => $role !== '',
            ));

            if ($roles === []) {
                continue;
            }

            $this->entries[] = [
                'token' => $token,
                'user' => new ApiUser($userId, $roles),
            ];
        }
    }

    public function authenticateHeader(?string $authorizationHeader): ?ApiUser
    {
        if ($authorizationHeader === null) {
            return null;
        }

        if (preg_match('/^Bearer\s+(.+)$/i', trim($authorizationHeader), $matches) !== 1) {
            return null;
        }

        $presentedToken = trim($matches[1]);
        if ($presentedToken === '') {
            return null;
        }

        $matchedUser = null;
        foreach ($this->entries as $entry) {
            if (hash_equals($entry['token'], $presentedToken)) {
                $matchedUser = $entry['user'];
            }
        }

        return $matchedUser;
    }
}
