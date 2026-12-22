<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\FeedbackRequest;
use App\Models\User\SalesDelivery;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\FeedbackSubjectRepository;
use App\Services\Documents\DocumentFormat;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase I1a: what a contact is asked for feedback about (21.29) - one
 * of their sales or online orders, a delivery or shipment that reached them,
 * a product or a service they bought, a subscription, or the business in
 * general. Each is offered while its app is on, to those who may see such
 * records, at the locations they may use. A request keeps its name as it is
 * then: "Invoice INV-00012 of 3 Dec 2026".
 *
 * Phase I2a: a journey asks about what entered its contact, with no one
 * signed in - whatever its location.
 */
class FeedbackSubjects
{
    /** The business in general: no record. */
    private const NONE = ['type' => null, 'id' => null, 'label' => null, 'date' => null, 'location_id' => null];

    /** Each record's app, and the permission seeing it takes. */
    private const NEEDS = [
        'invoice'      => ['sales', 'sales.invoices.view'],
        'online_order' => ['ecommerce', 'ecommerce.orders.view'],
        'delivery'     => ['sales', 'sales.deliveries.view'],
        'shipment'     => ['ecommerce', 'ecommerce.orders.view'],
        'item'         => ['sales', 'items.view'],
        'subscription' => ['subscriptions', 'subscriptions.subscriptions.view'],
    ];

    public function __construct(
        protected FeedbackSubjectRepository $records,
        protected WorkspaceAccess $access,
        protected BusinessCalendar $calendar,
    ) {}

    /** What $contact can be asked about, the latest of each first - only the kinds they have: [about => [record, ...]]. */
    public function offered(Workspace $workspace, Contact $contact): array
    {
        $apps       = WorkspaceApps::for($workspace);
        $contactIds = $this->records->contactIds($contact);

        return array_filter(array_map(
            fn (string $about) => collect(FeedbackRequest::SUBJECTS[$about])
                ->filter(fn (string $type) => $this->seen($apps, $type))
                ->flatMap(fn (string $type) => $this->named($workspace, $about, $type, $contactIds, $this->access->locations()))
                ->sortByDesc('date')
                ->take(FeedbackSubjectRepository::LATEST)
                ->values()
                ->all(),
            array_combine(array_keys(FeedbackRequest::SUBJECTS), array_keys(FeedbackRequest::SUBJECTS)),
        ));
    }

    /**
     * The record $contact is asked about: their $type numbered $id - an
     * online order's invoice as that order - or none, for the business in
     * general. Refused when it is not one they can be asked about.
     *
     * @return array{type: ?string, id: ?int, label: ?string, date: ?string, location_id: ?int}
     */
    public function find(Workspace $workspace, Contact $contact, string $about, ?string $type, ?int $id): array
    {
        if ($about === FeedbackRequest::BUSINESS) {
            return self::NONE;
        }

        $apps  = WorkspaceApps::for($workspace);
        $known = $type !== null && $id !== null && in_array($type, FeedbackRequest::SUBJECTS[$about], true) && $this->seen($apps, $type);
        $ids   = $known ? $this->records->contactIds($contact) : [];
        $found = $known ? $this->named($workspace, $about, $type, $ids, $this->access->locations(), $id)->first() : null;

        if ($found === null) {
            throw ValidationException::withMessages(['subject_id' => 'Choose which '.mb_strtolower(FeedbackRequest::ABOUT[$about]).' it is about.']);
        }

        return $this->asOrder($workspace, $about, $found, $ids, $this->access->locations());
    }

    /**
     * Phase I2a: what a journey asks $contact about - their $type numbered
     * $id, or the business in general: null for a record that can no longer
     * be asked about, such as an invoice cancelled since.
     *
     * @return array{about: string, type: ?string, id: ?int, label: ?string, date: ?string, location_id: ?int}|null
     */
    public function forJourney(Workspace $workspace, Contact $contact, string $about, ?string $type, ?int $id): ?array
    {
        if ($about === FeedbackRequest::BUSINESS) {
            return ['about' => $about, ...self::NONE];
        }

        $ids   = $this->records->contactIds($contact);
        $found = $id ? $this->named($workspace, $about, $type, $ids, null, $id)->first() : null;

        return $found ? ['about' => $about, ...$this->asOrder($workspace, $about, $found, $ids, null)] : null;
    }

    /** $found - an online order's invoice as that order, so one sale is asked about once. */
    private function asOrder(Workspace $workspace, string $about, array $found, array $contactIds, ?array $locations): array
    {
        if ($found['type'] !== 'invoice' || ! WorkspaceApps::for($workspace)->has('ecommerce')) {
            return $found;
        }

        $order = $this->records->invoices($workspace, $contactIds, $locations, $found['id'])->first()?->ecommerceOrder;

        return $order ? ($this->named($workspace, $about, 'online_order', $contactIds, $locations, $order->id)->first() ?? $found) : $found;
    }

    /** Whether the signed-in user is offered records of $type: its app on, and their role allowing it. */
    private function seen(WorkspaceApps $apps, string $type): bool
    {
        [$family, $permission] = self::NEEDS[$type];

        return $apps->has($family) && $this->access->can($permission);
    }

    /**
     * $contactIds' records of $type at $locations (null: every one) - or the one numbered $id - each named.
     *
     * @return Collection<int, array{type: string, id: int, label: string, date: ?string, location_id: ?int}>
     */
    private function named(Workspace $workspace, string $about, string $type, array $contactIds, ?array $locations, ?int $id = null): Collection
    {
        $format = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
        $entry  = fn (int $id, string $label, ?string $date, ?int $locationId, bool $dated = true) => [
            'type'        => $type,
            'id'          => $id,
            'label'       => Str::limit($label, FeedbackRequest::MAX_LABEL - 40).($dated && $date !== null ? ' of '.$format->date($date) : ''),
            'date'        => $date,
            'location_id' => $locationId,
        ];

        return match ($type) {
            'invoice' => $this->records->invoices($workspace, $contactIds, $locations, $id)
                ->map(fn (SalesDocument $invoice) => $entry($invoice->id, ($invoice->posOrder ? 'Sale ' : 'Invoice ').$invoice->number, $this->day($invoice->document_date), $invoice->location_id)),
            'online_order' => $this->records->onlineOrders($workspace, $contactIds, $locations, $id)
                ->map(fn (EcommerceOrder $order) => $entry($order->id, "Order {$order->number}", $order->placed_at?->timezone($this->calendar->timezone($workspace))->toDateString(), $order->location_id)),
            'delivery' => $this->records->deliveries($workspace, $contactIds, $locations, $id)
                ->map(fn (SalesDelivery $delivery) => $entry($delivery->id, "Delivery {$delivery->number}", $this->day($delivery->delivered_on), $delivery->location_id)),
            'shipment' => $this->records->shipments($workspace, $contactIds, $locations, $id)
                ->map(fn (EcommerceFulfilment $shipment) => $entry($shipment->id, Str::ucfirst($shipment->label())." of order {$shipment->order?->number}", $shipment->completed_on?->toDateString(), $shipment->location_id, false)),
            'item' => $this->records->items($workspace, $contactIds, $locations, $about === FeedbackRequest::SERVICE, $id)
                ->map(fn (object $item) => $entry((int) $item->id, $item->name, $this->day($item->bought_on), null, false)),
            'subscription' => $this->records->subscriptions($workspace, $contactIds, $locations, $id)
                ->map(fn (CustomerSubscription $subscription) => $entry($subscription->id, "Subscription {$subscription->number}".($subscription->plan ? " ({$subscription->plan->name})" : ''), $subscription->start_date?->toDateString(), $subscription->location_id, false)),
        };
    }

    /** A date column as its day alone, however the database gives it. */
    private function day(?string $date): ?string
    {
        return $date === null ? null : substr($date, 0, 10);
    }
}
