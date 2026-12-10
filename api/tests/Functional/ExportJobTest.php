<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use Symfony\Component\HttpFoundation\Response;

/**
 * A list's file is made by the import worker (docs/SPEC.md § 7, 2026-09-19 (3)): the request checks what it can know
 * and answers 202 with the job; the worker writes the file as the person who asked, judged again then, and keeps it for
 * them to fetch; each file handed out is on record.
 */
final class ExportJobTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $this->em()->persist(Product::create($this->company, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '1250', '900'), $unit, null, [], self::heldNow()));
        $this->em()->flush();
    }

    public function testTheWorkerMakesTheFileAndKeepsItForWhoAskedIt(): void
    {
        $this->signedIn('costs@twes.local', ['product.read', 'product.cost.read']);

        $this->postJson($this->path('/exports/products.csv?q=ART'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $queued = $this->json();
        $file = $this->stringAt($queued, 'file');
        self::assertSame(0, $this->exports(), 'nothing is handed out before it is fetched');

        $this->deliverQueued();
        $this->getJson($this->stringAt($queued, 'job'));
        self::assertSame('done', $this->stringAt($this->json(), 'status'));

        $this->client->request('GET', $file);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('products.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $lines = $this->lines();
        self::assertCount(2, $lines);
        self::assertStringContainsString('cost_price', $lines[0], 'the worker reads costs as its sender may');
        self::assertStringStartsWith('ART-001', $lines[1]);
        self::assertSame(1, $this->exports());

        $this->client->request('GET', $file);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->exports(), 'each file handed out is on record');
    }

    public function testAProofLapsedWhileTheFileWasMadeIsAskedAgainBeforeItIsHandedOut(): void
    {
        $this->signedIn('slow@twes.local', ['product.read']);
        $this->postJson($this->path('/exports/products.csv'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $file = $this->stringAt($this->json(), 'file');
        $this->deliverQueued();

        $this->moveClock('+10 minutes');
        $this->client->request('GET', $file);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        self::assertSame(0, $this->exports());

        $this->stepUp(self::PASSWORD);
        $this->client->request('GET', $file);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->exports());
    }

    public function testTheWorkerWritesNoCostForWhoMayNotReadOne(): void
    {
        $this->signedIn('sales@twes.local', ['product.read']);

        $this->exportFile($this->path('/exports/products.csv'));

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('cost_price', $this->lines()[0]);
    }

    public function testOnlyWhoAskedForAFileFetchesIt(): void
    {
        $this->signedIn('costs@twes.local', ['product.read', 'product.cost.read']);
        $this->postJson($this->path('/exports/products.csv'), null);
        $file = $this->stringAt($this->json(), 'file');
        $this->deliverQueued();

        $this->signedIn('other@twes.local', ['product.read', 'product.cost.read']);
        $this->client->request('GET', $file);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->exports());
    }

    public function testAPermissionLostOnceTheFileWasMadeKeepsItBack(): void
    {
        $this->signedIn('leaving@twes.local', ['product.read']);
        $this->postJson($this->path('/exports/products.csv'), null);
        $file = $this->stringAt($this->json(), 'file');
        $this->deliverQueued();

        $this->regrant('leaving@twes.local', ['customer.read']);
        $this->client->request('GET', $file);

        // As the list itself answers whoever may not read it.
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->exports());
    }

    public function testAFilterTheListDoesNotHaveIsSaidWhenItsFileIsFetched(): void
    {
        $this->signedIn('invoices@twes.local', ['invoice.read']);

        $this->exportFile($this->path('/exports/invoices.csv?status[]=paid-ish'));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('filter_refused', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->exports());
    }

    public function testAFileIsAskedForWithAProofOfWhoIsAtTheScreen(): void
    {
        $this->createUser('late@twes.local', self::PASSWORD, $this->company, ['product.read'], 'member');
        $this->login('late@twes.local', self::PASSWORD);

        $this->postJson($this->path('/exports/products.csv'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM import_job'));
    }

    /** @param list<string> $permissions */
    private function signedIn(string $email, array $permissions): void
    {
        // A role of their own each: a company's role names are its own, two of one name refused.
        $this->createUser($email, self::PASSWORD, $this->em()->find(Company::class, $this->company->getId()), $permissions, (string) strtok($email, '@'));
        $this->login($email, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
    }

    /** @param list<string> $permissions */
    private function regrant(string $email, array $permissions): void
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString($email)]);
        self::assertInstanceOf(User::class, $user);
        $membership = $this->em()->getRepository(Membership::class)->findOneBy(['user' => $user]);
        self::assertInstanceOf(Membership::class, $membership);
        $membership->getRole()->redefinePermissions($permissions);
        $this->em()->flush();
    }

    /** @return list<string> */
    private function lines(): array
    {
        return array_values(array_filter(explode("\n", $this->client->getInternalResponse()->getContent()), static fn (string $line): bool => '' !== trim($line)));
    }

    private function exports(): int
    {
        $count = $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'export.downloaded'");
        self::assertIsInt($count);

        return $count;
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().$rest;
    }
}
