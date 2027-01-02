<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Settings\Application;

use App\Settings\Application\ChangeSettings;
use App\Settings\Application\InvalidSettingValue;
use App\Settings\Application\PhoneSettings;
use App\Settings\Application\PresentationSettings;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingChange;
use App\Settings\Application\SettingContext;
use App\Settings\Application\SettingLevelRefused;
use App\Settings\Application\UnknownSetting;
use App\Settings\Domain\Event\PersonalSettingChanged;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\LiveChange;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\RecordingDomainEvents;
use App\Tests\Support\RecordingLiveChanges;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class ChangeSettingsTest extends TestCase
{
    private InMemorySettings $settings;
    private InMemoryAuditTrail $audit;
    private ChangeSettings $change;
    private Company $company;
    private SettingContext $context;
    private Uuid $userId;
    private RecordingDomainEvents $events;
    private RecordingLiveChanges $liveChanges;

    protected function setUp(): void
    {
        $this->settings = new InMemorySettings();
        $transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($transactions);
        $catalog = new SettingCatalog([new PresentationSettings(\App\Tests\Support\ShippedLanguages::catalogue()), new PhoneSettings()]);
        $this->change = new ChangeSettings($catalog, $this->settings, new ResolveSettings($catalog, $this->settings), $this->audit, new MockClock('2026-09-14 09:00:00'), $transactions, $this->events = new RecordingDomainEvents($transactions), new \App\Shared\Application\Phones\TypedPhones(new \App\Shared\Infrastructure\Intl\LibPhoneNumbers(new \Symfony\Component\Translation\IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), $this->liveChanges = new RecordingLiveChanges($transactions));
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->userId = Uuid::v7();
        $this->context = new SettingContext($this->company, Uuid::v7(), $this->userId);
    }

    public function testAUserChoosesADensityForThemselvesWithoutAnAuditEntry(): void
    {
        $density = $this->change->change($this->context, 'presentation.density', SettingLevel::User, 'compact', $this->userId);

        self::assertSame('compact', $density->value);
        self::assertSame(SettingLevel::User, $density->source);
        self::assertCount(1, $this->settings->settings);
        self::assertSame([], $this->audit->entries);
    }

    /**
     * A platform setting moved is said to every person, by kind alone, set or reset, so each open tab reads the session
     * again (the phone policy its fields judge by); a company's or a person's own choice is not.
     */
    public function testAPlatformSettingMovedIsSaidToEveryoneAndNoOtherLevelIs(): void
    {
        $platform = new SettingContext();
        $this->change->change($platform, PhoneSettings::OUTSIDE_RANGES, SettingLevel::Platform, PhoneSettings::KEEP, $this->userId);
        $this->change->change($platform, PhoneSettings::OUTSIDE_RANGES, SettingLevel::Platform, PhoneSettings::KEEP, $this->userId);
        $this->change->change($this->context, 'presentation.density', SettingLevel::Company, 'compact', $this->userId);
        $this->change->change($this->context, 'presentation.language', SettingLevel::User, 'en', $this->userId);
        $this->change->reset($platform, PhoneSettings::OUTSIDE_RANGES, SettingLevel::Platform, $this->userId);

        self::assertEquals(
            [ChangeSettings::platformSettingMoved(), ChangeSettings::platformSettingMoved()],
            array_values(array_filter($this->liveChanges->staged, static fn (LiveChange $change): bool => $change->toEveryone)),
            'the same value again moves nothing',
        );
        self::assertEquals(LiveChange::everyone('platform_setting', 'platform_setting.changed'), ChangeSettings::platformSettingMoved());
    }

    /**
     * A company's own default moved is said to its members' sessions by kind alone, set or reset, so every open tab reads
     * again what the session carries of it (how long a delete stays undoable); a person's own choice is not.
     */
    public function testACompanyDefaultMovedIsSaidToItsMembersSessionsAndAPersonsOwnIsNot(): void
    {
        $this->change->change($this->context, 'presentation.density', SettingLevel::Company, 'compact', $this->userId);
        $this->change->change($this->context, 'presentation.density', SettingLevel::Company, 'compact', $this->userId);
        $this->change->change($this->context, 'presentation.language', SettingLevel::User, 'en', $this->userId);
        $this->change->reset($this->context, 'presentation.density', SettingLevel::Company, $this->userId);

        self::assertEquals(
            [
                new LiveChange(ChangeSettings::COMPANY_KIND, null, ChangeSettings::CHANGED, $this->userId, $this->company->getId()),
                new LiveChange(ChangeSettings::COMPANY_KIND, null, ChangeSettings::RESET, $this->userId, $this->company->getId()),
            ],
            array_values(array_filter($this->liveChanges->staged, static fn (LiveChange $change): bool => ChangeSettings::COMPANY_KIND === $change->kind)),
            'the same value again moves nothing',
        );
        self::assertSame('company_setting', ChangeSettings::COMPANY_KIND);
    }

    /**
     * A default kept below the company's (a role's, a customer's, a product's) moves what the company's screens show as
     * surely as the company's own: it is said the same way, by kind alone, so every open screen reads again.
     */
    public function testADefaultBelowTheCompanysIsSaidAsTheCompanysIs(): void
    {
        $role = new SettingContext($this->company, Uuid::v7(), $this->userId);
        $this->change->change($role, 'presentation.density', SettingLevel::Role, 'compact', $this->userId);
        $this->change->reset($role, 'presentation.density', SettingLevel::Role, $this->userId);

        self::assertEquals(
            [
                new LiveChange(ChangeSettings::COMPANY_KIND, null, ChangeSettings::CHANGED, $this->userId, $this->company->getId()),
                new LiveChange(ChangeSettings::COMPANY_KIND, null, ChangeSettings::RESET, $this->userId, $this->company->getId()),
            ],
            array_values(array_filter($this->liveChanges->staged, static fn (LiveChange $change): bool => ChangeSettings::COMPANY_KIND === $change->kind)),
        );
    }

    /**
     * A person's own choice is not audited, but told to that person's other tabs and devices, set or reset, so they
     * read the person's settings again: their scheme, language or formats follow them without a reload.
     */
    public function testAPersonsOwnChoiceIsToldToTheirOtherScreensWithoutAnAuditEntry(): void
    {
        $this->change->change($this->context, 'presentation.density', SettingLevel::User, 'compact', $this->userId);
        $this->change->change($this->context, 'presentation.density', SettingLevel::User, 'compact', $this->userId);
        $this->change->changeAll($this->context, SettingLevel::User, [new SettingChange('presentation.language', 'en', 0)], $this->userId);
        $this->change->reset($this->context, 'presentation.density', SettingLevel::User, $this->userId);

        self::assertEquals([
            new LiveChange('setting', null, 'setting.changed', $this->userId, null, forUserId: $this->userId),
            new LiveChange('setting', null, 'setting.changed', $this->userId, null, forUserId: $this->userId),
            new LiveChange('setting', null, 'setting.reset', $this->userId, null, forUserId: $this->userId),
        ], $this->liveChanges->staged, 'the same value again moves nothing');
        self::assertSame([], $this->audit->entries);
    }

    /** What a person chooses for themselves can matter outside the settings (their language, which their mails read). */
    public function testAPersonsOwnChoiceIsToldInsideItsTransactionAndASharedOneIsNot(): void
    {
        $this->change->change($this->context, 'presentation.language', SettingLevel::User, 'en', $this->userId);
        $this->change->change($this->context, 'presentation.language', SettingLevel::User, 'en', $this->userId);
        $this->change->change($this->context, 'presentation.density', SettingLevel::Company, 'compact', $this->userId);
        $this->change->changeAll($this->context, SettingLevel::User, [new SettingChange('presentation.density', 'compact', 0)], $this->userId);
        $this->change->reset($this->context, 'presentation.language', SettingLevel::User, $this->userId);

        self::assertEquals([
            new PersonalSettingChanged($this->userId, 'presentation.language', 'en'),
            new PersonalSettingChanged($this->userId, 'presentation.density', 'compact'),
            new PersonalSettingChanged($this->userId, 'presentation.language', null, 'fr'),
        ], $this->events->published, 'the same value again changes nothing, and a company default is no person\'s');
        self::assertSame([true, true, true], $this->events->whileInTransaction, 'published inside the transaction, stored with the change (the outbox)');
    }

    public function testChangingAgainRevisesTheSameRow(): void
    {
        $this->change->change($this->context, 'presentation.density', SettingLevel::User, 'compact', $this->userId);
        $density = $this->change->change($this->context, 'presentation.density', SettingLevel::User, 'comfortable', $this->userId);

        self::assertSame('comfortable', $density->value);
        self::assertCount(1, $this->settings->settings);
    }

    public function testACompanyDefaultIsNormalisedAndAudited(): void
    {
        $accent = $this->change->change($this->context, 'presentation.accent', SettingLevel::Company, '#A0B1C2', $this->userId);

        self::assertSame('#a0b1c2', $accent->value);
        self::assertCount(1, $this->audit->entries);
        $entry = $this->audit->entries[0];
        self::assertSame('setting.changed', $entry->action);
        self::assertTrue($this->company->getId()->equals($entry->companyId));
        // Names only, never the value: a shared setting may hold a bank account in a document's printed notes or a
        // person's phone in the publisher's details.
        self::assertSame(['key' => 'presentation.accent', 'level' => 'company'], $entry->changes);
    }

    public function testAnUnknownSettingIsRefused(): void
    {
        $this->expectException(UnknownSetting::class);
        $this->change->change($this->context, 'presentation.invented', SettingLevel::User, 'x', $this->userId);
    }

    public function testALevelTheSettingDoesNotAllowIsRefused(): void
    {
        $this->expectException(SettingLevelRefused::class);
        $this->change->change($this->context, 'presentation.list.members', SettingLevel::Company, ['hidden' => []], $this->userId);
    }

    public function testALevelOutsideTheSettingsChainIsRefused(): void
    {
        $this->expectException(SettingLevelRefused::class);
        $this->change->change($this->context, 'presentation.density', SettingLevel::Customer, 'compact', $this->userId);
    }

    public function testALevelTheContextCannotAddressIsRefused(): void
    {
        $withoutRole = new SettingContext($this->company, null, $this->userId);

        $this->expectException(SettingLevelRefused::class);
        $this->change->change($withoutRole, 'presentation.density', SettingLevel::Role, 'compact', $this->userId);
    }

    public function testAValueOfTheWrongShapeIsRefusedAndNothingIsStored(): void
    {
        try {
            $this->change->change($this->context, 'presentation.density', SettingLevel::User, 'cosy', $this->userId);
            self::fail('A density nobody declared was accepted.');
        } catch (InvalidSettingValue) {
            self::assertSame([], $this->settings->settings);
        }
    }

    /**
     * A save says everything wrong with it at once, each refusal under its own key with its reason and parameters, so a
     * page marks every field at once rather than one per attempt; nothing of it is kept.
     */
    public function testASaveRefusesEveryKeyItWouldNotStoreAtOnce(): void
    {
        try {
            $this->change->changeAll($this->context, SettingLevel::Company, [
                new SettingChange('presentation.density', 'cosy', 0),
                new SettingChange('presentation.scheme', 'dark', 0),
                new SettingChange('presentation.scan-recount-ms', 100, 0),
                new SettingChange('presentation.shortcuts', ['new' => 'n'], 0),
                new SettingChange('presentation.scheme', 'light', 0),
            ], $this->userId);
            self::fail('A save holding refused values was kept.');
        } catch (InvalidSettingValue $refused) {
            $said = \array_map(static fn ($refusal): array => [$refusal->reason, $refusal->params], $refused->refusals);
            self::assertSame([
                'presentation.density' => ['unknown_choice', []],
                'presentation.scan-recount-ms' => ['whole_number_between', ['min' => 200, 'max' => 5000]],
                'presentation.shortcuts' => ['level_refused', []],
                'presentation.scheme' => ['invalid_value', []],
            ], $said);
            self::assertStringContainsString('presentation.density', $refused->getMessage());
            self::assertSame([], $this->settings->settings);
        }
    }

    public function testAResetFallsBackToTheNextLevel(): void
    {
        $this->change->change($this->context, 'presentation.density', SettingLevel::Company, 'compact', $this->userId);
        $this->change->change($this->context, 'presentation.density', SettingLevel::User, 'comfortable', $this->userId);

        $density = $this->change->reset($this->context, 'presentation.density', SettingLevel::User, $this->userId);

        self::assertSame('compact', $density->value);
        self::assertSame(SettingLevel::Company, $density->source);
        self::assertCount(1, $this->settings->settings);
    }

    public function testResettingWhatWasNeverChosenChangesNothing(): void
    {
        $density = $this->change->reset($this->context, 'presentation.density', SettingLevel::Company, $this->userId);

        self::assertSame('comfortable', $density->value);
        self::assertSame([], $this->audit->entries);
    }

    public function testAResetOfACompanyDefaultIsAudited(): void
    {
        $this->change->change($this->context, 'presentation.scheme', SettingLevel::Company, 'dark', $this->userId);

        $this->change->reset($this->context, 'presentation.scheme', SettingLevel::Company, $this->userId);

        self::assertSame(['setting.changed', 'setting.reset'], \array_map(static fn ($entry) => $entry->action, $this->audit->entries));
        self::assertSame([], $this->settings->settings);
    }
}
