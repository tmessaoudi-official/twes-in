<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application;

use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteNotDraft;
use App\Module\DeliveryNotes\Domain\Repository\DeliveryNoteRepository;
use App\Tenancy\Application\Numbering\NextNumber;
use App\Tenancy\Application\Numbering\NoNumberingSeries;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The number a draft would carry if it were validated now, said on the question before validating, as an invoice's is
 * before issuing: every document numbered for good says what it is about to number. Nothing is taken.
 */
final readonly class NextDeliveryNoteNumber
{
    public function __construct(private DeliveryNoteRepository $notes, private NextNumber $next)
    {
    }

    /**
     * @throws DeliveryNoteNotFound
     * @throws DeliveryNoteNotDraft
     * @throws NoNumberingSeries    when the note's establishment numbers no delivery note
     * @throws InvalidNumbering     when the company's day comes before the month of the series' last number
     */
    public function of(Company $company, Uuid $id): string
    {
        $note = $this->notes->ofIdInCompany($id, $company->getId()) ?? throw new DeliveryNoteNotFound();
        $note->assertDraft('is numbered', validating: true);

        return $this->next->of($company, $note->getEstablishment(), DeliveryNoteWorkflow::DOCUMENT_TYPE);
    }
}
