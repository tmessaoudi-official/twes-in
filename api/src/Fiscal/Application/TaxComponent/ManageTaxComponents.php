<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\TaxComponent;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\DocumentLanguageNames;
use App\Fiscal\Domain\Exception\InvalidFiscalValue;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** A company's own tax components: listed, added and revised, each change audited. */
final readonly class ManageTaxComponents implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'tax_component';
    public const string CREATED = 'tax_component.created';
    public const string REVISED = 'tax_component.revised';

    public function __construct(
        private TaxComponentRepository $components,
        private CurrencyScales $scales,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private RecordVersions $versions,
        private DocumentLanguageNames $languageNames,
    ) {
    }

    /** @return list<TaxComponent> */
    public function list(Company $company): array
    {
        return $this->components->ofCompany($company->getId());
    }

    /**
     * @throws TaxComponentCodeTaken
     * @throws InvalidFiscalValue
     */
    public function create(Company $company, TaxComponentDraft $draft, ?Uuid $actorUserId): TaxComponent
    {
        return $this->transactions->run(function () use ($company, $draft, $actorUserId): TaxComponent {
            $family = TaxFamily::tryFrom($draft->family) ?? throw new InvalidFiscalValue('family', \sprintf('"%s" is not a tax family.', $draft->family), 'not_one_of', ['choices' => implode(', ', \array_map(static fn (TaxFamily $each): string => $each->value, TaxFamily::cases()))]);
            if (null !== $this->components->ofCodeInCompany($draft->code, $company->getId())) {
                throw new TaxComponentCodeTaken(\sprintf('The company already has a tax coded %s.', $draft->code));
            }

            $component = TaxComponent::create(
                $company,
                $draft->code,
                $draft->name,
                $family,
                $draft->rate,
                $draft->amount,
                $draft->threshold,
                $draft->entersVatBase,
                $draft->isDefault,
                $draft->exemptionMention,
                $draft->sortOrder,
                $this->scales->of($company->getCurrency()),
                $this->clock->now(),
                $this->languageNames->checked($draft->names) ?? [],
            );
            $component->keepAccounts($draft->salesAccount, $draft->purchasesAccount, $this->clock->now());
            $this->components->save($component);
            $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $component->getId(), self::CREATED, $actorUserId, ['fields' => array_keys(self::snapshot($component))], $company->getId()));

            return $component;
        });
    }

    /**
     * `$version` is the one the editor opened; a caller revising what it finds names none.
     *
     * @throws TaxComponentNotFound for a component that does not exist or belongs to another company
     * @throws InvalidFiscalValue
     * @throws RecordChanged
     */
    public function revise(Company $company, Uuid $componentId, TaxComponentChanges $changes, ?Uuid $actorUserId, ?int $version = null): TaxComponent
    {
        return $this->transactions->run(function () use ($company, $componentId, $changes, $actorUserId, $version): TaxComponent {
            $component = $this->components->ofIdInCompany($componentId, $company->getId())
                ?? throw new TaxComponentNotFound('No such tax component.');
            if (null !== $version) {
                $this->versions->expect($component, $version);
            }

            $before = self::snapshot($component);
            $changed = $component->revise(
                $changes->name,
                $changes->rate,
                $changes->amount,
                $changes->threshold,
                $changes->entersVatBase,
                $changes->isDefault,
                $changes->isActive,
                $changes->exemptionMention,
                $changes->sortOrder,
                $this->scales->of($company->getCurrency()),
                $this->clock->now(),
                $this->languageNames->checked($changes->names),
            );
            $accounts = $component->keepAccounts($changes->salesAccount, $changes->purchasesAccount, $this->clock->now());
            if ($changed || $accounts) {
                $this->components->save($component);
                $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $component->getId(), self::REVISED, $actorUserId, ['fields' => self::changed($before, self::snapshot($component))], $company->getId()));
            }

            return $component;
        });
    }

    /**
     * The names of what a revision changed, read from the snapshots on either side of it: the journal names, never
     * holds the values, which the record itself keeps.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string>
     */
    private static function changed(array $before, array $after): array
    {
        return array_keys(array_filter($after, static fn (mixed $value, string $field): bool => ($before[$field] ?? null) !== $value, \ARRAY_FILTER_USE_BOTH));
    }

    /** @return array<string, mixed> */
    private static function snapshot(TaxComponent $component): array
    {
        return [
            'code' => $component->getCode(),
            'name' => $component->getName(),
            'names' => $component->getNames(),
            'family' => $component->getFamily()->value,
            'rate' => $component->getRate(),
            'amount' => $component->getAmount(),
            'threshold' => $component->getThreshold(),
            'enters_vat_base' => $component->entersVatBase(),
            'is_default' => $component->isDefault(),
            'is_active' => $component->isActive(),
            'exemption_mention' => $component->getExemptionMention(),
            'sort_order' => $component->getSortOrder(),
            'sales_account' => $component->getSalesAccount(),
            'purchases_account' => $component->getPurchasesAccount(),
        ];
    }

    public function auditActions(): array
    {
        return [
            self::CREATED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
