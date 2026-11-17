<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\RequestLog;
use App\Repository\RequestLogRepository;
use App\Service\ApiPresenter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Общий лог обращений через прокси (последние записи по всем провайдерам).
 */
#[Route('/admin')]
class LogsController
{
    public function __construct(
        private RequestLogRepository $requestLogRepository,
        private ApiPresenter $presenter,
        private int $requestLogRetentionDays,
    ) {
    }

    #[Route('/logs', name: 'admin_logs', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $limit = max(1, min(200, (int) $request->query->get('limit', 50)));
        $onlyErrors = $request->query->getBoolean('only_errors');

        $this->requestLogRepository->pruneOlderThan(
            new \DateTimeImmutable(sprintf('-%d days', max(1, $this->requestLogRetentionDays))),
        );

        $logs = $this->requestLogRepository->findLatest($limit, $onlyErrors);

        return new JsonResponse([
            'data' => array_map(fn (RequestLog $log): array => $this->presenter->requestLog($log), $logs),
            'total' => $this->requestLogRepository->countAll($onlyErrors),
            'retention_days' => max(1, $this->requestLogRetentionDays),
        ]);
    }
}
