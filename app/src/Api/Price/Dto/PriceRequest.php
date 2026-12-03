<?php

declare(strict_types=1);

namespace App\Api\Price\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PriceRequest
{
    private const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function __construct(
        #[Assert\Type('string')]
        #[Assert\NotBlank(message: 'Parameter "factory" is required.')]
        #[Assert\Regex(pattern: self::SLUG_PATTERN, message: 'Parameter "factory" must be a lowercase slug (letters, digits, hyphens).')]
        public ?string $factory = null,
        #[Assert\Type('string')]
        #[Assert\NotBlank(message: 'Parameter "collection" is required.')]
        #[Assert\Regex(pattern: self::SLUG_PATTERN, message: 'Parameter "collection" must be a lowercase slug (letters, digits, hyphens).')]
        public ?string $collection = null,
        #[Assert\Type('string')]
        #[Assert\NotBlank(message: 'Parameter "article" is required.')]
        #[Assert\Regex(pattern: self::SLUG_PATTERN, message: 'Parameter "article" must be a lowercase slug (letters, digits, hyphens).')]
        public ?string $article = null,
    ) {
    }

    /**
     * @return array{factory: string, collection: string, article: string}
     */
    public function toPathSegments(): array
    {
        return [
            'factory' => (string) $this->factory,
            'collection' => (string) $this->collection,
            'article' => (string) $this->article,
        ];
    }
}
