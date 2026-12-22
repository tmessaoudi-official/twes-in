<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\RecurringExpenses\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Module\RecurringExpenses\Application\RecurringExpenseModel;
use App\Module\RecurringExpenses\Domain\Model\RecurringExpense;
use App\Module\RecurringExpenses\Infrastructure\ApiPlatform\State\Processor\CreateRecurringExpenseProcessor;
use App\Module\RecurringExpenses\Infrastructure\ApiPlatform\State\Processor\ReviseRecurringExpenseProcessor;
use App\Module\RecurringExpenses\Infrastructure\ApiPlatform\State\Provider\RecurringExpenseCollectionProvider;
use App\Module\RecurringExpenses\Infrastructure\ApiPlatform\State\Provider\RecurringExpenseItemProvider;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Shared\Infrastructure\ApiPlatform\Payload\RequestedSchedule;
use App\Shared\Infrastructure\ApiPlatform\Payload\ScheduleRequest;
use App\Shared\Infrastructure\Validation\Day;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A company's recurring expenses: read with expense.read, made from one of its expenses and revised with
 * expense.write, deleted with expense.remove. The schedule is written flat: every so many days, weeks, months or years,
 * a month or a year on the day it is anchored to. A schedule that cannot recur, a model that is not an expense of the
 * company, or a first day already past answers 422 on the field that says so.
 */
#[ApiResource(
    shortName: 'RecurringExpense',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/recurring-expenses',
            provider: RecurringExpenseCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
        new Get(
            uriTemplate: '/companies/{companyId}/recurring-expenses/{recurringExpenseId}',
            provider: RecurringExpenseItemProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/recurring-expenses',
            processor: CreateRecurringExpenseProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::CREATE]],
            validationContext: ['groups' => [self::CREATE]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/recurring-expenses/{recurringExpenseId}',
            processor: ReviseRecurringExpenseProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::REVISE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::REVISE, RecordVersion::REVISE]],
        ),
    ],
)]
final class RecurringExpenseResource implements ScheduleRequest
{
    public const string READ = 'recurring_expense:read';
    public const string CREATE = 'recurring_expense:create';
    public const string REVISE = 'recurring_expense:revise';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    /** The expense each draft copies. */
    #[Assert\NotBlank(groups: [self::CREATE], payload: ['reason' => 'value_required'])]
    #[Assert\Uuid(groups: [self::CREATE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::READ, self::CREATE])]
    public string $modelExpenseId = '';

    /** The model's description, empty once it is gone. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $description = '';

    /** The model's vendor, or the payee it names in words. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $payee = null;

    /** What the model comes to, in its currency's decimals; what each draft starts from. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $amountGross = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $currency = null;

    /** One of day, week, month, year. */
    #[Assert\NotBlank(groups: [self::CREATE, self::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Choice(callback: [RequestedSchedule::class, 'units'], groups: [self::CREATE, self::REVISE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public string $unit = '';

    /** Every so many units, 1 to 99. */
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public int $every = 1;

    /** A month's or a year's day: date, last_day, weekday or last_weekday; null for a day or a week. */
    #[Assert\Choice(callback: [RequestedSchedule::class, 'anchors'], groups: [self::CREATE, self::REVISE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public ?string $anchor = null;

    /** The date of the month a date anchor keeps, 1 to 31. */
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public ?int $monthDay = null;

    /** Which of the month's weekdays a weekday anchor reads, 1 to 4. */
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public ?int $ordinal = null;

    /** The day of the week, 1 for Monday to 7 for Sunday. */
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public ?int $weekday = null;

    /** The first occurrence's earliest day, the company's own. */
    #[Assert\NotBlank(groups: [self::CREATE], payload: ['reason' => 'value_required'])]
    #[Assert\Date(groups: [self::CREATE], payload: ['reason' => 'not_a_date'])]
    #[Groups([self::READ, self::CREATE])]
    public string $startsOn = '';

    /** The last day an occurrence may fall on; null when it goes on. */
    #[Day(groups: [self::CREATE, self::REVISE], payload: ['reason' => 'not_a_date'])]
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public ?string $endsOn = null;

    /** Whether each bill comes to a different amount, so each draft is flagged for its amount to be checked. */
    #[Groups([self::READ, self::CREATE, self::REVISE])]
    public bool $variableAmount = false;

    #[Groups([self::READ, self::REVISE])]
    public bool $paused = false;

    /** The version read; a revision or a pause sends back the one it was read at, and one saved since, a run's included, answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    /** What stopped it when a run did, one of gone, vendor, category, tax, refused; null once taken up again, and when a person paused it. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $stoppedBy = null;

    /** The day of the next draft; null once past the last day. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $nextOn = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public int $drafted = 0;

    /** The last draft made; null while none was, or once that one is deleted. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $lastExpenseId = null;

    /** @param array<string, RecurringExpenseModel> $models what `models()` read, by id: the model's own words, and whether the last draft is still there */
    public static function of(RecurringExpense $recurring, array $models): self
    {
        $model = $models[$recurring->getModelExpenseId()->toRfc4122()] ?? null;
        $last = $recurring->getLastExpenseId()?->toRfc4122();
        $recurrence = $recurring->getRecurrence();
        $schedule = $recurrence->schedule;
        $resource = new self();
        $resource->id = $recurring->getId()->toRfc4122();
        $resource->modelExpenseId = $recurring->getModelExpenseId()->toRfc4122();
        $resource->description = $model->description ?? '';
        $resource->payee = $model?->payee;
        $resource->amountGross = $model?->amountGross;
        $resource->currency = $model?->currency;
        $resource->unit = $schedule->unit->value;
        $resource->every = $schedule->every;
        $resource->anchor = $schedule->anchor?->value;
        $resource->monthDay = $schedule->monthDay;
        $resource->ordinal = $schedule->ordinal;
        $resource->weekday = $schedule->weekday;
        $resource->startsOn = $recurrence->startsOn->format('Y-m-d');
        $resource->endsOn = $recurrence->endsOn?->format('Y-m-d');
        $resource->variableAmount = $recurring->hasVariableAmount();
        $resource->paused = $recurrence->paused;
        $resource->stoppedBy = $recurring->getStoppedBy()?->value;
        $resource->version = $recurring->getVersion();
        $resource->nextOn = $recurrence->nextOn?->format('Y-m-d');
        $resource->drafted = $recurrence->drafted;
        $resource->lastExpenseId = null !== $last && isset($models[$last]) ? $last : null;

        return $resource;
    }
}
