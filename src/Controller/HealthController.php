<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Health check endpoint verifying database connectivity.
 */
final class HealthController extends AbstractController
{
    #[Route('/health', name: 'health_check', methods: ['GET'])]
    public function __invoke(Connection $connection): JsonResponse
    {
        try {
            $connection->executeQuery('SELECT 1')->fetchOne();

            return new JsonResponse(
                ['status' => 'ok', 'database' => 'ok'],
                Response::HTTP_OK,
            );
        } catch (\Throwable) {
            return new JsonResponse(
                ['status' => 'error', 'database' => 'unavailable'],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }
    }
}
