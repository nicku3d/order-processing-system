<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Message\OrderMessage;
use App\MessageHandler\OrderMessageHandler;
use App\Tests\DatabaseTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class OrderApiControllerTest extends WebTestCase
{
    use DatabaseTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->resetDatabaseSchema();
    }

    public function testCreateOrderSuccess(): void
    {
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', ['CONTENT_TYPE' => 'application/json']),
            (string) json_encode([
                'customerName' => 'Jan Kowalski',
                'email' => 'jan.kowalski@example.com',
                'address' => 'ul. Warszawska 10, Kraków',
                'currency' => 'EUR',
                'products' => [
                    ['id' => 1, 'quantity' => 2, 'unitPrice' => 500],
                    ['id' => 3, 'quantity' => 1, 'unitPrice' => 1200],
                ],
            ]),
        );

        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('Location', '/api/orders/' . json_decode((string) $this->client->getResponse()->getContent(), true)['id']);
        $this->assertJson((string) $this->client->getResponse()->getContent());

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $this->assertNotEmpty($data['id']);
        $this->assertSame('Jan Kowalski', $data['customerName']);
        $this->assertSame('jan.kowalski@example.com', $data['email']);
        $this->assertSame('ul. Warszawska 10, Kraków', $data['address']);
        $this->assertSame('EUR', $data['currency']);
        $this->assertSame('pending', $data['status']);
        $this->assertSame(2200, $data['totalAmount']);
        $this->assertCount(2, $data['items']);
        $this->assertSame([
            'productId' => 1,
            'quantity' => 2,
            'unitPrice' => 500,
            'lineTotal' => 1000,
        ], $data['items'][0]);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $data['createdAt']));
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $data['updatedAt']));
    }

    public function testCreateOrderValidationErrors(): void
    {
        $invalidPayloads = [
            'invalid email' => [
                'customerName' => 'Jan Kowalski',
                'email' => 'not-an-email',
                'address' => 'ul. Warszawska 10',
                'products' => [['id' => 1, 'quantity' => 1]],
            ],
            'blank customerName' => [
                'customerName' => '',
                'email' => 'jan@example.com',
                'address' => 'ul. Warszawska 10',
                'products' => [['id' => 1, 'quantity' => 1]],
            ],
            'empty products' => [
                'customerName' => 'Jan Kowalski',
                'email' => 'jan@example.com',
                'address' => 'ul. Warszawska 10',
                'products' => [],
            ],
            'zero quantity' => [
                'customerName' => 'Jan Kowalski',
                'email' => 'jan@example.com',
                'address' => 'ul. Warszawska 10',
                'products' => [['id' => 1, 'quantity' => 0]],
            ],
            'negative unitPrice' => [
                'customerName' => 'Jan Kowalski',
                'email' => 'jan@example.com',
                'address' => 'ul. Warszawska 10',
                'products' => [['id' => 1, 'quantity' => 1, 'unitPrice' => -10]],
            ],
            'invalid currency' => [
                'customerName' => 'Jan Kowalski',
                'email' => 'jan@example.com',
                'address' => 'ul. Warszawska 10',
                'currency' => 'usd',
                'products' => [['id' => 1, 'quantity' => 1]],
            ],
        ];

        foreach ($invalidPayloads as $case => $payload) {
            $this->client->request(
                'POST',
                '/api/orders',
                [],
                [],
                $this->authHeaders('test-user-1-token', ['CONTENT_TYPE' => 'application/json']),
                (string) json_encode($payload),
            );

            $this->assertResponseStatusCodeSame(422, sprintf('Expected 422 for case "%s"', $case));
            $response = json_decode((string) $this->client->getResponse()->getContent(), true);
            $this->assertSame('Validation failed', $response['error']);
            $this->assertNotEmpty($response['violations']);
            $this->assertArrayHasKey('field', $response['violations'][0]);
            $this->assertArrayHasKey('message', $response['violations'][0]);
        }
    }

    public function testCreateOrderMalformedJsonAndInvalidTypes(): void
    {
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', ['CONTENT_TYPE' => 'application/json']),
            '{invalid json',
        );

        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertContains($statusCode, [400, 422]);
        $this->assertNotSame(500, $statusCode);
        $malformedResponse = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('error', $malformedResponse);

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', ['CONTENT_TYPE' => 'application/json']),
            (string) json_encode([
                'customerName' => 123,
                'email' => 'jan@example.com',
                'address' => 'ul. Warszawska 10',
                'products' => [['id' => 'abc', 'quantity' => 1]],
            ]),
        );

        $typeStatusCode = $this->client->getResponse()->getStatusCode();
        $this->assertContains($typeStatusCode, [400, 422]);
        $this->assertNotSame(500, $typeStatusCode);
        $typeResponse = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('error', $typeResponse);
    }

    public function testCreateOrderIdempotencyKey(): void
    {
        $payload = (string) json_encode([
            'customerName' => 'Jan Kowalski',
            'email' => 'jan@example.com',
            'address' => 'ul. Warszawska 10',
            'products' => [['id' => 1, 'quantity' => 2, 'unitPrice' => 300]],
        ]);

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => 'idem-key-001',
            ]),
            $payload,
        );

        $this->assertResponseStatusCodeSame(201);
        $first = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => 'idem-key-001',
            ]),
            $payload,
        );

        $this->assertResponseStatusCodeSame(200);
        $second = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($first['id'], $second['id']);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertSame(1, $entityManager->getRepository(Order::class)->count([]));
    }

    public function testGetOrderAndNotFound(): void
    {
        $created = $this->createOrderViaApi('test-user-1-token', 'Anna Nowak', 'anna.nowak@example.com');

        $this->client->request('GET', '/api/orders/' . $created['id'], [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);

        $fetched = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($created['id'], $fetched['id']);
        $this->assertSame('Anna Nowak', $fetched['customerName']);
        $this->assertSame('anna.nowak@example.com', $fetched['email']);
        $this->assertSame(1200, $fetched['totalAmount']);

        $this->client->request(
            'GET',
            '/api/orders/00000000-0000-0000-0000-000000000000',
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );
        $this->assertResponseStatusCodeSame(404);
        $notFound = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Order not found', $notFound['error']);
    }

    public function testGetOrdersEmptyDatabase(): void
    {
        $this->client->request('GET', '/api/orders', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $this->assertJson((string) $this->client->getResponse()->getContent());

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame([], $response['data']);
        $this->assertSame([
            'currentPage' => 1,
            'totalPages' => 1,
            'totalItems' => 0,
            'itemsPerPage' => 10,
        ], $response['meta']);
    }

    public function testGetOrders(): void
    {
        $this->seedOrders(1, 'user-1');

        $this->client->request('GET', '/api/orders', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $this->assertJson((string) $this->client->getResponse()->getContent());

        $orders = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($orders);
        $this->assertArrayHasKey('data', $orders);
        $this->assertGreaterThan(0, count($orders['data']));
        $this->assertArrayHasKey('id', $orders['data'][0]);
        $this->assertArrayHasKey('customerName', $orders['data'][0]);
        $this->assertArrayHasKey('email', $orders['data'][0]);
        $this->assertArrayHasKey('address', $orders['data'][0]);
        $this->assertArrayHasKey('items', $orders['data'][0]);
        $this->assertArrayHasKey('totalAmount', $orders['data'][0]);
        $this->assertArrayHasKey('currency', $orders['data'][0]);
        $this->assertArrayHasKey('status', $orders['data'][0]);
        $this->assertArrayHasKey('createdAt', $orders['data'][0]);
        $this->assertArrayHasKey('updatedAt', $orders['data'][0]);
    }

    public function testGetOrdersPaginationAndLimits(): void
    {
        $seededIds = $this->seedOrders(15, 'user-1');

        $this->client->request('GET', '/api/orders?page=1&limit=5', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $page1 = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(5, $page1['data']);
        $this->assertSame(1, $page1['meta']['currentPage']);
        $this->assertSame(3, $page1['meta']['totalPages']);
        $this->assertSame(15, $page1['meta']['totalItems']);
        $this->assertSame(5, $page1['meta']['itemsPerPage']);
        $this->assertSame($seededIds[14], $page1['data'][0]['id']);

        $this->client->request('GET', '/api/orders?page=3&limit=5', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $page3 = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(5, $page3['data']);
        $this->assertSame(3, $page3['meta']['currentPage']);
        $this->assertSame($seededIds[0], $page3['data'][4]['id']);

        // Limit above 100 is clamped to 100
        $this->client->request('GET', '/api/orders?limit=200', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $clamped = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(100, $clamped['meta']['itemsPerPage']);
        $this->assertCount(15, $clamped['data']);

        // Out of range page returns 404
        $this->client->request('GET', '/api/orders?page=999&limit=5', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(404);
        $outOfRange = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Page not found', $outOfRange['error']);
        $this->assertSame(3, $outOfRange['meta']['totalPages']);

        // Cancel one order and test ?status= filtering
        $this->client->request(
            'POST',
            '/api/orders/' . $seededIds[0] . '/cancel',
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );
        $this->assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/orders?status=pending&limit=100', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $pending = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(14, $pending['meta']['totalItems']);

        $this->client->request('GET', '/api/orders?status=cancelled', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $cancelled = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(1, $cancelled['meta']['totalItems']);
        $this->assertSame($seededIds[0], $cancelled['data'][0]['id']);

        // Invalid status filter returns 400
        $this->client->request('GET', '/api/orders?status=bogus', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(400);
        $invalidStatus = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Invalid status filter', $invalidStatus['error']);
    }

    public function testCancelOrderAndConflict(): void
    {
        $created = $this->createOrderViaApi('test-user-1-token', 'Piotr Zieliński', 'piotr@example.com');

        $this->client->request(
            'POST',
            '/api/orders/' . $created['id'] . '/cancel',
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );
        $this->assertResponseStatusCodeSame(200);
        $cancelled = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('cancelled', $cancelled['status']);

        $this->client->request(
            'POST',
            '/api/orders/' . $created['id'] . '/cancel',
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );
        $this->assertResponseStatusCodeSame(409);
        $conflict = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('error', $conflict);

        $this->client->request(
            'POST',
            '/api/orders/00000000-0000-0000-0000-000000000000/cancel',
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );
        $this->assertResponseStatusCodeSame(404);
    }

    public function testApiEndpointsRequireAuthentication(): void
    {
        $created = $this->createOrderViaApi('test-user-1-token', 'Auth Check', 'auth@example.com');
        $orderId = $created['id'];

        $requests = [
            ['POST', '/api/orders', (string) json_encode([
                'customerName' => 'No Auth',
                'email' => 'noauth@example.com',
                'address' => 'ul. Prosta 1',
                'products' => [['id' => 1, 'quantity' => 1, 'unitPrice' => 100]],
            ])],
            ['GET', '/api/orders', null],
            ['GET', '/api/orders/' . $orderId, null],
            ['POST', '/api/orders/' . $orderId . '/cancel', null],
        ];

        foreach ($requests as [$method, $uri, $body]) {
            // Missing Authorization header
            $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], $body);
            $this->assertResponseStatusCodeSame(401, sprintf('Missing token for %s %s', $method, $uri));
            $this->assertResponseHeaderSame('WWW-Authenticate', 'Bearer');

            // Invalid Bearer token
            $this->client->request(
                $method,
                $uri,
                [],
                [],
                $this->authHeaders('invalid-token', ['CONTENT_TYPE' => 'application/json']),
                $body,
            );
            $this->assertResponseStatusCodeSame(401, sprintf('Invalid token for %s %s', $method, $uri));
            $this->assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        }
    }

    public function testCrossUserIdorForbidden(): void
    {
        $user1Order = $this->createOrderViaApi('test-user-1-token', 'User One', 'u1@example.com');

        $this->client->request(
            'GET',
            '/api/orders/' . $user1Order['id'],
            [],
            [],
            $this->authHeaders('test-user-2-token'),
        );
        $this->assertResponseStatusCodeSame(403);

        $this->client->request(
            'POST',
            '/api/orders/' . $user1Order['id'] . '/cancel',
            [],
            [],
            $this->authHeaders('test-user-2-token'),
        );
        $this->assertResponseStatusCodeSame(403);
    }

    public function testOrderListingIsScopedToOwnerAndAdminSeesAll(): void
    {
        $user1Order = $this->createOrderViaApi('test-user-1-token', 'User One', 'u1@example.com');
        $user2Order = $this->createOrderViaApi('test-user-2-token', 'User Two', 'u2@example.com');

        // user-1 only sees user-1 orders
        $this->client->request('GET', '/api/orders', [], [], $this->authHeaders('test-user-1-token'));
        $this->assertResponseStatusCodeSame(200);
        $u1List = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(1, $u1List['meta']['totalItems']);
        $this->assertSame($user1Order['id'], $u1List['data'][0]['id']);

        // user-2 only sees user-2 orders
        $this->client->request('GET', '/api/orders', [], [], $this->authHeaders('test-user-2-token'));
        $this->assertResponseStatusCodeSame(200);
        $u2List = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(1, $u2List['meta']['totalItems']);
        $this->assertSame($user2Order['id'], $u2List['data'][0]['id']);

        // admin sees all orders and can view/cancel any order
        $this->client->request('GET', '/api/orders', [], [], $this->authHeaders('test-admin-token'));
        $this->assertResponseStatusCodeSame(200);
        $adminList = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(2, $adminList['meta']['totalItems']);

        $this->client->request(
            'GET',
            '/api/orders/' . $user1Order['id'],
            [],
            [],
            $this->authHeaders('test-admin-token'),
        );
        $this->assertResponseStatusCodeSame(200);

        $this->client->request(
            'POST',
            '/api/orders/' . $user2Order['id'] . '/cancel',
            [],
            [],
            $this->authHeaders('test-admin-token'),
        );
        $this->assertResponseStatusCodeSame(200);
        $cancelled = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('cancelled', $cancelled['status']);
    }

    public function testIdempotencyKeyIsScopedPerOwner(): void
    {
        $payload = (string) json_encode([
            'customerName' => 'Shared Key Customer',
            'email' => 'shared@example.com',
            'address' => 'ul. Wspólna 1',
            'products' => [['id' => 1, 'quantity' => 1, 'unitPrice' => 250]],
        ]);

        // user-1 creates order with shared key
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => 'shared-idem-key',
            ]),
            $payload,
        );
        $this->assertResponseStatusCodeSame(201);
        $user1First = json_decode((string) $this->client->getResponse()->getContent(), true);

        // user-2 uses the same Idempotency-Key -> creates a separate order
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-2-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => 'shared-idem-key',
            ]),
            $payload,
        );
        $this->assertResponseStatusCodeSame(201);
        $user2First = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNotSame($user1First['id'], $user2First['id']);

        // user-1 replays the same key -> 200 with user-1's original order
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => 'shared-idem-key',
            ]),
            $payload,
        );
        $this->assertResponseStatusCodeSame(200);
        $user1Replay = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($user1First['id'], $user1Replay['id']);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertSame(2, $entityManager->getRepository(Order::class)->count([]));
    }

    public function testHealthEndpoint(): void
    {
        $this->client->request('GET', '/health');
        $this->assertResponseStatusCodeSame(200);
        $this->assertJson((string) $this->client->getResponse()->getContent());

        $health = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(['status' => 'ok', 'database' => 'ok'], $health);
    }

    public function testCreateOrderRejectsOversizedIdempotencyKey(): void
    {
        $payload = (string) json_encode([
            'customerName' => 'Jan Kowalski',
            'email' => 'jan@example.com',
            'address' => 'ul. Warszawska 10',
            'products' => [['id' => 1, 'quantity' => 1, 'unitPrice' => 300]],
        ]);

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => str_repeat('a', 129),
            ]),
            $payload,
        );
        $this->assertResponseStatusCodeSame(400);

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => '   ',
            ]),
            $payload,
        );
        $this->assertResponseStatusCodeSame(201);
        $first = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => '   ',
            ]),
            $payload,
        );
        $this->assertResponseStatusCodeSame(201);
        $second = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->assertNotSame($first['id'], $second['id']);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertSame(2, $entityManager->getRepository(Order::class)->count([]));
    }

    public function testCancelNonExistentOrderReturnsNotFound(): void
    {
        $this->client->request(
            'POST',
            '/api/orders/non-existent-id/cancel',
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );

        $this->assertResponseStatusCodeSame(404);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Order not found', $response['error']);
    }

    public function testEndToEndOrderCreationAsyncProcessingAndCancelConflict(): void
    {
        /** @var InMemoryTransport $amqpTransport */
        $amqpTransport = static::getContainer()->get('messenger.transport.amqp');
        $amqpTransport->reset();

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders('test-user-1-token', ['CONTENT_TYPE' => 'application/json']),
            (string) json_encode([
                'customerName' => 'E2E Customer',
                'email' => 'e2e@example.com',
                'address' => 'ul. Długa 12, Kraków',
                'products' => [['id' => 1, 'quantity' => 2, 'unitPrice' => 500]],
            ]),
        );

        $this->assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);
        $orderId = $created['id'];

        $sent = $amqpTransport->getSent();
        $this->assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        $this->assertInstanceOf(OrderMessage::class, $message);
        $this->assertSame($orderId, $message->getOrderId());

        /** @var OrderMessageHandler $handler */
        $handler = static::getContainer()->get(OrderMessageHandler::class);
        $handler($message);

        $this->client->request(
            'GET',
            '/api/orders/' . $orderId,
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );
        $this->assertResponseStatusCodeSame(200);
        $fetched = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('processed', $fetched['status']);

        $this->client->request(
            'POST',
            '/api/orders/' . $orderId . '/cancel',
            [],
            [],
            $this->authHeaders('test-user-1-token'),
        );
        $this->assertResponseStatusCodeSame(409);
        $conflict = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('error', $conflict);
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function authHeaders(string $token = 'test-user-1-token', array $extra = []): array
    {
        return array_merge(['HTTP_AUTHORIZATION' => 'Bearer ' . $token], $extra);
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrderViaApi(string $token, string $customerName, string $email): array
    {
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            $this->authHeaders($token, ['CONTENT_TYPE' => 'application/json']),
            (string) json_encode([
                'customerName' => $customerName,
                'email' => $email,
                'address' => 'ul. Floriańska 5, Kraków',
                'products' => [['id' => 2, 'quantity' => 3, 'unitPrice' => 400]],
            ]),
        );

        $this->assertResponseStatusCodeSame(201);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return $decoded;
    }

    /**
     * @return list<string>
     */
    private function seedOrders(int $count, string $ownerId = 'user-1'): array
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $baseTime = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $ids = [];

        for ($i = 1; $i <= $count; $i++) {
            $order = new Order();
            $order->setCustomerName("Customer $i");
            $order->setEmail("customer$i@example.com");
            $order->setAddress("Address $i");
            $order->setOwnerId($ownerId);
            $order->addItem(new OrderItem($order, $i, 1, 100 * $i));
            $order->setCreatedAt($baseTime->modify("+$i seconds"));
            $order->setUpdatedAt($baseTime->modify("+$i seconds"));
            $entityManager->persist($order);
            $ids[] = $order->getId();
        }

        $entityManager->flush();

        return $ids;
    }
}
