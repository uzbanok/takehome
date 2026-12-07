<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Order\Soap\Idempotency;

use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Idempotency\CreateOrderFingerprinter;
use App\Api\Order\Soap\Value\StringableDateImmutable;
use App\Api\Order\Soap\Value\StringableDateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The CreateOrder fingerprint: a SHA-256 hex hash over the canonicalized
 * request field map. Same decoded data always hashes identically (property
 * assignment order and map key order included), every differing field value
 * hashes differently, omitted and explicitly null fields are equivalent,
 * and the hash is always 64 lowercase hex characters.
 */
final class CreateOrderFingerprinterTest extends TestCase
{
    public function testSameDataYieldsTheSameHash(): void
    {
        $fingerprinter = new CreateOrderFingerprinter();

        self::assertSame(
            $fingerprinter->fingerprint($this->fullRequest()),
            $fingerprinter->fingerprint($this->fullRequest()),
            'Two independently constructed requests with identical data must produce the same fingerprint.',
        );
    }

    public function testPropertyAssignmentOrderDoesNotMatter(): void
    {
        $fingerprinter = new CreateOrderFingerprinter();

        $first = new CreateOrderRequest();
        $first->hash = 'a1';
        $first->token = 'tok';
        $first->pay_type = 1;
        $first->locale = 'en';
        $first->name = 'Same order';
        $first->email = 'client@example.com';
        $first->delivery = 9.5;
        $first->delivery_time_min = new StringableDateImmutable('2024-01-31');

        $second = new CreateOrderRequest();
        $second->delivery_time_min = new StringableDateImmutable('2024-01-31');
        $second->delivery = 9.5;
        $second->email = 'client@example.com';
        $second->name = 'Same order';
        $second->locale = 'en';
        $second->pay_type = 1;
        $second->token = 'tok';
        $second->hash = 'a1';

        self::assertSame(
            $fingerprinter->fingerprint($first),
            $fingerprinter->fingerprint($second),
            'The field map is sorted by key, so assignment order is irrelevant.',
        );
    }

    #[DataProvider('fieldMutationProvider')]
    public function testAnyFieldDifferenceYieldsADifferentHash(\Closure $mutation, string $description): void
    {
        $fingerprinter = new CreateOrderFingerprinter();
        $baseline = $this->fullRequest();
        $mutated = $this->fullRequest();
        $mutation($mutated);

        self::assertNotSame(
            $fingerprinter->fingerprint($baseline),
            $fingerprinter->fingerprint($mutated),
            sprintf('"%s" must change the fingerprint.', $description),
        );
    }

    /**
     * One mutation per contract field shape: strings, integers, floats,
     * date, dateTime — any differing field value produces a new fingerprint.
     *
     * @return iterable<string, array{\Closure(CreateOrderRequest): void, string}>
     */
    public static function fieldMutationProvider(): iterable
    {
        yield 'hash differs' => [
            static function (CreateOrderRequest $request): void { $request->hash = 'a2'; },
            'hash differs',
        ];
        yield 'token differs' => [
            static function (CreateOrderRequest $request): void { $request->token = 'other'; },
            'token differs',
        ];
        yield 'user_id differs' => [
            static function (CreateOrderRequest $request): void { $request->user_id = 43; },
            'user_id differs',
        ];
        yield 'number differs' => [
            static function (CreateOrderRequest $request): void { $request->number = 'B-20'; },
            'number differs',
        ];
        yield 'email differs' => [
            static function (CreateOrderRequest $request): void { $request->email = 'other@example.com'; },
            'email differs',
        ];
        yield 'status differs' => [
            static function (CreateOrderRequest $request): void { $request->status = 2; },
            'status differs',
        ];
        yield 'delivery differs' => [
            static function (CreateOrderRequest $request): void { $request->delivery = 9.51; },
            'delivery differs',
        ];
        yield 'delivery_time_min differs' => [
            static function (CreateOrderRequest $request): void { $request->delivery_time_min = new StringableDateImmutable('2024-02-01'); },
            'delivery_time_min differs',
        ];
        yield 'pay_date_execution differs' => [
            static function (CreateOrderRequest $request): void { $request->pay_date_execution = new StringableDateTimeImmutable('2024-01-31T10:20:31'); },
            'pay_date_execution differs',
        ];
        yield 'name differs' => [
            static function (CreateOrderRequest $request): void { $request->name = 'Other order'; },
            'name differs',
        ];
        yield 'additional field set' => [
            static function (CreateOrderRequest $request): void { $request->currency = 'USD'; },
            'additional field set',
        ];
    }

    public function testOmittedAndExplicitlyNullFieldsAreEquivalent(): void
    {
        $fingerprinter = new CreateOrderFingerprinter();

        $omitted = new CreateOrderRequest();
        $omitted->hash = 'h';
        $omitted->token = 't';
        $omitted->pay_type = 1;
        $omitted->locale = 'en';
        $omitted->name = 'Minimal';

        $explicitNull = new CreateOrderRequest();
        $explicitNull->hash = 'h';
        $explicitNull->token = 't';
        $explicitNull->pay_type = 1;
        $explicitNull->locale = 'en';
        $explicitNull->name = 'Minimal';
        $explicitNull->email = null;
        $explicitNull->number = null;
        $explicitNull->delivery_time_min = null;

        self::assertSame(
            $fingerprinter->fingerprint($omitted),
            $fingerprinter->fingerprint($explicitNull),
            'An omitted element and an xsi:nil element decode to the same field map.',
        );
    }

    public function testHashIsSixtyFourLowercaseHexCharacters(): void
    {
        $hash = (new CreateOrderFingerprinter())->fingerprint($this->fullRequest());

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function testMinimalRequestHashesItsFiveMandatoryFields(): void
    {
        $fingerprinter = new CreateOrderFingerprinter();

        $request = new CreateOrderRequest();
        $request->hash = 'h';
        $request->token = 't';
        $request->pay_type = 1;
        $request->locale = 'en';
        $request->name = 'Minimal';

        $minimal = $fingerprinter->fingerprint($request);

        $request->number = 'A-1';
        self::assertNotSame($minimal, $fingerprinter->fingerprint($request), 'Adding an optional field changes the fingerprint.');
    }

    private function fullRequest(): CreateOrderRequest
    {
        $request = new CreateOrderRequest();
        $request->hash = 'a1';
        $request->user_id = 42;
        $request->token = 'tok';
        $request->number = 'A-10';
        $request->status = 1;
        $request->email = 'client@example.com';
        $request->vat_type = 1;
        $request->discount = 5;
        $request->delivery = 9.5;
        $request->delivery_type = 2;
        $request->delivery_time_min = new StringableDateImmutable('2024-01-31');
        $request->delivery_time_max = new StringableDateImmutable('2024-02-07');
        $request->delivery_city = 'Minsk';
        $request->client_name = 'Jane';
        $request->client_surname = 'Doe';
        $request->pay_type = 1;
        $request->pay_date_execution = new StringableDateTimeImmutable('2024-01-31T10:20:30');
        $request->locale = 'en';
        $request->cur_rate = 1.0;
        $request->currency = 'EUR';
        $request->measure = 'm';
        $request->name = 'Order name';
        $request->description = 'A description';
        $request->step = 1;
        $request->address_equal = 1;
        $request->weight_gross = 2.25;
        $request->bank_details = null;

        return $request;
    }
}
