<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\HealthController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;

final class HealthControllerTest extends TestCase
{
    public function testReturnsOkWhenDatabaseQuerySucceeds(): void
    {
        $result = $this->createMock(Result::class);
        $result->expects(self::once())
            ->method('fetchOne')
            ->willReturn(1);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeQuery')
            ->with('SELECT 1')
            ->willReturn($result);

        $response = (new HealthController())($connection);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ok', 'database' => 'ok'], json_decode((string) $response->getContent(), true));
    }

    public function testReturnsServiceUnavailableWhenDatabaseQueryThrows(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeQuery')
            ->with('SELECT 1')
            ->willThrowException(new \RuntimeException('DB down'));

        $response = (new HealthController())($connection);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['status' => 'error', 'database' => 'unavailable'], json_decode((string) $response->getContent(), true));
    }
}
