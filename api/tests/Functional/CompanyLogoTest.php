<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Files\Application\Attachments;
use App\Identity\Domain\Model\User;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Shared\Domain\ValueObject\KeptLogo;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MakesPictures;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/** docs/SPEC.md § 7, 2026-09-26 22:24: each company uploads its logo, which its documents and its switcher show. */
final class CompanyLogoTest extends ApiTestCase
{
    use MakesPictures;

    /** A 1x1 PNG. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
    }

    public function testAnAdministratorUploadsTheLogoAndAnyMemberReadsItBack(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->uploadFile($this->path(), 'logo.png', $this->png());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->path());
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame($this->png(), $this->client->getResponse()->getContent());
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
    }

    public function testTheProfileSaysWhetherALogoIsThereAndWhichOne(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/profile');
        self::assertArrayNotHasKey('logoVersion', $this->json());

        $this->uploadFile($this->path(), 'logo.png', $this->png());
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/profile');
        $first = $this->stringAt($this->json(), 'logoVersion');

        $this->uploadFile($this->path(), 'other.png', $this->png().'');
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/profile');
        self::assertNotSame($first, $this->stringAt($this->json(), 'logoVersion'), 'a replaced logo changes the version the screen caches by');
    }

    // A renderer puts a JPEG's bytes whole in the PDF it writes: a photographed logo carried where it was taken to every customer.
    public function testALogoNeverCarriesWhatItsCameraWroteOntoADocument(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $photo = self::jpegFullOfMetadata(40, 20);
        self::assertNotSame([], self::metadataWordsIn($photo));
        $this->uploadFile($this->path(), 'shop.jpg', $photo);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->path());
        self::assertSame([], self::metadataWordsIn((string) $this->client->getResponse()->getContent()), 'left out when it is kept');

        // One kept before that, as it was sent.
        $logos = static::getContainer()->get(CompanyLogo::class);
        $files = static::getContainer()->get(Attachments::class);
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        $logos->remove($company, null);
        $kept = $files->attach($company, CompanyLogo::SUBJECT, $company->getId(), 'before.jpg', $photo, null);
        self::assertNotSame([], self::metadataWordsIn($files->contents($kept)));
        foreach ([null, new KeptLogo($kept->getFile()->getId())] as $logo) {
            $printed = $logos->printed($company, new DocumentDesign(logo: $logo)) ?? '';
            self::assertStringStartsWith('data:image/jpeg;base64,', $printed);
            self::assertSame([], self::metadataWordsIn((string) base64_decode(substr($printed, 23), true)), 'left out when it is printed');
        }
    }

    public function testAPictureCutShortIsNoLogo(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->uploadFile($this->path(), 'cut.jpg', substr(self::jpegFullOfMetadata(400, 200), 0, -40));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->getJson($this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    // docs/SPEC.md § 7, 2026-09-26 22:24: the company switcher shows each company's logo, in one read for all of them.
    public function testTheListOfMyCompaniesNamesTheLogoOfEachThatHasOne(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $other = $this->createCompany('Other');
        $this->addMembership($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@twes.local']) ?? throw new \LogicException('no user'), $other);
        $this->login('admin@twes.local', 'password-1234');
        $this->uploadFile($this->path(), 'logo.png', $this->png());

        $this->getJson('/api/me/companies');

        self::assertResponseIsSuccessful();
        $byName = [];
        foreach ($this->jsonList() as $row) {
            $byName[$this->stringAt($row, 'name')] = $row;
        }
        self::assertArrayHasKey('logoVersion', $byName['Acme']);
        self::assertArrayNotHasKey('logoVersion', $byName['Other']);
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/profile');
        self::assertSame($this->json()['logoVersion'], $byName['Acme']['logoVersion'], 'the list and the profile name the same version');
    }

    public function testUploadingAgainReplacesTheLogoAndTheOldOneWaitsInTheBin(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->uploadFile($this->path(), 'one.png', $this->png());
        $this->uploadFile($this->path(), 'two.png', self::transparentPng(2, 2));

        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM attachment WHERE entity_type = 'company_logo' AND removed_at IS NULL"));
        $this->getJson($this->path());
        self::assertSame(self::transparentPng(2, 2), $this->client->getResponse()->getContent(), 'the logo is the new one');
        self::assertSame(['one.png'], array_column($this->bin(), 'name'), 'the one it replaced waits to be put back');
    }

    public function testAnAdministratorRemovesTheLogoAndPutsItBack(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->uploadFile($this->path(), 'logo.png', $this->png());

        $this->sendJson('DELETE', $this->path());
        self::assertResponseIsSuccessful();
        $removed = $this->json();
        self::assertSame('logo.png', $removed['name'] ?? null, 'the removal names what it took off, for « Annuler »');
        $this->getJson($this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $restorePath = $this->path().'/'.$this->stringAt($removed, 'id').'/restore';
        self::assertSame(
            [['id' => $removed['id'], 'kind' => 'company_logo', 'name' => 'logo.png', 'parentId' => $this->company->getId()->toRfc4122(), 'parentLabel' => 'Acme', 'restorePath' => $restorePath]],
            \array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'kind', 'name', 'parentId', 'parentLabel', 'restorePath'])), $this->bin()),
        );
        $this->postJson($restorePath, null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path());
        self::assertSame($this->png(), $this->client->getResponse()->getContent(), 'the picture itself is back');
        self::assertSame([], $this->bin(), 'back, it no longer waits');
        self::assertSame(['company.logo_changed', 'company.logo_removed', 'company.logo_restored'], $this->audited());

        $this->sendJson('DELETE', $this->path());
        $this->sendJson('DELETE', $this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'with no logo there is nothing to take off');
    }

    public function testPuttingALogoBackSendsTheOneInPlaceToTheBin(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->uploadFile($this->path(), 'old.png', $this->png());
        $this->sendJson('DELETE', $this->path());
        $old = $this->stringAt($this->json(), 'id');
        $this->uploadFile($this->path(), 'new.png', self::transparentPng(2, 2));

        $this->postJson($this->path().'/'.$old.'/restore', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path());
        self::assertSame($this->png(), $this->client->getResponse()->getContent());
        self::assertSame(['new.png'], array_column($this->bin(), 'name'), 'the one in place waits in its turn, nothing lost');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM attachment WHERE entity_type = 'company_logo' AND removed_at IS NULL"));

        $this->postJson($this->path().'/'.$old.'/restore', null);
        self::assertResponseIsSuccessful('the logo in place, put back again, stays as it is');
        $this->postJson($this->path().'/'.Uuid::v7()->toRfc4122().'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a logo the company never had');
    }

    public function testAnotherCompanysLogoIsNotPutBackHere(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $other = $this->createCompany('Other');
        $attachment = static::getContainer()->get(CompanyLogo::class)->set($other, 'theirs.png', $this->png(), null);
        static::getContainer()->get(CompanyLogo::class)->remove($other, null);

        $this->postJson($this->path().'/'.$attachment->getId()->toRfc4122().'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'this company still has no logo');
    }

    public function testAMemberWithoutTheSettingsPermissionCannotChangeTheLogo(): void
    {
        $this->signedIn(['company.read']);

        $this->uploadFile($this->path(), 'logo.png', $this->png());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->sendJson('DELETE', $this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postJson($this->path().'/'.Uuid::v7()->toRfc4122().'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testASignedOutCallerGetsNothing(): void
    {
        $this->getJson($this->path());

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testOnlyAPictureIsKept(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $picture = ['file_type', ['types' => 'image/png,image/jpeg,image/webp']];
        foreach ([
            'a PDF' => ['logo.pdf', '%PDF-1.4'."\n".'1 0 obj<<>>endobj', $picture],
            'a script dressed as a picture' => ['logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', $picture],
            'an empty file' => ['logo.png', '', ['file_empty', []]],
            'bytes that are no picture' => ['logo.png', 'not a picture at all', $picture],
            'a picture wider than a logo is' => ['logo.jpg', self::jpeg(CompanyLogo::MAX_SIDE + 1, 1), ['picture_too_wide', ['pixels' => CompanyLogo::MAX_SIDE]]],
        ] as $why => [$name, $contents, [$reason, $params]]) {
            $this->uploadFile($this->path(), $name, $contents);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $why);
            self::assertSame([['propertyPath' => 'file', 'reason' => $reason, 'params' => $params]], $this->refusals(), $why);
        }
        $this->getJson($this->path());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a refused upload leaves no logo');
    }

    public function testALogoThatIsTooLargeIsRefused(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->uploadFile($this->path(), 'big.png', $this->png().str_repeat('0', CompanyLogo::MAX_BYTES));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'file', 'reason' => 'file_too_large', 'params' => ['bytes' => CompanyLogo::MAX_BYTES]]], $this->refusals());
    }

    public function testAnotherCompanysLogoIsNotReadable(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $other = $this->createCompany('Other');

        $this->getJson('/api/companies/'.$other->getId()->toRfc4122().'/logo');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function png(): string
    {
        return (string) base64_decode(self::PNG, true);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('admin@twes.local', 'password-1234', $this->company, $permissions, 'admin');
        $this->login('admin@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    /** @return list<array<string, mixed>> what « Récemment supprimés » offers the person signed in */
    private function bin(): array
    {
        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/removed-files');
        self::assertResponseIsSuccessful();

        return $this->jsonList();
    }

    /** @return list<string> the logo's audit actions, as a set: several written within one second tie on their moment */
    private function audited(): array
    {
        $actions = $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE action LIKE 'company.logo%' AND company_id = :company ORDER BY action", ['company' => $this->company->getId()->toRfc4122()]);

        return \array_map(static fn (mixed $action): string => \is_string($action) ? $action : self::fail('an action is a string'), $actions);
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/logo';
    }
}
