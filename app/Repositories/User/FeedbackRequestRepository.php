<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\FeedbackRequest;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Doc 21 Phase I1a: the queries on requests for feedback (21.29). */
class FeedbackRequestRepository
{
    public const PER_PAGE = 25;

    private const SHOWN_WITH = ['contact:id,name', 'template:id,name,is_active', 'creator:id,first_name,last_name', 'enrolment:id,journey_id', 'enrolment.journey:id,name'];

    /**
     * A page of $workspace's requests, the latest first: at the locations of
     * $filters['location_ids'], by status, template, what they are about or
     * contact, and by the contact's name, the address or what it names.
     */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;

        return FeedbackRequest::query()
            ->where('workspace_id', $workspace->id)
            ->atLocations($filters['location_ids'])
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $this->withStatus($query, $status))
            ->when($filters['template_id'] ?? null, fn (Builder $query, $id) => $query->where('template_id', (int) $id))
            ->when($filters['about'] ?? null, fn (Builder $query, string $about) => $query->where('about', $about))
            ->when($filters['contact_id'] ?? null, fn (Builder $query, $id) => $query->where('contact_id', (int) $id))
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';

                $query->where(fn (Builder $query) => $query->where('address', 'like', $like)
                    ->orWhere('subject_label', 'like', $like)
                    ->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', $like)));
            })
            ->with(self::SHOWN_WITH)
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function findFor(Workspace $workspace, int $id): ?FeedbackRequest
    {
        return FeedbackRequest::query()->where('workspace_id', $workspace->id)->with(self::SHOWN_WITH)->find($id);
    }

    /** Request $id with all its e-mail takes: its template and purpose, its contact and business. */
    public function findToSend(int $id): ?FeedbackRequest
    {
        return FeedbackRequest::query()->with(['template.purpose:id,name', 'contact', 'workspace'])->find($id);
    }

    /** The request whose link has $token, with its template and business; none for a token never made. */
    public function findByToken(string $token): ?FeedbackRequest
    {
        return FeedbackRequest::query()->with(['template', 'workspace'])->where('token_hash', hash('sha256', $token))->first();
    }

    /** $request read again, its row locked until the transaction ends, with what it had loaded. */
    public function locked(FeedbackRequest $request): FeedbackRequest
    {
        return FeedbackRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail()->setRelations($request->getRelations());
    }

    /**
     * The request to $contactId about the same record - or, with none, about
     * the same thing in general - still open: queued, or sent with days left.
     * With $answered, one they answered stands in the way too; the one
     * numbered $except never does.
     */
    public function standing(Workspace $workspace, int $contactId, string $about, ?string $type, ?int $id, bool $answered, ?int $except = null): ?FeedbackRequest
    {
        return FeedbackRequest::query()
            ->where('workspace_id', $workspace->id)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))
            ->where('contact_id', $contactId)
            ->where('about', $about)
            ->when($type !== null, fn (Builder $query) => $query->where('subject_type', $type)->where('subject_id', $id), fn (Builder $query) => $query->whereNull('subject_type'))
            ->where(fn (Builder $query) => $query->where('status', FeedbackRequest::QUEUED)
                ->orWhere(fn (Builder $query) => $this->withStatus($query, FeedbackRequest::SENT))
                ->when($answered, fn (Builder $query) => $query->orWhere('status', FeedbackRequest::ANSWERED)))
            ->first();
    }

    public function create(array $data): FeedbackRequest
    {
        return FeedbackRequest::query()->create($data);
    }

    public function update(FeedbackRequest $request, array $data): void
    {
        $request->update($data);
    }

    /** $request's e-mail went: counted, and Sent - but one answered or cancelled while it went stays so. */
    public function markSent(FeedbackRequest $request): void
    {
        FeedbackRequest::query()->whereKey($request->id)->update([
            'status'  => DB::raw("CASE WHEN status = '".FeedbackRequest::QUEUED."' THEN '".FeedbackRequest::SENT."' ELSE status END"),
            'reason'  => null,
            'sent_at' => now(),
            'sends'   => $request->sends + 1,
        ]);
    }

    /** $request, while it still waits to go, reading $status for $reason. */
    public function settle(FeedbackRequest $request, string $status, string $reason): void
    {
        FeedbackRequest::query()->whereKey($request->id)->where('status', FeedbackRequest::QUEUED)->update(['status' => $status, 'reason' => $reason]);
    }

    /** $request answered: when, too - unless without a name, when neither says it, nor when it was last changed. */
    public function markAnswered(FeedbackRequest $request, bool $anonymous): void
    {
        $request->timestamps = ! $anonymous;
        $request->update(['status' => FeedbackRequest::ANSWERED, 'answered_at' => $anonymous ? null : now()]);
        $request->timestamps = true;
    }

    /** Phase I2a: whether any request a step of $enrolment's journey made of its contact is answered. */
    public function answeredIn(MarketingJourneyEnrolment $enrolment): bool
    {
        return FeedbackRequest::query()->where('journey_enrolment_id', $enrolment->id)->where('status', FeedbackRequest::ANSWERED)->exists();
    }

    /** Phase I2a: $workspace's requests numbered $ids, by id, with what a list of them says. */
    public function listed(int $workspaceId, array $ids): Collection
    {
        return FeedbackRequest::query()->where('workspace_id', $workspaceId)->whereKey($ids)->get(['id', 'subject_label'])->keyBy('id');
    }

    /**
     * Phase I2a: how many requests $journey's steps made with each feedback
     * template that went, and how many of those were answered.
     *
     * @return array<int, array{asked: int, answered: int}> by template
     */
    public function countsIn(MarketingJourney $journey): array
    {
        return FeedbackRequest::query()
            ->where('workspace_id', $journey->workspace_id)
            ->whereIn('journey_enrolment_id', MarketingJourneyEnrolment::query()->where('journey_id', $journey->id)->select('id'))
            ->whereNotNull('sent_at')
            ->groupBy('template_id')
            ->toBase()
            ->selectRaw('template_id, COUNT(*) AS asked, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS answered', [FeedbackRequest::ANSWERED])
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->template_id => ['asked' => (int) $row->asked, 'answered' => (int) $row->answered]])
            ->all();
    }

    /** $contact's row held until the transaction ends, so two asking them at once ask once. */
    public function holdContact(Contact $contact): void
    {
        Contact::query()->whereKey($contact->id)->lockForUpdate()->value('id');
    }

    /** Whether $contact was ever asked: they are then deactivated, not deleted. */
    public function usesContact(Contact $contact): bool
    {
        return FeedbackRequest::query()->where('contact_id', $contact->id)->exists();
    }

    /**
     * How many of $workspace's requests went from $since until before $until
     * - as $filters narrow them, by template, what they are about, contact
     * and location - and how many of those were answered.
     *
     * @return array{sent: int, answered: int}
     */
    public function rates(Workspace $workspace, array $filters, ?string $since, ?string $until): array
    {
        $row = FeedbackRequest::query()
            ->where('workspace_id', $workspace->id)
            ->atLocations($filters['location_ids'])
            ->whereNotNull('sent_at')
            ->when($since, fn (Builder $query) => $query->where('sent_at', '>=', $since))
            ->when($until, fn (Builder $query) => $query->where('sent_at', '<', $until))
            ->when($filters['template_id'] ?? null, fn (Builder $query, $id) => $query->where('template_id', (int) $id))
            ->when($filters['about'] ?? null, fn (Builder $query, string $about) => $query->where('about', $about))
            ->when($filters['contact_id'] ?? null, fn (Builder $query, $id) => $query->where('contact_id', (int) $id))
            ->when($filters['group_id'] ?? null, fn (Builder $query, $id) => $query->whereIn('contact_id', CustomerGroupRepository::contactsOf((int) $id)))
            ->when($filters['location_id'] ?? null, fn (Builder $query, $id) => $query->where('location_id', (int) $id))
            ->toBase()
            ->selectRaw('COUNT(*) AS sent')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS answered', [FeedbackRequest::ANSWERED])
            ->first();

        return ['sent' => (int) $row->sent, 'answered' => (int) $row->answered];
    }

    /** $query to the requests reading $status now: a sent one Sent until its days are over, then Expired. */
    private function withStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            FeedbackRequest::SENT    => $query->where('status', FeedbackRequest::SENT)->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            FeedbackRequest::EXPIRED => $query->where('status', FeedbackRequest::SENT)->where('expires_at', '<=', now()),
            default                  => $query->where('status', $status),
        };
    }
}
