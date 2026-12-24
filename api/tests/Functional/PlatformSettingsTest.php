<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform's own settings, which belong to its operators (docs/SPEC.md § 3 Settings): whether anyone may sign up,
 * and whether a company that signs up waits for an operator's approval. No company reads or changes them.
 */
final class PlatformSettingsTest extends ApiTestCase
{
    private const string PATH = '/api/platform/settings';

    public function testAnOperatorReadsThePlatformSettingsWithTheirDefaults(): void
    {
        $this->signedInAsOperator();

        $this->getJson(self::PATH);

        self::assertResponseIsSuccessful();
        $rows = $this->jsonList();
        $keys = array_column($rows, 'key');
        sort($keys);
        self::assertSame([
            // The days before a deletion a person asked for is final (Identity\Application\Account\AccountDeletionSettings).
            'account.deletion_days',
            // Whether the nightly run withdraws the deletion of an account become a company's only owner (the same class).
            'account.deletion_withdrawn_when_sole_owner',
            // Whether a second « Suspendre » says its reason anew (Settings\Application\PlatformSettings).
            'approval.resuspend_updates_reason',
            // The days the owner of a company closed down may take it back (Tenancy\Application\Company\CompanyClosingSettings).
            'company.reopen_days',
            // The years the platform keeps a closed company beyond its country's law, never fewer (Tenancy\Application\Closing\RetentionSettings).
            'company.retention_extra_years',
            // Whether visitors may try the demo, and how many sandboxes may exist at once (Demo\Application\DemoSettings).
            'demo.enabled', 'demo.sandboxes_max',
            // Whether anyone may sign in with a passkey alone (Identity\Application\Login\PasskeySignInSettings).
            'identity.passkey_sign_in',
            // Whether passkeys are bound to the shop's Tailscale name (Identity\Application\Mfa\Passkey\PasskeyHostSettings).
            'identity.passkeys_on_tailnet_name',
            // The rows one imported file may hold (ImportExport\Application\ImportSettings).
            'import.max_rows',
            // The publisher's and host's identity the legal pages name (Legal\Application\LegalSettings), empty until filled in.
            'legal.backup.provider', 'legal.commercial.email', 'legal.host.address', 'legal.host.country', 'legal.host.name', 'legal.host.phone', 'legal.jurisdiction',
            'legal.mail.provider', 'legal.monitor.provider', 'legal.privacy.email', 'legal.publisher.address', 'legal.publisher.director',
            'legal.publisher.email', 'legal.publisher.name', 'legal.publisher.phone', 'legal.publisher.registration',
            'legal.security.email', 'legal.source.url',
            'licensing.grace_days', 'licensing.hold_days', 'licensing.unpaid_mode',
            // The platform's own country, which its phone fields start on (Fiscal\Application\Preset\PlatformCountrySettings).
            'platform.country',
            // A phone outside the ranges its country hands out, refused or kept and marked (Settings\Application\PhoneSettings).
            'platform.phones.outside_ranges',
            // A company's setting whose installation default is the operator's (Settings\Application\PresentationSettings).
            'presentation.show-coming',
            'signup.approval_required', 'signup.enabled',
            // How a company reaches the operators (Settings\Application\SupportSettings), empty until filled in.
            'support.email', 'support.phone', 'support.status_url', 'support.whatsapp',
        ], $keys);
        $rows = array_column($rows, null, 'key');
        self::assertSame('', $rows['legal.publisher.name']['value']);
        self::assertSame(7, $rows['account.deletion_days']['value']);
        self::assertSame(7, $rows['company.reopen_days']['value']);
        self::assertSame([0, 0, 20], [$rows['company.retention_extra_years']['value'], $rows['company.retention_extra_years']['min'] ?? null, $rows['company.retention_extra_years']['max'] ?? null], 'none added unless the platform says');
        self::assertSame([5000, 1, 5000], [$rows['import.max_rows']['value'], $rows['import.max_rows']['min'] ?? null, $rows['import.max_rows']['max'] ?? null]);
        self::assertSame(7, $rows['licensing.grace_days']['value']);
        self::assertSame(7, $rows['licensing.hold_days']['value']);
        self::assertSame('read_only', $rows['licensing.unpaid_mode']['value']);
        $rows = [$rows['signup.enabled'], $rows['signup.approval_required']];
        self::assertFalse($rows[0]['value']);
        self::assertTrue($rows[1]['value']);
        self::assertNull($rows[0]['source']);
        self::assertSame('platform', $rows[0]['chain']);
        self::assertSame('bool', $rows[0]['type']);
        self::assertSame(['platform'], $rows[0]['writableLevels']);
    }

    /**
     * The platform's country starts on the installation's own (`app.platform.country`) and is one of the countries a
     * fiscal preset is written for: the phones of the platform's support and legal pages are read by it.
     */
    public function testThePlatformsCountryIsOneOfThePresetsCountries(): void
    {
        $this->signedInAsOperator();

        $row = $this->platformRows()['platform.country'];
        self::assertSame(['TN', 'enum', ['FR', 'TN'], ['platform']], [$row['value'], $row['type'], $row['choices'] ?? null, $row['writableLevels']]);

        $this->sendJson('PUT', self::PATH.'/platform.country', ['value' => 'DZ']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('TN', $this->platformRows()['platform.country']['value']);

        $this->sendJson('PUT', self::PATH.'/platform.country', ['value' => 'FR']);
        self::assertResponseIsSuccessful();
        self::assertSame('FR', $this->platformRows()['platform.country']['value']);
    }

    /**
     * The policy for a phone outside the ranges its country hands out (ruled 2026-10-29): « Refuser » by default, or
     * « Garder et marquer À vérifier »; the signed-in state carries it, so the screens judge a phone as the API does.
     */
    public function testThePolicyForAPhoneOutsideTheRangesIsTheScreensToo(): void
    {
        $this->signedInAsOperator();

        $row = $this->platformRows()['platform.phones.outside_ranges'];
        self::assertSame(['refuse', 'enum', ['refuse', 'keep'], ['platform']], [$row['value'], $row['type'], $row['choices'] ?? null, $row['writableLevels']]);
        $this->getJson('/api/auth/me');
        self::assertSame('refuse', $this->json()['phonesOutsideRanges']);

        $this->sendJson('PUT', self::PATH.'/platform.phones.outside_ranges', ['value' => 'keep']);
        self::assertResponseIsSuccessful();
        $this->getJson('/api/auth/me');
        self::assertSame('keep', $this->json()['phonesOutsideRanges']);
    }

    /** At least one row, and no more than one request was measured to bear. */
    public function testTheImportRowCapStaysWithinItsBounds(): void
    {
        $this->signedInAsOperator();

        $this->sendJson('PUT', self::PATH.'/import.max_rows', ['value' => 0]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->sendJson('PUT', self::PATH.'/import.max_rows', ['value' => 5001]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->sendJson('PUT', self::PATH.'/import.max_rows', ['value' => 1200]);
        self::assertResponseIsSuccessful();
        self::assertSame(1200, $this->json()['value']);
    }

    public function testAnOperatorChangesAPlatformSettingAndItHolds(): void
    {
        $this->signedInAsOperator();

        $this->sendJson('PUT', self::PATH.'/signup.enabled', ['value' => true]);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['value']);
        self::assertSame('platform', $this->json()['source']);

        $this->getJson(self::PATH);
        self::assertTrue(array_column($this->jsonList(), null, 'key')['signup.enabled']['value']);

        // Audited like a company default, with no company: the platform is nobody's tenant.
        $companies = $this->em()->getConnection()->fetchFirstColumn("SELECT company_id FROM audit_log WHERE action = 'setting.changed'");
        self::assertSame([null], $companies);
    }

    /** A value the operator set is forgotten as a company's is: the default is in force again, and the act audited. */
    public function testAnOperatorPutsAPlatformSettingBackToItsDefault(): void
    {
        $this->signedInAsOperator();
        $this->sendJson('PUT', self::PATH.'/import.max_rows', ['value' => 1200]);
        self::assertResponseIsSuccessful();
        // What the platform page lists as changed here, and offers to put back.
        $this->getJson(self::PATH);
        self::assertSame([1200, 'platform'], (static fn (array $row): array => [$row['value'], $row['source']])(array_column($this->jsonList(), null, 'key')['import.max_rows']));

        $this->sendJson('DELETE', self::PATH.'/import.max_rows?version='.$this->platformVersion('import.max_rows'));

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson(self::PATH);
        $row = array_column($this->jsonList(), null, 'key')['import.max_rows'];
        self::assertSame([$row['default'], null], [$row['value'], $row['source']]);
        self::assertSame([null], $this->em()->getConnection()->fetchFirstColumn("SELECT company_id FROM audit_log WHERE action = 'setting.reset'"));

        // Only a setting this screen may set can be put back from it.
        $this->sendJson('DELETE', self::PATH.'/presentation.density?version=1');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('DELETE', self::PATH.'/signup.invented?version=1');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A reset names the version the page read: a value another operator set or forgot since is refused as changed, never
     * dropped unseen, and a reset naming none is refused before anything is touched.
     */
    public function testAResetOnAValueChangedSinceItWasReadIsRefused(): void
    {
        $this->signedInAsOperator();
        $this->sendJson('PUT', self::PATH.'/import.max_rows', ['value' => 1200]);
        self::assertResponseIsSuccessful();
        $read = $this->platformVersion('import.max_rows');
        // Another operator's save since: the row now stands at the version after.
        $this->sendJson('PUT', self::PATH, ['changes' => [['key' => 'import.max_rows', 'value' => 1500, 'version' => $read]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->sendJson('DELETE', self::PATH.'/import.max_rows?version='.$read);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([1500, ['platform' => $read + 1]], [$this->platformRows()['import.max_rows']['value'], $this->platformRows()['import.max_rows']['versions']]);

        $this->sendJson('DELETE', self::PATH.'/import.max_rows');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(1500, $this->platformRows()['import.max_rows']['value']);

        $this->sendJson('DELETE', self::PATH.'/import.max_rows?version='.($read + 1));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        // Forgotten already: a second reset on the version read meets no row and is refused as changed too.
        $this->sendJson('DELETE', self::PATH.'/import.max_rows?version='.($read + 1));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        // Set anew since, it is another value: the version read of the first one forgets nothing.
        $this->sendJson('PUT', self::PATH.'/import.max_rows', ['value' => 1800]);
        self::assertResponseIsSuccessful();
        $this->sendJson('DELETE', self::PATH.'/import.max_rows?version='.$read);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(1800, $this->platformRows()['import.max_rows']['value']);
    }

    /** A platform page saves every key it changed in one go, as a company's does (docs/SPEC.md § 7, 2026-10-17 03:44). */
    public function testAnOperatorSavesSeveralPlatformSettingsTogetherOrNone(): void
    {
        $this->signedInAsOperator();

        $this->sendJson('PUT', self::PATH, ['changes' => [
            ['key' => 'support.email', 'value' => 'help@twes.tn', 'version' => 0],
            ['key' => 'licensing.grace_days', 'value' => 10, 'version' => 0],
        ]]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $rows = $this->platformRows();
        self::assertSame(['help@twes.tn', ['platform' => $this->platformVersion('support.email')]], [$rows['support.email']['value'], $rows['support.email']['versions']]);
        self::assertSame(10, $rows['licensing.grace_days']['value']);

        // The grace days were saved since this page read them: the phone is not kept either.
        $this->sendJson('PUT', self::PATH, ['changes' => [
            ['key' => 'support.phone', 'value' => '+216 71 000 000', 'version' => 0],
            ['key' => 'licensing.grace_days', 'value' => 12, 'version' => 0],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $rows = $this->platformRows();
        self::assertSame(['', 10], [$rows['support.phone']['value'], $rows['licensing.grace_days']['value']]);

        // A company's key is no platform setting, whatever else the save holds.
        $this->sendJson('PUT', self::PATH, ['changes' => [
            ['key' => 'support.phone', 'value' => '+216 71 000 000', 'version' => 0],
            ['key' => 'presentation.density', 'value' => 'compact', 'version' => 0],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame('', $this->platformRows()['support.phone']['value']);
    }

    /** Every refused key of a platform save is named on its own, as a company's are. */
    public function testEveryPlatformKeyRefusedIsNamedWithItsReason(): void
    {
        $this->signedInAsOperator();

        $this->sendJson('PUT', self::PATH, ['changes' => [
            ['key' => 'support.email', 'value' => 'help at twes', 'version' => 0],
            ['key' => 'licensing.grace_days', 'value' => -1, 'version' => 0],
            ['key' => 'support.phone', 'value' => '+216 71 000 000', 'version' => 0],
        ]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $said = array_map(static fn (array $refusal): array => [$refusal['propertyPath'], $refusal['reason']], $this->refusals());
        self::assertSame([['support.email', 'invalid_email'], ['licensing.grace_days', 'whole_number_between']], $said);
        self::assertSame('', $this->platformRows()['support.phone']['value'], 'nothing of a refused save is kept');
    }

    public function testAValueOfTheWrongShapeIsUnprocessable(): void
    {
        $this->signedInAsOperator();

        $this->sendJson('PUT', self::PATH.'/signup.enabled', ['value' => 'yes']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testOnlyThePlatformChainIsReachedHere(): void
    {
        $this->signedInAsOperator();

        $this->sendJson('PUT', self::PATH.'/signup.invented', ['value' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // A company's setting has no platform value to set from this screen.
        $this->sendJson('PUT', self::PATH.'/presentation.density', ['value' => 'compact']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * « Montrer ce qui arrive » is off until someone turns it on: the operator for the whole installation, a company for
     * its members, a person for themself, the nearer one winning.
     */
    public function testTheOperatorSetsTheInstallationDefaultOfWhatIsComing(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('member@twes.local', 'password-1234', $company, ['company.read'], Role::MEMBER);
        $this->signedInAsOperator();

        $row = $this->platformRows()['presentation.show-coming'];
        self::assertFalse($row['value']);
        self::assertSame(['presentation', ['platform']], [$row['chain'], $row['writableLevels']]);

        $this->sendJson('PUT', self::PATH.'/presentation.show-coming', ['value' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame([true, 'platform'], [$this->json()['value'], $this->json()['source']]);

        $this->login('member@twes.local', 'password-1234');
        self::assertTrue($this->showComingAt($company), 'a member who chose nothing reads the installation default');

        $this->sendJson('PUT', $this->companySetting($company), ['level' => 'user', 'value' => false]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->showComingAt($company), 'their own choice wins');

        // A member never sets the installation's value from a company's screen.
        $this->sendJson('PUT', $this->companySetting($company), ['level' => 'platform', 'value' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testWhatIsComingIsHiddenUntilSomeoneShowsIt(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('member@twes.local', 'password-1234', $company, ['company.read'], Role::MEMBER);
        $this->login('member@twes.local', 'password-1234');

        self::assertFalse($this->showComingAt($company));
    }

    private function companySetting(Company $company): string
    {
        return '/api/companies/'.$company->getId()->toRfc4122().'/settings/presentation.show-coming';
    }

    private function showComingAt(Company $company): bool
    {
        $this->getJson('/api/companies/'.$company->getId()->toRfc4122().'/settings?chain=presentation');
        self::assertResponseIsSuccessful();
        $value = array_column($this->jsonList(), 'value', 'key')['presentation.show-coming'] ?? null;
        self::assertIsBool($value);

        return $value;
    }

    public function testACompanyOwnerIsNotAnOperator(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->login('owner@twes.local', 'password-1234');

        $this->getJson(self::PATH);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->sendJson('PUT', self::PATH.'/signup.enabled', ['value' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testACompanyNeverSeesThePlatformChain(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->login('owner@twes.local', 'password-1234');

        $this->getJson('/api/companies/'.$company->getId()->toRfc4122().'/settings?chain=platform');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        // An owner may set every company default, and still not the platform's, by either verb.
        $companyLevels = ['not_one_of', ['choices' => implode(', ', array_map(static fn (SettingLevel $each): string => $each->value, array_values(array_filter(SettingLevel::cases(), static fn (SettingLevel $each): bool => SettingLevel::Platform !== $each))))]];
        $this->sendJson('PUT', '/api/companies/'.$company->getId()->toRfc4122().'/settings/signup.enabled', ['level' => 'platform', 'value' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($companyLevels, $this->refusalOf('level'));
        $this->sendJson('DELETE', '/api/companies/'.$company->getId()->toRfc4122().'/settings/signup.approval_required?level=platform');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($companyLevels, $this->refusalOf('level'));

        self::assertSame([], $this->em()->getConnection()->fetchFirstColumn("SELECT key FROM setting WHERE level = 'platform'"));
    }

    private function platformVersion(string $key): int
    {
        $versions = $this->platformRows()[$key]['versions'] ?? null;
        self::assertIsArray($versions);
        self::assertIsInt($versions['platform'] ?? null);

        return $versions['platform'];
    }

    /** @return array<string, array<string, mixed>> the platform's settings, by key */
    private function platformRows(): array
    {
        $this->getJson(self::PATH);
        self::assertResponseIsSuccessful();
        $rows = [];
        foreach ($this->jsonList() as $row) {
            self::assertIsString($row['key']);
            $rows[$row['key']] = $row;
        }

        return $rows;
    }

    private function signedInAsOperator(): void
    {
        $this->createUser('op@twes.local', 'password-1234', operator: true);
        $this->login('op@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        self::assertResponseIsSuccessful();
    }
}
