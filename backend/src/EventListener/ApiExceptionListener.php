<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Exception\ValidationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * Все ошибки API отдаём в JSON (OpenAI-подобная структура).
 */
#[AsEventListener(event: 'kernel.exception')]
class ApiExceptionListener
{
    public function __construct(
        private LoggerInterface $logger,
        #[Autowire('%kernel.debug%')]
        private bool $debug,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if (!str_starts_with($path, '/v1') && !str_starts_with($path, '/admin') && $path !== '/health') {
            return;
        }

        $throwable = $event->getThrowable();

        if ($throwable instanceof ValidationException) {
            $event->setResponse(new JsonResponse([
                'error' => [
                    'message' => $throwable->getMessage(),
                    'type' => 'validation_error',
                    'code' => 'validation_failed',
                ],
                'errors' => $throwable->getErrors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY));

            return;
        }

        if ($throwable instanceof HttpExceptionInterface) {
            $status = $throwable->getStatusCode();
        } elseif ($throwable instanceof ResourceNotFoundException) {
            $status = Response::HTTP_NOT_FOUND;
        } else {
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;
        }

        if ($status >= 500) {
            $this->logger->error('Необработанная ошибка API', [
                'exception' => $throwable,
                'path' => $path,
            ]);
        }

        if ($throwable instanceof NotFoundHttpException || $throwable instanceof ResourceNotFoundException) {
            $message = 'Ресурс не найден';
            $code = 'not_found';
        } else {
            $message = $status >= 500 && !$this->debug
                ? 'Внутренняя ошибка сервера'
                : $throwable->getMessage();
            $code = $status >= 500 ? 'internal_error' : 'request_error';
        }

        $event->setResponse(new JsonResponse([
            'error' => [
                'message' => $message !== '' ? $message : 'Ошибка',
                'type' => 'llgw_error',
                'code' => $code,
            ],
        ], $status));
    }
}
