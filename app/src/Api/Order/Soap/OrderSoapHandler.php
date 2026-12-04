<?php

declare(strict_types=1);

namespace App\Api\Order\Soap;

use App\Api\Order\Repository\OrdersRepository;
use App\Api\Order\Soap\Dto\CreateOrderRequest;
use App\Api\Order\Soap\Dto\CreateOrderResponse;
use App\Api\Order\Soap\Dto\OrderData;
use App\Api\Order\Soap\Dto\UpdateOrderRequest;
use App\Api\Order\Soap\Dto\UpdateOrderResponse;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * SOAP service handler behind the SoapServer: validates the decoded request
 * DTO with the shared contract rule set, persists via the repository and
 * returns the resulting stored order. Violations and a missing order surface
 * as Client faults carrying every message; database failures surface as a
 * Server fault that never leaks internals. The controller reads
 * $lastFaultCode after SoapServer::handle() to map Server faults to HTTP 500.
 */
final class OrderSoapHandler
{
    public const NOT_FOUND_MESSAGE = 'order not found';

    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly OrdersRepository $repository,
    ) {
    }

    private ?string $lastFaultCode = null;

    /**
     * Fault code of the last dispatched operation ("Client" or "Server").
     */
    public function lastFaultCode(): ?string
    {
        return $this->lastFaultCode;
    }

    /**
     * Clears the fault-code state before a new dispatch.
     */
    public function resetFaultCode(): void
    {
        $this->lastFaultCode = null;
    }

    public function CreateOrder(object $request): CreateOrderResponse
    {
        $this->lastFaultCode = null;
        \assert($request instanceof CreateOrderRequest);
        $this->assertValid($request);

        try {
            $stored = $this->repository->insert($request->toRow());
        } catch (\SoapFault $fault) {
            throw $fault;
        } catch (\Throwable) {
            throw $this->serverFault();
        }

        return new CreateOrderResponse(OrderData::fromRow($stored));
    }

    public function UpdateOrder(object $request): UpdateOrderResponse
    {
        $this->lastFaultCode = null;
        \assert($request instanceof UpdateOrderRequest);
        $this->assertValid($request);

        $id = $request->id();

        try {
            if (null === $this->repository->findById($id)) {
                throw $this->clientFault(self::NOT_FOUND_MESSAGE);
            }

            $stored = $this->repository->update($id, $request->toPatch());
            if (null === $stored) {
                throw $this->clientFault(self::NOT_FOUND_MESSAGE);
            }
        } catch (\SoapFault $fault) {
            throw $fault;
        } catch (\Throwable) {
            throw $this->serverFault();
        }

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

        throw $this->clientFault(implode("\n", $messages));
    }

    private function clientFault(string $message): \SoapFault
    {
        $this->lastFaultCode = 'Client';

        return new \SoapFault('Client', $message);
    }

    private function serverFault(): \SoapFault
    {
        $this->lastFaultCode = 'Server';

        return new \SoapFault('Server', 'Internal server error.');
    }
}
