<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Legal\Application\ManageLegalTexts;
use App\Legal\Domain\Model\LegalText;
use App\Legal\Domain\ValueObject\LegalLanguage;
use App\Legal\Domain\ValueObject\LegalPage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform operator writes each legal page per language, a new version each time, and validates the latest once
 * checked (docs/SPEC.md § 8 row 148). Nobody else may; anyone reads the result at /api/legal.
 */
final class PlatformLegalTextsTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';
    private const string VERSIONS = '/api/platform/legal-texts/mentions/fr/versions';

    public function testAnOperatorWritesANewVersionWhichAnyoneReadsAsADraft(): void
    {
        $operator = $this->signedInAsOperator();

        $this->postJson(self::VERSIONS, ['body' => "## Éditeur\n\ntwes"]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $written = $this->json();
        self::assertSame("## Éditeur\n\ntwes", $written['body']);
        self::assertFalse($written['validated']);
        self::assertSame('op@twes.local', $written['createdBy']);
        self::assertIsString($written['id']);
        self::assertSame(['legal_text.written'], $this->auditedActions($operator));

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/legal/mentions/fr', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame("## Éditeur\n\ntwes", $this->json()['body']);
        self::assertFalse($this->json()['validated']);
    }

    public function testValidatingMarksTheLatestVersionAndTheHistoryKeepsTheOlderOnes(): void
    {
        $operator = $this->signedInAsOperator();
        $this->postJson(self::VERSIONS, ['body' => 'first']);
        $this->postJson(self::VERSIONS, ['body' => 'second']);

        $this->postJson('/api/platform/legal-texts/mentions/fr/validate', ['versionId' => $this->json()['id']]);

        self::assertResponseIsSuccessful();
        self::assertSame('second', $this->json()['body']);
        self::assertTrue($this->json()['validated']);
        self::assertSame('op@twes.local', $this->json()['validatedBy']);
        $this->getJson(self::VERSIONS);
        self::assertSame(['second', 'first'], array_column($this->jsonList(), 'body'));
        self::assertSame([true, false], array_column($this->jsonList(), 'validated'));
        self::assertEqualsCanonicalizing(['legal_text.written', 'legal_text.written', 'legal_text.validated'], $this->auditedActions($operator));
    }

    /** Whoever validates answers for the text they read: a version another operator published since is not validated unread. */
    public function testAVersionNoLongerTheLatestIsNotValidatedNorTheOnePublishedSince(): void
    {
        $operator = $this->signedInAsOperator();
        $this->postJson(self::VERSIONS, ['body' => 'first']);
        $read = $this->json()['id'];
        $this->postJson(self::VERSIONS, ['body' => 'second']);

        $this->postJson('/api/platform/legal-texts/mentions/fr/validate', ['versionId' => $read]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson(self::VERSIONS);
        self::assertSame([false, false], array_column($this->jsonList(), 'validated'));
        self::assertNotContains('legal_text.validated', $this->auditedActions($operator));

        $this->postJson('/api/platform/legal-texts/mentions/fr/validate', []);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['value_required', []], $this->refusalOf('versionId'));
    }

    public function testTheOverviewNamesEveryPageInEveryLanguage(): void
    {
        $this->signedInAsOperator();
        $this->postJson('/api/platform/legal-texts/cookies/ar/versions', ['body' => 'نص']);

        $this->getJson('/api/platform/legal-texts');

        self::assertResponseIsSuccessful();
        $rows = $this->jsonList();
        self::assertCount(27, $rows);
        $cookies = array_values(array_filter($rows, static fn (array $row) => 'cookies' === $row['page'] && 'ar' === $row['language']));
        self::assertTrue($cookies[0]['written']);
        self::assertFalse($cookies[0]['validated']);
        $security = array_values(array_filter($rows, static fn (array $row) => 'security' === $row['page'] && 'ar' === $row['language']));
        self::assertFalse($security[0]['written']);
        self::assertNull($security[0]['publishedOn']);
    }

    /** A release whose draft of a page changed tells it over the version published, offers the draft to read, and stops once a version is published. */
    public function testAChangedShippedDraftIsToldAndOfferedUntilAVersionIsPublished(): void
    {
        $this->signedInAsOperator();
        $this->em()->persist(LegalText::draft(LegalPage::Privacy, LegalLanguage::of('fr'), 'le brouillon d’une version passée', null, self::heldNow()->modify('-30 days')));
        $this->em()->flush();

        self::assertTrue($this->statusOf('privacy', 'fr')['draftChanged']);
        self::assertFalse($this->statusOf('cookies', 'fr')['draftChanged'], 'a page never written is not told: the seed writes it');

        $this->getJson('/api/platform/legal-texts/privacy/fr/draft');
        self::assertResponseIsSuccessful();
        $draft = $this->json();
        self::assertSame(['page' => 'privacy', 'language' => 'fr'], ['page' => $draft['page'], 'language' => $draft['language']]);
        self::assertStringEqualsFile(\dirname(__DIR__, 2).'/resources/legal/privacy.fr.md', \is_string($draft['body']) ? $draft['body'] : '');

        $this->postJson('/api/platform/legal-texts/privacy/fr/versions', ['body' => 'relue et gardée']);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->statusOf('privacy', 'fr')['draftChanged']);
    }

    /** @return array<string, mixed> */
    private function statusOf(string $page, string $language): array
    {
        $this->getJson('/api/platform/legal-texts');
        self::assertResponseIsSuccessful();
        foreach ($this->jsonList() as $row) {
            if ($page === $row['page'] && $language === $row['language']) {
                return $row;
            }
        }
        self::fail("no status for {$page} {$language}");
    }

    public function testAnEmptyTextAnUnknownPageAndValidatingNothingAreRefused(): void
    {
        $this->signedInAsOperator();

        $this->postJson(self::VERSIONS, ['body' => "  \n"]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        // Said under the text itself, in the words the screen has for an empty field.
        self::assertSame(['value_required', []], $this->refusalOf('body'));
        $this->postJson(self::VERSIONS, ['body' => str_repeat('a', ManageLegalTexts::MAX_LENGTH + 1)]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['invalid_text', ['max' => ManageLegalTexts::MAX_LENGTH]], $this->refusalOf('body'));
        $this->postJson('/api/platform/legal-texts/nothing/fr/versions', ['body' => 'x']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson('/api/platform/legal-texts/security/ar/validate', ['versionId' => '0199a000-0000-7000-8000-000000000001']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testNobodyButAnOperatorWritesOrValidates(): void
    {
        $this->createUser('owner@acme.test', self::PASSWORD, $this->createCompany('Acme'));
        $this->login('owner@acme.test', self::PASSWORD);

        $this->postJson(self::VERSIONS, ['body' => 'mine']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->postJson('/api/platform/legal-texts/mentions/fr/validate', []);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->getJson('/api/platform/legal-texts');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->getJson('/api/platform/legal-texts/privacy/fr/draft');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function signedInAsOperator(): User
    {
        $this->client->getCookieJar()->clear();
        $operator = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('op@twes.local')])
            ?? $this->createUser('op@twes.local', self::PASSWORD, operator: true);
        $this->login('op@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        self::assertResponseIsSuccessful();

        return $operator;
    }

    /** @return list<string> */
    private function auditedActions(User $operator): array
    {
        /** @var list<string> $actions */
        $actions = $this->em()->getConnection()->fetchFirstColumn(
            "SELECT action FROM audit_log WHERE actor_user_id = ? AND action LIKE 'legal_text.%'",
            [$operator->getId()->toRfc4122()],
        );

        return $actions;
    }
}
