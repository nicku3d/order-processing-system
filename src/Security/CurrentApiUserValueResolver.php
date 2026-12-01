<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Resolves authenticated ApiUser controller arguments from request attributes.
 */
final class CurrentApiUserValueResolver implements ValueResolverInterface
{
    /**
     * @return list<ApiUser>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== ApiUser::class) {
            return [];
        }

        $user = $request->attributes->get(ApiAuthSubscriber::USER_ATTRIBUTE);
        if (!$user instanceof ApiUser) {
            throw new UnauthorizedHttpException('Bearer', 'Authentication required');
        }

        return [$user];
    }
}
