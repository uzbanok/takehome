<?php

declare(strict_types=1);

namespace App\Api\Order\Controller;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class OrdersSoapController
{
    private const WSDL_CONTENT_TYPE = 'text/xml';

    public function __construct(
        #[Autowire('%kernel.project_dir%/src/Api/Order/Soap/orders.wsdl')]
        private readonly string $wsdlPath,
    ) {
    }

    #[Route('/api/orders/soap', name: 'api_orders_soap_wsdl', methods: ['GET'])]
    public function wsdl(Request $request): Response
    {
        if (!$request->query->has('wsdl')) {
            throw new NotFoundHttpException('The WSDL document is served via /api/orders/soap?wsdl.');
        }

        return new Response(
            (string) file_get_contents($this->wsdlPath),
            Response::HTTP_OK,
            ['Content-Type' => self::WSDL_CONTENT_TYPE],
        );
    }
}
