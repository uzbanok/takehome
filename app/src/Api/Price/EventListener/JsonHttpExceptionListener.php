<?php

declare(strict_types=1);

namespace App\Api\Price\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Renders HTTP exceptions (validation failures from the payload resolver,
 * routing errors) as JSON, keeping the API's {"error": ...} response contract.
 */
#[AsEventListener]
final class JsonHttpExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();

        if (!$throwable instanceof HttpExceptionInterface) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => $throwable->getMessage()],
            $throwable->getStatusCode(),
        ));
    }
}
