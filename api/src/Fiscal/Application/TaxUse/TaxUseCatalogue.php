<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\TaxUse;

use App\ModuleRegistry\Application\ModuleStates;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every module's answer to what a tax change reaches, asked of the modules switched on and told only of the documents
 * the reader may read, as « À surveiller » tells its subjects.
 */
final readonly class TaxUseCatalogue
{
    /** @var list<DeclaresTaxUses> */
    private array $declarations;

    /** @param iterable<DeclaresTaxUses> $declarations */
    public function __construct(#[AutowireIterator('app.fiscal.tax_uses')] iterable $declarations, private ModuleStates $modules)
    {
        $byKey = [];
        foreach ($declarations as $declaration) {
            $key = $declaration->key();
            if (isset($byKey[$key])) {
                throw new \LogicException(\sprintf('The tax uses %s are declared twice.', $key));
            }
            $byKey[$key] = $declaration;
        }
        ksort($byKey);
        $this->declarations = array_values($byKey);
    }

    /** @return array<string, list<string>> each column read, as `table.column`, with the declarations reading it */
    public function holders(): array
    {
        $holders = [];
        foreach ($this->declarations as $declaration) {
            foreach ($declaration->holders() as $holder) {
                $holders[$holder][] = $declaration->key();
            }
        }
        ksort($holders);

        return $holders;
    }

    /**
     * Each kind of document the change reaches, with how many; a kind reaching none is left out.
     *
     * @param \Closure(string): bool $may whether the reader's role in the company grants a permission
     *
     * @return list<array{kind: string, count: int}>
     */
    public function counts(Company $company, TaxUses $uses, \Closure $may): array
    {
        if ($uses->isEmpty()) {
            return [];
        }
        $counts = [];
        foreach ($this->declarations as $declaration) {
            $module = $declaration->module();
            if ((null !== $module && !$this->modules->isEnabled($company->getId(), $module)) || !$may($declaration->permission())) {
                continue;
            }
            foreach ($declaration->kinds() as $kind) {
                $count = $declaration->count($kind, $company, $uses);
                if ($count > 0) {
                    $counts[] = ['kind' => $kind, 'count' => $count];
                }
            }
        }

        return $counts;
    }
}
