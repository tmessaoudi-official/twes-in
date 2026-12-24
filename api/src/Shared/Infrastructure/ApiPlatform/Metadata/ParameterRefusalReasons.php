<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\ApiPlatform\Metadata;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use App\Shared\Infrastructure\Validation\DefaultRefusalReasons;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Validator\Constraint;

/**
 * Gives the constraints API Platform builds from a query parameter's schema the reason their kind says, as a written
 * field's have it (`DefaultRefusalReasons`), so a price asked for a quantity that is none says so. A kind with no reason
 * true of every use (a pattern) takes the one its parameter names under `REASON`. A list's parameters are left as they
 * are: `InvalidFilterListener` answers them as the filters they are. Runs after API Platform built the constraints
 * (1000) and before the metadata is cached (-10).
 */
#[AsDecorator('api_platform.metadata.resource.metadata_collection_factory', priority: 90)]
final readonly class ParameterRefusalReasons implements ResourceMetadataCollectionFactoryInterface
{
    /** The extra property a parameter names its pattern's reason under. */
    public const string REASON = 'refusal_reason';

    public function __construct(#[AutowireDecorated] private ResourceMetadataCollectionFactoryInterface $inner)
    {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->inner->create($resourceClass);
        foreach ($collection as $resource) {
            foreach ($resource->getOperations() ?? [] as $operation) {
                if ($operation instanceof CollectionOperationInterface) {
                    continue;
                }
                foreach ($operation->getParameters() ?? [] as $parameter) {
                    $constraints = $parameter->getConstraints();
                    $reason = $parameter->getExtraProperties()[self::REASON] ?? null;
                    DefaultRefusalReasons::give(
                        array_filter(\is_array($constraints) ? $constraints : [$constraints], static fn (mixed $one): bool => $one instanceof Constraint),
                        \is_string($reason) ? $reason : null,
                    );
                }
            }
        }

        return $collection;
    }
}
