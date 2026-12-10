<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\ApiPlatform\Metadata;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * An exception extending one of API Platform's error resources (`Unavailable`, a `ValidationException` carrying a
 * Retry-After) is answered as that resource. API Platform takes the subclass for a resource, as it is one, then finds no
 * operation on it, since PHP attributes are not inherited, and the error listener fails with « Operation "" not found ».
 * A throwable described by nothing of its own is described here by its nearest parent that is.
 */
#[AsDecorator('api_platform.metadata.resource.metadata_collection_factory', priority: 110)]
final readonly class ErrorsAsTheirParent implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(#[AutowireDecorated] private ResourceMetadataCollectionFactoryInterface $inner)
    {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->inner->create($resourceClass);
        if (0 !== \count($collection) || !is_a($resourceClass, \Throwable::class, true)) {
            return $collection;
        }
        for ($parent = get_parent_class($resourceClass); false !== $parent; $parent = get_parent_class($parent)) {
            $described = $this->inner->create($parent);
            if (0 !== \count($described)) {
                return $described;
            }
        }

        return $collection;
    }
}
