<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure\Http;

use App\Identity\Application\StepUp\StepUpRequired;
use App\Records\Application\Chosen\NoRecordChosen;
use App\Records\Application\Chosen\TooManyRecords;
use App\Records\Application\Merge\HolderMergedSince;
use App\Records\Application\Merge\MergeAlias;
use App\Records\Application\Merge\MergeConflict;
use App\Records\Application\Merge\MergeCycle;
use App\Records\Application\Merge\MergeIntoItself;
use App\Records\Application\Merge\MergeMismatch;
use App\Records\Application\Merge\MergeRefused;
use App\Records\Application\Merge\MergeTransacted;
use App\Records\Application\RecordsInUse;
use App\Records\Application\RemovalConflict;
use App\Records\Application\UnknownRecords;
use App\Records\Domain\Exception\RemovalNoLongerPending;
use App\Records\Domain\Model\RecordRemoval;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * How a delete, a merge and their restore answer, and how a removal is described: one canon for the bin's own routes
 * and for whatever else puts a removal back, as an import's undo queued for the worker.
 */
final class RemovalAnswers
{
    /** @param callable(): Response $work */
    public static function answer(callable $work): Response
    {
        try {
            return $work();
        } catch (NoRecordChosen) {
            return new JsonResponse(['error' => 'no_record'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TooManyRecords $refused) {
            throw DomainRule::refused('ids', $refused->getMessage(), 'selection_count', ['max' => $refused->most], $refused);
        } catch (RecordsInUse $used) {
            return new JsonResponse(['error' => 'record_used', 'records' => $used->records], Response::HTTP_CONFLICT);
        } catch (RemovalNoLongerPending $over) {
            // error-codes: RemovalNoLongerPending
            return new JsonResponse(['error' => $over->reason], Response::HTTP_CONFLICT);
        } catch (RemovalConflict $conflict) {
            return new JsonResponse(['error' => 'restore_conflict', 'table' => $conflict->table], Response::HTTP_CONFLICT);
        } catch (HolderMergedSince) {
            return new JsonResponse(['error' => 'restore_merged_holder'], Response::HTTP_CONFLICT);
        } catch (MergeIntoItself) {
            return new JsonResponse(['error' => 'merge_into_itself'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (MergeCycle) {
            return new JsonResponse(['error' => 'merge_cycle'], Response::HTTP_CONFLICT);
        } catch (MergeConflict $conflict) {
            return new JsonResponse(['error' => 'merge_conflict', 'table' => $conflict->table], Response::HTTP_CONFLICT);
        } catch (MergeAlias) {
            return new JsonResponse(['error' => 'merge_alias'], Response::HTTP_CONFLICT);
        } catch (MergeMismatch $mismatch) {
            return new JsonResponse(['error' => 'merge_mismatch', 'column' => $mismatch->column], Response::HTTP_CONFLICT);
        } catch (MergeRefused $refused) {
            return new JsonResponse(['error' => 'merge_refused', 'reason' => $refused->reason, ...$refused->params], Response::HTTP_CONFLICT);
        } catch (MergeTransacted $traded) {
            return new JsonResponse(['error' => 'merge_transacted', 'uses' => $traded->uses], Response::HTTP_CONFLICT);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        } catch (UnknownRecords $absent) {
            throw new NotFoundHttpException($absent->getMessage(), $absent);
        }
    }

    /** @return array{id: string, kind: string, subject: string, kept: array{id: string, label: string}|null, items: list<array{id: string, label: string}>, removedAt: string, effectiveAt: string, state: string} */
    public static function described(RecordRemoval $removal): array
    {
        return [
            'id' => $removal->getId()->toRfc4122(),
            'kind' => $removal->getKind()->value,
            'subject' => $removal->getSubject(),
            'kept' => $removal->kept(),
            'items' => $removal->getItems(),
            'removedAt' => $removal->getRemovedAt()->format(\DateTimeInterface::ATOM),
            'effectiveAt' => $removal->getEffectiveAt()->format(\DateTimeInterface::ATOM),
            'state' => $removal->getState()->value,
        ];
    }
}
