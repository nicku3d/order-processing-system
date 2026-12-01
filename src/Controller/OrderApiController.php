<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\CreateOrderRequest;
use App\Dto\OrderResponse;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Enum\OrderStatus;
use App\Message\OrderMessage;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Exception\OutOfRangeCurrentPageException;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST API controller for creating, listing, retrieving, and cancelling orders.
 */
final class OrderApiController extends AbstractController
{
    private const MAX_IDEMPOTENCY_KEY_LENGTH = 128;
    private const MAX_PAGE_LIMIT = 100;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderRepository $orderRepository,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[Route('/api/orders', name: 'create_order', methods: ['POST'])]
    public function createOrder(
        #[MapRequestPayload] CreateOrderRequest $dto,
        Request $request,
    ): JsonResponse {
        $rawKey = $request->headers->get('Idempotency-Key');
        $idempotencyKey = $rawKey !== null ? trim($rawKey) : null;
        if ($idempotencyKey === '') {
            $idempotencyKey = null;
        }

        if ($idempotencyKey !== null && strlen($idempotencyKey) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            return new JsonResponse(
                ['error' => sprintf('Idempotency-Key header must not exceed %d characters.', self::MAX_IDEMPOTENCY_KEY_LENGTH)],
                Response::HTTP_BAD_REQUEST,
            );
        }

        if ($idempotencyKey !== null) {
            $existing = $this->orderRepository->findOneByOwnerAndIdempotencyKey('anonymous', $idempotencyKey);
            if ($existing !== null) {
                return new JsonResponse(OrderResponse::fromEntity($existing), Response::HTTP_OK);
            }
        }

        $order = new Order();
        $order->setCustomerName($dto->customerName);
        $order->setEmail($dto->email);
        $order->setAddress($dto->address);
        $order->setCurrency($dto->currency);
        $order->setIdempotencyKey($idempotencyKey);

        foreach ($dto->products as $product) {
            $order->addItem(new OrderItem(
                $order,
                (int) $product->id,
                (int) $product->quantity,
                $product->unitPrice,
            ));
        }

        $this->entityManager->persist($order);
        $this->entityManager->flush();

        $this->bus->dispatch(new OrderMessage($order->getId()));

        return new JsonResponse(
            OrderResponse::fromEntity($order),
            Response::HTTP_CREATED,
            ['Location' => $this->generateUrl('get_order', ['id' => $order->getId()])],
        );
    }

    #[Route('/api/orders/{id}', name: 'get_order', methods: ['GET'])]
    public function getOrder(string $id): JsonResponse
    {
        $order = $this->orderRepository->find($id);
        if ($order === null) {
            return new JsonResponse(['error' => 'Order not found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(OrderResponse::fromEntity($order), Response::HTTP_OK);
    }

    #[Route('/api/orders', name: 'get_orders', methods: ['GET'])]
    public function getOrders(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(self::MAX_PAGE_LIMIT, max(1, (int) $request->query->get('limit', 10)));

        $statusParam = $request->query->get('status');
        $status = null;
        if ($statusParam !== null && $statusParam !== '') {
            $status = OrderStatus::tryFrom((string) $statusParam);
            if ($status === null) {
                return new JsonResponse(['error' => 'Invalid status filter'], Response::HTTP_BAD_REQUEST);
            }
        }

        $queryBuilder = $this->orderRepository->createListQueryBuilder(null, $status);
        $pager = new Pagerfanta(new QueryAdapter($queryBuilder));
        $pager->setMaxPerPage($limit);

        try {
            $pager->setCurrentPage($page);
        } catch (OutOfRangeCurrentPageException) {
            return new JsonResponse([
                'error' => 'Page not found',
                'meta' => [
                    'currentPage' => $page,
                    'totalPages' => $pager->getNbPages(),
                    'totalItems' => $pager->getNbResults(),
                    'itemsPerPage' => $pager->getMaxPerPage(),
                ],
            ], Response::HTTP_NOT_FOUND);
        }

        $orders = array_values(array_map(
            static fn (Order $order): array => OrderResponse::fromEntity($order),
            iterator_to_array($pager->getCurrentPageResults()),
        ));

        return new JsonResponse([
            'data' => $orders,
            'meta' => [
                'currentPage' => $pager->getCurrentPage(),
                'totalPages' => $pager->getNbPages(),
                'totalItems' => $pager->getNbResults(),
                'itemsPerPage' => $pager->getMaxPerPage(),
            ],
        ], Response::HTTP_OK);
    }

    #[Route('/api/orders/{id}/cancel', name: 'cancel_order', methods: ['POST'])]
    public function cancelOrder(string $id): JsonResponse
    {
        $order = $this->orderRepository->find($id);
        if ($order === null) {
            return new JsonResponse(['error' => 'Order not found'], Response::HTTP_NOT_FOUND);
        }

        $order->cancel();
        $this->entityManager->flush();

        return new JsonResponse(OrderResponse::fromEntity($order), Response::HTTP_OK);
    }
}
