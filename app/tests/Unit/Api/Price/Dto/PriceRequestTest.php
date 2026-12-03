<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Price\Dto;

use App\Api\Price\Dto\PriceRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

final class PriceRequestTest extends TestCase
{
    private const VALID = [
        'factory' => 'marca-corona',
        'collection' => 'arteseta',
        'article' => 'k263-arteseta-camoscio-s000628660',
    ];

    public function testValidRequestHasNoViolations(): void
    {
        self::assertCount(0, $this->validate(new PriceRequest(...self::VALID)));
    }

    public function testSingleSegmentSlugsAreValid(): void
    {
        self::assertCount(0, $this->validate(new PriceRequest('a', 'b0', 'c9')));
    }

    public function testMultiSegmentSlugsAreValid(): void
    {
        self::assertCount(0, $this->validate(new PriceRequest(...self::VALID)));
    }

    public function testMissingFactoryIsReported(): void
    {
        self::assertSingleViolationForProperty(new PriceRequest(null, 'arteseta', 'k263'), 'factory');
    }

    public function testMissingCollectionIsReported(): void
    {
        self::assertSingleViolationForProperty(new PriceRequest('marca-corona', null, 'k263'), 'collection');
    }

    public function testMissingArticleIsReported(): void
    {
        self::assertSingleViolationForProperty(new PriceRequest('marca-corona', 'arteseta', null), 'article');
    }

    public function testEmptyStringParamsAreRejected(): void
    {
        $violations = $this->validate(new PriceRequest('', '', ''));

        self::assertCount(3, $violations);
    }

    #[DataProvider('malformedArticleProvider')]
    public function testMalformedArticleIsRejected(string $malformed): void
    {
        $violations = $this->validate(new PriceRequest(
            factory: self::VALID['factory'],
            collection: self::VALID['collection'],
            article: $malformed,
        ));

        self::assertCount(1, $violations);
        self::assertSame('article', $violations[0]->getPropertyPath());
    }

    public static function malformedArticleProvider(): \Generator
    {
        yield 'uppercase' => ['K263-Arteseta'];
        yield 'spaces' => ['k263 arteseta'];
        yield 'underscore' => ['k263_arteseta'];
        yield 'leading hyphen' => ['-k263'];
        yield 'trailing hyphen' => ['k263-'];
        yield 'double hyphen' => ['k263--arteseta'];
        yield 'special chars' => ['k263/arteseta'];
        yield 'accents' => ['camoscio-é'];
    }

    private function validate(PriceRequest $request): ConstraintViolationListInterface
    {
        $validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();

        return $validator->validate($request);
    }

    private function assertSingleViolationForProperty(
        PriceRequest $request,
        string $property,
    ): void {
        $violations = $this->validate($request);
        self::assertInstanceOf(ConstraintViolationList::class, $violations);

        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        self::assertContains($property, $paths, "Expected a violation for \"$property\".");
        self::assertCount(1, $violations);
    }
}
