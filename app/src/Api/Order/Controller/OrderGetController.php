<?php

declare(strict_types=1);

namespace App\Api\Order\Controller;

use App\Api\Order\Repository\OrdersRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class OrderGetController
{
    public function __construct(
        private readonly OrdersRepository $repository,
    ) {
    }

    #[Route('/api/orders/{id}', name: 'api_orders_get', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function __invoke(string $id): JsonResponse
    {
        $order = $this->repository->findById((int) $id);

        if (null === $order) {
            return new JsonResponse(['error' => sprintf('Order %s not found.', $id)], 404);
        }

        return JsonResponse::fromJsonString(
            json_encode($order, JSON_PRESERVE_ZERO_FRACTION),
        );
    }
}
