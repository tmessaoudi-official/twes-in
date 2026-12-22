<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Customers\Application\ManageContacts;
use App\Module\Customers\Domain\ValueObject\ContactDetails;
use App\Module\Quotes\Application\ManageQuotes;
use App\Module\Quotes\Application\QuoteInput;
use App\Module\Quotes\Domain\ValueObject\QuoteHeader;
use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeRecords;
use App\Records\Application\RecordCatalogue;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 merges the customer `merged` into `kept` and keeps its transaction open `lingerMs`; racer 1, halfway through,
 * writes something under the customer merged away, which it still reads as standing: a contact, a setting or a quote, as
 * `writing` says. What it writes is decided only once the merge has committed, every time.
 */
final class WriteWhileMerging implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $actor = Uuid::fromString(Rows::text($arguments['actor'] ?? null));
        $merged = Uuid::fromString(Rows::text($arguments['merged'] ?? null));
        $linger = \is_int($arguments['lingerMs'] ?? null) ? $arguments['lingerMs'] : 0;
        if (0 === $index) {
            RacerContext::provedAgain($container, $actor);

            return $container->get(Transactions::class)->run(static function () use ($container, $company, $arguments, $merged, $actor, $linger): string {
                $merge = $container->get(MergeRecords::class)->handle(
                    $company,
                    $container->get(RecordCatalogue::class)->subject('customer'),
                    Rows::text($arguments['kept'] ?? null),
                    [$merged->toRfc4122()],
                    new MergeActor($actor, static fn (string $permission): bool => true),
                )->getId()->toRfc4122();
                usleep(1000 * $linger);

                return $merge;
            });
        }
        usleep(500 * $linger);

        return match (Rows::text($arguments['writing'] ?? null)) {
            'contact' => $container->get(ManageContacts::class)->add($company, $merged, new ContactDetails('Amel', 'Trabelsi', null, null, null), false, $actor)->getId()->toRfc4122(),
            'setting' => $container->get(ChangeSettings::class)->change(new SettingContext($company, customerId: $merged), 'credit.limit', SettingLevel::Customer, '900', $actor)->value,
            'quote' => $container->get(ManageQuotes::class)->create($company, new QuoteInput($merged, null, new QuoteHeader(), []), $actor)->getId()->toRfc4122(),
            default => throw new \LogicException('The race writes a contact, a setting or a quote.'),
        };
    }
}
