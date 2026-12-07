<?php

declare(strict_types=1);

namespace App\Api\Order\Soap;

use App\Api\Order\Repository\OrdersRepository;
use App\Api\Order\Search\OrderSearchIndexer;
use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\CreateOrderResponse;
use App\Api\Order\Soap\Dto\OrderData;
use App\Api\Order\Soap\Dto\UpdateOrderRequest;
use App\Api\Order\Soap\Dto\UpdateOrderResponse;
use App\Api\Order\Soap\Exception\ClientSoapFault;
use App\Api\Order\Soap\Exception\ServerSoapFault;
use App\Api\Order\Soap\Idempotency\CreateOrderIdempotency;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * SOAP service handler behind the SoapServer: validates the decoded request
 * DTO with the shared contract rule set, persists via the repository and
 * returns the resulting stored order. After every successful write the
 * stored row is pushed into the Manticore search index (best-effort sync —
 * see OrderSearchIndexer; sync failures never affect the response).
 * CreateOrder runs behind short-window idempotency (CreateOrderIdempotency):
 * identical payloads within the TTL replay the original response instead of
 * inserting a second row. Violations and a missing order raise a
 * ClientSoapFault, database failures a ServerSoapFault — both SoapFault
 * exceptions, which propagate out of SoapServer::handle() so the controller
 * can render the fault envelope and map the fault code to the HTTP status.
 */
final class OrderSoapHandler
{
    public const NOT_FOUND_MESSAGE = 'order not found';

    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly OrdersRepository $repository,
        private readonly OrderSearchIndexer $searchIndexer,
        private readonly CreateOrderIdempotency $idempotency,
    ) {
    }

    public function CreateOrder(CreateOrderRequest $request): CreateOrderResponse
    {
        $this->assertValid($request);

        return $this->idempotency->execute(
            $request,
            function (CreateOrderRequest $request): CreateOrderResponse {
                try {
                    $stored = $this->repository->insert($request->toRow());
                } catch (\Throwable) {
                    throw new ServerSoapFault();
                }

                $this->searchIndexer->index($stored);

                return new CreateOrderResponse(OrderData::fromRow($stored));
            },
        );
    }

    public function UpdateOrder(UpdateOrderRequest $request): UpdateOrderResponse
    {
        $this->assertValid($request);

        $id = $request->id();

        try {
            $found = $this->repository->findById($id);
        } catch (\Throwable) {
            throw new ServerSoapFault();
        }

        if (null === $found) {
            throw new ClientSoapFault(self::NOT_FOUND_MESSAGE);
        }

        try {
            $stored = $this->repository->update($id, $request->toPatch());
        } catch (\Throwable) {
            throw new ServerSoapFault();
        }

        if (null === $stored) {
            throw new ClientSoapFault(self::NOT_FOUND_MESSAGE);
        }

        $this->searchIndexer->index($stored);

        return new UpdateOrderResponse(OrderData::fromRow($stored));
    }

    public function assertValid(object $request): void
    {
        $violations = $this->validator->validate($request);
        if (0 === \count($violations)) {
            return;
        }

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
        }

        throw new ClientSoapFault(implode("\n", $messages));
    }
}
