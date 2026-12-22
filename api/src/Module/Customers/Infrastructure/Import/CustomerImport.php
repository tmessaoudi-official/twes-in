<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Import;

use App\CustomFields\Domain\Model\CustomFieldDefinition;
use App\CustomFields\Domain\Repository\CustomFieldDefinitionRepository;
use App\CustomFields\Domain\ValueObject\CustomFieldEntity;
use App\CustomFields\Domain\ValueObject\CustomFieldType;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\TaxUse\RegimeChangeUses;
use App\Fiscal\Application\TaxUse\TaxUseCatalogue;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\ImportExport\Application\DeclaresImport;
use App\ImportExport\Application\ImportCells;
use App\ImportExport\Application\ImportColumn;
use App\ImportExport\Application\ImportContext;
use App\ImportExport\Application\ImportHeading;
use App\ImportExport\Application\ImportMode;
use App\ImportExport\Application\ImportRecord;
use App\ImportExport\Application\ImportSubject;
use App\ImportExport\Application\RowFaults;
use App\ImportExport\Application\RowIdentity;
use App\ImportExport\Application\RowImported;
use App\ImportExport\Application\RowNotes;
use App\ImportExport\Application\RowRejected;
use App\ImportExport\Application\SetAside;
use App\ImportExport\Application\Undo\ReadsImportedCells;
use App\ImportExport\Infrastructure\Import\SetAsideMarks;
use App\ImportExport\Infrastructure\Validation\ResourceRules;
use App\Module\Customers\Application\CustomerCheckScopes;
use App\Module\Customers\Application\CustomerInput;
use App\Module\Customers\Application\CustomerNumberTaken;
use App\Module\Customers\Application\ManageCustomers;
use App\Module\Customers\Domain\Exception\InvalidCustomer;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Repository\CustomerGroupRepository;
use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Customers\Infrastructure\ApiPlatform\Resource\CustomerResource;
use App\Module\Customers\Infrastructure\ApiPlatform\Security\CustomerPermission;
use App\Module\Customers\Infrastructure\Module\CustomersModule;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Shared\Domain\ValueObject\PhoneKept;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * What a customer file holds, for one company, and what one of its rows does (docs/SPEC.md § 7, 2026-09-17).
 *
 * Two groups of columns are the company's own and cannot be written down here: the registration numbers its fiscal
 * preset asks for — a SIRET and a VAT number in France, something else elsewhere — and the custom fields it has
 * defined for a customer. Both are read per company, which is why a template is generated rather than shipped.
 *
 * A row is written through ManageCustomers, the use case the customer form uses, so a file is held to every rule a
 * person is: the preset's regimes and registration numbers, the company's groups, taxes and custom fields. A row whose
 * number is a customer's already updates it in upsert mode, from the cells the row fills in only: a blank cell keeps
 * what is there (docs/SPEC.md § 7, 2026-09-19).
 *
 * The declaration lives in Infrastructure, beside this module's settings and manifest declarations, because it reads
 * the fiscal preset and the custom fields of other contexts.
 */
final readonly class CustomerImport implements DeclaresImport, ReadsImportedCells
{
    public const string KEY = 'customers';

    /** A custom field's key is the company's own, so it is prefixed to keep it out of the fixed columns' namespace. */
    public const string CUSTOM_PREFIX = 'custom.';

    /** The column each field a refusal names is read from, beside the cells the form's rules hold. */
    private const array COLUMN_OF = [
        'number' => 'number',
        'name' => 'name',
        'taxRegime' => 'tax_regime_code',
        'customerGroupId' => 'customer_group',
        'defaultTaxComponentIds' => 'default_tax_codes',
        'defaultDiscountRate' => 'default_discount_rate',
        'checkNote' => 'to_check',
    ];

    /**
     * The cells the form's rules hold, by the resource property whose rules each is held to: a file meets every rule
     * the form does, the domain's among them, before the use case, and a refusal carries the reason the form gives.
     */
    private const array CELL_RULES = [
        'legalName' => 'legal_name',
        'email' => 'email',
        'phone' => 'phone',
        'website' => 'website',
        'billingAddressLine1' => 'billing_line1',
        'billingAddressLine2' => 'billing_line2',
        'billingPostalCode' => 'billing_postal_code',
        'billingCity' => 'billing_city',
        'billingCountryCode' => 'billing_country_code',
        'shippingAddressLine1' => 'shipping_line1',
        'shippingAddressLine2' => 'shipping_line2',
        'shippingPostalCode' => 'shipping_postal_code',
        'shippingCity' => 'shipping_city',
        'shippingCountryCode' => 'shipping_country_code',
        'notes' => 'notes',
    ];

    private const array YES = ['yes', 'y', 'true', '1', 'oui', 'o'];
    /** A kind by its code or as the screen names it, in French and in English. */
    private const array KINDS = [
        'company' => 'company', 'entreprise' => 'company', 'société' => 'company', 'societe' => 'company',
        'individual' => 'individual', 'particulier' => 'individual',
    ];
    private const array NO = ['no', 'n', 'false', '0', 'non'];

    public function __construct(
        private FiscalPresets $presets,
        private CustomerCheckScopes $checkScopes,
        private CustomFieldDefinitionRepository $customFields,
        private ManageCustomers $manage,
        private CustomerRepository $customers,
        private CustomerGroupRepository $groups,
        private TaxComponentRepository $taxes,
        private EntityManagerInterface $entityManager,
        private ResourceRules $rules,
        private CustomerSettingCells $settingCells,
        private SetAsideMarks $marks,
        private RegimeChangeUses $regimes,
        private TaxUseCatalogue $taxUses,
        private CompanyGuard $guard,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function permission(): string
    {
        return CustomerPermission::WRITE;
    }

    public function module(): string
    {
        return CustomersModule::KEY;
    }

    public function identityColumns(): array
    {
        return ['number'];
    }

    public function updates(): bool
    {
        return true;
    }

    public function identityOf(Company $company, ImportRecord $record): ?RowIdentity
    {
        return RowIdentity::ofColumns($record, $this->identityColumns());
    }

    public function finished(Company $company, ImportContext $context, ?Uuid $actorUserId): void
    {
    }

    public function cellsOf(Company $company, Uuid $id, array $columns, array $named = []): ?array
    {
        $customer = $this->customers->ofIdInCompany($id, $company->getId());
        if (null === $customer || $customer->isMergedAway()) {
            return null;
        }

        return $this->inFile($company, $customer, new ImportContext(Uuid::v7(), columns: $columns), $this->taxCodes($company));
    }

    public function writtenBeside(): array
    {
        return [];
    }

    public function notPutBack(): array
    {
        return [];
    }

    public function subjectFor(Company $company): ImportSubject
    {
        return new ImportSubject(self::KEY, [...$this->fixed(), ...$this->identifiers($company), ...$this->custom($company)]);
    }

    /**
     * A doubtful registration number, e-mail or phone is set aside rather than refusing the row (docs/SPEC.md § 7,
     * 2026-10-22 18:09): the row is read again without it, and the customer written is marked « À vérifier » with it.
     */
    public function import(Company $company, ImportRecord $record, ImportMode $mode, ?Uuid $actorUserId, RowNotes $notes, ImportContext $context): RowImported
    {
        $aside = new SetAside($context->puttingBack);

        return $aside->import($record, $notes, fn (ImportRecord $row, RowNotes $tried): RowImported => $this->importRow($company, $row, $aside, $mode, $actorUserId, $tried, $context));
    }

    private function importRow(Company $company, ImportRecord $record, SetAside $aside, ImportMode $mode, ?Uuid $actorUserId, RowNotes $notes, ImportContext $context): RowImported
    {
        $number = $record->value('number') ?? throw new RowRejected('number', 'A customer is found again by its number, so every row needs one.', 'value_required');
        // Held from here: a cell the row leaves blank keeps what the customer has now, not what it had before a save made meanwhile.
        $existing = $this->customers->lockedOfNumberInCompany($number, $company->getId());
        if (null !== $existing && ImportMode::Create === $mode) {
            throw new RowRejected('number', 'A customer already has this number. Import in "create and update" mode to update it.', 'already_exists');
        }
        // What a customer merged away was stays as merged, for the documents that still name it.
        if (null !== $existing && $existing->isMergedAway()) {
            $kept = $existing->standingFor()->getNumber();
            throw new RowRejected('number', \sprintf('The customer %s was merged into %s: change %s instead.', $number, $kept, $kept), 'customer_merged', ['number' => $number, 'kept' => $kept]);
        }
        // Every cell is read before anything is written, and every fault found is said at once (ruling 9).
        $faults = new RowFaults();
        $faults->read(fn () => $this->rules->hold(CustomerResource::class, CustomerResource::WRITE, self::cells($record)));
        $settings = $this->settingCells->read($company, $record, $faults);

        $written = null;
        try {
            $input = $this->input($company, $record, $existing, $faults, $aside);
            $faults->stopIfAny();
            // Judged and rendered before the write, which changes the customer in place.
            $phone = $this->manage->phoneKept($company, $input, $existing);
            $numbers = $this->manage->numbersDoubted($company, $input, $existing);
            $regime = TypedText::trimmed($input->taxRegimeCode);
            $reach = $this->regimeReach($company, $existing, $regime, $context);
            $codes = null === $existing ? [] : $this->taxCodes($company);
            $before = null === $existing ? [] : $this->inFile($company, $existing, $context, $codes);
            $written = null === $existing
                ? $this->manage->create($company, $input, $actorUserId)
                : $this->manage->revise($company, $existing->getId(), $input, $actorUserId);
            $this->settingCells->write($company, $written->getId(), $settings, $actorUserId);
            self::noteKeptPhone($phone, $record, $notes);
            self::noteDoubtedNumbers($numbers, $record, $notes);
            $aside->noteOn($notes);
            $this->noteMissingIdentifiers($company, $written, $notes);
            self::noteRegimeReach($reach, $regime, $notes);
            if (null === $existing) {
                $context->created('customer', $written->getId());

                return RowImported::Created;
            }

            if (!$notes->changedBetween($before, $this->inFile($company, $written, $context, $codes))) {
                return RowImported::Unchanged;
            }
            $context->changed('customer', $written->getId(), ['number' => $number], $notes->changes());

            return RowImported::Updated;
        } catch (InvalidCustomer $refused) {
            throw new RowRejected(self::columnOf($refused->field), $refused->getMessage(), $refused->reason, $refused->params);
        } catch (CustomerNumberTaken) {
            throw new RowRejected('number', 'A customer already has this number.', 'already_exists');
        } finally {
            // Doctrine's batch processing: every flush walks every managed entity, so a row's customer stays out of
            // the unit of work once written, or a file costs the square of its length. Nothing reads it back here.
            // A put-back writes one row inside an undo that goes on with the same records: it stays.
            foreach ($context->puttingBack ? [] : [$existing, $written] as $customer) {
                if (null !== $customer) {
                    $this->entityManager->detach($customer);
                }
            }
        }
    }

    /**
     * The customer as the file writes it, over the columns of this run, its own settings included (docs/SPEC.md § 7,
     * 2026-10-09 10:40, ruling 5).
     *
     * @param array<string, string> $taxCodes by tax id
     *
     * @return array<string, string> by column
     */
    private function inFile(Company $company, Customer $customer, ImportContext $context, array $taxCodes): array
    {
        $own = $this->settingCells->shown($company, [$customer->getId()])[$customer->getId()->toRfc4122()] ?? [];
        $cells = [];
        foreach ($context->columns as $column) {
            $cells[$column] = CustomerSettingCells::covers($column) ? $own[$column] ?? '' : CustomerInFile::cell($customer, $column, $taxCodes);
        }

        return $cells;
    }

    /** @return array<string, string> the company's tax codes by tax id */
    private function taxCodes(Company $company): array
    {
        $codes = [];
        foreach ($this->taxes->ofCompany($company->getId()) as $tax) {
            $codes[$tax->getId()->toRfc4122()] = $tax->getCode();
        }

        return $codes;
    }

    /**
     * The customer the row describes: every cell it fills in, and for an existing customer what it already holds
     * wherever the row leaves a cell blank.
     *
     * A refused cell is kept among the row's faults and leaves what the customer holds in its place.
     *
     * @throws InvalidCustomer
     */
    private function input(Company $company, ImportRecord $record, ?Customer $current, RowFaults $faults, SetAside $aside): CustomerInput
    {
        $profile = $current?->getProfile();
        $kind = $record->value('kind');
        $identifiers = $profile->identifiers ?? [];
        $carriesOne = false;
        foreach ($this->presets->get($company->getFiscalPreset())->identifiers as $identifier) {
            $carriesOne = $carriesOne || null !== $record->value($identifier->key) || $aside->has($identifier->key);
            $identifiers[$identifier->key] = $record->or($identifier->key, $identifiers[$identifier->key] ?? null);
        }
        // A row silent on its kind is a business when it names one by its registration number, and a person otherwise.
        $blankKind = $profile->kind ?? ($carriesOne ? CustomerKind::Company : CustomerKind::Individual);

        return new CustomerInput(
            $record->value('number') ?? '',
            new CustomerProfile(
                null === $kind ? $blankKind : $faults->read(static fn (): CustomerKind => CustomerKind::tryFrom(self::KINDS[mb_strtolower(TypedText::trimmed($kind))] ?? '') ?? throw new RowRejected('kind', 'A customer is a "company" or an "individual".', 'not_one_of', ['choices' => implode(', ', array_column(CustomerKind::cases(), 'value'))]), $blankKind),
                $record->or('name', $profile->name ?? '') ?? '',
                $record->or('legal_name', $profile?->legalName),
                $identifiers,
                $record->or('email', $profile?->email),
                $record->or('phone', $profile?->phone),
                $record->or('website', $profile?->website),
                $this->address($company, $record, 'billing', $profile?->billingAddress) ?? new PostalAddress(countryCode: $company->getCountryCode()),
                $this->address($company, $record, 'shipping', $profile?->shippingAddress),
                $faults->read(static fn (): ?string => ImportCells::decimal($record, 'default_discount_rate', 3)) ?? ($record->empties('default_discount_rate') ? null : $profile?->defaultDiscountRate),
                $record->or('notes', $profile?->notes),
            ),
            $faults->read(fn (): ?Uuid => $this->groupId($company, $record, $current), $current?->getGroup()?->getId()),
            $record->or('tax_regime_code', $current?->getTaxRegime()->getCode()) ?? 'standard',
            $faults->read(fn (): array => $this->taxIds($company, $record, $current), []),
            $faults->read(static fn (): ?bool => self::yesNo($record, 'active')) ?? $current?->isActive() ?? true,
            $this->customValues($company, $record, $current, $faults),
            identifiersMayFollow: true,
            mark: $this->marks->marked($aside, $faults->read(static fn (): ?CheckMark => ImportCells::checkMark($record, 'to_check')), $current?->getCheckMark(), $this->labels($company)),
        );
    }

    /**
     * The label of each column a cell may be set aside from, as the person reads it on the record's mark.
     *
     * @return array<string, string>
     */
    private function labels(Company $company): array
    {
        $labels = ['email' => $this->marks->label('email'), 'phone' => $this->marks->label('phone')];
        foreach ($this->presets->get($company->getFiscalPreset())->identifiers as $identifier) {
            $labels[$identifier->key] = $this->marks->labelIn($identifier->labelKey, 'fiscal');
        }

        return $labels;
    }

    /**
     * The drafts a row's new regime reaches, counted before the write as the customer's screen counts them before it
     * asks: those carrying a tax it refuses, and those carrying none of the taxes it now allows. Only what the importer
     * may read is counted, as on the screen; a new customer has no drafts, and an unknown regime is the write's refusal.
     *
     * A model (`<subject>.model`), copied on a schedule, is counted apart: it is no draft, and « À surveiller » lists the
     * copies made of it, never the model itself.
     *
     * @return array{refused: array{drafts: int, models: int}, lacking: array{drafts: int, models: int}}|null
     */
    private function regimeReach(Company $company, ?Customer $current, string $code, ImportContext $context): ?array
    {
        if (null === $current || $current->getTaxRegime()->getCode() === $code) {
            return null;
        }
        $change = $this->regimes->ofCustomerRegime($company, $current->getTaxRegime(), $code, $current->getId());
        if (null === $change) {
            return null;
        }
        $may = fn (string $permission): bool => $context->once('may '.$permission, fn (): bool => $this->guard->may($company, $permission));
        /** @return array{drafts: int, models: int} */
        $reached = function (TaxUses $uses) use ($company, $may): array {
            $counted = ['drafts' => 0, 'models' => 0];
            foreach ($this->taxUses->counts($company, $uses, $may) as ['kind' => $kind, 'count' => $count]) {
                $counted[str_ends_with($kind, '.model') ? 'models' : 'drafts'] += $count;
            }

            return $counted;
        };

        return ['refused' => $reached($change->refused), 'lacking' => $reached($change->lacking)];
    }

    /**
     * What a row's regime change reaches is said on its cell, as the customer's screen says it before the change: the
     * import refuses nothing for it, since the regime is the customer's and the drafts are corrected after.
     *
     * @param array{refused: array{drafts: int, models: int}, lacking: array{drafts: int, models: int}}|null $reach
     */
    private static function noteRegimeReach(?array $reach, string $code, RowNotes $notes): void
    {
        if (null === $reach) {
            return;
        }
        $said = [
            'regime_refuses_drafts' => $reach['refused']['drafts'],
            'regime_refuses_models' => $reach['refused']['models'],
            'regime_leaves_drafts_bare' => $reach['lacking']['drafts'],
            'regime_leaves_models_bare' => $reach['lacking']['models'],
        ];
        foreach ($said as $note => $count) {
            if ($count > 0) {
                $notes->note('tax_regime_code', $note, ['regime' => $code, 'count' => $count]);
            }
        }
    }

    /**
     * A number outside the ones its country hands out, kept under the platform's « Garder et marquer », is said on its
     * cell as well as on the customer's mark: the person reading the report learns which rows to look at.
     */
    private static function noteKeptPhone(PhoneKept $phone, ImportRecord $record, RowNotes $notes): void
    {
        if (null !== $phone->doubt) {
            $notes->note('phone', 'phone_kept_to_check', ['value' => $record->value('phone') ?? '']);
        }
    }

    /**
     * A registration number the preset keeps with a letter outside its part's set, under its « mark » answer for that
     * part, is said on its cell as well as on the record's mark, whose note names the parts to check, as a kept phone is.
     *
     * @param array<string, list<string>> $numbers by identifier key, the parts doubted
     */
    private static function noteDoubtedNumbers(array $numbers, ImportRecord $record, RowNotes $notes): void
    {
        foreach (array_keys($numbers) as $key) {
            $notes->note($key, 'identifier_kept_to_check', ['value' => $record->value($key) ?? '']);
        }
    }

    /** A business customer stored without the number the preset requires of one: it cannot be invoiced until it has it. */
    private function noteMissingIdentifiers(Company $company, Customer $written, RowNotes $notes): void
    {
        foreach ($written->missingIdentifiers($this->checkScopes->of($company)) as $key) {
            $notes->note($key, 'identifier_missing', ['identifier' => $key]);
        }
    }

    /** The address the row fills in over the one held, in the company's country when neither names one. */
    private function address(Company $company, ImportRecord $record, string $prefix, ?PostalAddress $held): ?PostalAddress
    {
        $address = new PostalAddress(
            $record->or($prefix.'_line1', $held?->line1),
            $record->or($prefix.'_line2', $held?->line2),
            $record->or($prefix.'_postal_code', $held?->postalCode),
            $record->or($prefix.'_city', $held?->city),
            self::country($record->value($prefix.'_country_code')) ?? ($record->empties($prefix.'_country_code') ? null : $held?->countryCode),
        );
        if ($address->isEmpty()) {
            return null;
        }

        return null !== $address->countryCode ? $address : new PostalAddress($address->line1, $address->line2, $address->postalCode, $address->city, $company->getCountryCode());
    }

    private function groupId(Company $company, ImportRecord $record, ?Customer $current): ?Uuid
    {
        $name = $record->value('customer_group');
        if (null === $name) {
            return $record->empties('customer_group') ? null : $current?->getGroup()?->getId();
        }

        return $this->groups->ofNameInCompany($name, $company->getId())?->getId()
            ?? throw new RowRejected('customer_group', \sprintf('The company has no customer group named "%s". Create it first.', $name), 'unknown_group', ['name' => $name]);
    }

    /** @return list<Uuid> */
    private function taxIds(Company $company, ImportRecord $record, ?Customer $current): array
    {
        $codes = $record->value('default_tax_codes');
        if (null === $codes) {
            return $record->empties('default_tax_codes') ? [] : array_map(Uuid::fromString(...), $current?->getDefaultTaxComponentIds() ?? []);
        }

        $ids = [];
        foreach (preg_split('/[\s;,]+/', $codes, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $code) {
            $ids[] = $this->taxes->ofCodeInCompany($code, $company->getId())?->getId()
                ?? throw new RowRejected('default_tax_codes', \sprintf('The company has no tax coded "%s".', $code), 'unknown_tax_code', ['code' => $code]);
        }

        return $ids;
    }

    /**
     * The row's custom field cells, typed as the form sends them, over the values held.
     *
     * @return array<string, string|int|float|bool>
     */
    private function customValues(Company $company, ImportRecord $record, ?Customer $current, RowFaults $faults): array
    {
        $values = $current?->getCustomFields() ?? [];
        foreach ($this->customFields->ofCompanyAndEntity($company->getId(), CustomFieldEntity::Customer) as $field) {
            $column = self::CUSTOM_PREFIX.$field->getKey();
            $cell = $record->value($column);
            if ($record->empties($column)) {
                unset($values[$field->getKey()]);
            }
            if (null === $cell || !$field->isActive()) {
                continue;
            }
            $values[$field->getKey()] = $faults->read(static fn (): string|int|float|bool => match ($field->getType()) {
                CustomFieldType::Number => ImportCells::number($record, $column) ?? throw new RowRejected($column, 'A number.', 'not_a_number'),
                CustomFieldType::Date => ImportCells::day($cell, $record->notation->days),
                CustomFieldType::Bool => self::yesNo($record, $column) ?? throw new RowRejected($column, 'Yes or no.', 'not_yes_or_no'),
                default => $cell,
            }, $cell);
        }

        return $values;
    }

    /**
     * The columns every company has. `number` is required because a customer is found again by it on a second import.
     *
     * @return list<ImportColumn>
     */
    private function fixed(): array
    {
        return [
            new ImportColumn('number', 'import.customers.number', true, 'CLI-0001', 'import.customers.number_note', code: true),
            new ImportColumn('kind', 'import.customers.kind', false, 'company', 'import.customers.kind_note'),
            new ImportColumn('name', 'import.customers.name', true, 'Boulangerie Mercier'),
            new ImportColumn('legal_name', 'import.customers.legal_name', false, 'Mercier SARL'),
            new ImportColumn('email', 'import.customers.email', false, 'contact@mercier.fr'),
            new ImportColumn('phone', 'import.customers.phone', false, '+33 1 23 45 67 89', code: true),
            new ImportColumn('website', 'import.customers.website', false, 'https://mercier.fr'),
            new ImportColumn('billing_line1', 'import.customers.billing_line1', false, '12 rue des Lilas'),
            new ImportColumn('billing_line2', 'import.customers.billing_line2', false, 'Bâtiment C'),
            new ImportColumn('billing_postal_code', 'import.customers.billing_postal_code', false, '75011', code: true),
            new ImportColumn('billing_city', 'import.customers.billing_city', false, 'Paris'),
            new ImportColumn('billing_country_code', 'import.customers.billing_country_code', false, 'FR', 'import.country_note'),
            new ImportColumn('shipping_line1', 'import.customers.shipping_line1', false, null, 'import.customers.shipping_note'),
            new ImportColumn('shipping_line2', 'import.customers.shipping_line2'),
            new ImportColumn('shipping_postal_code', 'import.customers.shipping_postal_code', code: true),
            new ImportColumn('shipping_city', 'import.customers.shipping_city'),
            new ImportColumn('shipping_country_code', 'import.customers.shipping_country_code', false, null, 'import.country_note'),
            new ImportColumn('customer_group', 'import.customers.group', false, null, 'import.customers.group_note'),
            new ImportColumn('tax_regime_code', 'import.customers.tax_regime', false, null, 'import.customers.tax_regime_note'),
            new ImportColumn('default_tax_codes', 'import.customers.default_taxes', false, null, 'import.customers.default_taxes_note'),
            new ImportColumn('default_discount_rate', 'import.customers.discount', false, '5.000', 'import.rate_note'),
            ...$this->settingCells->columns(),
            new ImportColumn('notes', 'import.customers.notes'),
            new ImportColumn('active', 'import.customers.active', false, 'yes', 'import.boolean_note'),
            new ImportColumn('to_check', 'import.customers.to_check', false, null, 'import.customers.to_check_note'),
        ];
    }

    /**
     * The registration numbers this company's preset asks for, each under its own key. The heading is the preset's own
     * label, so a French company reads "SIRET" where a Tunisian one reads its own.
     *
     * @return list<ImportColumn>
     */
    private function identifiers(Company $company): array
    {
        $columns = [];
        foreach ($this->presets->get($company->getFiscalPreset())->identifiers as $identifier) {
            $columns[] = new ImportColumn($identifier->key, $identifier->labelKey, false, $identifier->example, 'import.identifier_note', ImportHeading::FiscalLabel, code: true);
        }

        return $columns;
    }

    /**
     * This company's own custom fields for a customer, active ones only: a field switched off is not asked for in a
     * file a person is about to fill in.
     *
     * @return list<ImportColumn>
     */
    private function custom(Company $company): array
    {
        $columns = [];
        foreach ($this->customFields->ofCompanyAndEntity($company->getId(), CustomFieldEntity::Customer) as $field) {
            if (!$field->isActive()) {
                continue;
            }

            $columns[] = new ImportColumn(
                self::CUSTOM_PREFIX.$field->getKey(),
                $field->getLabel(),
                $field->isRequired(),
                self::exampleOf($field),
                headingIs: ImportHeading::Label,
            );
        }

        return $columns;
    }

    private static function exampleOf(CustomFieldDefinition $field): ?string
    {
        $choices = $field->getChoices();

        return [] === $choices ? null : (string) reset($choices);
    }

    private static function columnOf(string $field): ?string
    {
        if (str_starts_with($field, 'identifiers.')) {
            return substr($field, \strlen('identifiers.'));
        }
        if (str_starts_with($field, 'customFields.')) {
            return self::CUSTOM_PREFIX.substr($field, \strlen('customFields.'));
        }

        return self::COLUMN_OF[$field] ?? self::CELL_RULES[$field] ?? null;
    }

    /**
     * The cells the form's rules hold, by the property each fills; a country as the column holds it.
     *
     * @return array<string, array{column: string, value: ?string}>
     */
    private static function cells(ImportRecord $record): array
    {
        $cells = [];
        foreach (self::CELL_RULES as $property => $column) {
            $value = $record->value($column);
            $cells[$property] = ['column' => $column, 'value' => str_ends_with($property, 'ountryCode') ? self::country($value) : $value];
        }

        return $cells;
    }

    /** A country code in capitals, as a spreadsheet may well write it in small letters. */
    private static function country(?string $cell): ?string
    {
        return null === $cell ? null : mb_strtoupper($cell);
    }

    /** @throws RowRejected when the cell is neither a yes nor a no */
    private static function yesNo(ImportRecord $record, string $column): ?bool
    {
        $cell = $record->value($column);
        if (null === $cell) {
            return null;
        }
        $cell = mb_strtolower($cell);

        return match (true) {
            \in_array($cell, self::YES, true) => true,
            \in_array($cell, self::NO, true) => false,
            default => throw new RowRejected($column, 'Yes or no.', 'not_yes_or_no'),
        };
    }
}
