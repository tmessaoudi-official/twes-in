<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use App\ImportExport\Application\Export\ExportRefused;
use App\ImportExport\Application\ImportReport;
use App\ImportExport\Application\Undo\ImportNotUndoable;
use App\ImportExport\Application\Undo\ImportUndone;
use App\ImportExport\Application\UnreadableImport;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Infrastructure\Http\ImportAnswers;
use App\ImportExport\Infrastructure\Messenger\RunImportJob;
use App\Module\Invoices\Application\FacturX\FacturXRefused;
use App\Module\Scanning\Infrastructure\Http\PairingErrors;
use App\Records\Domain\Exception\RemovalNoLongerPending;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Shared\Application\Spreadsheet\TextEncoding;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Domain\ValueObject\ListFilters;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The OpenAPI document is the contract the TypeScript client is generated from: a property the API always
 * sends must be "required" there, or every consumer has to null-check what is never null.
 */
final class OpenApiTest extends KernelTestCase
{
    /** Routes the contract leaves out, each with why: no screen and no client of the API reads their answers. */
    private const array ROUTES_LEFT_OUT = [
        '/api/client-errors' => 'the page reports its own errors there and reads no answer',
        '/api/health/deep' => 'the monitor\'s own; to anyone else it does not exist',
        '/api/legal/security.txt' => 'the text file RFC 9116 describes, read at /.well-known/security.txt',
        '/api/web-manifest' => 'the browser reads it, in the shape the W3C\'s Web Application Manifest gives',
        '/api/docs' => 'the document itself',
        '/api/{index}' => 'API Platform\'s entry point, the resources\' addresses',
        '/api/contexts/{shortName}' => 'API Platform\'s JSON-LD contexts',
        '/api/.well-known/genid/{id}' => 'API Platform\'s name for what has no address, answered to nobody',
        '/api/errors/{status}' => 'API Platform\'s name for an error',
        '/api/validation_errors/{id}' => 'API Platform\'s name for a refusal',
        '/api/stock_holdings/{locationId}' => 'API Platform\'s name for a line of a list, answered to nobody',
        '/api/invoice_reminders/{id}' => 'API Platform\'s name for a line of a list, answered to nobody',
    ];

    public function testTheAuthEndpointsAndTheMeShapeAreInTheContract(): void
    {
        self::bootKernel();
        $openApi = static::getContainer()->get(OpenApiFactoryInterface::class)();
        $schemas = $openApi->getComponents()->getSchemas();
        self::assertNotNull($schemas);

        $paths = $openApi->getPaths();
        self::assertNotNull($paths->getPath('/api/auth/login')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/logout')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/me')?->getGet());
        self::assertNotNull($paths->getPath('/api/health')?->getGet());
        self::assertNotNull($paths->getPath('/api/auth/mfa/passkeys')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/mfa/passkeys/{id}')?->getDelete());
        self::assertNotNull($paths->getPath('/api/auth/mfa/authenticator')?->getDelete());
        self::assertNotNull($paths->getPath('/api/auth/mfa/authenticator/replacement')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/mfa/authenticator/replacement/confirm')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/mfa/passkey-login')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/mfa/recovery-codes/passkey/options')?->getPost());
        self::assertNotNull($paths->getPath('/api/platform/settings')?->getGet());
        self::assertNotNull($paths->getPath('/api/platform/settings/{key}')?->getPut());
        self::assertNotNull($paths->getPath('/api/platform/companies')?->getGet());
        self::assertNotNull($paths->getPath('/api/platform/companies/{companyId}/approve')?->getPost());
        self::assertNotNull($paths->getPath('/api/platform/companies/{companyId}/reject')?->getPost());
        $signup = $paths->getPath('/api/signup');
        self::assertNotNull($signup?->getGet());
        self::assertNotNull($signup->getPost());
        self::assertNotNull($paths->getPath('/api/signup/{token}')?->getGet());
        self::assertNotNull($paths->getPath('/api/signup/{token}/complete')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/mfa/recovery-codes/passkey')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/mfa/passkey-sign-in')?->getPut());
        self::assertNotNull($paths->getPath('/api/companies/{companyId}/customer-screen/lock')?->getPost());
        self::assertNotNull($paths->getPath('/api/auth/customer-screen')?->getDelete());

        self::assertSame(['user', 'company', 'permissions', 'mfa', 'modules', 'plannedModules', 'customerScreenCompanyId', 'support', 'supportAccessUntil', 'supportAccessReason', 'companyProof', 'phonesOutsideRanges', 'stepUpProof'], $this->required($schemas['Me']));
        self::assertSame(['phone', 'whatsapp', 'email'], $this->required($schemas['MeSupport']));
        self::assertSame(['key', 'planned'], $this->required($schemas['MePlannedModule']));
        self::assertSame(['enrolled', 'required', 'totp', 'passkeys', 'recoveryCodes', 'passkeySignIn', 'passkeySignInAllowed', 'passkeysElsewhere'], $this->required($schemas['MeMfa']));
        self::assertSame(['id', 'email', 'displayName', 'locale', 'isPlatformOperator', 'demo'], $this->required($schemas['MeUser']));
        self::assertSame(['id', 'name', 'countryCode', 'currency', 'locale', 'timezone', 'status', 'role', 'access', 'subscription', 'logoVersion', 'closing', 'refused', 'suspensionReason', 'recordsUndoableSeconds', 'eInvoicingFormats'], $this->required($schemas['MeCompany']));
        self::assertSame(['retainUntil', 'reopenUntil'], $this->required($schemas['MeClosing']));
        self::assertSame(['email', 'password'], $this->required($schemas['LoginRequest']));
        self::assertSame(['status', 'database', 'build', 'deployment', 'statusUrl', 'passkeys', 'web'], $this->required($schemas['Health']));
        // The durations a screen states are the operator's, told with the page's other values (/api/health).
        $health = json_decode(json_encode($schemas['Health'], \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($health);
        self::assertIsArray($health['properties'] ?? null);
        $web = $health['properties']['web'] ?? null;
        self::assertIsArray($web);
        self::assertSame(['errorReportsPerPage', 'errorReportBytes', 'errorMessageLength', 'errorStackLength', 'submissionRetryMinutes', 'passwordResetSeconds', 'signupSeconds', 'stepUpSeconds', 'recordsUndoableSeconds', 'erasureUndoableSeconds', 'attachmentMaxBytes', 'attachmentTypes', 'attachmentsPerSubject'], $web['required'] ?? null);

        // ArrayObjects all the way down: a JSON round trip is the plain view of the schema.
        $me = json_decode(json_encode($schemas['Me'], \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($me);
        self::assertIsArray($me['properties']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $me['properties']['permissions']);
        $company = $me['properties']['company'];
        self::assertIsArray($company);
        self::assertIsArray($company['anyOf'] ?? null);
        self::assertContains(['type' => 'null'], $company['anyOf'], 'company is required but may be null');
    }

    /**
     * The web words every code `AuthError` names or fails its type-check, so a code answered and left out of it reaches a
     * screen unworded: each `{error: <code>}` the Identity context writes is in the enum.
     */
    public function testEveryCodeTheAuthEndpointsAnswerIsInTheContract(): void
    {
        self::bootKernel();
        $openApi = static::getContainer()->get(OpenApiFactoryInterface::class)();
        $schemas = json_decode(json_encode($openApi->getComponents()->getSchemas(), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        $named = $schemas;
        foreach (['AuthError', 'properties', 'error', 'enum'] as $key) {
            self::assertIsArray($named);
            $named = $named[$key] ?? null;
        }
        self::assertIsArray($named);
        $named = array_filter($named, is_string(...));

        $answered = self::codesTheIdentityContextAnswers();

        self::assertGreaterThanOrEqual(25, \count($answered), 'the sweep reads the codes');
        self::assertSame([], array_values(array_diff($answered, $named)), 'answered, and not in AuthError');
    }

    /**
     * A plain controller's route is unknown to API Platform, so a context's own decorator describes it: a route neither
     * described nor left out with its reason is one a client cannot know, and whose answer may change with no type-check.
     */
    public function testEveryRouteOfTheApiIsInTheContractOrSaysWhyNot(): void
    {
        self::bootKernel();
        $paths = static::getContainer()->get(OpenApiFactoryInterface::class)()->getPaths();

        $met = 0;
        $undescribed = [];
        $left = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $route) {
            $path = str_replace('.{_format}', '', $route->getPath());
            if (!str_starts_with($path, '/api/')) {
                continue;
            }
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                if ('HEAD' === $method) {
                    continue;
                }
                ++$met;
                $described = null !== match ($method) {
                    'GET' => $paths->getPath($path)?->getGet(),
                    'POST' => $paths->getPath($path)?->getPost(),
                    'PUT' => $paths->getPath($path)?->getPut(),
                    'PATCH' => $paths->getPath($path)?->getPatch(),
                    'DELETE' => $paths->getPath($path)?->getDelete(),
                    default => self::fail("$method $path: a method this sweep does not read"),
                };
                if (isset(self::ROUTES_LEFT_OUT[$path])) {
                    self::assertFalse($described, "$path is in the contract now: strike it off");
                    $left[$path] = true;
                } elseif (!$described) {
                    $undescribed[] = "$method $path";
                }
            }
        }

        self::assertGreaterThan(250, $met, 'the routes are found');
        self::assertSame([], $undescribed);
        self::assertSame([], array_values(array_diff(array_keys(self::ROUTES_LEFT_OUT), array_keys($left))), 'left out, and no route');
    }

    /** `nullable` is OpenAPI 3.0's word, which 3.1 reads as nothing: a property that may be null names it in its type. */
    public function testNoSchemaSaysNullInAWordTheDocumentDoesNotRead(): void
    {
        self::bootKernel();
        $document = json_encode(static::getContainer()->get(NormalizerInterface::class)->normalize(static::getContainer()->get(OpenApiFactoryInterface::class)(), 'json'), \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('"openapi":"3.0', $document);
        self::assertStringNotContainsString('"nullable"', $document);
    }

    /**
     * A text asked in an address is as long as what it is looked for in: one with no maximum searches for whatever is
     * sent, and a screen or a client reads no bound to hold a person to. A date, an identifier or a choice bounds itself.
     */
    public function testEveryTextAskedInAnAddressSaysItsLongest(): void
    {
        self::bootKernel();
        $words = 0;
        $unbounded = [];
        foreach (static::getContainer()->get(OpenApiFactoryInterface::class)()->getPaths()->getPaths() as $path => $item) {
            \assert($item instanceof PathItem);
            foreach ($item->getGet()?->getParameters() ?? [] as $parameter) {
                if ('query' !== $parameter->getIn()) {
                    continue;
                }
                $schema = $parameter->getSchema();
                // What a list's file reads its words by too (`ExportQuery`).
                $words += (int) ('q' === $parameter->getName() && ListFilters::TEXT_MAX === ($schema['maxLength'] ?? null));
                if ('string' === ($schema['type'] ?? 'string') && [] === array_intersect(['maxLength', 'enum', 'format', 'pattern'], array_keys($schema))) {
                    $unbounded[] = $path.' ?'.$parameter->getName();
                }
            }
        }

        self::assertGreaterThan(25, $words, 'the lists searched by words are found');
        self::assertSame([], $unbounded);
    }

    public function testTheProofOfACompanysEntryNamesWhatItReads(): void
    {
        self::bootKernel();
        $openApi = static::getContainer()->get(OpenApiFactoryInterface::class)();
        $content = $openApi->getPaths()->getPath('/api/companies/{companyId}/proof')?->getPost()?->getRequestBody()?->getContent()['application/json'] ?? null;
        self::assertInstanceOf(MediaType::class, $content);
        self::assertSame(['$ref' => '#/components/schemas/CompanyProofPassword'], $content->getSchema()?->getArrayCopy());

        $schemas = json_decode(json_encode($openApi->getComponents()->getSchemas(), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($schemas);
        $body = $schemas['CompanyProofPassword'] ?? null;
        self::assertIsArray($body);
        self::assertSame('object', $body['type'] ?? null);
        self::assertSame(['password'], $body['required'] ?? null);
        self::assertIsArray($body['properties'] ?? null);
        self::assertSame(['password', 'code'], array_keys($body['properties']));
    }

    /** A duration the operator sets is said in the contract as the operator set it, never as the value shipped. */
    public function testTheDurationsTheContractStatesAreTheOperators(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $paths = $container->get(OpenApiFactoryInterface::class)()->getPaths();

        $proved = $paths->getPath('/api/companies/{companyId}/proof')?->getPost()?->getResponses()['204'] ?? null;
        self::assertInstanceOf(Response::class, $proved);
        $said = $proved->getDescription();
        self::assertNotNull($said);
        self::assertStringContainsString($container->getParameter('app.company_proof.idle').' left alone (app.company_proof.idle)', $said);
        self::assertStringContainsString($container->getParameter('app.company_proof.lifetime').' in all (app.company_proof.lifetime)', $said);

        $options = $paths->getPath('/api/auth/mfa/passkeys/options')?->getPost()?->getResponses()['200'] ?? null;
        self::assertInstanceOf(Response::class, $options);
        $said = $options->getDescription();
        self::assertNotNull($said);
        self::assertStringContainsString('within '.$container->getParameter('app.mfa.pending_ttl').' (app.mfa.pending_ttl)', $said);
    }

    /**
     * A field the web reads with a default of its own (`?? true`) would turn quietly wrong if a stale metadata pool left
     * it out of the document the types are generated from: each read shape of these resources names it.
     */
    public function testTheFieldsTheScreensDecideOnAreInEveryReadShape(): void
    {
        self::bootKernel();
        $schemas = static::getContainer()->get(OpenApiFactoryInterface::class)()->getComponents()->getSchemas();
        self::assertNotNull($schemas);
        $shapes = json_decode(json_encode($schemas, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($shapes);

        foreach ([
            ['PlatformCompany', 'platform_company', 'opened', true],
            ['PaymentDeclaration', 'payment_declaration', 'periodsMax', true],
            ['StockMovement', 'stock_movement', 'withoutStock', false],
        ] as [$resource, $group, $field, $required]) {
            $found = 0;
            foreach ($shapes as $name => $shape) {
                // API Platform writes the group's colon as a dot in a schema's name.
                if (!\is_string($name) || 1 !== preg_match('/^'.$resource.'(\.jsonld)?-'.$group.'[:.]read$/', $name)) {
                    continue;
                }
                ++$found;
                self::assertIsArray($shape);
                // A JSON-LD shape keeps its own fields in an allOf beside Hydra's base.
                $parts = \is_array($shape['allOf'] ?? null) ? $shape['allOf'] : [$shape];
                $properties = [];
                $requires = [];
                foreach ($parts as $part) {
                    self::assertIsArray($part);
                    $properties += \is_array($part['properties'] ?? null) ? $part['properties'] : [];
                    $requires = [...$requires, ...$this->required($part)];
                }
                self::assertArrayHasKey($field, $properties, "$name names $field");
                if ($required) {
                    self::assertContains($field, $requires, "$name requires $field");
                }
            }
            self::assertGreaterThan(0, $found, "no read shape of $resource found under $group:read");
        }
    }

    public function testASettingValueIsAnyJsonValueAndEachLevelNamesItsValue(): void
    {
        self::bootKernel();
        $schemas = static::getContainer()->get(OpenApiFactoryInterface::class)()->getComponents()->getSchemas();
        self::assertNotNull($schemas);
        self::assertTrue(isset($schemas['Setting-setting.read']), 'the settings read shape is in the contract');

        $setting = json_decode(json_encode($schemas['Setting-setting.read'], \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($setting);
        self::assertIsArray($setting['properties']);
        // A setting holds a colour, a number, a flag or a list layout: typed as a string, a layout would not compile.
        foreach (['value', 'default'] as $name) {
            $property = $setting['properties'][$name];
            self::assertIsArray($property);
            self::assertIsArray($property['anyOf'] ?? null);
            self::assertContains(['type' => 'object', 'additionalProperties' => true], $property['anyOf'], "$name may be an object");
            self::assertContains(['type' => 'boolean'], $property['anyOf'], "$name may be a flag");
        }
        $levels = $setting['properties']['levels'];
        self::assertIsArray($levels);
        self::assertIsArray($levels['items'] ?? null);
        self::assertSame(['level', 'value'], $levels['items']['required'] ?? null);
    }

    public function testTheChainsACompanyReadsAreAllInTheContract(): void
    {
        self::bootKernel();
        $read = static::getContainer()->get(OpenApiFactoryInterface::class)()->getPaths()->getPath('/api/companies/{companyId}/settings')?->getGet();
        $chain = array_find($read?->getParameters() ?? [], static fn (Parameter $one): bool => 'chain' === $one->getName());

        self::assertSame(array_map(static fn (SettingChain $one): string => $one->value, SettingChain::ofCompanies()), $chain?->getSchema()['enum'] ?? null);
    }

    public function testTheFacturXFilesAndWhyThereIsNoneAreInTheContract(): void
    {
        self::bootKernel();
        $paths = static::getContainer()->get(OpenApiFactoryInterface::class)()->getPaths();

        foreach (['/factur-x.xml' => 'application/xml', '/factur-x.pdf' => 'application/pdf'] as $file => $type) {
            $operation = $paths->getPath('/api/companies/{companyId}/invoices/{invoiceId}'.$file)?->getGet();
            self::assertNotNull($operation, $file);
            $responses = $operation->getResponses() ?? [];
            self::assertSame(['200', '401', '404', '409', '422'], array_values(array_intersect(['200', '401', '404', '409', '422'], array_map(strval(...), array_keys($responses)))), $file);
            $ok = $responses['200'] ?? null;
            self::assertInstanceOf(Response::class, $ok);
            self::assertArrayHasKey($type, $ok->getContent()?->getArrayCopy() ?? [], $file);
            $refusal = $responses['422'] ?? null;
            self::assertInstanceOf(Response::class, $refusal);
            $media = $refusal->getContent()?->getArrayCopy()['application/json'] ?? null;
            self::assertInstanceOf(MediaType::class, $media, $file);
            $schema = $media->getSchema()?->getArrayCopy();
            self::assertIsArray($schema);
            self::assertSame(['code', 'params', 'message', 'gaps'], $schema['required'] ?? null, $file);
            $properties = $schema['properties'] ?? null;
            self::assertIsArray($properties);
            $gaps = $properties['gaps'] ?? null;
            self::assertIsArray($gaps);
            $item = $gaps['items'] ?? null;
            self::assertIsArray($item);
            $itemProperties = $item['properties'] ?? null;
            self::assertIsArray($itemProperties);
            $code = $itemProperties['code'] ?? null;
            self::assertIsArray($code);
            self::assertSame(FacturXRefused::GAPS, $code['enum'] ?? null, $file);
        }
    }

    /** What a pairing refuses, the detail of a request it cannot read among it. */
    public function testAPairingsRefusalSaysAllItAnswers(): void
    {
        self::bootKernel();
        $schemas = static::getContainer()->get(OpenApiFactoryInterface::class)()->getComponents()->getSchemas();
        self::assertNotNull($schemas);
        $answered = json_decode((string) PairingErrors::invalid('why')->getContent(), true);
        self::assertIsArray($answered);

        self::assertSame(array_keys($answered), array_keys($this->arrayAt((array) $schemas['ScanPairingRefusal'], 'properties')));
        self::assertSame(['error'], $this->required($schemas['ScanPairingRefusal']), 'another refusal says its code alone');
    }

    /**
     * What a file sent may say, and all a job may answer: the screen picks a CSV's encoding and pairs its headings, and a
     * reason or a shape the contract leaves out is one a client has no case for.
     */
    public function testAnImportJobSaysAllItReadsAndAnswers(): void
    {
        self::bootKernel();
        $paths = static::getContainer()->get(OpenApiFactoryInterface::class)()->getPaths();
        $body = $paths->getPath('/api/companies/{companyId}/import-jobs/{subject}')?->getPost()?->getRequestBody()?->getContent()['multipart/form-data'] ?? null;
        self::assertInstanceOf(MediaType::class, $body);
        $sent = $this->arrayAt((array) $body->getSchema(), 'properties');
        self::assertSame(['file', 'mode', 'dryRun', 'switches', 'choices', 'encoding', 'decimalMark', 'dayOrder', 'pairing'], array_keys($sent), 'what ImportRequests reads');
        self::assertSame(array_column(TextEncoding::cases(), 'value'), $this->arrayAt($sent, 'encoding')['enum'] ?? null);

        $job = $this->answered($paths->getPath('/api/companies/{companyId}/import-jobs/{id}')?->getGet()?->getResponses()['200'] ?? null);
        $job = $this->arrayAt($job, 'properties');
        $kind = $this->arrayAt($job, 'kind');
        self::assertSame(array_column(ImportJobKind::cases(), 'value'), $kind['enum'] ?? null);
        self::assertIsString($kind['description'] ?? null);
        self::assertStringContainsString('a file written', $kind['description']);
        $reason = $this->arrayAt($job, 'reason')['description'] ?? null;
        self::assertIsString($reason);
        foreach ([RunImportJob::class => ['KIND', 'ENDED'], ImportNotUndoable::class => [], RemovalNoLongerPending::class => []] as $class => $other) {
            foreach (array_diff_key((new \ReflectionClass($class))->getConstants(\ReflectionClassConstant::IS_PUBLIC), array_flip($other)) as $name => $code) {
                self::assertIsString($code);
                self::assertStringContainsString("`$code`", $reason, "$class::$name");
            }
        }

        $reports = [];
        foreach ($this->arrayAt($this->arrayAt($job, 'report'), 'oneOf') as $schema) {
            self::assertIsArray($schema);
            if ('null' !== $schema['type']) {
                $reports[] = array_keys($this->arrayAt($schema, 'properties'));
            }
        }
        $refusals = $this->refusalSchema($job);
        self::assertSame([
            array_keys(ImportAnswers::report(new ImportReport(true, [], [], []), null)),
            array_keys(ImportAnswers::unreadable(new UnreadableImport(UnreadableImport::EMPTY), null)),
            ['removal', 'removed', 'kept', 'rowsKept', 'stockTakenBack', 'stockKept', 'costsKept', 'updated', 'changesPutBack', 'changesKept'],
            ['stands'],
            ['id', 'kind', 'subject', 'kept', 'items', 'removedAt', 'effectiveAt', 'state'],
            ['table'],
            ['bytes'],
            array_keys(new InvalidFilter('period', 'why', 'invalid')->report()),
            array_keys(new ExportRefused('month', 'why', 'invalid')->report()),
        ], $reports, 'a file, its refusal, an undo and its refusal, a restore and its refusal, a file written and its two');
        self::assertEqualsCanonicalizing(
            // Both say `unreadable`: a key each, so it counts once.
            array_keys(array_flip(array_filter([
                ...array_values((new \ReflectionClass(UnreadableImport::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC)),
                ...array_values((new \ReflectionClass(UnreadableSpreadsheet::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC)),
            ], is_string(...)))),
            $this->arrayAt($refusals, 'error')['enum'] ?? null,
        );
    }

    /**
     * @param array<mixed> $job the job's properties
     *
     * @return array<mixed> the properties of a file's refusal, the report naming its `error`
     */
    private function refusalSchema(array $job): array
    {
        foreach ($this->arrayAt($this->arrayAt($job, 'report'), 'oneOf') as $schema) {
            if (\is_array($schema) && \is_array($schema['properties'] ?? null) && isset($schema['properties']['error'])) {
                return $schema['properties'];
            }
        }
        self::fail('no report says why a file was refused');
    }

    /**
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    private function arrayAt(array $schema, string $key): array
    {
        $value = $schema[$key] ?? null;
        self::assertIsArray($value, "$key is an array");

        return $value;
    }

    /** @return array<mixed> the schema of a JSON answer */
    private function answered(mixed $response): array
    {
        self::assertInstanceOf(Response::class, $response);
        $media = $response->getContent()['application/json'] ?? null;
        self::assertInstanceOf(MediaType::class, $media);

        return (array) $media->getSchema();
    }

    public function testAPreviewIsDescribedAsWhatItIsAndAnswersTheFiguresAlone(): void
    {
        self::bootKernel();
        $paths = static::getContainer()->get(OpenApiFactoryInterface::class)()->getPaths();

        foreach (['/invoices/preview', '/invoices/{invoiceId}/preview', '/quotes/preview', '/quotes/{quoteId}/preview', '/delivery-notes/preview', '/delivery-notes/{deliveryNoteId}/preview'] as $path) {
            $operation = $paths->getPath('/api/companies/{companyId}'.$path)?->getPost();
            self::assertNotNull($operation, $path);
            self::assertStringContainsString('kept nowhere', (string) $operation->getSummary(), $path);
            $ok = ($operation->getResponses() ?? [])['200'] ?? null;
            self::assertInstanceOf(Response::class, $ok, $path);
            $media = $ok->getContent()?->getArrayCopy()['application/json'] ?? null;
            self::assertInstanceOf(MediaType::class, $media, $path);
            $schema = json_encode($media->getSchema()?->getArrayCopy(), \JSON_THROW_ON_ERROR);
            self::assertStringContainsString('DocumentPreview', $schema, $path);
        }
    }

    /** @return list<string> */
    private function required(mixed $schema): array
    {
        $array = $schema instanceof \ArrayObject ? $schema->getArrayCopy() : $schema;
        self::assertIsArray($array);
        $required = $array['required'] ?? [];
        self::assertIsArray($required);
        $names = [];
        foreach ($required as $name) {
            self::assertIsString($name);
            $names[] = $name;
        }

        return $names;
    }

    /**
     * A code written out, a constant, or what the line's `// error-codes:` comment names (scripts/gates/error-codes.sh holds
     * every code made at run time to one): a constant, or a class whose constants are the codes.
     *
     * @return list<string>
     */
    private static function codesTheIdentityContextAnswers(): array
    {
        $root = \dirname(__DIR__, 2).'/src/Identity';
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $files[$file->getBasename('.php')] = 'App\\Identity\\'.str_replace('/', '\\', substr($file->getPathname(), \strlen($root) + 1, -4));
            }
        }
        $codes = [];
        foreach ($files as $name => $class) {
            $source = (string) file_get_contents($root.'/'.str_replace('\\', '/', substr($class, \strlen('App\\Identity\\'))).'.php');
            preg_match_all("/JsonResponse\\(\\[\\s*'error' => '(\\w+)'/", $source, $written);
            preg_match_all("/JsonResponse\\(\\[\\s*'error' => (\\w+::\\w+)\\]/", $source, $constants);
            preg_match_all('/\/\/ error-codes: (.+)/', $source, $made);
            $codes = [...$codes, ...$written[1]];
            foreach ([...$constants[1], ...explode(' ', trim(implode(' ', $made[1])))] as $token) {
                if ('' === $token) {
                    continue;
                }
                $parts = explode('::', $token);
                $constant = $parts[1] ?? null;
                $holder = 'self' === $parts[0] ? $class : $files[$parts[0]] ?? null;
                self::assertNotNull($holder, "$name names $token, a class of another context: read it here too");
                self::assertTrue(class_exists($holder));
                $values = new \ReflectionClass($holder)->getConstants();
                $codes = [...$codes, ...array_values(null === $constant ? $values : [$values[$constant]])];
            }
        }
        $codes = array_values(array_unique(array_filter($codes, is_string(...))));
        sort($codes);

        return $codes;
    }
}
