<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\LocationAccess;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\RouteRecords;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A subscription made from a quotation or a sales order (Doc 20 Phase I2b,
 * section 20.34): a quotation once sent - sent, expired or accepted - or a
 * confirmed order, as SalesDocumentRules offers it (create_subscription).
 * Its form starts from the document's customer, location, reference,
 * salesperson and team, and the quantities of its items; saved, the
 * subscription keeps where it came from - a quotation becomes Converted, as
 * a conversion makes it; an order makes as many as it needs and stays as it
 * is. Each page links to the other.
 */
class CustomerSubscriptionSources
{
    /** What a subscription is made from. */
    public const TYPES = [DocumentType::Quotation, DocumentType::SalesOrder];

    public function __construct(
        protected SalesDocumentRepository $documents,
        protected CustomerSubscriptionRepository $subscriptions,
        protected SalesDocumentRules $rules,
        protected WorkspaceAccess $access,
        protected BusinessCalendar $calendar,
        protected LocationAccess $locations,
    ) {}

    /** A subscription's customer as a new one's is checked: a customer, active, not merged into another - else null. */
    public function customer(?Contact $contact): ?array
    {
        return $contact !== null && $contact->isCustomer() && $contact->is_active && ! $contact->isMerged() ? ['id' => $contact->id, 'name' => $contact->name] : null;
    }

    /**
     * What a new subscription's form starts from, opened from document $id's
     * page - none, unless a subscription may be made from it by the user:
     * its customer (if a subscription may be theirs), its location (if the
     * user may use it), reference, salesperson and team, its currency, and
     * how much of each item it holds.
     */
    public function prefill(Workspace $workspace, int $id): ?array
    {
        $document = $this->documents->findOfTypes($workspace, self::TYPES, $id);

        if ($document === null || ! $this->sees($document) || ! $this->offers($workspace, $document)) {
            return null;
        }

        $items = [];

        foreach ($document->lines->whereNotNull('item_id') as $line) {
            /** @var SalesDocumentLine $line */
            $items[$line->item_id] = bcadd($items[$line->item_id] ?? '0', (string) $line->quantity, 3);
        }

        return [
            ...$this->link($document),
            'currency'           => $document->currency,
            'customer'           => $this->customer($document->contact),
            'location_id'        => $document->location_id !== null && $this->access->usesLocation($document->location_id) ? $document->location_id : null,
            'customer_reference' => $document->customer_reference,
            'salesperson_id'     => $document->salesperson_id,
            'sales_team_id'      => $document->sales_team_id,
            'items'              => array_map(fn (int $item, string $quantity) => ['item_id' => $item, 'quantity' => $quantity], array_keys($items), array_values($items)),
        ];
    }

    /**
     * Document $id, for a new subscription for customer $contactId - or why
     * not: one of the business's the user may see, offering it, and theirs.
     */
    public function check(Workspace $workspace, int $id, int $contactId): SalesDocument
    {
        $document = $this->documents->findOfTypes($workspace, self::TYPES, $id);

        if ($document === null || ! $this->sees($document)) {
            throw ValidationException::withMessages(['source_document_id' => 'Choose one of your quotations or sales orders.']);
        }

        if (! $this->offers($workspace, $document)) {
            throw ValidationException::withMessages(['source_document_id' => ucfirst($this->describe($document)).' cannot become a subscription: a quotation does once sent, until it is converted, rejected or cancelled; a sales order once confirmed.']);
        }

        if ($document->contact_id !== $contactId) {
            throw ValidationException::withMessages(['contact_id' => "A subscription made from {$this->describe($document)} is for its customer".($document->contact ? ", {$document->contact->name}" : '').'.']);
        }

        return $document;
    }

    /** Inside the subscription's save: a quotation becomes Converted, as a conversion makes it; an order stays as it is. */
    public function made(SalesDocument $document, User $user): void
    {
        if ($document->type === DocumentType::Quotation) {
            $this->documents->update($document, ['status' => SalesDocumentStatus::Converted, 'updated_by' => $user->id]);
        }
    }

    /** "quotation QUO-00001", "sales order SO-00002". */
    public function describe(SalesDocument $document): string
    {
        return strtolower($document->type->label()).' '.($document->number ?? '(draft)');
    }

    /** The document a subscription's page names, for whoever may see that kind - else null. */
    public function shownSource(CustomerSubscription $subscription): ?array
    {
        $document = $subscription->sourceDocument;

        return $document !== null && $this->sees($document) ? [...$this->link($document), 'currency' => $document->currency] : null;
    }

    /**
     * The subscriptions made from $document, for its page: for whoever may
     * view subscriptions while Subscriptions is on or has records, at their
     * locations, the first first. None for another kind.
     *
     * @return list<array{id: int, number: string}>
     */
    public function shownFor(SalesDocument $document): array
    {
        $workspace = app(Request::class)->attributes->get('workspace');

        if (! in_array($document->type, self::TYPES, true) || ! $workspace instanceof Workspace || ! $this->access->can('subscriptions.subscriptions.view')) {
            return [];
        }

        $apps = WorkspaceApps::for($workspace);

        if (! $apps->has('subscriptions') && ! $apps->hasHistory('subscriptions')) {
            return [];
        }

        return $this->subscriptions->madeFrom($workspace, $document->id, $this->access->locations())
            ->map(fn (CustomerSubscription $subscription) => ['id' => $subscription->id, 'number' => $subscription->number])->all();
    }

    private function offers(Workspace $workspace, SalesDocument $document): bool
    {
        return $this->rules->allows($document, 'create_subscription', $this->calendar->today($workspace)->toDateString());
    }

    /** Whether the signed-in user may open its page: view its kind, at their locations (LocationAccess). */
    private function sees(SalesDocument $document): bool
    {
        $workspace = app(Request::class)->attributes->get('workspace');

        return $workspace instanceof Workspace && $this->access->can("{$document->type->permissionGroup()}.view")
            && $this->locations->reaches($workspace, RouteRecords::SALES_DOCUMENT, $document->id);
    }

    /** As a document's page links to another. */
    private function link(SalesDocument $document): array
    {
        return ['id' => $document->id, 'kind' => $document->type->kind(), 'label' => $document->type->label(), 'number' => $document->number];
    }
}
