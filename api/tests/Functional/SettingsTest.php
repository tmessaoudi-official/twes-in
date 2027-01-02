<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Identity\Infrastructure\Settings\KeepAccountLanguageOnSettings;
use App\Settings\Domain\Event\PersonalSettingChanged;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * A company's settings through the chains: anyone in the company reads them and keeps their own preferences;
 * company and role defaults belong to whoever may change the company's settings.
 */
final class SettingsTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
    }

    public function testAMemberReadsThePresentationChainWithItsDefaults(): void
    {
        $this->signedIn(['company.read']);

        $this->getJson($this->path().'?chain=presentation');

        self::assertResponseIsSuccessful();
        $rows = $this->jsonList();
        $keys = array_column($rows, 'key');
        self::assertSame(['identity.passkey_entry', 'presentation.accent', 'presentation.scheme', 'presentation.theme-preset', 'presentation.density', 'presentation.sidebar', 'presentation.sidebar-settings', 'presentation.plan-labels', 'presentation.stock-map-view', 'presentation.page-size', 'presentation.margin-basis', 'presentation.expense-line-change', 'presentation.receive-serials', 'presentation.language', 'presentation.show-coming', 'presentation.scan-feedback', 'presentation.scan-recount-ms', 'presentation.shortcuts', 'presentation.date-format', 'presentation.number-format', 'presentation.folded-sections', 'presentation.settings-list'], $keys);
        // Read by key and not by position: what each case below is about is one setting's own default, and an
        // ordinal makes every future presentation setting shift assertions that have nothing to do with it.
        $row = static function (string $key) use ($rows, $keys): array {
            $at = array_search($key, $keys, true);
            self::assertIsInt($at, $key.' is not in the presentation chain.');

            return $rows[$at];
        };
        self::assertSame('expanded', $row('presentation.sidebar')['value']);
        // The scheme follows the device until someone chooses (docs/SPEC.md § 7, 2026-09-16 review).
        self::assertSame('auto', $row('presentation.scheme')['value']);
        self::assertSame(['auto', 'light', 'dark'], $row('presentation.scheme')['choices']);
        // The plan writes the location's code until a reader asks for its name (docs/SPEC.md § 7, 2026-09-22).
        self::assertSame('code', $row('presentation.plan-labels')['value']);
        self::assertSame(['code', 'name', 'both'], $row('presentation.plan-labels')['choices']);
        // A margin in percent is a share of the price until someone reads it as a share of the cost.
        self::assertSame(['margin', ['margin', 'markup']], [$row('presentation.margin-basis')['value'], $row('presentation.margin-basis')['choices']]);
        // An expense line added or removed keeps the others' nets, and serial numbers are received in one column, until chosen otherwise.
        self::assertSame(['nets', ['nets', 'totals']], [$row('presentation.expense-line-change')['value'], $row('presentation.expense-line-change')['choices']]);
        self::assertSame(['column', ['column', 'fields']], [$row('presentation.receive-serials')['value'], $row('presentation.receive-serials')['choices']]);
        // What customer view used to hide is gone: the locked customer screen shows an allow-list instead, so nothing is left to choose.
        self::assertNotContains('presentation.customer-view.cost', $keys);
        // The interface language is remembered like any presentation choice, French until one is made.
        self::assertSame('fr', $row('presentation.language')['value']);
        self::assertSame(['fr', 'en', 'ar'], $row('presentation.language')['choices']);
        $accent = $row('presentation.accent');
        self::assertSame('#1f6feb', $accent['value']);
        self::assertSame('#1f6feb', $accent['default']);
        self::assertNull($accent['source']);
        self::assertSame('colour', $accent['type']);
        self::assertSame('presentation', $accent['chain']);
        self::assertSame([], $accent['levels']);
        self::assertSame(['company', 'role', 'user'], $accent['overridableLevels']);
        self::assertSame(['user'], $accent['writableLevels']);
        self::assertSame(['comfortable', 'compact'], $row('presentation.density')['choices']);
    }

    public function testAPreferenceOfTheUserWinsOverTheCompanyDefault(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'company', 'value' => 'compact']);
        self::assertResponseIsSuccessful();
        self::assertSame('company', $this->json()['source']);
        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'user', 'value' => 'comfortable']);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path().'?chain=presentation');
        $density = $this->row('presentation.density');
        self::assertSame('comfortable', $density['value']);
        self::assertSame('user', $density['source']);
        self::assertSame([['level' => 'company', 'value' => 'compact'], ['level' => 'user', 'value' => 'comfortable']], $density['levels']);
        self::assertSame(['company', 'role', 'user'], $density['writableLevels']);
    }

    public function testAResetFallsBackToTheCompanyDefault(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'company', 'value' => 'compact']);
        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'user', 'value' => 'comfortable']);

        $this->sendJson('DELETE', $this->path().'/presentation.density?level=user');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->path().'?chain=presentation');
        self::assertSame('compact', $this->row('presentation.density')['value']);
        self::assertSame('company', $this->row('presentation.density')['source']);
    }

    /** Going back to the company's language moves the account's mails to the language the screens now show. */
    public function testGoingBackToTheCompanysLanguageMovesTheMailsToIt(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->sendJson('PUT', $this->path().'/presentation.language', ['level' => 'company', 'value' => 'en']);
        $this->sendJson('PUT', $this->path().'/presentation.language', ['level' => 'user', 'value' => 'ar']);
        self::assertSame('ar', $this->accountLanguage());

        $this->sendJson('DELETE', $this->path().'/presentation.language?level=user');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame('en', $this->accountLanguage());
    }

    /** With no company language, going back from one's own takes the language the company's place gives (the e2e's path). */
    public function testGoingBackFromOnesOwnLanguageWithNoCompanyLanguageTakesTheOneInForce(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        // One kernel serves every request, as the FrankenPHP worker does.
        $this->client->disableReboot();
        $this->getJson($this->path().'?chain=presentation');
        $inForce = $this->row('presentation.language')['value'];
        self::assertIsString($inForce);
        self::assertNotSame('en', $inForce, 'the company does not speak English already');
        $this->sendJson('PUT', $this->path().'/presentation.language', ['level' => 'user', 'value' => 'en']);
        self::assertSame('en', $this->accountLanguage());

        $this->sendJson('DELETE', $this->path().'/presentation.language?level=user');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame($inForce, $this->accountLanguage());
    }

    /**
     * A language change handled again after later ones (a retry, a worker taking it out of turn) leaves the account on
     * the language the person's settings hold now: their own choice, or the company's once they went back to it.
     */
    public function testALanguageChangeHandledOutOfTurnLeavesTheLanguageThePersonHoldsNow(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->sendJson('PUT', $this->path().'/presentation.language', ['level' => 'company', 'value' => 'en']);
        $this->sendJson('PUT', $this->path().'/presentation.language', ['level' => 'user', 'value' => 'ar']);
        $person = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('accountant@twes.local')]);
        self::assertNotNull($person);
        $listener = self::getContainer()->get(KeepAccountLanguageOnSettings::class);
        self::assertInstanceOf(KeepAccountLanguageOnSettings::class, $listener);

        $listener->onChanged(new PersonalSettingChanged($person->getId(), 'presentation.language', 'fr'));
        self::assertSame('ar', $this->accountLanguage());

        $this->sendJson('DELETE', $this->path().'/presentation.language?level=user');
        self::assertSame('en', $this->accountLanguage());
        $listener->onChanged(new PersonalSettingChanged($person->getId(), 'presentation.language', 'ar'));
        self::assertSame('en', $this->accountLanguage());
    }

    public function testAMemberKeepsTheirOwnPreferenceButMayNotChangeTheCompanyDefault(): void
    {
        $this->signedIn(['company.read']);

        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'user', 'value' => 'compact']);
        self::assertResponseIsSuccessful();

        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'company', 'value' => 'compact']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('DELETE', $this->path().'/presentation.density?level=company');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** A role made for one screen, without `company.read`: it keeps its language, and reads the defaults its own form takes. */
    public function testARoleMadeForOneScreenKeepsItsOwnChoicesAndReadsItsFormsDefaults(): void
    {
        $this->createUser('desk@twes.local', 'password-1234', $this->company, ['customer.read'], 'desk');
        $this->signedIn(['product.read', 'product.write']);

        $this->sendJson('PUT', $this->path().'/presentation.scheme', ['level' => 'user', 'value' => 'dark']);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path().'?chain=presentation');
        self::assertResponseIsSuccessful();
        self::assertSame('dark', $this->row('presentation.scheme')['value']);
        $versions = $this->row('presentation.scheme')['versions'] ?? null;
        self::assertIsArray($versions);
        $this->sendJson('PUT', $this->path(), ['level' => 'user', 'changes' => [['key' => 'presentation.scheme', 'value' => 'light', 'version' => $versions['user'] ?? null]]]);
        self::assertResponseIsSuccessful();
        $this->sendJson('DELETE', $this->path().'/presentation.scheme?level=user');
        self::assertResponseIsSuccessful();
        $this->getJson($this->path().'?chain=articles');
        self::assertResponseIsSuccessful();

        foreach (['?chain=parties', '?chain=venue', '?chain=robot', ''] as $chain) {
            $this->getJson($this->path().$chain);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $chain);
        }
        $this->sendJson('PUT', $this->path().'/presentation.scheme', ['level' => 'company', 'value' => 'dark']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->login('desk@twes.local', 'password-1234');
        $this->getJson($this->path().'?chain=parties');
        self::assertResponseIsSuccessful();
        $this->getJson($this->path().'?chain=articles');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testARoleDefaultReachesThatRole(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $role = $this->em()->getRepository(Role::class)->findOneBy(['company' => $this->company, 'name' => 'accountant']);
        self::assertNotNull($role);

        $this->sendJson('PUT', $this->path().'/presentation.scheme', ['level' => 'role', 'roleId' => $role->getId()->toRfc4122(), 'value' => 'dark']);

        self::assertResponseIsSuccessful();
        self::assertSame('role', $this->json()['source']);
        $this->getJson($this->path().'?chain=presentation');
        self::assertSame('dark', $this->row('presentation.scheme')['value']);
    }

    public function testAnotherRolesChainIsReadAsThatRoleSeesIt(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $clerk = new Role('clerk', ['company.read'], $this->company, self::heldNow());
        $this->em()->persist($clerk);
        $this->em()->flush();
        $this->sendJson('PUT', $this->path().'/presentation.scheme', ['level' => 'role', 'roleId' => $clerk->getId()->toRfc4122(), 'value' => 'dark']);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path().'?chain=presentation&roleId='.$clerk->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertSame('dark', $this->row('presentation.scheme')['value']);
        self::assertSame('role', $this->row('presentation.scheme')['source']);
        $writable = $this->row('presentation.scheme')['writableLevels'];
        self::assertIsArray($writable);
        self::assertContains('role', $writable);
        $this->getJson($this->path().'?chain=presentation');
        self::assertNotSame('dark', $this->row('presentation.scheme')['value'], 'the caller reads their own role, not the clerk\'s');
    }

    public function testOnlyWhoSetsTheCompanysDefaultsReadsAnotherRolesChain(): void
    {
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['company.read', 'company.settings'], 'settings-owner');
        $clerk = new Role('clerk', ['company.read'], $this->company, self::heldNow());
        $foreign = new Role('clerk', ['company.read'], $this->createCompany('Globex'), self::heldNow());
        $this->em()->persist($clerk);
        $this->em()->persist($foreign);
        $this->em()->flush();
        $this->signedIn(['company.read']);

        $this->getJson($this->path().'?chain=presentation&roleId='.$clerk->getId()->toRfc4122());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->login('owner@twes.local', 'password-1234');
        $this->getJson($this->path().'?chain=presentation&roleId='.$foreign->getId()->toRfc4122());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testARoleOfAnotherCompanyIsNotFound(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $foreign = new Role('clerk', ['company.read'], $this->createCompany('Globex'), self::heldNow());
        $this->em()->persist($foreign);
        $this->em()->flush();

        $this->sendJson('PUT', $this->path().'/presentation.scheme', ['level' => 'role', 'roleId' => $foreign->getId()->toRfc4122(), 'value' => 'dark']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAListLayoutIsKeptUnderItsOwnKey(): void
    {
        $this->signedIn(['company.read']);
        $layout = ['hidden' => ['email'], 'order' => ['role', 'name'], 'widths' => ['name' => 240], 'sort' => null];

        $this->sendJson('PUT', $this->path().'/presentation.list.members', ['level' => 'user', 'value' => $layout]);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path().'?chain=presentation');
        self::assertEquals($layout, $this->row('presentation.list.members')['value']);
    }

    /** A key a list could never have is one no setting covers, not a write the database cuts short. */
    public function testAListLayoutsKeyLongerThanOneIsKeptUnderIsUnknown(): void
    {
        $this->signedIn(['company.read']);
        $longest = 'presentation.list.'.str_repeat('a', SettingDefinition::KEY_MAX - \strlen('presentation.list.'));

        foreach ([$longest.'a', 'presentation.list.'.str_repeat('a', 200).'.views'] as $key) {
            $this->sendJson('PUT', $this->path().'/'.$key, ['level' => 'user', 'value' => ['hidden' => []]]);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $this->sendJson('PUT', $this->path().'/'.$longest, ['level' => 'user', 'value' => ['hidden' => []]]);
        self::assertResponseIsSuccessful();
    }

    public function testAnAdministratorSetsTheCompanysPaymentTerms(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->getJson($this->path().'?chain=parties');
        self::assertResponseIsSuccessful();
        self::assertSame(['activity.retention_months', 'import.csv_encoding', 'import.reuse_last_pairing', 'import.repeat_file', 'import.undo_stock_conflict', 'import.decimal_mark', 'import.day_order', 'delivery_note.show_prices', 'delivery_note.reception_block', 'delivery_note.receiver', 'expense.late_grace_days', 'watch.late_after_days', 'invoice.receiver', 'late_fees.enabled', 'late_fees.tiers', 'late_fees.line_taxes', 'reminders.enabled', 'reminders.stages', 'reminders.hour', 'purchase_receipt.receiver', 'purchase_receipt.over_receipt_tolerance_percent', 'purchase_order.late_grace_days', 'quote.validity_days', 'quote.signature_block', 'quote.receiver', 'watch.quotes_ending_days', 'document.payment_terms_days', 'document.language', 'document.printed_notes', 'document.how_to_pay', 'document.amount_in_words', 'document.late_payment_rate', 'document.exemption_reference', 'document.layout', 'document.accent', 'document.watermark_intensity', 'document.watermark_copies', 'document.watermark_spread', 'document.watermark_turn', 'document.logo_width', 'document.logo_height', 'document.logo_keep_proportions', 'document.paid_stamp', 'document.savings_line', 'document.names_as_issued', 'document.look_as_issued', 'credit.limit', 'aged_balance.first_days', 'aged_balance.second_days', 'aged_balance.third_days', 'aged_balance.home_first_days', 'aged_balance.home_second_days', 'aged_balance.home_third_days', 'watch.instruments_days', 'document.inactive_party_at_issue', 'customer.merge_main_contact', 'credit_note.returned_by_default', 'credit_note.cost', 'credit_note.stamp', 'price_list.same_kind_tie', 'delivery_note.mixed_customers_invoicing', 'purchase_order.print_for_non_cost_readers', 'vendors.merged_names_on_screens', 'members.admin_grants_admin', 'members.invitation_valid_days', 'document.drafts_offer_cancel', 'records.configuration_links', 'records.undoable_for', 'reports.export_headers', 'accounting_export.account_codes', 'export.moments', 'document.vat_rounding_point', 'document.line_discount_amount_entry', 'notifications.reach.invitation.accepted', 'notifications.reach.company.closed_down', 'notifications.reach.company.reopened', 'notifications.reach.company.removal_near', 'notifications.reach.support_access.granted', 'notifications.reach.support_access.ended', 'notifications.reach.subscription.set', 'notifications.reach.subscription.stopped', 'notifications.reach.subscription.lapsing', 'notifications.reach.subscription.payment_decided', 'notifications.reach.installation.update_available', 'notifications.reach.installation.address_moved', 'notifications.reach.installation.security_updated'], array_column($this->jsonList(), 'key'));
        $terms = $this->row('document.payment_terms_days');
        self::assertSame(30, $terms['value']);
        self::assertSame(['company'], $terms['writableLevels']);

        $this->sendJson('PUT', $this->path().'/document.payment_terms_days', ['level' => 'company', 'value' => 45]);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path().'?chain=parties');
        self::assertSame(45, $this->row('document.payment_terms_days')['value']);
        $this->sendJson('PUT', $this->path().'/document.payment_terms_days', ['level' => 'user', 'value' => 10]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testEveryChainIsReadWithoutTheParameter(): void
    {
        $this->signedIn(['company.read']);

        $this->getJson($this->path());

        self::assertResponseIsSuccessful();
        $chains = \array_map(fn (array $row): string => $this->stringAt($row, 'chain'), $this->jsonList());
        self::assertSame(['parties', 'articles', 'presentation', 'venue'], array_values(array_unique($chains)));
    }

    public function testAnUnknownSettingIsNotFound(): void
    {
        $this->signedIn(['company.read']);

        $this->sendJson('PUT', $this->path().'/presentation.invented', ['level' => 'user', 'value' => 'x']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAValueOfTheWrongShapeIsUnprocessable(): void
    {
        $this->signedIn(['company.read']);

        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'user', 'value' => 'cosy']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'presentation.density', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals());
    }

    /** A level the setting is not kept at is said on the setting, as a value it refuses is. */
    public function testALevelRefusedIsSaidOnItsSetting(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('PUT', $this->path().'/document.payment_terms_days', ['level' => 'user', 'value' => 10]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'document.payment_terms_days', 'reason' => 'level_refused', 'params' => []]], $this->refusals());
    }

    /**
     * A setting declared down to the document is still refused there: no document is addressed yet, so a value written
     * for one would be kept where nothing reads it.
     */
    public function testTheDocumentLevelIsRefusedUntilADocumentIsAddressed(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('PUT', $this->path().'/document.payment_terms_days', ['level' => 'document', 'value' => 10]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'document.payment_terms_days', 'reason' => 'level_refused', 'params' => []]], $this->refusals());
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM setting WHERE key = 'document.payment_terms_days'"), 'nothing kept');
    }

    /** Putting a setting back at a level it is not kept at is refused on the setting too, as changing it there is. */
    public function testAResetAtALevelRefusedIsSaidOnItsSetting(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('DELETE', $this->path().'/document.payment_terms_days?level=user');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'document.payment_terms_days', 'reason' => 'level_refused', 'params' => []]], $this->refusals());
    }

    // docs/SPEC.md § 7, 2026-09-24 22:51, row 125: each person's own keys, which no company or role sets for them.
    public function testEachPersonChangesAndRestoresTheirOwnKeyboardShortcuts(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->getJson($this->path().'?chain=presentation');
        self::assertNull($this->row('presentation.shortcuts')['value']);
        self::assertSame('json', $this->row('presentation.shortcuts')['type']);
        self::assertSame(['user'], $this->row('presentation.shortcuts')['writableLevels']);

        $keys = ['create' => 'k', 'new' => 'n', 'next' => 'e', 'search' => '/'];
        $this->sendJson('PUT', $this->path().'/presentation.shortcuts', ['level' => 'user', 'value' => $keys]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path().'/presentation.shortcuts', ['level' => 'company', 'value' => $keys]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->getJson($this->path().'?chain=presentation');
        // The mapping, not its order: jsonb keeps an object's keys in its own order.
        self::assertEquals($keys, $this->row('presentation.shortcuts')['value']);

        // « Rétablir » forgets the person's own choice, and the keys are the ruled ones again.
        $this->sendJson('DELETE', $this->path().'/presentation.shortcuts?level=user');
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->path().'?chain=presentation');
        self::assertNull($this->row('presentation.shortcuts')['value']);
    }

    // docs/SPEC.md § 7, 2026-09-26 12:05, row 152: the menu sections a person folded, theirs alone, on every device.
    public function testEachPersonKeepsTheMenuSectionsTheyFolded(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->getJson($this->path().'?chain=presentation');
        self::assertNull($this->row('presentation.folded-sections')['value']);
        self::assertSame('json', $this->row('presentation.folded-sections')['type']);
        self::assertSame(['user'], $this->row('presentation.folded-sections')['writableLevels']);

        $folded = ['nav.manage', 'settings.company'];
        $this->sendJson('PUT', $this->path().'/presentation.folded-sections', ['level' => 'user', 'value' => $folded]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path().'/presentation.folded-sections', ['level' => 'company', 'value' => $folded]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->getJson($this->path().'?chain=presentation');
        self::assertSame($folded, $this->row('presentation.folded-sections')['value']);
    }

    // docs/SPEC.md § 7, 2026-09-26 11:17, row 151: whether the Paramètres list is folded to a rail, each person's own.
    public function testEachPersonFoldsTheSettingsListForThemselves(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->getJson($this->path().'?chain=presentation');
        self::assertSame('expanded', $this->row('presentation.settings-list')['value']);
        self::assertSame(['user'], $this->row('presentation.settings-list')['writableLevels']);

        $this->sendJson('PUT', $this->path().'/presentation.settings-list', ['level' => 'user', 'value' => 'rail']);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path().'/presentation.settings-list', ['level' => 'user', 'value' => 'hidden']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->sendJson('PUT', $this->path().'/presentation.settings-list', ['level' => 'company', 'value' => 'rail']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->getJson($this->path().'?chain=presentation');
        self::assertSame('rail', $this->row('presentation.settings-list')['value']);
    }

    // docs/SPEC.md § 7, 2026-09-25 12:45, row 130: a date and a number format of one's own, person then company, which
    // follow the language and country until someone chooses.
    public function testADateAndANumberFormatAreChosenByThePersonThenTheCompany(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->getJson($this->path().'?chain=presentation');
        foreach (['presentation.date-format' => ['auto', 'dmy', 'mdy', 'ymd', 'dmy-dots'], 'presentation.number-format' => ['auto', 'space-comma', 'dot-comma', 'comma-dot']] as $key => $choices) {
            self::assertSame('auto', $this->row($key)['value'], $key);
            self::assertSame($choices, $this->row($key)['choices'], $key);
        }

        $this->sendJson('PUT', $this->path().'/presentation.date-format', ['level' => 'company', 'value' => 'ymd']);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path().'/presentation.number-format', ['level' => 'user', 'value' => 'comma-dot']);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path().'/presentation.number-format', ['level' => 'user', 'value' => '1,234.56']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'only a declared format');

        $this->getJson($this->path().'?chain=presentation');
        self::assertSame('ymd', $this->row('presentation.date-format')['value']);
        self::assertSame('comma-dot', $this->row('presentation.number-format')['value']);
    }

    public function testALevelTheSettingDoesNotAllowIsUnprocessable(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('PUT', $this->path().'/presentation.list.members', ['level' => 'company', 'value' => ['hidden' => []]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->sendJson('PUT', $this->path().'/presentation.density', ['level' => 'galaxy', 'value' => 'compact']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['not_one_of', ['choices' => implode(', ', \array_map(static fn (SettingLevel $each): string => $each->value, array_values(array_filter(SettingLevel::cases(), static fn (SettingLevel $each): bool => SettingLevel::Platform !== $each))))]], $this->refusalOf('level'), 'a level there is not is refused with the levels a company names');
    }

    public function testAnUnknownChainIsABadRequest(): void
    {
        $this->signedIn(['company.read']);

        $this->getJson($this->path().'?chain=galaxy');

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        foreach (SettingChain::ofCompanies() as $chain) {
            self::assertStringContainsString($chain->value, $this->stringAt($this->json(), 'detail'));
        }
    }

    public function testAnotherCompanysSettingsAreNotFound(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $other = $this->createCompany('Globex');

        $this->getJson('/api/companies/'.$other->getId()->toRfc4122().'/settings?chain=presentation');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('PUT', '/api/companies/'.$other->getId()->toRfc4122().'/settings/presentation.density', ['level' => 'user', 'value' => 'compact']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnAnonymousCallerIsRefused(): void
    {
        $this->getJson($this->path().'?chain=presentation');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('accountant@twes.local', 'password-1234', $this->company, $permissions, 'accountant');
        $this->login('accountant@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, mixed> */
    private function row(string $key): array
    {
        foreach ($this->jsonList() as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }
        self::fail("No setting $key in the response.");
    }

    /** @phpstan-impure it reads the account again, which each request may have moved */
    private function accountLanguage(): ?string
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('accountant@twes.local')])?->getLocale();
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/settings';
    }
}
