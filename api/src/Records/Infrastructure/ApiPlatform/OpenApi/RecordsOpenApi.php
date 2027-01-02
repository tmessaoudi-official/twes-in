<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Application\RemovedFiles\ReadRemovedFiles;
use App\Records\Domain\Exception\RemovalNoLongerPending;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Records\Domain\ValueObject\RemovalState;
use App\Shared\Infrastructure\ApiPlatform\OpenApi\Described;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * Documents deleting, merging, « Récemment supprimés » and its restore, plain controllers API Platform does not describe
 * (RecordRemovalController, whose answers are RemovalAnswers', and RemovedFilesController). The restore of what an
 * import's undo took is ImportOpenApi's.
 */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class RecordsOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $decorated, private RecordCatalogue $catalogue, private ReadRemovedFiles $files)
    {
    }

    /**
     * A removal as RemovalAnswers describes it, whichever route answers it.
     *
     * @return array<string, mixed>
     */
    public static function removal(): array
    {
        $label = ['type' => 'object', 'required' => ['id', 'label'], 'properties' => ['id' => ['type' => 'string', 'format' => 'uuid'], 'label' => ['type' => 'string']]];

        return [
            'type' => 'object',
            'required' => ['id', 'kind', 'subject', 'kept', 'items', 'removedAt', 'effectiveAt', 'state'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The delete, by which it is put back.'],
                'kind' => ['type' => 'string', 'enum' => array_column(RemovalKind::cases(), 'value')],
                'subject' => ['type' => 'string'],
                'kept' => ['description' => 'The record a merge kept; null for anything else.', 'oneOf' => [$label, ['type' => 'null']]],
                'items' => ['type' => 'array', 'description' => 'The records taken, each named as it read when it went.', 'items' => $label],
                'removedAt' => ['type' => 'string', 'format' => 'date-time'],
                'effectiveAt' => ['type' => 'string', 'format' => 'date-time', 'description' => 'When it is final, and no longer put back.'],
                'state' => ['type' => 'string', 'enum' => array_column(RemovalState::cases(), 'value')],
            ],
        ];
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();
        $subjects = ['type' => 'string', 'enum' => array_keys($this->catalogue->subjects()), 'description' => 'What the records are, by their table.'];
        $identifiers = ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'format' => 'uuid']];
        $counts = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['table', 'count'], 'properties' => ['table' => ['type' => 'string'], 'count' => ['type' => 'integer']]]];
        $table = ['type' => 'string', 'description' => 'Whose rows are in the way: with restore_conflict, restore_numbers_given and merge_conflict.'];

        $schemas['RecordRemoval'] = new \ArrayObject(self::removal());
        $schemas['RecordMergePreview'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'label', 'moves', 'stays', 'carries'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'label' => ['type' => 'string'],
                'moves' => $counts + ['description' => 'What names the record and would name the one kept.'],
                'stays' => $counts + ['description' => 'What names it and stays so, as the books and the stock recorded it.'],
                'carries' => ['type' => 'array', 'description' => 'What its module carries beyond the rows, only the figures the reader may read.', 'items' => [
                    'type' => 'object',
                    'required' => ['kind', 'params'],
                    'properties' => ['kind' => ['type' => 'string'], 'params' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer']]]],
                ]],
            ],
        ]);
        $schemas['RemovedFile'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'kind', 'name', 'parentId', 'parentLabel', 'removedAt', 'effectiveAt', 'restorePath'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'kind' => ['type' => 'string', 'enum' => \array_map(static fn (DeclaresRemovedFiles $owner): string => $owner->kind(), $this->files->owners())],
                'name' => ['type' => 'string', 'description' => 'The file\'s name as it was sent.'],
                'parentId' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The record it was on.'],
                'parentLabel' => ['type' => ['string', 'null'], 'description' => 'How that record reads; null when it has no name yet, such as a draft quote.'],
                'removedAt' => ['type' => 'string', 'format' => 'date-time'],
                'effectiveAt' => ['type' => 'string', 'format' => 'date-time', 'description' => 'When it is final, and no longer put back.'],
                'restorePath' => ['type' => 'string', 'description' => 'The record\'s own address putting it back, by POST.'],
            ],
        ]);

        $paths = $openApi->getPaths();
        $company = Described::company();
        $paths->addPath('/api/companies/{companyId}/record-removals', new PathItem(
            get: new Operation(
                operationId: 'recordRemovals',
                tags: ['Records'],
                responses: [
                    '200' => Described::json('What may still be put back, of the subjects the person may write under a module switched on, the latest first', Described::listOf('RecordRemoval')),
                    '401' => Described::notSignedIn(),
                    '404' => new Response('No such company, or no company.read'),
                ],
                summary: '« Récemment supprimés »',
                parameters: [$company],
            ),
            post: new Operation(
                operationId: 'removeRecords',
                tags: ['Records'],
                responses: [
                    '201' => Described::json('Every record asked for is deleted, restorable until effectiveAt', Described::ref('RecordRemoval')),
                    '400' => new Response('The body is not a JSON object'),
                    '401' => Described::notSignedIn(),
                    '404' => new Response('No such subject, its module switched off, no permission to delete it, or a record the company does not have'),
                    '409' => Described::refused('None of them went: a record is still named elsewhere, or was merged into another', ['record_used', 'merge_alias'], [
                        'records' => ['type' => 'array', 'description' => 'Each record still named, and by what: with record_used.', 'items' => [
                            'type' => 'object',
                            'required' => ['id', 'label', 'uses'],
                            'properties' => [
                                'id' => ['type' => 'string', 'format' => 'uuid'],
                                'label' => ['type' => 'string'],
                                'uses' => ['type' => 'array', 'items' => [
                                    'type' => 'object',
                                    'required' => ['table', 'column', 'count'],
                                    'properties' => ['table' => ['type' => 'string'], 'column' => ['type' => 'string'], 'count' => ['type' => 'integer']],
                                ]],
                            ],
                        ]],
                    ]),
                    '422' => Described::refused('No record named, or a violation on `ids` when they are more than a selection holds', ['no_record']),
                ],
                summary: 'Delete records of one subject, all of them or none',
                parameters: [$company],
                requestBody: Described::body('The subject and its records', ['type' => 'object', 'required' => ['subject', 'ids'], 'properties' => ['subject' => $subjects, 'ids' => $identifiers]]),
            ),
        ));

        $paths->addPath('/api/companies/{companyId}/record-merges', new PathItem(post: new Operation(
            operationId: 'mergeRecords',
            tags: ['Records'],
            responses: [
                '201' => Described::json('The records are merged into the one kept, which undoing puts back until effectiveAt', Described::ref('RecordRemoval')),
                '400' => new Response('The body is not a JSON object'),
                '401' => Described::notSignedIn(),
                '403' => Described::notProved(),
                '404' => new Response('No such subject, its module switched off, no permission to merge it, or a record the company does not have'),
                '409' => Described::refused('Why none of them was merged', ['merge_cycle', 'merge_conflict', 'merge_alias', 'merge_mismatch', 'merge_refused'], [
                    'table' => $table,
                    'column' => ['type' => 'string', 'description' => 'Where the records disagree: with merge_mismatch.'],
                    'reason' => ['type' => 'string', 'description' => 'The module\'s own reason, translated by the screen, what it names beside it: with merge_refused.'],
                ]),
                '422' => Described::refused('No record named, the one kept among those merged, or a violation on `ids` when they are more than a selection holds', ['no_record', 'merge_into_itself']),
            ],
            summary: 'Merge records of one subject into the one kept, all of them or none',
            parameters: [$company],
            requestBody: Described::body('The subject, the record kept and those merged into it', ['type' => 'object', 'required' => ['subject', 'keptId', 'ids'], 'properties' => ['subject' => $subjects, 'keptId' => ['type' => 'string', 'format' => 'uuid'], 'ids' => $identifiers]]),
        )));
        $paths->addPath('/api/companies/{companyId}/record-merges/preview', new PathItem(get: new Operation(
            operationId: 'recordMergePreview',
            tags: ['Records'],
            responses: [
                '200' => Described::json('Each record, in the order asked', Described::listOf('RecordMergePreview')),
                '401' => Described::notSignedIn(),
                '404' => new Response('No such subject, its module switched off, no permission to merge it, or a record the company does not have'),
                '422' => Described::refused('No record named, or a violation on `ids` when they are more than a selection holds', ['no_record']),
            ],
            summary: 'What merging each of these records would move and leave',
            parameters: [
                $company,
                new Parameter('subject', 'query', 'What the records are', true, schema: $subjects),
                new Parameter('ids[]', 'query', 'The records', true, schema: $identifiers),
            ],
        )));
        $paths->addPath('/api/companies/{companyId}/record-removals/{removalId}/restore', new PathItem(post: new Operation(
            operationId: 'restoreRecords',
            tags: ['Records'],
            responses: [
                '200' => Described::json('Put back, or the merge undone', Described::ref('RecordRemoval')),
                '401' => Described::notSignedIn(),
                '403' => Described::refused('`step_up_required`: undoing a merge, and every restore where the operator asks it, takes a proof given again in the last few minutes', ['step_up_required']),
                '404' => new Response('No such delete, what an import\'s undo took (`…/restore-job`), its module switched off, or no permission to write its subject'),
                '409' => Described::refused('Why it stays as it is', [RemovalNoLongerPending::FINAL, RemovalNoLongerPending::RESTORED, RemovalNoLongerPending::MERGE_UNDONE, 'restore_conflict', 'restore_numbers_given', 'merge_alias', 'merge_transacted', 'merge_refused'], [
                    'table' => $table,
                    'uses' => $counts + ['description' => 'What has named the record kept since the merge: with merge_transacted.'],
                    'reason' => ['type' => 'string', 'description' => 'The module\'s own reason, translated by the screen, what it names beside it: with merge_refused.'],
                    'next' => ['type' => 'string', 'description' => 'The number the establishment put back would give next: with restore_numbers_given.'],
                    'last' => ['type' => 'string', 'description' => 'The last of those documents already carry: with restore_numbers_given.'],
                ]),
            ],
            summary: 'Put a delete back, or undo a merge',
            parameters: [$company, Described::identifier('removalId', 'The delete')],
        )));
        $paths->addPath('/api/companies/{companyId}/removed-files', new PathItem(get: new Operation(
            operationId: 'removedFiles',
            tags: ['Records'],
            responses: [
                '200' => Described::json('The files that may still be put back, of the records the person may write, the latest first', Described::listOf('RemovedFile')),
                '401' => Described::notSignedIn(),
                '404' => new Response('No such company, or no company.read'),
            ],
            summary: 'The files taken off records, in « Récemment supprimés »',
            parameters: [$company],
        )));

        return $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));
    }
}
