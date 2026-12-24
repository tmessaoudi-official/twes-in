<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Request;

/**
 * Off debug, API Platform puts « Internal Server Error » in the detail of every 5xx, as a server error's message may
 * say what it should not. A problem's detail is written to be read: a full disk or a database out of reach keeps its
 * own, as with debug on. An error that is no problem still says nothing of itself.
 *
 * @implements ProviderInterface<object>
 */
#[AsDecorator('api_platform.state.error_provider')]
final readonly class ProblemsInTheirOwnWords implements ProviderInterface
{
    /** @param ProviderInterface<object> $inner */
    public function __construct(#[AutowireDecorated] private ProviderInterface $inner)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $error = $this->inner->provide($operation, $uriVariables, $context);
        $request = $context['request'] ?? null;
        $met = $request instanceof Request ? $request->attributes->get('exception') : null;
        if ($met instanceof ProblemExceptionInterface && $met !== $error && \is_object($error) && method_exists($error, 'setDetail')) {
            $error->setDetail($met->getDetail());
        }

        return $error;
    }
}
