<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * How an operator's parameter is held between its floor and its ceiling when the container is built: a deployment
 * outside them never starts, so no value typed in services.yaml weakens what the shipped value protects. Each context's
 * compiler pass names its parameters and their bounds; this says how a duration, a whole number, a share, an hour
 * and a switch are read.
 */
final class ParameterBounds
{
    /**
     * @param string $said the bounds as a person reads them, « PT1M to PT15M »
     *
     * @throws InvalidArgumentException when the parameter is no ISO 8601 duration within the bounds
     */
    public static function duration(ContainerBuilder $container, string $parameter, int $shortestSeconds, int $longestSeconds, string $said): void
    {
        $value = $container->getParameter($parameter);
        $seconds = \is_string($value) ? self::seconds($value) : null;
        if (null === $seconds || $seconds < $shortestSeconds || $seconds > $longestSeconds) {
            throw new InvalidArgumentException(\sprintf('%s is an ISO 8601 duration from %s; %s is not.', $parameter, $said, json_encode($value)));
        }
    }

    /**
     * @param string|null $mostFrom where a ceiling read from another parameter comes from, as a person reads it, « at
     *                              most app.session.absolute_ttl »: the operator who changed that one is refused a
     *                              value they did not touch, and reads which
     *
     * @throws InvalidArgumentException when the parameter is no whole number within the bounds
     */
    public static function whole(ContainerBuilder $container, string $parameter, int $fewest, int $most, ?string $mostFrom = null): void
    {
        $value = $container->getParameter($parameter);
        if (!\is_int($value) || $value < $fewest || $value > $most) {
            $from = null === $mostFrom ? '' : ' ('.$mostFrom.')';
            throw new InvalidArgumentException(\sprintf('%s is a whole number from %d to %d%s; %s is not.', $parameter, $fewest, $most, $from, json_encode($value)));
        }
    }

    /**
     * A part of a whole, « 0.2 » for a fifth.
     *
     * @throws InvalidArgumentException when the parameter is no number within the bounds
     */
    public static function share(ContainerBuilder $container, string $parameter, float $least, float $most): void
    {
        $value = $container->getParameter($parameter);
        // Asked to be within, not outside: a value that is no number compares false both ways.
        if ((!\is_int($value) && !\is_float($value)) || !($value >= $least && $value <= $most)) {
            throw new InvalidArgumentException(\sprintf('%s is a share from %s to %s; %s is not.', $parameter, $least, $most, var_export($value, true)));
        }
    }

    /**
     * An hour of the day as a clock shows it, « 02:30 »: PHP's own reading takes a day name or an hour of tomorrow too.
     *
     * @throws InvalidArgumentException when the parameter is no hour from 00:00 to 23:59
     */
    public static function clock(ContainerBuilder $container, string $parameter): void
    {
        $value = $container->getParameter($parameter);
        if (!\is_string($value) || 1 !== preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value)) {
            throw new InvalidArgumentException(\sprintf('%s is an hour of the day from 00:00 to 23:59; %s is not.', $parameter, json_encode($value)));
        }
    }

    /**
     * A switch is true or false itself: YAML reads « yes », « no », « on » and « off » as text, and a bool argument
     * would take any of them, « no » included, as true.
     *
     * @throws InvalidArgumentException when the parameter is no bool
     */
    public static function bool(ContainerBuilder $container, string $parameter): void
    {
        $value = $container->getParameter($parameter);
        if (!\is_bool($value)) {
            throw new InvalidArgumentException(\sprintf('%s is true or false; %s is not.', $parameter, json_encode($value)));
        }
    }

    /**
     * A length of time as Symfony's rate limiter reads it, words and not ISO 8601 (« 15 minutes », « 1 day »).
     *
     * @param string $said the bounds as a person reads them, « one minute to a day »
     *
     * @throws InvalidArgumentException when the parameter is no such length within the bounds
     */
    public static function spoken(ContainerBuilder $container, string $parameter, int $shortestSeconds, int $longestSeconds, string $said): void
    {
        $value = $container->getParameter($parameter);
        $seconds = \is_string($value) ? self::spokenSeconds($value) : null;
        if (null === $seconds || $seconds < $shortestSeconds || $seconds > $longestSeconds) {
            throw new InvalidArgumentException(\sprintf('%s is a length of time in words from %s (« 15 minutes »); %s is not.', $parameter, $said, json_encode($value)));
        }
    }

    /** A length in words in seconds, counted from a fixed day as `seconds()` counts; null when the words say none. */
    public static function spokenSeconds(string $words): ?int
    {
        try {
            $interval = \DateInterval::createFromDateString($words);
        } catch (\Exception) {
            return null;
        }
        $from = new \DateTimeImmutable('2000-01-01T00:00:00Z');

        return $from->add($interval)->getTimestamp() - $from->getTimestamp();
    }

    /** The duration in seconds, counted from a fixed day so a month or a year has one length; null when it is none. */
    public static function seconds(string $duration): ?int
    {
        try {
            $interval = new \DateInterval($duration);
        } catch (\Exception) {
            return null;
        }
        $from = new \DateTimeImmutable('2000-01-01T00:00:00Z');

        return $from->add($interval)->getTimestamp() - $from->getTimestamp();
    }
}
