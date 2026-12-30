<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Vendors\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\Preset\DoubtedNumbers;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Preset\IdentifierRules;
use App\Module\Vendors\Domain\Exception\InvalidVendor;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\Module\Vendors\Domain\ValueObject\VendorSearch;
use App\Shared\Application\Phones\TypedPhones;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Domain\ValueObject\PhoneKept;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\TextsInForce;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company's vendors. The registration numbers a vendor carries are those the company's preset knows, each in its
 * shape, and none is required: a supplier's number is recorded from its invoice, never demanded before buying.
 * Audited with the names of the fields a revision changed, never their values: a vendor may be a private person. A
 * default expense category, when named, is an active one of the company; one that was deactivated since stays.
 */
final readonly class ManageVendors implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'vendor';
    public const string CREATED = 'vendor.created';
    public const string REVISED = 'vendor.revised';

    public function __construct(
        private VendorRepository $vendors,
        private FiscalPresets $presets,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private ExpenseCategoryDirectory $expenseCategories,
        private Transactions $transactions,
        private RecordVersions $versions,
        private TypedPhones $phones,
        private DoubtedNumbers $doubted,
        private TextsInForce $texts,
    ) {
    }

    /** @return Page<Vendor> */
    public function search(Company $company, VendorSearch $search, PageRequest $page): Page
    {
        return $this->vendors->search($company->getId(), $search, $page);
    }

    /** @return list<Vendor> */
    public function list(Company $company): array
    {
        return $this->vendors->ofCompany($company->getId());
    }

    /** @throws VendorNotFound */
    public function get(Company $company, Uuid $id): Vendor
    {
        return $this->vendors->ofIdInCompany($id, $company->getId()) ?? throw new VendorNotFound();
    }

    /**
     * @throws VendorNumberTaken
     * @throws InvalidVendor
     */
    public function create(Company $company, VendorInput $input, ?Uuid $actorUserId): Vendor
    {
        $input = $this->withNumbersAsStored($company, $input);

        return $this->transactions->run(function () use ($company, $input, $actorUserId): Vendor {
            $input = $this->creatable($company, $input);
            $vendor = Vendor::create($company, $input->number, $input->profile, $this->clock->now());
            if (!$input->isActive) {
                $vendor->revise($input->number, $input->profile, false, $this->clock->now());
            }
            $this->writeCheck($vendor, $input);
            $this->vendors->save($vendor);
            $this->record($company, $vendor->getId(), self::CREATED, [], $actorUserId);

            return $vendor;
        });
    }

    /**
     * `$version` is the one the editor opened; an import, which revises what it finds, names none.
     *
     * @throws VendorNotFound
     * @throws VendorNumberTaken
     * @throws VendorMergedAway
     * @throws InvalidVendor
     * @throws RecordChanged
     */
    public function revise(Company $company, Uuid $id, VendorInput $input, ?Uuid $actorUserId, ?int $version = null): Vendor
    {
        $input = $this->withNumbersAsStored($company, $input);

        return $this->transactions->run(function () use ($company, $id, $input, $actorUserId, $version): Vendor {
            // Under its row's lock, before the category it names: so does an import, and so do a merge and a delete of categories.
            $vendor = $this->vendors->lockedOfIdInCompany($id, $company->getId()) ?? throw new VendorNotFound();
            $input = $this->revisable($company, $vendor, $input, $version);

            // After the name, whose rename settles a doubt about it.
            $changed = [...$vendor->revise($input->number, $input->profile, $input->isActive, $this->clock->now()), ...$this->writeCheck($vendor, $input)];
            if ([] !== $changed) {
                $this->vendors->save($vendor);
                $this->record($company, $vendor->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            }

            return $vendor;
        });
    }

    /**
     * What `create` refuses, read before the person is asked to prove who they are for the bank details (nobody proves
     * it only to be told no); `create` decides it again in its transaction.
     *
     * @throws VendorNumberTaken
     * @throws InvalidVendor
     */
    public function assertMayCreate(Company $company, VendorInput $input): void
    {
        $this->creatable($company, $this->withNumbersAsStored($company, $input));
    }

    /**
     * What `revise` refuses, read before the proof; decided again in its transaction.
     *
     * @throws VendorNotFound
     * @throws VendorNumberTaken
     * @throws VendorMergedAway
     * @throws InvalidVendor
     * @throws RecordChanged
     */
    public function assertMayRevise(Company $company, Uuid $id, VendorInput $input, ?int $version = null): void
    {
        $this->revisable($company, $this->get($company, $id), $this->withNumbersAsStored($company, $input), $version);
    }

    /**
     * @return VendorInput what is written, its phone and numbers as kept
     *
     * @throws VendorNumberTaken
     * @throws InvalidVendor
     */
    private function creatable(Company $company, VendorInput $input): VendorInput
    {
        if (null !== $this->vendors->ofNumberInCompany(TypedText::trimmed($input->number), $company->getId())) {
            throw new VendorNumberTaken();
        }
        $input = $this->withPhoneAsKept($company, $input, null);
        $input = $this->withNumbersMarked($company, $input, null);
        $this->check($company, $input, null);

        return $input;
    }

    /**
     * What is written, its phone and numbers as kept.
     *
     * @throws VendorNumberTaken
     * @throws VendorMergedAway
     * @throws InvalidVendor
     * @throws RecordChanged
     */
    private function revisable(Company $company, Vendor $vendor, VendorInput $input, ?int $version): VendorInput
    {
        if (null !== $version) {
            $this->versions->expect($vendor, $version);
        }
        if ($vendor->isMergedAway()) {
            throw new VendorMergedAway(\sprintf('The vendor %s was merged into %s: it is no longer revised.', $vendor->getNumber(), $vendor->standingFor()->getNumber()));
        }
        $holder = $this->vendors->ofNumberInCompany(TypedText::trimmed($input->number), $company->getId());
        if (null !== $holder && !$holder->getId()->equals($vendor->getId())) {
            throw new VendorNumberTaken();
        }
        $input = $this->withPhoneAsKept($company, $input, $vendor);
        $input = $this->withNumbersMarked($company, $input, $vendor);
        $this->check($company, $input, $vendor);

        return $input;
    }

    /**
     * Marks the vendor « À vérifier » with this note, for what the night found it keeps that today's rules refuse
     * (row 208). One already marked, for this or any reason, or merged away is left as it is, so the night marks a
     * record once and a person who takes the mark off without correcting the value finds it again the next night.
     * No one acts: the journal names no person.
     *
     * @return bool whether the vendor was marked
     *
     * @throws VendorNotFound
     */
    public function markToCheck(Company $company, Uuid $id, string $note): bool
    {
        return $this->transactions->run(function () use ($company, $id, $note): bool {
            $vendor = $this->vendors->lockedOfIdInCompany($id, $company->getId()) ?? throw new VendorNotFound();
            if ($vendor->getCheckMark()->marked || $vendor->isMergedAway()) {
                return false;
            }
            $changed = $vendor->reviseCheck(new CheckMark(true, mb_substr($note, 0, CheckMark::NOTE_MAX)), true, $this->clock->now());
            $this->vendors->save($vendor);
            $this->record($company, $vendor->getId(), self::REVISED, ['fields' => $changed], null);

            return true;
        });
    }

    /**
     * @return list<string> the fields that changed
     *
     * @throws InvalidVendor
     */
    private function writeCheck(Vendor $vendor, VendorInput $input): array
    {
        $now = $this->clock->now();
        $changed = null === $input->mark ? [] : $vendor->reviseCheck($input->mark, $input->nameDoubtful ?? true, $now);
        if (null === $input->mark && false === $input->nameDoubtful) {
            $changed = $vendor->reviseCheck($vendor->getCheckMark(), false, $now);
        }
        if ($input->doubtsName && !$vendor->isNameDoubtful()) {
            $vendor->markNameDoubtful($now);
            $changed[] = 'nameDoubtful';
        }

        return array_values(array_unique($changed));
    }

    /** The input with its registration numbers as the preset stores them, however they were written. */
    private function withNumbersAsStored(Company $company, VendorInput $input): VendorInput
    {
        $preset = $this->presets->get($company->getFiscalPreset());

        return $input->withProfile($input->profile->withIdentifiers(IdentifierRules::normalised($preset, $input->profile->identifiers, '')));
    }

    /**
     * The registration numbers the save would keep and mark « À vérifier », each with its parts doubted: an import reads
     * them before writing, to say on their cells what the save does with them.
     *
     * @return array<string, list<string>>
     */
    public function numbersDoubted(Company $company, VendorInput $input, ?Vendor $current): array
    {
        $input = $this->withNumbersAsStored($company, $input);

        return DoubtedNumbers::changed($this->presets->get($company->getFiscalPreset()), $input->profile->identifiers, $current?->getProfile()->identifiers ?? [], '');
    }

    /**
     * How the input's phone is kept, refused or doubted, judged as a save judges it: an import reads it before writing,
     * to say on its cell what the save does with it.
     */
    public function phoneKept(Company $company, VendorInput $input, ?Vendor $current): PhoneKept
    {
        return $this->texts->for($company->getId(), fn (): PhoneKept => $this->phones->kept($input->profile->phone, $current?->getProfile()->phone, $input->profile->address->countryCode ?? $company->getCountryCode()));
    }

    /**
     * The input marked « À vérifier » for each number it changes that the preset keeps with a letter outside its part's
     * set rather than refuse (`DoubtedNumbers`), its line after the note the mark already carries; the same number sent
     * back leaves the mark as it is.
     */
    private function withNumbersMarked(Company $company, VendorInput $input, ?Vendor $current): VendorInput
    {
        $mark = $this->texts->for($company->getId(), fn (): ?CheckMark => $this->doubted->markOn($this->presets->get($company->getFiscalPreset()), $input->profile->identifiers, $current?->getProfile()->identifiers ?? [], '', $input->mark ?? $current?->getCheckMark()));

        return null === $mark ? $input : $input->withMark($mark);
    }

    /**
     * The input with its phone as kept (`TypedPhones`), read by the vendor's country, else the company's. A number of
     * the right length outside the ones handed out marks the vendor « À vérifier », its line after the note the mark
     * already carries.
     *
     * @throws InvalidVendor
     */
    private function withPhoneAsKept(Company $company, VendorInput $input, ?Vendor $current): VendorInput
    {
        $profile = $input->profile;
        $kept = $this->phoneKept($company, $input, $current);
        if (null !== $kept->refusal) {
            throw new InvalidVendor('phone', $kept->refusal->message, $kept->refusal->reason, $kept->refusal->params);
        }
        $input = $input->withProfile($profile->withPhone($kept->phone));
        $mark = $kept->markOn($input->mark ?? $current?->getCheckMark());

        return null === $mark ? $input : $input->withMark($mark);
    }

    private function check(Company $company, VendorInput $input, ?Vendor $current): void
    {
        $refusal = IdentifierRules::refusal($this->presets->get($company->getFiscalPreset()), $input->profile->identifiers, '');
        if (null !== $refusal) {
            throw new InvalidVendor($refusal->field, $refusal->message, $refusal->reason, $refusal->params);
        }
        $category = $input->profile->defaultExpenseCategoryId;
        $kept = null !== $category && null !== $current && true === $current->getProfile()->defaultExpenseCategoryId?->equals($category);
        if (null !== $category && !$kept && !$this->expenseCategories->isActiveInCompany($category, $company->getId())) {
            throw new InvalidVendor('defaultExpenseCategoryId', 'No active expense category of this company has this id.', 'unknown_choice');
        }
    }

    /** @param array<string, mixed> $changes */
    private function record(Company $company, Uuid $vendorId, string $action, array $changes, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $vendorId, $action, $actorUserId, $changes, $company->getId()));
    }

    public function auditActions(): array
    {
        return [
            self::CREATED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
