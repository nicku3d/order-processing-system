<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Converts exceptions thrown on /api and /health routes into structured JSON responses.
 */
final class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug = false,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 10],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        if (!str_starts_with($path, '/api') && !str_starts_with($path, '/health')) {
            return;
        }

        $throwable = $event->getThrowable();

        if ($throwable instanceof ValidationFailedException) {
            $event->setResponse($this->createValidationErrorResponse($throwable->getViolations()));

            return;
        }

        if ($throwable instanceof HttpExceptionInterface) {
            $previous = $throwable->getPrevious();
            $headers = $throwable->getHeaders();

            if ($previous instanceof ValidationFailedException) {
                $event->setResponse($this->createValidationErrorResponse($previous->getViolations(), $headers));

                return;
            }

            if (
                $previous instanceof NotNormalizableValueException
                || $previous instanceof MissingConstructorArgumentsException
                || $previous instanceof PartialDenormalizationException
                || $previous instanceof NotEncodableValueException
                || $previous instanceof \JsonException
                || $throwable instanceof BadRequestHttpException
            ) {
                $statusCode = $throwable->getStatusCode();
                if ($statusCode < 400 || $statusCode >= 500) {
                    $statusCode = Response::HTTP_BAD_REQUEST;
                }

                $event->setResponse(new JsonResponse(
                    ['error' => $throwable->getMessage() !== '' ? $throwable->getMessage() : 'Invalid request payload'],
                    $statusCode,
                    $headers,
                ));

                return;
            }

            $event->setResponse(new JsonResponse(
                ['error' => $throwable->getMessage() !== '' ? $throwable->getMessage() : 'HTTP error'],
                $throwable->getStatusCode(),
                $headers,
            ));

            return;
        }

        if (
            $throwable instanceof NotNormalizableValueException
            || $throwable instanceof MissingConstructorArgumentsException
            || $throwable instanceof PartialDenormalizationException
        ) {
            $event->setResponse(new JsonResponse(
                ['error' => $throwable->getMessage()],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ));

            return;
        }

        if ($throwable instanceof NotEncodableValueException || $throwable instanceof \JsonException) {
            $event->setResponse(new JsonResponse(
                ['error' => 'Malformed JSON payload'],
                Response::HTTP_BAD_REQUEST,
            ));

            return;
        }

        if ($throwable instanceof \DomainException) {
            $event->setResponse(new JsonResponse(
                ['error' => $throwable->getMessage()],
                Response::HTTP_CONFLICT,
            ));

            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => $this->debug ? $throwable->getMessage() : 'Internal server error'],
            Response::HTTP_INTERNAL_SERVER_ERROR,
        ));
    }

    /**
     * @param array<string, string|string[]> $headers
     */
    private function createValidationErrorResponse(ConstraintViolationListInterface $violations, array $headers = []): JsonResponse
    {
        $formattedViolations = [];
        foreach ($violations as $violation) {
            $formattedViolations[] = [
                'field' => $violation->getPropertyPath(),
                'message' => (string) $violation->getMessage(),
            ];
        }

        return new JsonResponse(
            [
                'error' => 'Validation failed',
                'violations' => $formattedViolations,
            ],
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $headers,
        );
    }
}
