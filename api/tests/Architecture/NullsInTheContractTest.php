<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use ApiPlatform\JsonSchema\Schema;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * A property that may be null says so in the contract, or a client generated from it is told « a text » where null
 * arrives: every property an answer writes null in (`skip_null_values` off) and every one a request may leave null.
 */
final class NullsInTheContractTest extends KernelTestCase
{
    public function testAPropertyThatMayBeNullSaysSo(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $resources = $container->get(ResourceMetadataCollectionFactoryInterface::class);
        $described = $container->get(PropertyMetadataFactoryInterface::class);

        $read = 0;
        $silent = [];
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            if (!class_exists($class)) {
                continue;
            }
            foreach ($resources->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    $context = $operation->getNormalizationContext() ?? [];
                    $answered = false === ($context['skip_null_values'] ?? null) ? self::groupsOf($context) : [];
                    $asked = \in_array($operation->getMethod(), ['POST', 'PUT', 'PATCH'], true) && false !== $operation->canDeserialize() ? self::groupsOf($operation->getDenormalizationContext() ?? []) : [];
                    foreach (new \ReflectionClass($class)->getProperties() as $property) {
                        $groups = array_merge(...\array_map(static fn (\ReflectionAttribute $of): array => $of->newInstance()->groups, $property->getAttributes(Groups::class)));
                        $written = [] !== array_intersect($groups, $asked) && !self::refusesNull($property);
                        if (true !== $property->getType()?->allowsNull() || (!$written && [] === array_intersect($groups, $answered))) {
                            continue;
                        }
                        ++$read;
                        if (!self::saysNull($described->create($class, $property->getName())->getSchema() ?? [])) {
                            $silent[] = $property->class.'::'.$property->getName();
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(200, $read, 'the nullable properties are found');
        self::assertSame([], array_values(array_unique($silent)));
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return list<string>
     */
    private static function groupsOf(array $context): array
    {
        return array_values(array_filter((array) ($context['groups'] ?? []), \is_string(...)));
    }

    private static function refusesNull(\ReflectionProperty $property): bool
    {
        return [] !== $property->getAttributes(NotBlank::class) || [] !== $property->getAttributes(NotNull::class);
    }

    /** @param array<array-key, mixed> $schema */
    private static function saysNull(array $schema): bool
    {
        $enum = $schema['enum'] ?? null;
        if (\is_array($enum) && !\in_array(null, $enum, true)) {
            return false;
        }
        // An object of ours: the document writes its reference beside null itself.
        if (Schema::UNKNOWN_TYPE === ($schema['type'] ?? null)) {
            return true;
        }
        if (isset($schema['type'])) {
            return \in_array('null', (array) $schema['type'], true);
        }
        foreach (['anyOf', 'oneOf'] as $several) {
            if (isset($schema[$several])) {
                return array_any((array) $schema[$several], static fn (mixed $one): bool => \is_array($one) && self::saysNull($one));
            }
        }

        // Neither a type nor a reference: any value, null among them.
        return !isset($schema['$ref']);
    }
}
