<?php

declare(strict_types=1);

namespace App\Api\Order\Controller;

use App\Api\Order\Dto\OrdersSearchRequest;
use App\Api\Order\Search\ManticoreUnavailable;
use App\Api\Order\Search\OrdersSearcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class OrdersSearchController
{
    public function __construct(
        private readonly OrdersSearcher $searcher,
    ) {
    }

    #[Route('/api/orders/search', name: 'api_orders_search', methods: ['GET'])]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        OrdersSearchRequest $request,
    ): JsonResponse {
        try {
            $hits = $this->searcher->search($request->q(), $request->limit(), $request->offset());
        } catch (ManticoreUnavailable $e) {
            return new JsonResponse(
                ['error' => sprintf('Order search is unavailable: %s', $e->getMessage())],
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        return JsonResponse::fromJsonString(
            json_encode($hits, JSON_PRESERVE_ZERO_FRACTION),
        );
    }
}
