<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;

/**
 * What a context's decorator writes to describe a plain controller in the OpenAPI document: an answer, a refusal by its
 * codes, a violation, a body and an identifier in the path, each said the same way whatever the context.
 */
final class Described
{
    /** @param array<string, mixed> $schema */
    public static function json(string $description, array $schema): Response
    {
        return new Response($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject($schema))]));
    }

    /** @return array{'$ref': string} */
    public static function ref(string $schema): array
    {
        return ['$ref' => '#/components/schemas/'.$schema];
    }

    /** @return array{type: 'array', items: array{'$ref': string}} */
    public static function listOf(string $schema): array
    {
        return ['type' => 'array', 'items' => self::ref($schema)];
    }

    /**
     * An act refused: `{error: <one of the codes>}`, beside what some of them name.
     *
     * @param list<string>                        $codes
     * @param array<string, array<string, mixed>> $named each property by its name, only with the codes its description says
     */
    public static function refused(string $description, array $codes, array $named = []): Response
    {
        return self::json($description, [
            'type' => 'object',
            'required' => ['error'],
            'properties' => ['error' => ['type' => 'string', 'enum' => $codes]] + $named,
        ]);
    }

    public static function notProved(): Response
    {
        return self::refused('`step_up_required`: who is at the screen was not proved in the last few minutes; nothing was done', ['step_up_required']);
    }

    /** A value sent refused, on its field, as a resource's is. */
    public static function violation(string $description): Response
    {
        return self::json($description, self::ref('ConstraintViolation'));
    }

    public static function notSignedIn(): Response
    {
        return new Response('Not signed in');
    }

    /** @param array<string, mixed> $schema */
    public static function body(string $description, array $schema): RequestBody
    {
        return new RequestBody($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject($schema))]), true);
    }

    public static function identifier(string $name, string $description): Parameter
    {
        return new Parameter($name, 'path', $description, true, schema: ['type' => 'string', 'format' => 'uuid']);
    }

    public static function company(): Parameter
    {
        return self::identifier('companyId', 'The company');
    }
}
