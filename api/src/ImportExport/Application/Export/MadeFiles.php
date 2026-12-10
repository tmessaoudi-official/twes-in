<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

use App\ModuleRegistry\Application\ModuleStates;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Every file a module has the import worker make, collected once, as the lists' exports are (`ExportCatalogue`). */
final readonly class MadeFiles
{
    /** @var array<string, DeclaresMadeFile> */
    private array $declarations;

    /** @param iterable<DeclaresMadeFile> $declarations */
    public function __construct(#[AutowireIterator('app.export.made')] iterable $declarations, private ModuleStates $modules)
    {
        $byKey = [];
        foreach ($declarations as $declaration) {
            $key = $declaration->key();
            if (isset($byKey[$key])) {
                throw new \LogicException(\sprintf('The made file %s is declared twice.', $key));
            }
            $byKey[$key] = $declaration;
        }
        $this->declarations = $byKey;
    }

    /** @return list<string> every made file's subject */
    public function keys(): array
    {
        return array_keys($this->declarations);
    }

    /** Whether a file of that subject comes in that format: a list's own file may share its subject. */
    public function offers(string $key, string $format): bool
    {
        return \in_array($format, ($this->declarations[$key] ?? null)?->formats() ?? [], true);
    }

    /**
     * The declaration alone, before any company is known: it names the permission to check first.
     *
     * @throws UnknownExportSubject
     */
    public function declaration(string $key): DeclaresMadeFile
    {
        return $this->declarations[$key] ?? throw new UnknownExportSubject(\sprintf('No file named "%s" is made.', $key));
    }

    /**
     * A file whose module the company switched off is as unknown as one nobody declares: the same 404 the module's own
     * resources answer.
     *
     * @throws UnknownExportSubject
     */
    public function declarationFor(string $key, Company $company): DeclaresMadeFile
    {
        $declaration = $this->declaration($key);
        $module = $declaration->module();
        if (null !== $module && !$this->modules->isEnabled($company->getId(), $module)) {
            throw new UnknownExportSubject(\sprintf('No file named "%s" is made.', $key));
        }

        return $declaration;
    }
}
