<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\ImportChoice;
use App\ImportExport\Application\ImportColumn;
use App\ImportExport\Application\ImportDefaults;
use App\ImportExport\Application\ImportHeading;
use App\ImportExport\Application\ImportSettings;
use App\ImportExport\Application\ImportSwitch;
use App\ImportExport\Application\UnknownImportSubject;
use App\ImportExport\Domain\Repository\ImportRunRepository;
use App\ImportExport\Infrastructure\ApiPlatform\Output\ImportGuideColumn;
use App\ImportExport\Infrastructure\ApiPlatform\Output\ImportGuideSwitch;
use App\ImportExport\Infrastructure\ApiPlatform\Resource\ImportGuideResource;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Spreadsheet\TextEncoding;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The import guide for one subject and one company. A heading the screen's catalogue holds is left for the screen to
 * translate; a preset's label is translated here, in the person's language, since the API owns the fiscal catalogue.
 *
 * @implements ProviderInterface<ImportGuideResource>
 */
final readonly class ImportGuideProvider implements ProviderInterface
{
    public function __construct(
        private ImportCatalogue $catalogue,
        private CompanyGuard $guard,
        private TranslatorInterface $translator,
        private ImportRunRepository $runs,
        private ReadSetting $settings,
        private ImportDefaults $defaults,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ImportGuideResource
    {
        $key = \is_string($uriVariables['subject'] ?? null) ? $uriVariables['subject'] : '';
        try {
            // Importing writes, so the guide is for whoever may import: the same check, in the same order, as the import.
            $declaration = $this->catalogue->declaration($key);
            $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), $declaration->permission());
            $subject = $this->catalogue->subject($key, $company);
        } catch (UnknownImportSubject $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }

        $guide = new ImportGuideResource();
        $guide->subject = $subject->key;
        $guide->identity = $declaration->identityColumns();
        $guide->updates = $declaration->updates();
        $guide->maxRows = $this->settings->integer(new SettingContext(), ImportSettings::MAX_ROWS);
        $guide->columns = \array_map(fn (ImportColumn $column): ImportGuideColumn => new ImportGuideColumn(
            $column->key,
            $column->required,
            ImportHeading::ScreenText === $column->headingIs ? $column->heading : null,
            match ($column->headingIs) {
                ImportHeading::ScreenText => null,
                ImportHeading::FiscalLabel => $this->translator->trans($column->heading, [], 'fiscal'),
                ImportHeading::Label => $column->heading,
            },
            $column->example,
            $column->note,
        ), $subject->columns);
        $defaults = $this->defaults->of($company, $subject);
        $guide->switches = \array_map(static fn (ImportSwitch $switch): ImportGuideSwitch => new ImportGuideSwitch(
            $switch->key,
            $switch->label,
            $switch->note,
            \array_map(static fn (ImportChoice $choice): array => ['key' => $choice->key, 'labelKey' => $choice->label], $switch->choices),
            [] === $switch->choices && true === ($defaults[$switch->key] ?? false),
            [] === $switch->choices ? null : $switch->answer(null, \is_string($defaults[$switch->key] ?? null) ? $defaults[$switch->key] : null),
        ), $subject->switches);
        $companySettings = new SettingContext($company);
        $guide->lastPairing = [];
        // A company that reuses no pairing is offered none; the last one stays kept, for when it does again.
        $reuse = $this->settings->value($companySettings, ImportSettings::REUSE_LAST_PAIRING);
        \is_bool($reuse) || throw new \LogicException(ImportSettings::REUSE_LAST_PAIRING.' is declared as a switch.');
        $guide->reusesLastPairing = $reuse;
        if ($reuse) {
            foreach ($this->runs->lastPairingOf($company->getId(), $declaration->key()) as $heading => $column) {
                $guide->lastPairing[] = ['heading' => (string) $heading, 'column' => $column];
            }
        }
        $encoding = $this->settings->text($companySettings, ImportSettings::CSV_ENCODING);
        $guide->csvEncoding = ImportSettings::AUTOMATIC === $encoding ? null : TextEncoding::from($encoding)->value;
        $notation = $this->defaults->notation($company);
        $guide->decimalMark = $notation->decimals->value;
        $guide->dayOrder = $notation->days->value;

        return $guide;
    }
}
