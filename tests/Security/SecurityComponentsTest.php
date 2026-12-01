<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Order;
use App\Security\ApiAuthSubscriber;
use App\Security\ApiTokenAuthenticator;
use App\Security\ApiUser;
use App\Security\CurrentApiUserValueResolver;
use App\Security\OrderAuthorizationChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SecurityComponentsTest extends TestCase
{
    public function testCurrentApiUserValueResolverReturnsEmptyForNonApiUserArgument(): void
    {
        $resolver = new CurrentApiUserValueResolver();
        $request = Request::create('/api/orders', 'GET');
        $argument = new ArgumentMetadata('id', 'string', false, false, null);

        self::assertSame([], $resolver->resolve($request, $argument));
    }

    public function testCurrentApiUserValueResolverThrowsUnauthorizedWhenUserAttributeMissing(): void
    {
        $resolver = new CurrentApiUserValueResolver();
        $request = Request::create('/api/orders', 'GET');
        $argument = new ArgumentMetadata('user', ApiUser::class, false, false, null);

        $this->expectException(UnauthorizedHttpException::class);

        $resolver->resolve($request, $argument);
    }

    public function testCurrentApiUserValueResolverReturnsAuthenticatedUserFromAttributes(): void
    {
        $resolver = new CurrentApiUserValueResolver();
        $user = new ApiUser('user-1', ['ROLE_USER']);
        $request = Request::create('/api/orders', 'GET');
        $request->attributes->set(ApiAuthSubscriber::USER_ATTRIBUTE, $user);
        $argument = new ArgumentMetadata('user', ApiUser::class, false, false, null);

        self::assertSame([$user], $resolver->resolve($request, $argument));
    }

    public function testOrderAuthorizationCheckerAllowsOwnerAndAdmin(): void
    {
        $checker = new OrderAuthorizationChecker();
        $order = new Order();
        $order->setOwnerId('user-1');

        $owner = new ApiUser('user-1', ['ROLE_USER']);
        $admin = new ApiUser('admin-1', ['ROLE_ADMIN']);

        $this->expectNotToPerformAssertions();

        $checker->assertCanView($order, $owner);
        $checker->assertCanCancel($order, $owner);
        $checker->assertCanView($order, $admin);
        $checker->assertCanCancel($order, $admin);
    }

    public function testOrderAuthorizationCheckerDeniesNonOwnerNonAdminOnView(): void
    {
        $checker = new OrderAuthorizationChecker();
        $order = new Order();
        $order->setOwnerId('user-1');
        $otherUser = new ApiUser('user-2', ['ROLE_USER']);

        $this->expectException(AccessDeniedHttpException::class);

        $checker->assertCanView($order, $otherUser);
    }

    public function testOrderAuthorizationCheckerDeniesNonOwnerNonAdminOnCancel(): void
    {
        $checker = new OrderAuthorizationChecker();
        $order = new Order();
        $order->setOwnerId('user-1');
        $otherUser = new ApiUser('user-2', ['ROLE_USER']);

        $this->expectException(AccessDeniedHttpException::class);

        $checker->assertCanCancel($order, $otherUser);
    }

    public function testApiAuthSubscriberIgnoresHealthRoute(): void
    {
        $subscriber = new ApiAuthSubscriber(new ApiTokenAuthenticator('user-tok:user-1:ROLE_USER'));
        $request = Request::create('/health', 'GET');
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $subscriber->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertFalse($request->attributes->has(ApiAuthSubscriber::USER_ATTRIBUTE));
    }

    public function testApiAuthSubscriberRejectsTokenWithOnlyGuestRole(): void
    {
        $subscriber = new ApiAuthSubscriber(new ApiTokenAuthenticator('guest-tok:guest-1:ROLE_GUEST'));
        $request = Request::create('/api/orders', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer guest-tok',
        ]);
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $subscriber->onKernelRequest($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        self::assertFalse($request->attributes->has(ApiAuthSubscriber::USER_ATTRIBUTE));
    }

    public function testApiAuthSubscriberAcceptsRoleUserAndSetsRequestAttribute(): void
    {
        $subscriber = new ApiAuthSubscriber(new ApiTokenAuthenticator('user-tok:user-1:ROLE_USER'));
        $request = Request::create('/api/orders', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer user-tok',
        ]);
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $subscriber->onKernelRequest($event);

        self::assertNull($event->getResponse());

        $resolvedUser = $request->attributes->get(ApiAuthSubscriber::USER_ATTRIBUTE);
        self::assertInstanceOf(ApiUser::class, $resolvedUser);
        self::assertSame('user-1', $resolvedUser->id);
        self::assertSame(['ROLE_USER'], $resolvedUser->roles);
    }
}
