<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Invoices\Application\Payment\ManagePayments;
use App\Module\Invoices\Application\Reminder\RemindLateInvoices;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/** Racer 0 records the payment of what `invoice` owes; racer 1 runs the reminders' pass, which read it as late before. */
final class PayWhileReminding implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $text = static fn (string $key): string => Rows::text($arguments[$key] ?? null);

        return Signal::overlapping(
            $container, $index, Rows::int($arguments['signal'] ?? null),
            static fn (): string => $container->get(ManagePayments::class)->record($company, Uuid::fromString($text('invoice')), new PaymentDetails(new \DateTimeImmutable($text('day')), $text('amount'), PaymentMethod::Cash), null)->getId()->toRfc4122(),
            static fn (): int => $container->get(RemindLateInvoices::class)->handle($company),
        );
    }
}
