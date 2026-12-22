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
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\ImportExport\Application\Notation\DayOrder;
use App\ImportExport\Application\Notation\DecimalMark;
use App\ImportExport\Application\Undo\ImportNotUndoable;
use App\ImportExport\Application\Undo\PutBackImportChanges;
use App\ImportExport\Application\UnreadableImport;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use App\ImportExport\Infrastructure\Http\ImportRequests;
use App\ImportExport\Infrastructure\Messenger\RunImportJob;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;
use App\Shared\Infrastructure\Http\ReceivedFile;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * Documents the import jobs, the template and « Annuler cet import », plain controllers API Platform does not describe
 * (ImportJobController, which reads a multipart upload, ImportTemplateController, which answers bytes, and
 * ImportRunController). The guide beside them is a resource.
 */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class ImportOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $decorated)
    {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $company = new Parameter('companyId', 'path', 'The company', true, schema: ['type' => 'string', 'format' => 'uuid']);
        $subject = new Parameter('subject', 'path', 'What is imported, such as `customers`', true, schema: ['type' => 'string', 'pattern' => '^[a-z-]+$']);
        $json = static fn (array $schema): \ArrayObject => new \ArrayObject(['application/json' => new MediaType(new \ArrayObject($schema))]);
        $lines = ['type' => 'array', 'items' => ['type' => 'integer']];
        $report = [
            'type' => 'object',
            'required' => ['committed', 'created', 'updated', 'unchanged', 'rejected', 'changes', 'notes', 'alreadyImportedAt', 'run'],
            'properties' => [
                'committed' => ['type' => 'boolean', 'description' => 'Whether the file was stored: never for a preview, nor while a row is rejected.'],
                'created' => $lines + ['description' => 'The file’s own line numbers, empty lines counted.'],
                'updated' => $lines + ['description' => 'The lines found again whose record changes.'],
                'unchanged' => $lines + ['description' => 'The lines found again whose record the row leaves as it is: nothing is written for them.'],
                'rejected' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['line', 'column', 'code', 'params', 'message'],
                    'properties' => [
                        'line' => ['type' => 'integer'],
                        'column' => ['type' => ['string', 'null'], 'description' => 'The column at fault, when there is one.'],
                        'code' => ['type' => 'string', 'description' => 'A stable reason, translated by the screen as `import.rejections.<code>`.'],
                        'params' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer']], 'description' => 'What the translation names, such as the group the file gave.'],
                        'message' => ['type' => 'string', 'description' => 'The reason in English, for a code the screen does not know yet.'],
                    ],
                ]],
                'changes' => ['type' => 'array', 'description' => 'What each line updated changes, cell by cell, as the file writes each value.', 'items' => [
                    'type' => 'object',
                    'required' => ['line', 'column', 'before', 'after'],
                    'properties' => [
                        'line' => ['type' => 'integer'],
                        'column' => ['type' => 'string'],
                        'before' => ['type' => 'string', 'description' => 'The value held, empty when there was none.'],
                        'after' => ['type' => 'string'],
                    ],
                ]],
                'notes' => ['type' => 'array', 'description' => 'What a row imported was noted for, such as the reference its new product was given; a note never stops the file.', 'items' => [
                    'type' => 'object',
                    'required' => ['line', 'column', 'code', 'params'],
                    'properties' => [
                        'line' => ['type' => 'integer'],
                        'column' => ['type' => ['string', 'null']],
                        'code' => ['type' => 'string', 'description' => 'A stable code, translated by the screen as `import.notes.<code>`.'],
                        'params' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer']]],
                    ],
                ]],
                'alreadyImportedAt' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'When this very file (the same bytes) was last imported into this subject, committed; null when it never was.'],
                'run' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'The import kept, which `POST …/import-runs/{id}/undo-job` takes back within its day; null for a preview or a file stopped on rejected rows.'],
            ],
        ];
        $refused = [
            'type' => 'object',
            'required' => ['error'],
            'properties' => [
                'error' => ['type' => 'string', 'enum' => [UnreadableImport::UNREADABLE, UnreadableImport::EMPTY, UnreadableImport::UNKNOWN_COLUMNS, UnreadableImport::DUPLICATE_COLUMNS, UnreadableImport::MISSING_COLUMNS, UnreadableImport::TOO_MANY_ROWS, UnreadableImport::INVALID_PAIRING, UnreadableImport::UNREADABLE_ENCODING, UnreadableSpreadsheet::DOCUMENT_TYPE]],
                'columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The columns the reason names.'],
                'limit' => ['type' => ['integer', 'null'], 'description' => 'The row cap, for `too_many_rows`.'],
            ],
        ];

        $kept = ['type' => 'object', 'required' => ['reference', 'location', 'reason'], 'properties' => [
            'reference' => ['type' => 'string'],
            'location' => ['type' => 'string', 'description' => 'The stock location\'s code.'],
            'reason' => ['type' => 'string', 'enum' => ['counted_since', 'below_zero', 'product_merged'], 'description' => 'Counted there since, goods gone out since so that taking it back would leave less than nothing, or the product merged away since, whose stock went to the product kept.'],
        ]];
        $undone = [
            'type' => 'object',
            'required' => ['removal', 'removed', 'kept', 'rowsKept', 'stockTakenBack', 'stockKept', 'costsKept', 'updated', 'changesPutBack', 'changesKept'],
            'properties' => [
                'removal' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'The delete « Récemment supprimés » restores whole; null when no record went.'],
                'removed' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'label'], 'properties' => ['id' => ['type' => 'string', 'format' => 'uuid'], 'label' => ['type' => 'string']]]],
                'kept' => ['type' => 'array', 'description' => 'The records created that something uses since, which stay.', 'items' => ['type' => 'object', 'required' => ['id', 'label', 'uses'], 'properties' => [
                    'id' => ['type' => 'string', 'format' => 'uuid'],
                    'label' => ['type' => 'string'],
                    'uses' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['table', 'column', 'count'], 'properties' => ['table' => ['type' => 'string'], 'column' => ['type' => 'string'], 'count' => ['type' => 'integer']]]],
                ]]],
                'rowsKept' => ['type' => 'array', 'description' => 'The links the file added that stay, such as a vendor still holding a code of the product, and what a file replacing a list dropped that cannot come back, such as a code another product holds since.', 'items' => ['type' => 'object', 'required' => ['label', 'reason'], 'properties' => [
                    'label' => ['type' => 'string'],
                    'reason' => ['type' => 'string', 'enum' => ['vendor_has_code', 'product_merged', 'barcode_taken', 'product_gone', 'vendor_gone', 'vendor_merged']],
                ]]],
                'stockTakenBack' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['reference', 'location', 'quantity'], 'properties' => [
                    'reference' => ['type' => 'string'],
                    'location' => ['type' => 'string'],
                    'quantity' => ['type' => 'string', 'description' => 'What the file had brought, signed, in the unit\'s own decimals.'],
                ]]],
                'stockKept' => ['type' => 'array', 'items' => $kept],
                'costsKept' => ['type' => 'array', 'description' => 'The products whose cost the goods had moved as they came in, by reference: their stock is taken back, that cost stays.', 'items' => ['type' => 'string']],
                'updated' => ['type' => 'integer', 'description' => 'The records the file changed; for a run kept before its changes were, they stay as changed.'],
                'changesPutBack' => ['type' => 'array', 'description' => 'The records the file changed that were written back as they were, by their label.', 'items' => ['type' => 'string']],
                'changesKept' => ['type' => 'array', 'description' => 'What the file changed that stays: a cell someone changed since, a record gone since (no column), a value refused today, a column the undo does not put back (a product\'s home or reorder point).', 'items' => ['type' => 'object', 'required' => ['label', 'column', 'reason'], 'properties' => [
                    'label' => ['type' => 'string'],
                    'column' => ['type' => ['string', 'null']],
                    'reason' => ['type' => 'string', 'enum' => [PutBackImportChanges::CHANGED_SINCE, PutBackImportChanges::GONE, PutBackImportChanges::REFUSED, PutBackImportChanges::NOT_PUT_BACK]],
                ]]],
            ],
        ];
        $queued = $json(['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The job, read at `GET …/import-jobs/{id}` until it ends.']]]);
        $openApi->getPaths()->addPath('/api/companies/{companyId}/import-jobs/{subject}', new PathItem(post: new Operation(
            operationId: 'importFile',
            tags: ['ImportGuide'],
            responses: [
                '202' => new Response('The file is kept as a job the import worker runs; what came of it is the job\'s report once it ends', $queued),
                '401' => new Response('Not signed in'),
                '404' => new Response('No such subject, its module switched off, or no permission to write it'),
                '422' => new Response(\sprintf('A value sent refused: a violation on file (its reason one of %s; file_too_large with bytes), or on mode, encoding, decimalMark, dayOrder, switches, choices or pairing (%s). Nothing was kept', implode(', ', [...ReceivedFile::REASONS, ImportRequests::FILE_FORMAT]), ImportRequests::NOT_OFFERED)),
            ],
            summary: 'Import a CSV or .xlsx file, or preview what it would do, on the import worker',
            parameters: [$company, $subject],
            requestBody: new RequestBody('The file and how to read it', new \ArrayObject(['multipart/form-data' => new MediaType(new \ArrayObject([
                'type' => 'object',
                'required' => ['file'],
                'properties' => [
                    'file' => ['type' => 'string', 'format' => 'binary', 'description' => 'A .csv or .xlsx file, its first non-empty row the column keys.'],
                    'mode' => ['type' => 'string', 'enum' => ['create', 'upsert'], 'default' => 'create', 'description' => 'upsert only where the guide says updates; a file that only adds refuses it.'],
                    'dryRun' => ['type' => 'boolean', 'default' => false, 'description' => 'A preview: the same run, rolled back.'],
                    'switches' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The keys of the subject’s switches ticked, as its guide lists them; any other is ignored.'],
                    'choices' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'The answer of each switch that is a choice, by its key, as its guide lists them; its first answer when none is sent, 422 for an answer it does not offer.'],
                    'decimalMark' => ['type' => 'string', 'enum' => array_map(static fn (DecimalMark $mark): string => $mark->value, DecimalMark::cases()), 'description' => 'The mark this CSV writes decimals with; the company\'s (the guide\'s `decimalMark`) when none is sent. A workbook\'s cells keep their own.'],
                    'dayOrder' => ['type' => 'string', 'enum' => array_map(static fn (DayOrder $order): string => $order->value, DayOrder::cases()), 'description' => 'The order this CSV writes a day\'s parts in; the company\'s (the guide\'s `dayOrder`) when none is sent.'],
                ],
            ]))]), true),
        )));

        $openApi->getPaths()->addPath('/api/companies/{companyId}/import-jobs/{id}', new PathItem(get: new Operation(
            operationId: 'importJob',
            tags: ['ImportGuide'],
            responses: [
                '200' => new Response('Where the job stands and, once ended, what came of it', $json([
                    'type' => 'object',
                    'required' => ['id', 'kind', 'subject', 'fileName', 'status', 'reason', 'report', 'effects', 'createdAt', 'endedAt'],
                    'properties' => [
                        'id' => ['type' => 'string', 'format' => 'uuid'],
                        'kind' => ['type' => 'string', 'enum' => array_map(static fn (ImportJobKind $kind): string => $kind->value, ImportJobKind::cases()), 'description' => 'A file, an import\'s undo, or the bin\'s restore of what an undo took.'],
                        'subject' => ['type' => 'string', 'description' => 'What is imported, such as `customers`.'],
                        'fileName' => ['type' => ['string', 'null'], 'description' => 'The file\'s name as sent; null for an undo or a restore.'],
                        'status' => ['type' => 'string', 'enum' => array_map(static fn (ImportJobStatus $status): string => $status->value, ImportJobStatus::cases())],
                        'reason' => ['type' => ['string', 'null'], 'description' => \sprintf('Why the job did not end done: the file\'s refusal, `%s`, `%s`, `%s`, `%s`, an undo\'s `%s` or `%s`, a restore\'s refusal, or the person no longer acting for the company.', RunImportJob::STEP_UP_REQUIRED, RunImportJob::NOT_FOUND, RunImportJob::WORKER_STOPPED, RunImportJob::FAILED, ImportNotUndoable::UNDONE, ImportNotUndoable::FINAL)],
                        'report' => ['description' => 'What the work did: a file\'s report or its refusal, an undo\'s answer, a restore\'s; null while it runs or where it ended with nothing to say.', 'oneOf' => [$report, $refused, $undone, ['type' => 'object'], ['type' => 'null']]],
                        'effects' => ['type' => 'array', 'description' => 'What the work did beyond its subject, as `X-Effects` says it.', 'items' => ['type' => 'object']],
                        'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                        'endedAt' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    ],
                ])),
                '401' => new Response('Not signed in'),
                '404' => new Response('No such job sent by this person, or no permission to write its subject any more'),
            ],
            summary: 'An import, its undo or a restore, as the worker runs it',
            parameters: [$company, new Parameter('id', 'path', 'The job', true, schema: ['type' => 'string', 'format' => 'uuid'])],
        )));

        $openApi->getPaths()->addPath('/api/companies/{companyId}/import-templates/{subject}.{format}', new PathItem(get: new Operation(
            operationId: 'importTemplate',
            tags: ['ImportGuide'],
            responses: [
                '200' => new Response('One header row, the column keys', new \ArrayObject([
                    SpreadsheetFormat::Csv->mediaType() => new MediaType(new \ArrayObject(['type' => 'string', 'format' => 'binary'])),
                    SpreadsheetFormat::Xlsx->mediaType() => new MediaType(new \ArrayObject(['type' => 'string', 'format' => 'binary'])),
                ])),
                '401' => new Response('Not signed in'),
                '404' => new Response('No such subject, its module switched off, or no permission to write it'),
                '503' => new Response('The file could not be prepared (file_unprepared); try again after Retry-After'),
            ],
            summary: 'The empty file to fill in',
            parameters: [$company, $subject, new Parameter('format', 'path', 'The file format', true, schema: ['type' => 'string', 'enum' => ['csv', 'xlsx']])],
        )));

        $openApi->getPaths()->addPath('/api/companies/{companyId}/import-runs', new PathItem(get: new Operation(
            operationId: 'importRuns',
            tags: ['ImportGuide'],
            responses: [
                '200' => new Response('« Imports récents »: the imports of the last day into the subjects the person may write, the latest first', $json(['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['id', 'subject', 'at', 'by', 'created', 'updated', 'undoableUntil', 'undoneAt'],
                    'properties' => [
                        'id' => ['type' => 'string', 'format' => 'uuid'],
                        'subject' => ['type' => 'string', 'description' => 'What was imported, such as `customers`.'],
                        'at' => ['type' => 'string', 'format' => 'date-time'],
                        'by' => ['type' => ['string', 'null'], 'description' => 'Who ran it, by the name the person goes by; null for an account gone since.'],
                        'created' => ['type' => 'integer'],
                        'updated' => ['type' => 'integer'],
                        'undoableUntil' => ['type' => 'string', 'format' => 'date-time', 'description' => 'Until when « Annuler cet import » takes it back.'],
                        'undoneAt' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'When it was taken back; null while it stands, the bin\'s restore included.'],
                    ],
                ]])),
                '401' => new Response('Not signed in'),
                '404' => new Response('No such company'),
            ],
            summary: 'The imports « Annuler cet import » may still take back',
            parameters: [$company],
        )));

        $refusedUndo = $json(['type' => 'object', 'required' => ['error'], 'properties' => ['error' => ['type' => 'string', 'enum' => [ImportNotUndoable::UNDONE, ImportNotUndoable::FINAL]], 'stands' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What stands on the import, where that is why.']]]);
        $openApi->getPaths()->addPath('/api/companies/{companyId}/import-runs/{runId}/undo-job', new PathItem(post: new Operation(
            operationId: 'undoImport',
            tags: ['ImportGuide'],
            responses: [
                '202' => new Response('The undo is a job the import worker runs, the same one answered while it waits; what it took back and kept is its report once it ends', $queued),
                '401' => new Response('Not signed in'),
                '403' => new Response('`step_up_required`: the proof given again is not recent; nothing was queued', $json(['type' => 'object', 'properties' => ['error' => ['type' => 'string', 'enum' => ['step_up_required']]]])),
                '404' => new Response('No such import, its module switched off, or no permission to write its subject'),
                '409' => new Response('`import_undone` once taken back, `import_final` once its day is over', $refusedUndo),
            ],
            summary: '« Annuler cet import », on the import worker',
            parameters: [$company, new Parameter('runId', 'path', 'The import', true, schema: ['type' => 'string', 'format' => 'uuid'])],
        )));

        $openApi->getPaths()->addPath('/api/companies/{companyId}/record-removals/{removalId}/restore-job', new PathItem(post: new Operation(
            operationId: 'restoreUndoneImport',
            tags: ['ImportGuide'],
            responses: [
                '202' => new Response('The restore of what an import\'s undo took is a job the import worker runs, the same one answered while it waits', $queued),
                '401' => new Response('Not signed in'),
                '403' => new Response('`step_up_required`: the proof given again is not recent; nothing was queued', $json(['type' => 'object', 'properties' => ['error' => ['type' => 'string', 'enum' => ['step_up_required']]]])),
                '404' => new Response('No delete an import\'s undo made, its module switched off, or no permission to write its subject'),
                '409' => new Response('The delete is final, or came back already', $json(['type' => 'object', 'required' => ['error'], 'properties' => ['error' => ['type' => 'string']]])),
            ],
            summary: 'Put back what « Annuler cet import » took, on the import worker',
            parameters: [$company, new Parameter('removalId', 'path', 'The delete the undo made', true, schema: ['type' => 'string', 'format' => 'uuid'])],
        )));

        return $openApi;
    }
}
