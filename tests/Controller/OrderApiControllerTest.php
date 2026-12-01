<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Tests\DatabaseTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
            ['CONTENT_TYPE' => 'application/json'],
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
                ['CONTENT_TYPE' => 'application/json'],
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
            ['CONTENT_TYPE' => 'application/json'],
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
            ['CONTENT_TYPE' => 'application/json'],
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
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => 'idem-key-001',
            ],
            $payload,
        );

        $this->assertResponseStatusCodeSame(201);
        $first = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_IDEMPOTENCY_KEY' => 'idem-key-001',
            ],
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
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'customerName' => 'Anna Nowak',
                'email' => 'anna.nowak@example.com',
                'address' => 'ul. Floriańska 5, Kraków',
                'products' => [['id' => 2, 'quantity' => 3, 'unitPrice' => 400]],
            ]),
        );

        $this->assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->client->request('GET', '/api/orders/' . $created['id']);
        $this->assertResponseStatusCodeSame(200);

        $fetched = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($created['id'], $fetched['id']);
        $this->assertSame('Anna Nowak', $fetched['customerName']);
        $this->assertSame('anna.nowak@example.com', $fetched['email']);
        $this->assertSame(1200, $fetched['totalAmount']);

        $this->client->request('GET', '/api/orders/00000000-0000-0000-0000-000000000000');
        $this->assertResponseStatusCodeSame(404);
        $notFound = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Order not found', $notFound['error']);
    }

    public function testGetOrdersEmptyDatabase(): void
    {
        $this->client->request('GET', '/api/orders');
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
        $this->seedOrders(1);

        $this->client->request('GET', '/api/orders');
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
        $seededIds = $this->seedOrders(15);

        $this->client->request('GET', '/api/orders?page=1&limit=5');
        $this->assertResponseStatusCodeSame(200);
        $page1 = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(5, $page1['data']);
        $this->assertSame(1, $page1['meta']['currentPage']);
        $this->assertSame(3, $page1['meta']['totalPages']);
        $this->assertSame(15, $page1['meta']['totalItems']);
        $this->assertSame(5, $page1['meta']['itemsPerPage']);
        $this->assertSame($seededIds[14], $page1['data'][0]['id']);

        $this->client->request('GET', '/api/orders?page=3&limit=5');
        $this->assertResponseStatusCodeSame(200);
        $page3 = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(5, $page3['data']);
        $this->assertSame(3, $page3['meta']['currentPage']);
        $this->assertSame($seededIds[0], $page3['data'][4]['id']);

        // Limit above 100 is clamped to 100
        $this->client->request('GET', '/api/orders?limit=200');
        $this->assertResponseStatusCodeSame(200);
        $clamped = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(100, $clamped['meta']['itemsPerPage']);
        $this->assertCount(15, $clamped['data']);

        // Out of range page returns 404
        $this->client->request('GET', '/api/orders?page=999&limit=5');
        $this->assertResponseStatusCodeSame(404);
        $outOfRange = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Page not found', $outOfRange['error']);
        $this->assertSame(3, $outOfRange['meta']['totalPages']);

        // Cancel one order and test ?status= filtering
        $this->client->request('POST', '/api/orders/' . $seededIds[0] . '/cancel');
        $this->assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/orders?status=pending&limit=100');
        $this->assertResponseStatusCodeSame(200);
        $pending = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(14, $pending['meta']['totalItems']);

        $this->client->request('GET', '/api/orders?status=cancelled');
        $this->assertResponseStatusCodeSame(200);
        $cancelled = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(1, $cancelled['meta']['totalItems']);
        $this->assertSame($seededIds[0], $cancelled['data'][0]['id']);

        // Invalid status filter returns 400
        $this->client->request('GET', '/api/orders?status=bogus');
        $this->assertResponseStatusCodeSame(400);
        $invalidStatus = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Invalid status filter', $invalidStatus['error']);
    }

    public function testCancelOrderAndConflict(): void
    {
        $this->client->request(
            'POST',
            '/api/orders',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'customerName' => 'Piotr Zieliński',
                'email' => 'piotr@example.com',
                'address' => 'ul. Długa 1, Gdańsk',
                'products' => [['id' => 5, 'quantity' => 1, 'unitPrice' => 1000]],
            ]),
        );
        $this->assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->client->request('POST', '/api/orders/' . $created['id'] . '/cancel');
        $this->assertResponseStatusCodeSame(200);
        $cancelled = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('cancelled', $cancelled['status']);

        $this->client->request('POST', '/api/orders/' . $created['id'] . '/cancel');
        $this->assertResponseStatusCodeSame(409);
        $conflict = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('error', $conflict);

        $this->client->request('POST', '/api/orders/00000000-0000-0000-0000-000000000000/cancel');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testHealthEndpoint(): void
    {
        $this->client->request('GET', '/health');
        $this->assertResponseStatusCodeSame(200);
        $this->assertJson((string) $this->client->getResponse()->getContent());

        $health = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(['status' => 'ok', 'database' => 'ok'], $health);
    }

    /**
     * @return list<string>
     */
    private function seedOrders(int $count): array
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
