<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\DocumentTotals;
use App\Fiscal\Domain\Calculation\LineTotals;
use App\Fiscal\Domain\Calculation\TaxTotal;
use App\Fiscal\Infrastructure\ApiPlatform\Output\DocumentPreview;
use App\Module\DeliveryNotes\Application\DeliveryNoteInput;
use App\Module\DeliveryNotes\Application\DeliveryNoteLineInput;
use App\Module\DeliveryNotes\Application\Invoicing\CarryingInvoice;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLineTax;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\CancelDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\CreateDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\DeliverDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\DuplicateDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\PreviewDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\ReceiveDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\ReviseDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\ValidateAndDeliverDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor\ValidateDeliveryNoteProcessor;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Provider\DeliveryNoteCollectionProvider;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Provider\DeliveryNoteItemProvider;
use App\Shared\Application\ListLimits;
use App\Shared\Application\Receivers\ReceiverChoice;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Shared\Infrastructure\Validation\Day;
use App\Shared\Infrastructure\Validation\Identifier;
use App\Shared\Infrastructure\Validation\ListLimit;
use App\Tenancy\Infrastructure\ApiPlatform\Security\ShortSaleConsents;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A company's delivery notes (docs/SPEC.md § 4 delivery_note). Read with delivery_note.read, drafted and revised with
 * delivery_note.write; a note that is no longer a draft answers 409 to a revision. The shape is checked here, the
 * company's customers, products, units and taxes by the use case. The figures are worked out on every read and never
 * written: amounts are decimal strings at the currency's scale, quantities with three decimals, prices with four.
 */
#[ApiResource(
    shortName: 'DeliveryNote',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/delivery-notes',
            provider: DeliveryNoteCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
            // One page at a time, with its total, which only JSON-LD carries.
            outputFormats: ['jsonld' => ['application/ld+json']],
            parameters: [
                'q' => new QueryParameter(schema: ['type' => 'string', 'maxLength' => 100], description: 'Words found in the number, the customer\'s reference, the customer as the note recorded them or who received the goods, whatever their case and accents; under three characters, the exact number only. A draft carries no number and no recorded customer: narrow it with customerId.'),
                'status[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['draft', 'validated', 'delivered', 'cancelled', 'invoiced']]], description: 'Several statuses, OR\'d: `status[]=draft&status[]=delivered`; a single `status=draft` is the same filter with one value.', constraints: []),
                'customerId[]' => new QueryParameter(schema: ['type' => 'array', 'items' => self::ID], description: 'Several customers, OR\'d; a single `customerId=…` still works.', constraints: []),
                'issueDate[from]' => new QueryParameter(schema: self::DAY, description: 'Issued on or after this day. A draft has no issue day, so it is left out by any end.'),
                'issueDate[to]' => new QueryParameter(schema: self::DAY, description: 'Issued on or before this day.'),
                'deliveryDate[from]' => new QueryParameter(schema: self::DAY, description: 'To be delivered, or delivered, on or after this day.'),
                'deliveryDate[to]' => new QueryParameter(schema: self::DAY, description: 'To be delivered, or delivered, on or before this day.'),
                'order[number]' => new QueryParameter(schema: self::DIRECTION, description: 'Drafts carry no number and come last whichever the direction.'),
                'order[customer]' => new QueryParameter(schema: self::DIRECTION, description: 'By the customer\'s current name.'),
                'order[issueDate]' => new QueryParameter(schema: self::DIRECTION),
                'order[deliveryDate]' => new QueryParameter(schema: self::DIRECTION),
                'order[status]' => new QueryParameter(schema: self::DIRECTION),
            ],
        ),
        new Get(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}',
            provider: DeliveryNoteItemProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes',
            processor: CreateDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}',
            processor: ReviseDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/preview',
            openapi: new OpenApiOperation(summary: 'What a new delivery note with this body would come to, kept nowhere.', description: 'Takes the body a save takes and answers what saving it would come to, through the calculator every document shares: each line, then the totals. Nothing is written. Asks delivery_note.write, as saving does; refused as saving is, with the field named (422).'),
            status: 200,
            processor: PreviewDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            output: DocumentPreview::class,
            normalizationContext: ['groups' => [DocumentPreview::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/preview',
            openapi: new OpenApiOperation(summary: 'What this draft delivery note would come to with this body, kept nowhere.', description: 'Takes the body a save takes and answers what saving it would come to, through the calculator every document shares: each line, then the totals. Nothing is written. Asks delivery_note.write, as saving does; refused as saving is, with the field named (422), and 409 once the note is no longer a draft.'),
            status: 200,
            processor: PreviewDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            output: DocumentPreview::class,
            normalizationContext: ['groups' => [DocumentPreview::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/validate',
            status: 200,
            processor: ValidateDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            input: false,
            parameters: [ShortSaleConsents::QUERY => new QueryParameter(schema: ['type' => 'string', 'enum' => [ShortSaleConsents::CONFIRMED]], description: ShortSaleConsents::DESCRIPTION)],
            normalizationContext: self::NORMALIZATION,
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/deliver',
            status: 200,
            processor: DeliverDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::DELIVER]],
            validationContext: ['groups' => [self::DELIVER]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/validate-and-deliver',
            status: 200,
            processor: ValidateAndDeliverDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            parameters: [ShortSaleConsents::QUERY => new QueryParameter(schema: ['type' => 'string', 'enum' => [ShortSaleConsents::CONFIRMED]], description: ShortSaleConsents::DESCRIPTION)],
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::RECEIVE]],
            validationContext: ['groups' => [self::RECEIVE]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/receiver',
            openapi: new OpenApiOperation(summary: 'Puts right who received a numbered note\'s goods, or names nobody.', description: 'Takes `receivedBy` as a save does and records it on a validated, delivered or invoiced note, whose stored print is kept as issued: a copy printed on request says who received. Asks delivery_note.write. Audited by the field it changed, never the name. 409 on a draft, which a save names, or a cancelled note; 422 naming `receivedBy` as a delivery refuses it.'),
            status: 200,
            processor: ReceiveDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::RECEIVE]],
            validationContext: ['groups' => [self::RECEIVE]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/duplicate',
            openapi: new OpenApiOperation(summary: 'Copies a delivery note, whatever its state, into a new draft and answers the copy.', description: 'Asks delivery_note.write. The copy carries what was typed: the customer (the one kept, for a customer merged away), the establishment, the delivery address, the reference, the remarks, the notes and every line as stated, its price and taxes. What validating, delivering or invoicing gave the original is not copied: its number, its days, who received, a line\'s lot, the quote or invoice it came from, so the copy is a note of its own, invoiced as any other. Checked as a save is: a customer, a product, a unit or a tax switched off since is refused (422, the line named). Audited as a creation naming the note copied.'),
            processor: DuplicateDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            input: false,
            normalizationContext: self::NORMALIZATION,
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/cancel',
            status: 200,
            processor: CancelDeliveryNoteProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            input: false,
            normalizationContext: self::NORMALIZATION,
        ),
    ],
)]
final class DeliveryNoteResource
{
    public const string READ = 'delivery_note:read';
    public const string WRITE = 'delivery_note:write';
    public const string DELIVER = 'delivery_note:deliver';
    /** Who received, alone: sent to validate and deliver, and to put it right once numbered. */
    public const string RECEIVE = 'delivery_note:receive';
    /** A day and a time to the minute on the company's clock, as a person writes when the goods arrived. */
    public const string LOCAL_MOMENT = 'Y-m-d\\TH:i';
    /** Nulls are answered: a draft's absent number and a line without a product read alike; no identifiers read `{}`. */
    public const array NORMALIZATION = ['groups' => [self::READ], AbstractObjectNormalizer::SKIP_NULL_VALUES => false, AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true];
    private const array TEXT_OR_NULL = ['type' => ['string', 'null']];
    private const array RECEIVER_GROUPS = [self::WRITE, self::DELIVER, self::RECEIVE];
    private const array ID = ['type' => 'string', 'format' => 'uuid'];
    private const array DAY = ['type' => 'string', 'format' => 'date'];
    /** Which way one of the list's sorts reads. */
    private const array DIRECTION = ['type' => 'string', 'enum' => ['asc', 'desc']];

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    /** The version read; a revision sends back the one it was opened at, and one saved since answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    /** The number validation gives the note; null while it is a draft. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $number = null;

    #[ApiProperty(writable: false, schema: ['type' => 'string', 'enum' => ['draft', 'validated', 'delivered', 'cancelled', 'invoiced']])]
    #[Groups([self::READ])]
    public string $status = 'draft';

    /** The issued invoice the note is on; null until one is (POST .../invoices/from-delivery-notes, then issuing), and again once it is credited whole. */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null'], 'format' => 'uuid'])]
    #[Groups([self::READ])]
    public ?string $invoicedByInvoiceId = null;

    /**
     * The invoices taking some of the note's lines, drafts included, the oldest first: where the note links to. One
     * cancelled takes nothing, one credited whole only what came back into stock.
     *
     * @var list<array{invoiceId: string, number: string|null, status: string}>
     */
    #[ApiProperty(writable: false, schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['invoiceId', 'number', 'status'],
            'properties' => [
                'invoiceId' => self::ID,
                'number' => self::TEXT_OR_NULL,
                'status' => ['type' => 'string', 'enum' => ['draft', 'issued', 'partially_paid', 'paid']],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $invoices = [];

    /**
     * The accepted quote the note delivers (POST .../quotes/{quoteId}/delivery-notes), where it links to; null for a note
     * of no quote, or for whoever may not open quotes.
     *
     * @var array{quoteId: string, number: string|null}|null
     */
    #[ApiProperty(writable: false, schema: [
        'type' => ['object', 'null'],
        'required' => ['quoteId', 'number'],
        'properties' => ['quoteId' => self::ID, 'number' => self::TEXT_OR_NULL],
    ])]
    #[Groups([self::READ])]
    public ?array $quote = null;

    /**
     * The issued invoice whose goods the note hands over (POST .../invoices/{invoiceId}/deliveries), where it links to;
     * null for a note of no invoice, or for whoever may not open invoices.
     *
     * @var array{invoiceId: string, number: string|null}|null
     */
    #[ApiProperty(writable: false, schema: [
        'type' => ['object', 'null'],
        'required' => ['invoiceId', 'number'],
        'properties' => ['invoiceId' => self::ID, 'number' => self::TEXT_OR_NULL],
    ])]
    #[Groups([self::READ])]
    public ?array $invoice = null;

    /** One of the company's active customers (GET .../delivery-note-options). */
    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public string $customerId = '';

    /**
     * Who the note is for, in the customer's current words, so a form that opens one need not be handed the company's
     * whole book of customers to say who (docs/SPEC.md § 7, 2026-09-17, ruling 3).
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $customerName = '';

    /** One of the company's establishments; left out, the default one. */
    #[Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $establishmentId = null;

    /**
     * What the customer was called, where it was billed and its tax regime, the day the note was validated; null before.
     *
     * @var array<string, mixed>|null
     */
    #[ApiProperty(writable: false, schema: [
        'type' => ['object', 'null'],
        'required' => ['number', 'kind', 'name', 'legalName', 'identifiers', 'billingAddress', 'taxRegimeCode', 'taxMentionKey'],
        'properties' => [
            'number' => ['type' => 'string'],
            'kind' => ['type' => 'string', 'enum' => ['company', 'individual']],
            'name' => ['type' => 'string'],
            'legalName' => self::TEXT_OR_NULL,
            'identifiers' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'billingAddress' => [
                'type' => 'object',
                'required' => ['line1', 'line2', 'postalCode', 'city', 'countryCode'],
                'properties' => ['line1' => self::TEXT_OR_NULL, 'line2' => self::TEXT_OR_NULL, 'postalCode' => self::TEXT_OR_NULL, 'city' => self::TEXT_OR_NULL, 'countryCode' => self::TEXT_OR_NULL],
            ],
            'taxRegimeCode' => ['type' => 'string'],
            'taxMentionKey' => self::TEXT_OR_NULL,
        ],
    ])]
    #[Groups([self::READ])]
    public ?array $customerSnapshot = null;

    /**
     * When the goods arrived, YYYY-MM-DDTHH:MM in the company's time zone, from its issue day to now; left out, now.
     * Sent to deliver: the company's own clock, so a screen anywhere writes the time the paper says.
     */
    #[ApiProperty(readable: false, schema: ['type' => ['string', 'null'], 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}$'])]
    #[Assert\DateTime(format: self::LOCAL_MOMENT, groups: [self::DELIVER])]
    #[Groups([self::DELIVER])]
    public ?string $delivered = null;

    /**
     * Who received the goods, as the note copied them: `{name, contactId}`, contactId the customer's contact named or
     * null for a name typed; null while nobody is named. Sent to a save, to deliver, to validate and deliver, and to
     * POST .../receiver: `{contactId}` names one of the customer's contacts, whose name is copied as it reads now;
     * `{name, addToContacts}` a name typed, added to the customer's contacts when asked; null, nobody. Sent back as
     * read, the receiver is kept as it was copied. Refused naming `receivedBy`: `unknown_choice`, `invalid_text`,
     * `contacts_not_writable` for a name to add asked without customer.write, `receiver_off` where the customer's notes
     * name nobody, `receiver_required` at a delivery naming nobody where they
     * must name someone.
     *
     * @var array<string, mixed>|null
     */
    #[ApiProperty(schema: [
        'type' => ['object', 'null'],
        'properties' => [
            'contactId' => ['type' => ['string', 'null'], 'format' => 'uuid'],
            'name' => ['type' => ['string', 'null'], 'maxLength' => Receiver::NAME_MAX],
            'addToContacts' => ['type' => 'boolean', 'writeOnly' => true, 'description' => 'Adds the name typed to the customer\'s contacts as it is recorded; asked without customer.write, refused as `contacts_not_writable`.'],
        ],
    ])]
    #[Assert\Collection(fields: [
        'contactId' => new Assert\Optional([new Assert\Type('string', groups: self::RECEIVER_GROUPS)], groups: self::RECEIVER_GROUPS),
        'name' => new Assert\Optional([new Assert\Type('string', groups: self::RECEIVER_GROUPS)], groups: self::RECEIVER_GROUPS),
        'addToContacts' => new Assert\Optional([new Assert\Type('bool', groups: self::RECEIVER_GROUPS)], groups: self::RECEIVER_GROUPS),
    ], groups: self::RECEIVER_GROUPS)]
    // count: an object of three named keys, held by its Assert\Collection, never a list
    #[Groups([self::READ, self::WRITE, self::DELIVER, self::RECEIVE])]
    public ?array $receivedBy = null;

    /**
     * Whether the customer's notes name who received: `off`, `optional` or `required` (the setting
     * delivery_note.receiver); null on a page of the list, which does not read it.
     */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null'], 'enum' => ['off', 'optional', 'required', null]])]
    #[Groups([self::READ])]
    public ?string $receiverRule = null;

    /** The day validation numbered the note, in the company's time zone; null while it is a draft. */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    #[Groups([self::READ])]
    public ?string $issueDate = null;

    /** The day the goods are expected, YYYY-MM-DD; once delivered, the company's day they arrived. */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    #[Day(groups: [self::WRITE], payload: ['reason' => 'not_a_date'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $deliveryDate = null;

    /** The moment the goods arrived, ISO 8601 in UTC; null until the note is delivered, or invoiced after it was. */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null'], 'format' => 'date-time'])]
    #[Groups([self::READ])]
    public ?string $deliveredAt = null;

    #[Assert\Length(max: 200, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 200]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $deliveryAddressLine1 = null;

    #[Assert\Length(max: 200, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 200]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $deliveryAddressLine2 = null;

    #[Assert\Length(max: 20, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 20]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $deliveryPostalCode = null;

    #[Assert\Length(max: 120, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 120]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $deliveryCity = null;

    #[Assert\Country(groups: [self::WRITE], payload: ['reason' => 'invalid_country'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $deliveryCountryCode = null;

    /** The customer's own reference for the order, such as a purchase order number. */
    #[Assert\Length(max: DeliveryNoteHeader::REFERENCE_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => DeliveryNoteHeader::REFERENCE_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $customerReference = null;

    /** Printed on the note. */
    #[Assert\Length(max: DeliveryNoteHeader::TEXT_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => DeliveryNoteHeader::TEXT_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $remarksPrinted = null;

    /** Kept inside the company, never printed. */
    #[Assert\Length(max: DeliveryNoteHeader::TEXT_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => DeliveryNoteHeader::TEXT_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $notesInternal = null;

    /**
     * The lines, in order. A line naming a product may leave out its description, unit, price and taxes (null), which
     * then come from the product; a line of a product tracked by lot or serial may name the one handed over, which
     * validation takes out of stock (docs/SPEC.md § 7, 2026-09-24 12:40 row 5); `net` is answered, never read.
     *
     * @var list<array<string, mixed>>
     */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['quantity'],
            'properties' => [
                'productId' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                'productReference' => ['type' => ['string', 'null'], 'description' => 'The product as it reads today, so a form shows the line without the catalogue. Read only.'],
                'productName' => ['type' => ['string', 'null'], 'description' => 'The product as it reads today. Read only.'],
                'productTracking' => ['type' => ['string', 'null'], 'enum' => ['none', 'lot', 'serial', null], 'description' => 'How the product\'s stock is told apart today, so a form knows whether the line names a lot. Read only.'],
                'description' => ['type' => ['string', 'null'], 'maxLength' => DeliveryNoteLineDetails::DESCRIPTION_MAX],
                'quantity' => ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]{0,10})(\.[0-9]{1,3})?$', 'example' => '2.5'],
                'unitId' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                'unitPriceNet' => ['type' => ['string', 'null'], 'pattern' => '^(0|[1-9][0-9]{0,9})(\.[0-9]{1,4})?$', 'example' => '1250.5000'],
                'taxComponentIds' => ['type' => ['array', 'null'], 'items' => self::ID],
                'lotCode' => ['type' => ['string', 'null'], 'maxLength' => DeliveryNoteLineDetails::LOT_CODE_MAX, 'description' => 'The lot or serial handed over, for a product tracked by one.'],
                'sourceQuoteLineId' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'The accepted quote\'s line the line delivers, whose product, unit, price and taxes it keeps; sent back as read when the note is revised.'],
                'sourceInvoiceLineId' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'The issued invoice\'s line whose goods the line hands over, which that invoice billed and took out of stock: the line moves no stock and is never invoiced; sent back as read when the note is revised.'],
                'discountRate' => ['type' => ['string', 'null'], 'readOnly' => true, 'description' => 'The discount its quote\'s or its invoice\'s line gives, as a rate, which `net` counts; null when that is an amount or none. A note gives no discount of its own.'],
                'discountAmount' => ['type' => ['string', 'null'], 'readOnly' => true, 'description' => 'This line\'s part, by quantity, of the amount its quote\'s or its invoice\'s line takes off, which `net` counts; null when that is a rate or none.'],
                'net' => ['type' => 'string', 'readOnly' => true],
            ],
        ],
    ])]
    #[Assert\Type('list', groups: [self::WRITE])]
    #[Assert\All([new Assert\Collection(fields: [
        'productId' => new Assert\Optional([new Assert\Type('string', groups: [self::WRITE]), new Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])], groups: [self::WRITE]),
        'description' => new Assert\Optional([new Assert\Type('string', groups: [self::WRITE]), new Assert\Length(max: DeliveryNoteLineDetails::DESCRIPTION_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => DeliveryNoteLineDetails::DESCRIPTION_MAX]])], groups: [self::WRITE]),
        'quantity' => new Assert\Required([new Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required']), new Assert\Type('string', groups: [self::WRITE])], groups: [self::WRITE]),
        'unitId' => new Assert\Optional([new Assert\Type('string', groups: [self::WRITE]), new Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])], groups: [self::WRITE]),
        'unitPriceNet' => new Assert\Optional([new Assert\Type('string', groups: [self::WRITE])], groups: [self::WRITE]),
        'taxComponentIds' => new Assert\Optional([
            new Assert\Type('list', groups: [self::WRITE]),
            new Assert\All([new Assert\Type('string', groups: [self::WRITE]), new Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'], nullable: false)], groups: [self::WRITE]),
        ], groups: [self::WRITE]),
        'lotCode' => new Assert\Optional([new Assert\Type('string', groups: [self::WRITE])], groups: [self::WRITE]),
        'sourceQuoteLineId' => new Assert\Optional([new Assert\Type('string', groups: [self::WRITE]), new Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])], groups: [self::WRITE]),
        'sourceInvoiceLineId' => new Assert\Optional([new Assert\Type('string', groups: [self::WRITE]), new Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])], groups: [self::WRITE]),
    ], allowExtraFields: true, groups: [self::WRITE])], groups: [self::WRITE])]
    #[ListLimit(ListLimits::DOCUMENT_LINES, groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public array $lines = [];

    /** What its prices were typed on, chosen by the company as it was made: a unit price and a discount amount are read on it. */
    #[ApiProperty(writable: false, required: true, schema: ['type' => 'string', 'enum' => ['exclusive', 'inclusive'], 'readOnly' => true])]
    #[Groups([self::READ])]
    public string $taxBasis = 'exclusive';

    /** The lines' net amounts added up. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $subtotalNet = '0';

    /** @var list<array{code: string, rate: string, base: string, amount: string}> each line tax over the lines carrying it */
    #[ApiProperty(writable: false, schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['code', 'rate', 'base', 'amount'],
            'properties' => ['code' => ['type' => 'string'], 'rate' => ['type' => 'string'], 'base' => ['type' => 'string'], 'amount' => ['type' => 'string']],
        ],
    ])]
    #[Groups([self::READ])]
    public array $taxes = [];

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $totalTax = '0';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $total = '0';

    /**
     * Whether a draft offers its cancel beside its delete, as the company chose (document.drafts_offer_cancel): false
     * only for a draft nothing names where the company offers the cancel once a delete would be refused. True on what
     * is no draft, whose cancel this does not decide, and by default, so an answer never hides an action.
     */
    #[ApiProperty(writable: false, required: true)]
    #[Groups([self::READ])]
    public bool $offersCancel = true;

    /**
     * @param list<CarryingInvoice>                              $invoices
     * @param array<string, array{?string, ?string}>             $discounts the rate or the amount by line id
     * @param array{quoteId: string, number: string|null}|null   $quote
     * @param array{invoiceId: string, number: string|null}|null $invoice
     */
    public static function of(DeliveryNote $note, DocumentTotals $totals, array $invoices = [], ?array $quote = null, ?array $invoice = null, ?ReceiverRule $receiverRule = null, array $discounts = []): self
    {
        $header = $note->getHeader();
        $resource = new self();
        $resource->id = $note->getId()->toRfc4122();
        $resource->version = $note->getVersion();
        $resource->number = $note->getNumber();
        $resource->status = $note->getStatus()->value;
        $resource->invoicedByInvoiceId = $note->getInvoicedByInvoiceId()?->toRfc4122();
        $resource->invoices = \array_map(static fn (CarryingInvoice $invoice): array => ['invoiceId' => $invoice->id->toRfc4122(), 'number' => $invoice->number, 'status' => $invoice->status], $invoices);
        $resource->quote = $quote;
        $resource->invoice = $invoice;
        $resource->customerId = $note->getCustomer()->getId()->toRfc4122();
        $resource->customerName = $note->getCustomer()->standingFor()->getProfile()->name;
        $resource->establishmentId = $note->getEstablishment()->getId()->toRfc4122();
        $snapshot = $note->getCustomerSnapshot();
        $resource->customerSnapshot = null === $snapshot ? null : ['identifiers' => new \ArrayObject($snapshot->identifiers)] + $snapshot->toArray();
        $resource->issueDate = $note->getIssueDate()?->format('Y-m-d');
        $resource->deliveryDate = $header->deliveryDate?->format('Y-m-d');
        $resource->deliveredAt = $note->getDeliveredAt()?->format(\DATE_ATOM);
        [$resource->deliveryAddressLine1, $resource->deliveryAddressLine2, $resource->deliveryPostalCode, $resource->deliveryCity, $resource->deliveryCountryCode] = $header->deliveryAddress->parts();
        $resource->customerReference = $header->customerReference;
        $resource->remarksPrinted = $header->remarksPrinted;
        $resource->notesInternal = $header->notesInternal;
        $resource->receivedBy = null === $header->receivedBy ? null : ['name' => $header->receivedBy->name, 'contactId' => $header->receivedBy->contactId?->toRfc4122()];
        $resource->receiverRule = $receiverRule?->value;
        $resource->lines = \array_map(static fn (DeliveryNoteLine $line, LineTotals $figures): array => [
            'productId' => $line->getProduct()?->getId()->toRfc4122(),
            'productReference' => $line->getProduct()?->getReference(),
            'productName' => $line->getProduct()?->getDetails()->name,
            'productTracking' => $line->getProduct()?->getTracking()->value,
            'description' => $line->getDescription(),
            'quantity' => $line->getQuantity(),
            'unitId' => $line->getUnit()->getId()->toRfc4122(),
            'unitPriceNet' => $line->getUnitPriceNet(),
            'taxComponentIds' => \array_map(static fn (DeliveryNoteLineTax $tax): string => $tax->getTaxComponent()->getId()->toRfc4122(), $line->getTaxes()),
            'lotCode' => $line->getLotCode(),
            'sourceQuoteLineId' => $line->getSourceQuoteLineId()?->toRfc4122(),
            'sourceInvoiceLineId' => $line->getSourceInvoiceLineId()?->toRfc4122(),
            'discountRate' => $discounts[$line->getId()->toRfc4122()][0] ?? null,
            'discountAmount' => $discounts[$line->getId()->toRfc4122()][1] ?? null,
            'net' => $figures->net,
        ], $note->getLines(), $totals->lines);
        $resource->taxBasis = $note->getTaxBasis()->value;
        $resource->subtotalNet = $totals->subtotalNet;
        $resource->taxes = \array_map(static fn (TaxTotal $tax): array => [
            'code' => $tax->code,
            'rate' => Decimal::format(Decimal::of($tax->rate->percentage()), 3),
            'base' => $tax->base,
            'amount' => $tax->amount,
        ], $totals->taxes);
        $resource->totalTax = $totals->totalTax;
        $resource->total = $totals->total;

        return $resource;
    }

    /** @throws InvalidDeliveryNote */
    public function input(bool $mayAddContacts): DeliveryNoteInput
    {
        $lines = [];
        foreach ($this->lines as $line) {
            $taxIds = $line['taxComponentIds'] ?? null;
            $lines[] = new DeliveryNoteLineInput(
                self::uuid(self::text($line, 'productId')),
                self::text($line, 'description'),
                self::text($line, 'quantity') ?? '',
                self::uuid(self::text($line, 'unitId')),
                self::text($line, 'unitPriceNet'),
                \is_array($taxIds) ? array_values(\array_map(static fn (mixed $id): Uuid => Uuid::fromString(\is_string($id) ? $id : ''), $taxIds)) : null,
                self::text($line, 'lotCode'),
                self::uuid(self::text($line, 'sourceQuoteLineId')),
                self::uuid(self::text($line, 'sourceInvoiceLineId')),
            );
        }

        return new DeliveryNoteInput(
            Uuid::fromString($this->customerId),
            self::uuid($this->establishmentId),
            new DeliveryNoteHeader(
                null === $this->deliveryDate ? null : new \DateTimeImmutable($this->deliveryDate, new \DateTimeZone('UTC')),
                new PostalAddress($this->deliveryAddressLine1, $this->deliveryAddressLine2, $this->deliveryPostalCode, $this->deliveryCity, $this->deliveryCountryCode),
                $this->customerReference,
                $this->remarksPrinted,
                $this->notesInternal,
            ),
            $lines,
            $this->receiverChoice($mayAddContacts),
        );
    }

    /** Who the request named as receiver, added to the contacts only by someone who may change customers; null for nobody. */
    public function receiverChoice(bool $mayAddContacts): ?ReceiverChoice
    {
        if (null === $this->receivedBy) {
            return null;
        }
        $contactId = $this->receivedBy['contactId'] ?? null;
        $name = $this->receivedBy['name'] ?? null;

        return new ReceiverChoice(\is_string($contactId) ? $contactId : null, \is_string($name) ? $name : null, true === ($this->receivedBy['addToContacts'] ?? false), $mayAddContacts);
    }

    /** @param array<string, mixed> $line */
    private static function text(array $line, string $key): ?string
    {
        $value = $line[$key] ?? null;

        return \is_string($value) ? $value : null;
    }

    private static function uuid(?string $id): ?Uuid
    {
        return null === $id ? null : Uuid::fromString($id);
    }
}
