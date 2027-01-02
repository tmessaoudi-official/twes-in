<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Legal\Application;

use App\Legal\Application\EmptyLegalText;
use App\Legal\Application\LegalDraft;
use App\Legal\Application\LegalDrafts;
use App\Legal\Application\LegalTextNotWritten;
use App\Legal\Application\ManageLegalTexts;
use App\Legal\Domain\Model\LegalText;
use App\Legal\Domain\ValueObject\LegalLanguage;
use App\Legal\Domain\ValueObject\LegalPage;
use App\Shared\Application\LiveChange;
use App\Shared\Application\RecordChanged;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryLegalTexts;
use App\Tests\Support\RecordingLiveChanges;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class ManageLegalTextsTest extends TestCase
{
    private InMemoryLegalTexts $texts;
    private InMemoryAuditTrail $audit;
    private MockClock $clock;
    private ManageLegalTexts $manage;
    private Uuid $operator;
    private RecordingLiveChanges $liveChanges;
    /** @var list<LegalDraft> what the release ships, as a case sets it */
    private array $shipped = [];

    protected function setUp(): void
    {
        $transactions = new FakeTransactions();
        $this->texts = new InMemoryLegalTexts();
        $this->audit = new InMemoryAuditTrail($transactions);
        $this->clock = new MockClock('2026-09-27 10:00');
        $this->manage = new ManageLegalTexts($this->texts, $this->audit, $transactions, $this->clock, \App\Tests\Support\ShippedLanguages::legal(), $this->liveChanges = new RecordingLiveChanges($transactions), new readonly class($this) implements LegalDrafts {
            public function __construct(private ManageLegalTextsTest $test)
            {
            }

            public function all(): array
            {
                return $this->test->shipped();
            }
        });
        $this->operator = Uuid::v7();
    }

    public function testWritingAddsAnUnvalidatedVersionByItsAuthorAndKeepsTheOlderOnes(): void
    {
        $first = $this->manage->write(LegalPage::Mentions, LegalLanguage::of('fr'), "Éditeur : à compléter\n", $this->operator, 'operator@twes.local');
        $this->clock->sleep(3600);
        $second = $this->manage->write(LegalPage::Mentions, LegalLanguage::of('fr'), 'Éditeur : twes', $this->operator, 'operator@twes.local');

        self::assertFalse($second->isValidated());
        self::assertSame('operator@twes.local', $second->getCreatedBy());
        self::assertSame([$second, $first], $this->manage->versions(LegalPage::Mentions, LegalLanguage::of('fr')));
        self::assertSame(['legal_text.written', 'legal_text.written'], \array_map(static fn ($entry) => $entry->action, $this->audit->entries));
        self::assertSame(['page' => 'mentions', 'language' => 'fr'], $this->audit->entries[0]->changes);
        self::assertSame($this->operator, $this->audit->entries[0]->actorUserId);
    }

    public function testATextWithNothingInItIsRefused(): void
    {
        $this->expectException(EmptyLegalText::class);
        $this->manage->write(LegalPage::Mentions, LegalLanguage::of('fr'), "  \n ", $this->operator, 'operator@twes.local');
    }

    public function testValidatingMarksTheLatestVersionOnceAndRecordsIt(): void
    {
        $this->manage->write(LegalPage::Cookies, LegalLanguage::of('en'), 'older', $this->operator, 'operator@twes.local');
        $this->clock->sleep(60);
        $latest = $this->manage->write(LegalPage::Cookies, LegalLanguage::of('en'), 'latest', $this->operator, 'operator@twes.local');

        $validated = $this->manage->validate(LegalPage::Cookies, LegalLanguage::of('en'), $latest->getId(), $this->operator, 'reviewer@twes.local');
        $again = $this->manage->validate(LegalPage::Cookies, LegalLanguage::of('en'), $latest->getId(), $this->operator, 'someone@twes.local');

        self::assertSame($latest, $validated);
        self::assertSame($latest, $again);
        self::assertSame('reviewer@twes.local', $latest->getValidatedBy(), 'validating again changes nothing');
        self::assertSame(1, \count(array_filter($this->audit->entries, static fn ($entry) => 'legal_text.validated' === $entry->action)));
    }

    public function testAVersionReadBeforeAnotherWasPublishedIsNeverValidatedInItsPlace(): void
    {
        $read = $this->manage->write(LegalPage::Cookies, LegalLanguage::of('en'), 'older', $this->operator, 'operator@twes.local');
        $this->clock->sleep(60);
        $latest = $this->manage->write(LegalPage::Cookies, LegalLanguage::of('en'), 'latest', $this->operator, 'operator@twes.local');

        try {
            $this->manage->validate(LegalPage::Cookies, LegalLanguage::of('en'), $read->getId(), $this->operator, 'reviewer@twes.local');
            self::fail('A version no longer the latest was validated.');
        } catch (RecordChanged) {
            self::assertFalse($read->isValidated());
            self::assertFalse($latest->isValidated());
        }
    }

    public function testValidatingAPageNeverWrittenIsRefused(): void
    {
        $this->expectException(LegalTextNotWritten::class);
        $this->manage->validate(LegalPage::Security, LegalLanguage::of('ar'), Uuid::v7(), $this->operator, 'operator@twes.local');
    }

    public function testTheOverviewNamesEveryPageInEveryLanguageWithItsLatestVersionOrNone(): void
    {
        $this->texts->add(LegalText::draft(LegalPage::Cookies, LegalLanguage::of('fr'), 'old', null, new \DateTimeImmutable('2026-09-01')));
        $latest = LegalText::draft(LegalPage::Cookies, LegalLanguage::of('fr'), 'new', null, new \DateTimeImmutable('2026-09-20'));
        $this->texts->add($latest);

        $overview = $this->manage->overview();

        self::assertCount(\count(LegalPage::cases()) * \count(\App\Tests\Support\ShippedLanguages::legal()->all()), $overview);
        self::assertEquals([LegalPage::Mentions, LegalLanguage::of('fr'), null], [$overview[0]->page, $overview[0]->language, $overview[0]->latest]);
        $cookies = array_values(array_filter($overview, static fn ($row) => LegalPage::Cookies === $row->page && $row->language->equals(LegalLanguage::of('fr'))));
        self::assertSame($latest, $cookies[0]->latest);
    }

    /** The legal pages are public and every operator's « Pages légales » shows their state: a change is said to everyone, by kind alone. */
    public function testWritingAndValidatingAreSaidToEveryScreenAndAValidationThatChangesNothingIsNot(): void
    {
        $text = $this->manage->write(LegalPage::Cookies, LegalLanguage::of('en'), 'text', $this->operator, 'operator@twes.local');
        $this->manage->validate(LegalPage::Cookies, LegalLanguage::of('en'), $text->getId(), $this->operator, 'reviewer@twes.local');
        $this->manage->validate(LegalPage::Cookies, LegalLanguage::of('en'), $text->getId(), $this->operator, 'someone@twes.local');

        self::assertEquals([
            LiveChange::everyone('legal_text', 'legal_text.written'),
            LiveChange::everyone('legal_text', 'legal_text.validated'),
        ], $this->liveChanges->staged);
    }

    /** @return list<LegalDraft> */
    public function shipped(): array
    {
        return $this->shipped;
    }

    /** A release changed the page's shipped draft under a version written before such a draft was stamped: the operator is told. */
    public function testAChangedShippedDraftIsToldOverAVersionTheOldDraftWrote(): void
    {
        $this->texts->add(LegalText::draft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de juin', null, new \DateTimeImmutable('2026-06-01')));
        $this->shipped = [new LegalDraft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de décembre')];

        self::assertTrue($this->standing(LegalPage::Privacy, 'fr')->draftChanged);
    }

    /** An operator's version written on top of the old draft, before the hash was kept, came from that draft. */
    public function testAnOperatorsOlderVersionReadsTheDraftItWasWrittenOver(): void
    {
        $this->texts->add(LegalText::draft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de juin', null, new \DateTimeImmutable('2026-06-01')));
        $this->texts->add(LegalText::draft(LegalPage::Privacy, LegalLanguage::of('fr'), 'complété', 'operator@twes.local', new \DateTimeImmutable('2026-06-10')));
        $this->shipped = [new LegalDraft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de juin')];
        self::assertFalse($this->standing(LegalPage::Privacy, 'fr')->draftChanged, 'the draft it came from is still the one shipped');

        $this->shipped = [new LegalDraft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de décembre')];
        self::assertTrue($this->standing(LegalPage::Privacy, 'fr')->draftChanged);
    }

    /** Publishing a version while told counts as having read the draft: the version keeps the draft it was written beside. */
    public function testAVersionPublishedSinceTheDraftChangedIsNotToldAgain(): void
    {
        $this->texts->add(LegalText::draft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de juin', null, new \DateTimeImmutable('2026-06-01')));
        $this->shipped = [new LegalDraft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de décembre')];

        $this->manage->write(LegalPage::Privacy, LegalLanguage::of('fr'), 'ma version relue', $this->operator, 'operator@twes.local');

        self::assertFalse($this->standing(LegalPage::Privacy, 'fr')->draftChanged);
        $this->shipped = [new LegalDraft(LegalPage::Privacy, LegalLanguage::of('fr'), 'brouillon de mars')];
        self::assertTrue($this->standing(LegalPage::Privacy, 'fr')->draftChanged, 'a later draft is told again');
    }

    /** Nothing is told for a page the release ships no draft of, nor one never written, nor one whose text is the draft. */
    public function testNothingIsToldWithoutADraftWithoutAVersionOrWhenTheTextIsTheDraft(): void
    {
        $this->texts->add(LegalText::draft(LegalPage::Privacy, LegalLanguage::of('fr'), 'à moi', 'operator@twes.local', new \DateTimeImmutable('2026-06-01')));
        self::assertFalse($this->standing(LegalPage::Privacy, 'fr')->draftChanged, 'no draft shipped');

        $this->shipped = [new LegalDraft(LegalPage::Cookies, LegalLanguage::of('en'), 'draft')];
        self::assertFalse($this->standing(LegalPage::Cookies, 'en')->draftChanged, 'never written: the seed writes it');

        $this->texts->add(LegalText::draft(LegalPage::Cookies, LegalLanguage::of('en'), 'draft', 'operator@twes.local', new \DateTimeImmutable('2026-06-01')));
        self::assertFalse($this->standing(LegalPage::Cookies, 'en')->draftChanged, 'the text is the draft itself');
    }

    private function standing(LegalPage $page, string $language): \App\Legal\Application\LegalTextStatus
    {
        foreach ($this->manage->overview() as $row) {
            if ($row->page === $page && $row->language->equals(LegalLanguage::of($language))) {
                return $row;
            }
        }
        self::fail('no status for '.$page->value.' '.$language);
    }
}
