<?php

declare(strict_types=1);

namespace App\Controller\V1;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HealthController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function index(Connection $connection): JsonResponse
    {
        $database = 'ok';
        $status = Response::HTTP_OK;

        try {
            $connection->executeQuery('SELECT 1');
        } catch (\Throwable) {
            $database = 'unavailable';
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
        }

        return new JsonResponse([
            'status' => $status === Response::HTTP_OK ? 'ok' : 'degraded',
            'database' => $database,
            'time' => (new \DateTimeImmutable())->format(\DATE_ATOM),
        ], $status);
    }
}
