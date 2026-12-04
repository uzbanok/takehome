<?php

declare(strict_types=1);

namespace App\Api\Order\Controller;

use App\Api\Order\Dto\OrdersGroupedRequest;
use App\Api\Order\Repository\OrderStatisticsRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class OrdersGroupedController
{
    public function __construct(
        private readonly OrderStatisticsRepository $repository,
    ) {
    }

    #[Route('/api/orders/grouped', name: 'api_orders_grouped', methods: ['GET'])]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        OrdersGroupedRequest $ordersGroupedRequest,
    ): JsonResponse {
        $totalItems = $this->repository->countGroups(
            $ordersGroupedRequest->year(),
            $ordersGroupedRequest->month(),
        );
        $totalPages = (int) ceil($totalItems / $ordersGroupedRequest->perPage());

        return new JsonResponse([
            'meta' => [
                'page' => $ordersGroupedRequest->page(),
                'perPage' => $ordersGroupedRequest->perPage(),
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
                'groupBy' => $ordersGroupedRequest->groupBy()->value,
            ],
            'data' => $this->repository->findGroupedCounts(
                $ordersGroupedRequest->year(),
                $ordersGroupedRequest->month(),
                $ordersGroupedRequest->perPage(),
                $this->offset($ordersGroupedRequest, $totalPages, $totalItems),
            ),
        ]);
    }

    /**
     * Pages beyond the last page yield no data; clamping the offset there
     * also keeps the arithmetic inside integer range for huge page numbers.
     */
    private function offset(OrdersGroupedRequest $request, int $totalPages, int $totalItems): int
    {
        if (0 === $totalPages || $request->page() > $totalPages) {
            return $totalItems;
        }

        return ($request->page() - 1) * $request->perPage();
    }
}
