<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\ApiExceptionSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class ApiExceptionSubscriberTest extends TestCase
{
    public function testIgnoresNonApiAndNonHealthRoutes(): void
    {
        $subscriber = new ApiExceptionSubscriber(debug: false);
        $event = $this->createExceptionEvent('/other', new \RuntimeException('Unexpected failure'));

        $subscriber->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    public function testMasksInternalExceptionWhenDebugIsFalseAndExposesWhenDebugIsTrue(): void
    {
        $exception = new \RuntimeException('sensitive db password');

        $prodSubscriber = new ApiExceptionSubscriber(debug: false);
        $prodEvent = $this->createExceptionEvent('/api/orders', $exception);
        $prodSubscriber->onKernelException($prodEvent);

        $prodResponse = $prodEvent->getResponse();
        self::assertNotNull($prodResponse);
        self::assertSame(500, $prodResponse->getStatusCode());
        self::assertSame(['error' => 'Internal server error'], json_decode((string) $prodResponse->getContent(), true));

        $debugSubscriber = new ApiExceptionSubscriber(debug: true);
        $debugEvent = $this->createExceptionEvent('/api/orders', $exception);
        $debugSubscriber->onKernelException($debugEvent);

        $debugResponse = $debugEvent->getResponse();
        self::assertNotNull($debugResponse);
        self::assertSame(500, $debugResponse->getStatusCode());
        self::assertSame(['error' => 'sensitive db password'], json_decode((string) $debugResponse->getContent(), true));
    }

    public function testDirectValidationFailedExceptionReturnsUnprocessableEntityWithViolations(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation(
                'This value should not be blank.',
                null,
                [],
                null,
                'customerName',
                '',
            ),
        ]);
        $exception = new ValidationFailedException(new \stdClass(), $violations);

        $subscriber = new ApiExceptionSubscriber(debug: false);
        $event = $this->createExceptionEvent('/api/orders', $exception);

        $subscriber->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'error' => 'Validation failed',
            'violations' => [
                [
                    'field' => 'customerName',
                    'message' => 'This value should not be blank.',
                ],
            ],
        ], json_decode((string) $response->getContent(), true));
    }

    public function testNotEncodableAndJsonExceptionReturnBadRequest(): void
    {
        $subscriber = new ApiExceptionSubscriber(debug: false);

        foreach ([new NotEncodableValueException('Syntax error'), new \JsonException('Syntax error')] as $exception) {
            $event = $this->createExceptionEvent('/api/orders', $exception);
            $subscriber->onKernelException($event);

            $response = $event->getResponse();
            self::assertNotNull($response);
            self::assertSame(400, $response->getStatusCode());
            self::assertSame(['error' => 'Malformed JSON payload'], json_decode((string) $response->getContent(), true));
        }
    }

    public function testNotNormalizableValueExceptionReturnsUnprocessableEntity(): void
    {
        $exception = NotNormalizableValueException::createForUnexpectedDataType(
            'Expected integer, got string.',
            'abc',
            ['int'],
            'quantity',
        );

        $subscriber = new ApiExceptionSubscriber(debug: false);
        $event = $this->createExceptionEvent('/api/orders', $exception);

        $subscriber->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(422, $response->getStatusCode());
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);
        self::assertSame('Expected integer, got string.', $decoded['error']);
    }

    public function testHttpExceptionPreservesStatusCodeAndCustomHeaders(): void
    {
        $subscriber = new ApiExceptionSubscriber(debug: false);

        $tooManyRequests = new HttpException(429, 'Rate limit exceeded', null, ['Retry-After' => '60']);
        $rateLimitEvent = $this->createExceptionEvent('/api/orders', $tooManyRequests);
        $subscriber->onKernelException($rateLimitEvent);

        $rateLimitResponse = $rateLimitEvent->getResponse();
        self::assertNotNull($rateLimitResponse);
        self::assertSame(429, $rateLimitResponse->getStatusCode());
        self::assertSame('60', $rateLimitResponse->headers->get('Retry-After'));
        self::assertSame(['error' => 'Rate limit exceeded'], json_decode((string) $rateLimitResponse->getContent(), true));

        $unauthorized = new HttpException(401, 'Authentication required', null, ['WWW-Authenticate' => 'Bearer']);
        $authEvent = $this->createExceptionEvent('/health', $unauthorized);
        $subscriber->onKernelException($authEvent);

        $authResponse = $authEvent->getResponse();
        self::assertNotNull($authResponse);
        self::assertSame(401, $authResponse->getStatusCode());
        self::assertSame('Bearer', $authResponse->headers->get('WWW-Authenticate'));
        self::assertSame(['error' => 'Authentication required'], json_decode((string) $authResponse->getContent(), true));
    }

    public function testDomainExceptionReturnsConflict(): void
    {
        $subscriber = new ApiExceptionSubscriber(debug: false);
        $event = $this->createExceptionEvent('/api/orders/123/cancel', new \DomainException('Processed order cannot be cancelled'));

        $subscriber->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Processed order cannot be cancelled'],
            json_decode((string) $response->getContent(), true),
        );
    }

    private function createExceptionEvent(string $path, \Throwable $throwable): ExceptionEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create($path, 'GET');

        return new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $throwable);
    }
}
