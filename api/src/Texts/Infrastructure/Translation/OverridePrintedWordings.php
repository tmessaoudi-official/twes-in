<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Texts\Infrastructure\Translation;

use App\Shared\Domain\ValueObject\KeptWording;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\PrintedWordings;
use App\Texts\Domain\Repository\TextOverrideRepository;
use App\Texts\Domain\Service\TextLocks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/** Reads the overrides as they stand, never the translator's copy of them, which a long request may hold from before. */
final readonly class OverridePrintedWordings implements PrintedWordings
{
    public function __construct(private TextOverrideRepository $overrides, private TextLocks $locks, private EntityManagerInterface $entityManager)
    {
    }

    public function inForce(Uuid $companyId, string $language): KeptWording
    {
        $language = str_replace('_', '-', $language);
        $labels = [];
        // The installation's first, the company's laid over them.
        foreach ([null, $this->entityManager->getReference(Company::class, $companyId)] as $company) {
            foreach ($this->overrides->of($company, $language) as $override) {
                $address = $override->address();
                if (self::DOMAIN === $address->domain && !$this->locks->locked($address)) {
                    $labels[$address->key] = $override->getValue();
                }
            }
        }
        ksort($labels);

        return new KeptWording($labels);
    }
}
