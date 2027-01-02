<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Texts;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\Catalogue\TextCatalogue;
use App\Texts\Application\Catalogue\TextCatalogueQuery;
use App\Texts\Application\FollowMovedTexts;
use App\Texts\Application\OverrideText;
use App\Texts\Application\ReadTextOverrides;
use App\Texts\Application\ShippedTexts;
use App\Texts\Domain\ValueObject\TextAddress;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A screen text a release moves into a page's own file keeps its wording: the wording is stored under the file that
 * shipped the text when it was written, and every reader matches that file, so without this the company's words were
 * neither shown nor listed in « Textes », the shipped word back on screen, unsaid. A screen key lives in one file only,
 * so the key names where its wording now goes. A wording that cannot follow stays where it is.
 */
final class FollowMovedTextsTest extends KernelTestCase
{
    private const string MOVED = 'products.labels.title';

    public function testAWordingLeftUnderTheFileItsTextLeftIsReadAndListedAgainOnceItFollows(): void
    {
        $company = $this->company('Étiquettes');
        $this->stored($company, 'screen', self::MOVED, 'Étiquettes de la boutique', '2026-10-25 09:00:00');

        self::assertSame(0, $this->listed($company, 'Étiquettes de la boutique')['total'], 'the defect: the wording is kept but nobody reads it');

        self::assertSame(1, $this->follow()->follow());

        $listed = $this->listed($company, 'Étiquettes de la boutique');
        self::assertSame(1, $listed['total']);
        self::assertSame('screen:labels', $listed['items'][0]->domain);
        self::assertSame(self::MOVED, $listed['items'][0]->key);
        self::assertSame('Étiquettes de la boutique', $listed['items'][0]->company);
        self::assertSame(0, $this->follow()->follow(), 'a second start moves nothing');
    }

    /** An update taken back starts the release before it on the same rows, and that one reads a wording under the file it was written in. */
    public function testTheReleaseBeforeStillReadsTheWordingWhereItWasWritten(): void
    {
        $company = $this->company('Reprise');
        $this->stored($company, 'screen', self::MOVED, 'Étiquettes de la boutique', '2026-10-25 09:00:00');

        $this->follow()->follow();

        $read = static::getContainer()->get(ReadTextOverrides::class)->screens($company, 'fr');
        self::assertSame('Étiquettes de la boutique', $read['screen'][self::MOVED] ?? null, 'what the release before lays over its own file');
        self::assertSame('Étiquettes de la boutique', $read['screen:labels'][self::MOVED] ?? null);
    }

    /** A wording changed after the update is changed where the release before reads it too, or a release taken back would say the older words. */
    #[TestWith(['screen', self::MOVED, 'screen:labels', self::MOVED])]
    #[TestWith(['roles', 'admin', 'emails', 'roles.admin'])]
    public function testAWordingChangedAfterTheUpdateIsWhatTheReleaseBeforeReads(string $left, string $key, string $now, string $keyNow): void
    {
        $company = $this->company('Reprise tardive');
        $address = new TextAddress('fr', $now, $keyNow);
        $original = static::getContainer()->get(ShippedTexts::class)->original($address);
        self::assertNotNull($original);
        $this->stored($company, $left, $key, 'Les mots d’avant', '2026-10-25 09:00:00', $original);
        // The installation's own is another level's: a company's change leaves it alone.
        $this->stored(null, $left, $key, 'Pour toute l’installation', '2026-10-25 09:00:00', $original);
        $this->follow()->follow();

        $this->reword($company, $address, 'Les mots d’après');

        self::assertEquals(["$left $key" => 'Les mots d’après', "$now $keyNow" => 'Les mots d’après'], $this->wordings($company));
        self::assertEquals(["$left $key" => 'Pour toute l’installation', "$now $keyNow" => 'Pour toute l’installation'], $this->wordings(null));
        self::assertSame(0, $this->follow()->follow(), 'the next start finds both the same');
    }

    /** What a text must keep is read off its original: one the release changed as it moved it may name what the release before never fills in. */
    public function testAWordingOfATextTheReleaseChangedStaysAsTheReleaseBeforeKnewIt(): void
    {
        $company = $this->company('Texte changé');
        $this->stored($company, 'screen', self::MOVED, 'Les mots d’avant', '2026-10-25 09:00:00', 'Un original d’avant');
        $this->follow()->follow();

        $this->reword($company, new TextAddress('fr', 'screen:labels', self::MOVED), 'Les mots d’après');

        self::assertSame(['screen '.self::MOVED => 'Les mots d’avant', 'screen:labels '.self::MOVED => 'Les mots d’après'], $this->wordings($company));
        self::assertSame(0, $this->follow()->follow());
        self::assertSame('Les mots d’après', $this->wordings($company)['screen:labels '.self::MOVED]);
    }

    /** The mails' own word for a role and the roles' were two texts: changing one leaves the other. */
    public function testAWordingOfItsOwnChangedLeavesTheOtherTextAlone(): void
    {
        $company = $this->company('Deux textes');
        $original = static::getContainer()->get(ShippedTexts::class)->original(new TextAddress('fr', 'emails', 'roles.member'));
        self::assertNotNull($original);
        $this->stored($company, 'emails', 'roles.member', 'équipier', '2026-10-25 09:00:00', $original);
        $this->stored($company, 'roles', 'member', 'ancien mot', '2026-10-26 09:00:00', $original);

        $this->reword($company, new TextAddress('fr', 'emails', 'roles.member'), 'coéquipier');

        self::assertSame(['emails roles.member' => 'coéquipier', 'roles member' => 'ancien mot'], $this->wordings($company));
    }

    public function testAWordingTakenBackIsNotBroughtBackByTheOneLeftBehind(): void
    {
        $company = $this->company('Annulée');
        $this->stored($company, 'screen', self::MOVED, 'Étiquettes de la boutique', '2026-10-25 09:00:00');
        // The installation's own is another level's: a company taking its wording back leaves it alone.
        $this->stored(null, 'screen', self::MOVED, 'Pour toute l’installation', '2026-10-25 09:00:00');
        $this->follow()->follow();

        self::assertTrue(static::getContainer()->get(OverrideText::class)->reset($company, new TextAddress('fr', 'screen:labels', self::MOVED), $this->versionOf($company, 'screen:labels'), null));

        self::assertSame(0, $this->follow()->follow());
        $read = static::getContainer()->get(ReadTextOverrides::class)->screens($company, 'fr');
        self::assertSame('Pour toute l’installation', $read['screen:labels'][self::MOVED] ?? null, 'the next start leaves it taken back');
        self::assertSame('Pour toute l’installation', $read['screen'][self::MOVED] ?? null, 'and so would the release before');
    }

    public function testAWordingWrittenWhileTheUpdateWasTakenBackFollowsOverTheOlderCopy(): void
    {
        $company = $this->company('Entre deux');
        $this->stored($company, 'screen', self::MOVED, 'Étiquettes, avant', '2026-10-25 09:00:00');
        $this->follow()->follow();
        // The release before is back: it writes the wording where it reads it.
        $this->db()->update('text_override', ['value' => 'Étiquettes, entre-temps', 'updated_at' => '2026-10-26 09:00:00'], ['company_id' => $company->getId()->toRfc4122(), 'domain' => 'screen']);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(1, $this->follow()->follow());

        self::assertSame(1, $this->listed($company, 'Étiquettes, entre-temps')['total']);
        self::assertSame(0, $this->follow()->follow());
    }

    /**
     * The release before knows one row of the wording and takes that one back: the copy goes at the next start, whatever was
     * written over it before the update was taken back.
     */
    #[TestWith(['screen', self::MOVED, 'screen:labels', self::MOVED])]
    #[TestWith(['screen', self::MOVED, 'screen:labels', self::MOVED, true])]
    #[TestWith(['roles', 'admin', 'emails', 'roles.admin'])]
    public function testAWordingTheReleaseBeforeTookBackDoesNotComeBackWithTheUpdate(string $left, string $key, string $now, string $keyNow, bool $wordedAgain = false): void
    {
        $company = $this->company('Reprise annulée');
        $this->stored($company, $left, $key, 'Les mots de la boutique', '2026-10-25 09:00:00');
        // The installation's own, still where it was, is another level's.
        $this->stored(null, $left, $key, 'Pour toute l’installation', '2026-10-25 09:00:00');
        self::assertSame(2, $this->follow()->follow());
        if ($wordedAgain) {
            $this->reword($company, new TextAddress('fr', $now, $keyNow), 'D’autres mots');
        }
        $this->db()->delete('text_override', ['company_id' => $company->getId()->toRfc4122(), 'domain' => $left]);
        $this->em()->clear();

        self::assertSame(0, $this->follow()->follow());

        self::assertSame([], $this->wordings($company));
        self::assertEquals(["$left $key" => 'Pour toute l’installation', "$now $keyNow" => 'Pour toute l’installation'], $this->wordings(null));
    }

    /** The invitation's names of the roles moved among the mails' texts, where the code says and no key can. */
    public function testARoleWordedWhileTheUpdateWasTakenBackFollowsOverTheCopyAndIsTakenBackWhole(): void
    {
        $company = $this->company('Rôles');
        $this->stored($company, 'roles', 'admin', 'gérant', '2026-10-25 09:00:00');
        self::assertSame(1, $this->follow()->follow());
        $this->db()->update('text_override', ['value' => 'patron', 'updated_at' => '2026-10-26 09:00:00'], ['company_id' => $company->getId()->toRfc4122(), 'domain' => 'roles']);
        $this->em()->clear();

        self::assertSame(1, $this->follow()->follow());
        self::assertSame(['emails roles.admin' => 'patron', 'roles admin' => 'patron'], $this->wordings($company));
        self::assertSame(0, $this->follow()->follow());

        self::assertTrue(static::getContainer()->get(OverrideText::class)->reset($company = $this->em()->find(Company::class, $company->getId()) ?? self::fail('the company vanished'), new TextAddress('fr', 'emails', 'roles.admin'), $this->versionOf($company, 'emails'), null));
        self::assertSame(0, $this->follow()->follow());
        self::assertSame([], $this->wordings($company));
    }

    /** The mails already said a role's name in words of the company's own: two texts then, so neither replaces the other. */
    public function testARoleTheMailsAlreadyNamedInWordsOfTheirOwnKeepsThem(): void
    {
        $company = $this->company('Deux mots');
        $this->stored($company, 'emails', 'roles.member', 'équipier', '2026-10-25 09:00:00');
        $this->stored($company, 'roles', 'member', 'ancien mot', '2026-10-26 09:00:00');

        self::assertSame(0, $this->follow()->follow());

        self::assertSame(['emails roles.member' => 'équipier', 'roles member' => 'ancien mot'], $this->wordings($company));
    }

    public function testAWordingNeverReplacesOneAlreadyAtItsPlaceNorMovesWhereNoScreenFileShipsItsText(): void
    {
        $company = $this->company('Restes');
        // Worded again at its new place after the move: the newer one stays in force, the older one where it was.
        $this->stored($company, 'screen', 'products.labels.copies', 'Copies, avant', '2026-10-25 09:00:00');
        $this->stored($company, 'screen:labels', 'products.labels.copies', 'Copies, après', '2026-11-01 09:00:00');
        // Left twice by two moves: the one written last follows.
        $this->stored($company, 'screen', 'products.labels.back', 'Retour, premier', '2026-10-25 09:00:00');
        $this->stored($company, 'screen:settings', 'products.labels.back', 'Retour, dernier', '2026-11-01 09:00:00');
        // Shipped nowhere any more, and an API text: neither has a screen file to go to.
        $this->stored($company, 'screen', 'products.labels.nowhere', 'Disparu', '2026-10-25 09:00:00');
        $this->stored($company, 'pdf', 'products.labels.title', 'Pas un écran', '2026-10-25 09:00:00');
        // The installation's own wording follows as a company's does.
        $this->stored(null, 'screen', self::MOVED, 'Pour toute l’installation', '2026-10-25 09:00:00');

        self::assertSame(2, $this->follow()->follow());

        self::assertSame(
            [
                ['company' => 'Restes', 'domain' => 'pdf', 'text_key' => 'products.labels.title', 'value' => 'Pas un écran'],
                ['company' => 'Restes', 'domain' => 'screen', 'text_key' => 'products.labels.back', 'value' => 'Retour, premier'],
                ['company' => 'Restes', 'domain' => 'screen', 'text_key' => 'products.labels.copies', 'value' => 'Copies, avant'],
                ['company' => 'Restes', 'domain' => 'screen', 'text_key' => 'products.labels.nowhere', 'value' => 'Disparu'],
                ['company' => 'Restes', 'domain' => 'screen:labels', 'text_key' => 'products.labels.back', 'value' => 'Retour, dernier'],
                ['company' => 'Restes', 'domain' => 'screen:labels', 'text_key' => 'products.labels.copies', 'value' => 'Copies, après'],
                ['company' => 'Restes', 'domain' => 'screen:settings', 'text_key' => 'products.labels.back', 'value' => 'Retour, dernier'],
                ['company' => '', 'domain' => 'screen', 'text_key' => self::MOVED, 'value' => 'Pour toute l’installation'],
                ['company' => '', 'domain' => 'screen:labels', 'text_key' => self::MOVED, 'value' => 'Pour toute l’installation'],
            ],
            \array_map(
                static fn (array $row): array => \array_map(static fn (mixed $value): string => Rows::text($value ?? ''), $row),
                $this->db()->fetchAllAssociative('SELECT c.name AS company, t.domain, t.text_key, t.value FROM text_override t LEFT JOIN company c ON c.id = t.company_id ORDER BY c.name NULLS LAST, t.domain, t.text_key'),
            ),
        );
    }

    /** @return array{items: list<\App\Texts\Application\Catalogue\TextCatalogueEntry>, total: int} */
    private function listed(Company $company, string $search): array
    {
        return static::getContainer()->get(TextCatalogue::class)->page($company, 'fr', new TextCatalogueQuery($search, null, false, false, 1, 25));
    }

    private function versionOf(Company $company, string $domain): int
    {
        return Rows::int($this->db()->fetchOne('SELECT version FROM text_override WHERE company_id = ? AND domain = ?', [$company->getId()->toRfc4122(), $domain]));
    }

    /** @return array<string, string> each wording of that level, by its file and key */
    private function wordings(?Company $company): array
    {
        $rows = $this->db()->fetchAllKeyValue("SELECT domain || ' ' || text_key, value FROM text_override WHERE company_id IS NOT DISTINCT FROM ? ORDER BY domain, text_key", [$company?->getId()->toRfc4122()]);

        return array_combine(\array_map(\strval(...), array_keys($rows)), \array_map(Rows::text(...), array_values($rows)));
    }

    private function stored(?Company $company, string $domain, string $key, string $value, string $at, string $original = 'Original'): void
    {
        $this->db()->insert('text_override', [
            'id' => Uuid::v7()->toRfc4122(),
            'company_id' => $company?->getId()->toRfc4122(),
            'language' => 'fr',
            'domain' => $domain,
            'text_key' => $key,
            'value' => $value,
            'original' => $original,
            'updated_at' => $at,
            'version' => 1,
        ]);
    }

    /** The wording of that level saved over the one its page read. */
    private function reword(Company $company, TextAddress $address, string $value): void
    {
        $this->em()->clear();
        $read = Rows::int($this->db()->fetchOne('SELECT version FROM text_override WHERE company_id = ? AND domain = ? AND text_key = ?', [$company->getId()->toRfc4122(), $address->domain, $address->key]));
        static::getContainer()->get(OverrideText::class)->override($this->em()->find(Company::class, $company->getId()), $address, $value, $read, null);
        $this->em()->clear();
    }

    private function company(string $name): Company
    {
        self::bootKernel();
        $company = new Company($name, 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($company);
        $entityManager->flush();

        return $company;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function db(): Connection
    {
        return $this->em()->getConnection();
    }

    private function follow(): FollowMovedTexts
    {
        return static::getContainer()->get(FollowMovedTexts::class);
    }
}
