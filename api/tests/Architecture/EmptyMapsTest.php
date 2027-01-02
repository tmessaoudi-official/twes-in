<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

/**
 * What the contract declares as an object keyed by free names is one when empty too: PHP writes an empty array as a
 * list, `[]`, so a client reading the contract to the letter refuses the answer. A map is handed over as an
 * `ArrayObject`, by its own type or a callback, and the operation keeps an empty one.
 */
final class EmptyMapsTest extends KernelTestCase
{
    public function testAnEmptyMapLeavesAsTheObjectTheContractDeclares(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $resources = $container->get(ResourceMetadataCollectionFactoryInterface::class);

        $violations = [];
        $read = 0;
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            foreach ($resources->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $name => $operation) {
                    self::assertInstanceOf(HttpOperation::class, $operation);
                    $answered = self::answeredBy($operation);
                    if (null === $answered || 'DELETE' === $operation->getMethod()) {
                        continue;
                    }
                    $context = $operation->getNormalizationContext() ?? [];
                    $callbacks = $context[AbstractNormalizer::CALLBACKS] ?? [];
                    self::assertIsArray($callbacks);
                    foreach (self::mapsOf($answered, array_filter((array) ($context['groups'] ?? []), \is_string(...))) as $property => $isTheMap) {
                        ++$read;
                        if (true !== ($context[AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS] ?? false)) {
                            $violations[] = "$name: $property, the operation writes an empty object as a list";
                        }
                        if ($isTheMap && !isset($callbacks[$property]) && !self::isArrayObject($answered, $property)) {
                            $violations[] = "$name: $property, an array handed over as it is";
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(40, $read, 'the maps of the contract are found');
        self::assertSame([], $violations);
    }

    /** @return ?class-string what the operation answers, null for nothing */
    private static function answeredBy(HttpOperation $operation): ?string
    {
        $output = $operation->getOutput();
        $class = \is_array($output) ? $output['class'] ?? null : $operation->getClass();

        return \is_string($class) && class_exists($class) ? $class : null;
    }

    /**
     * The properties of these groups whose schema holds a map, each with whether it is the map itself rather than holds one deeper.
     *
     * @param class-string  $class
     * @param array<string> $groups
     *
     * @return array<string, bool>
     */
    private static function mapsOf(string $class, array $groups): array
    {
        $maps = [];
        foreach (new \ReflectionClass($class)->getProperties() as $property) {
            $declared = ($property->getAttributes(ApiProperty::class)[0] ?? null)?->newInstance()->getSchema();
            $of = ($property->getAttributes(Groups::class)[0] ?? null)?->newInstance()->groups ?? [];
            if (null === $declared || [] === array_intersect($of, $groups) || !self::holdsAMap($declared)) {
                continue;
            }
            $choices = \is_array($declared['anyOf'] ?? null) ? $declared['anyOf'] : [$declared];
            $maps[$property->getName()] = [] !== array_filter($choices, static fn (mixed $schema): bool => \is_array($schema) && isset($schema['additionalProperties']));
        }

        return $maps;
    }

    /**
     * Whether a map is declared there or deeper; a value that may be a list as well as a map is either when empty.
     *
     * @param array<mixed> $schema
     */
    private static function holdsAMap(array $schema): bool
    {
        if (\in_array('array', array_column(array_filter((array) ($schema['anyOf'] ?? []), \is_array(...)), 'type'), true)) {
            return false;
        }
        if (isset($schema['additionalProperties'])) {
            return true;
        }

        return [] !== array_filter($schema, static fn (mixed $part): bool => \is_array($part) && self::holdsAMap($part));
    }

    /** @param class-string $class */
    private static function isArrayObject(string $class, string $property): bool
    {
        $type = new \ReflectionProperty($class, $property)->getType();

        return $type instanceof \ReflectionNamedType && \ArrayObject::class === $type->getName();
    }
}
