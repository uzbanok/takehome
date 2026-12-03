<?php

declare(strict_types=1);

namespace App\Api\Price\Controller;

use App\Api\Price\Dto\PriceRequest;
use App\Api\Price\Scraper\PriceScraperInterface;
use App\Api\Price\Scraper\ProductNotFoundException;
use App\Api\Price\Scraper\ScrapingException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsController]
final class PriceController
{
    public function __construct(
        private readonly PriceScraperInterface $scraper,
        private readonly ValidatorInterface $validator,
    ) {
    }

    #[Route('/api/price', name: 'api_price', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $params = $request->query->all();
        $priceRequest = new PriceRequest(
            factory: self::stringOrNull($params, 'factory'),
            collection: self::stringOrNull($params, 'collection'),
            article: self::stringOrNull($params, 'article'),
        );

        $violations = $this->validator->validate($priceRequest);

        if (0 < \count($violations)) {
            $messages = [];
            foreach ($violations as $violation) {
                $messages[] = $violation->getMessage();
            }

            return self::errorResponse(implode(' ', $messages), Response::HTTP_BAD_REQUEST);
        }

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

    /**
     * @param array<mixed> $params
     */
    private static function stringOrNull(array $params, string $key): ?string
    {
        $value = $params[$key] ?? null;

        return \is_string($value) ? $value : null;
    }

    private static function errorResponse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status);
    }
}
