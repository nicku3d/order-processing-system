<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\ApiTokenAuthenticator;
use PHPUnit\Framework\TestCase;

final class ApiTokenAuthenticatorTest extends TestCase
{
    public function testAuthenticatesValidUserAndAdminTokens(): void
    {
        $authenticator = new ApiTokenAuthenticator(
            'user-tok:user-1:ROLE_USER,admin-tok:admin:ROLE_ADMIN',
        );

        $user = $authenticator->authenticateHeader('Bearer user-tok');
        $this->assertNotNull($user);
        $this->assertSame('user-1', $user->id);
        $this->assertSame(['ROLE_USER'], $user->roles);
        $this->assertTrue($user->hasRole('ROLE_USER'));
        $this->assertFalse($user->isAdmin());

        $admin = $authenticator->authenticateHeader('bearer admin-tok');
        $this->assertNotNull($admin);
        $this->assertSame('admin', $admin->id);
        $this->assertTrue($admin->isAdmin());
    }

    public function testParsesMultiplePipeSeparatedRolesAndSkipsMalformedEntries(): void
    {
        $authenticator = new ApiTokenAuthenticator(
            ' , invalid-entry, missing-roles:u2:, :u3:ROLE_USER, multi-tok:user-9:ROLE_A|ROLE_B|ROLE_ADMIN , ',
        );

        $user = $authenticator->authenticateHeader('Bearer multi-tok');
        $this->assertNotNull($user);
        $this->assertSame('user-9', $user->id);
        $this->assertSame(['ROLE_A', 'ROLE_B', 'ROLE_ADMIN'], $user->roles);
        $this->assertTrue($user->hasRole('ROLE_A'));
        $this->assertTrue($user->hasRole('ROLE_B'));
        $this->assertTrue($user->isAdmin());

        $this->assertNull($authenticator->authenticateHeader('Bearer missing-roles'));
    }

    public function testRejectsMissingNonBearerAndInvalidTokens(): void
    {
        $authenticator = new ApiTokenAuthenticator('valid-tok:user-1:ROLE_USER');

        $this->assertNull($authenticator->authenticateHeader(null));
        $this->assertNull($authenticator->authenticateHeader(''));
        $this->assertNull($authenticator->authenticateHeader('Basic dXNlcjpwYXNz'));
        $this->assertNull($authenticator->authenticateHeader('Bearer '));
        $this->assertNull($authenticator->authenticateHeader('Bearer wrong-tok'));
    }

    public function testEmptyConfigurationAlwaysReturnsNull(): void
    {
        $authenticator = new ApiTokenAuthenticator('');

        $this->assertNull($authenticator->authenticateHeader('Bearer any-token'));
    }
}
