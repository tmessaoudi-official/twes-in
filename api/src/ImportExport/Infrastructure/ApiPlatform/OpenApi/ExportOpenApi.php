<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Shared\Infrastructure\ApiPlatform\OpenApi\Described;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * Documents a list's or a module's file asked for and fetched once made, plain controllers API Platform does not describe
 * (ExportController, ExportFileController). A file with a body, a parameter or a refusal of its own is described by its
 * module beside this one, at its own address.
 */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class ExportOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $decorated)
    {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();
        $schemas['ExportQueued'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'job', 'file'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'job' => ['type' => 'string', 'description' => 'Where the job is read until it ends.'],
                'file' => ['type' => 'string', 'description' => 'Where the file is fetched once made.'],
            ],
        ]);

        $paths = $openApi->getPaths();
        $refused = 'A filter the file cannot be made under: a violation on it, as its list answers; or what a module\'s file cannot be made of, a violation or the refusal the module words itself';
        $paths->addPath('/api/companies/{companyId}/exports/{subject}.{format}', new PathItem(post: new Operation(
            operationId: 'exportList',
            tags: ['Export'],
            responses: [
                '202' => Described::json('Asked for: the import worker writes it. Wait on `job`, then fetch `file`', Described::ref('ExportQueued')),
                '401' => Described::notSignedIn(),
                '403' => Described::notProved(),
                '404' => new Response('No such file, a format it is not made in, its module switched off, or no permission to read its list'),
                '422' => Described::violation($refused),
            ],
            summary: 'Ask for a list as a file, under the filters its own address carries, which this one takes as its query',
            parameters: [
                Described::company(),
                new Parameter('subject', 'path', 'The list, such as `customers`', true, schema: ['type' => 'string', 'pattern' => '^[a-z-]+$']),
                new Parameter('format', 'path', 'The file format', true, schema: ['type' => 'string', 'enum' => ['csv', 'xlsx', 'pdf', 'zip', 'xml'], 'description' => 'csv or xlsx for a list; a module\'s file names its own.']),
            ],
        )));
        $paths->addPath('/api/companies/{companyId}/export-jobs/{id}/file', new PathItem(get: new Operation(
            operationId: 'exportFile',
            tags: ['Export'],
            responses: [
                '200' => new Response('The file, named in Content-Disposition', new \ArrayObject(['*/*' => new MediaType(new \ArrayObject(['type' => 'string', 'format' => 'binary']))])),
                '401' => Described::notSignedIn(),
                '403' => Described::notProved(),
                '404' => new Response('No such file asked for by this person, not made yet, no longer kept, or a list they may no longer read'),
                '422' => Described::violation($refused),
                '503' => new Response(\sprintf('The PDF was not rendered (%s) or the file not prepared (%s): ask for it again after Retry-After', Unavailable::RENDERER, Unavailable::FILE)),
                '507' => new Response('No room was left to write it'),
            ],
            summary: 'A file asked for, once made',
            parameters: [Described::company(), Described::identifier('id', 'The job')],
        )));

        return $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));
    }
}
