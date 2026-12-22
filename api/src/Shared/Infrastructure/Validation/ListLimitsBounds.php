<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use App\Shared\Application\ListLimits;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * The most entries each list may hold (app.list_limits), checked when the container is built: every list the code reads
 * is given a whole number, at least its floor (`ParameterListLimits::FLOORS`, else one), and no other list is named, so
 * a list left out or misspelt stops the start instead of failing the first request that writes one.
 */
final class ListLimitsBounds implements CompilerPassInterface
{
    public const string LIMITS = 'app.list_limits';

    public function process(ContainerBuilder $container): void
    {
        $limits = self::byList($container->getParameter(self::LIMITS));
        if (null === $limits) {
            throw new InvalidArgumentException(\sprintf('%s is a limit for each list; %s is not.', self::LIMITS, json_encode($container->getParameter(self::LIMITS))));
        }
        $read = array_values(array_filter((new \ReflectionClass(ListLimits::class))->getConstants(), \is_string(...)));
        $unread = array_diff(array_keys($limits), $read);
        if ([] !== $unread) {
            throw new InvalidArgumentException(\sprintf('%s names a list nothing reads, %s; those read are %s.', self::LIMITS, implode(', ', $unread), implode(', ', $read)));
        }
        foreach ($read as $list) {
            $most = $limits[$list] ?? null;
            $floor = ParameterListLimits::FLOORS[$list] ?? 1;
            if (!\is_int($most) || $most < $floor) {
                throw new InvalidArgumentException(\sprintf('%s: %s is a whole number of at least %d; %s is not.', self::LIMITS, $list, $floor, json_encode($most)));
            }
        }
    }

    /**
     * Read as mixed: static analysis knows the shipped value, not what an operator writes over it.
     *
     * @return array<array-key, mixed>|null
     */
    private static function byList(mixed $value): ?array
    {
        return \is_array($value) ? $value : null;
    }
}
