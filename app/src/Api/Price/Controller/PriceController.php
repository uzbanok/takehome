<?php

declare(strict_types=1);

namespace App\Api\Price\Controller;

use App\Api\Price\Dto\PriceRequest;
use App\Api\Price\Scraper\PriceScraperInterface;
use App\Api\Price\Scraper\ProductNotFoundException;
use App\Api\Price\Scraper\ScrapingException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class PriceController
{
    public function __construct(
        private readonly PriceScraperInterface $scraper,
    ) {
    }

    #[Route('/api/price', name: 'api_price', methods: ['GET'])]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        PriceRequest $priceRequest,
    ): JsonResponse {
        try {
            $price = $this->scraper->fetchPrice(...$priceRequest->toPathSegments());
        } catch (ProductNotFoundException $e) {
            return self::errorResponse($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (ScrapingException $e) {
            return self::errorResponse($e->getMessage(), Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse([
            'price' => $price,
            'factory' => $priceRequest->factory,
            'collection' => $priceRequest->collection,
            'article' => $priceRequest->article,
        ]);
    }

    private static function errorResponse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status);
    }
}
