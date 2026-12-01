<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceReview;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceReviewRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The business's product reviews (Doc 19 section 19.34 - Phase I4a): the
 * Reviews page and one review whole, under Moderate Reviews, at the member's
 * locations (by the storefront it was written on) - to anyone else not
 * found. A review is moderated by where it stands, never by its words, which
 * stay the customer's (19.34):
 *
 * - published - from any other status - on its product's page;
 * - rejected - from any other - with its reason, kept and shown to its
 *   writer alone;
 * - archived - once published - taken off its product's page and kept.
 *
 * Each keeps who moderated it last and when, and is in the Activity Log.
 */
class EcommerceReviewService
{
    public function __construct(
        protected EcommerceReviewRepository $reviews,
        protected WorkspaceAccess $access,
    ) {}

    /** $filters: status, rating, storefront_id and search. */
    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->reviews->paginateFor($workspace, $this->access->locations(), $filters, $perPage);
    }

    public function find(Workspace $workspace, int $id): EcommerceReview
    {
        return $this->reviews->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such review.');
    }

    public function publish(Workspace $workspace, User $user, int $id): EcommerceReview
    {
        return $this->moderate($workspace, $user, $id, EcommerceReview::PUBLISHED, null);
    }

    public function reject(Workspace $workspace, User $user, int $id, string $reason): EcommerceReview
    {
        return $this->moderate($workspace, $user, $id, EcommerceReview::REJECTED, trim($reason));
    }

    public function archive(Workspace $workspace, User $user, int $id): EcommerceReview
    {
        return $this->moderate($workspace, $user, $id, EcommerceReview::ARCHIVED, null);
    }

    /**
     * The review $id, read again locked so it moves once, put at $status -
     * Archived only from Published - with $reason when it is rejected, none
     * otherwise; who did it and when kept, and logged.
     */
    private function moderate(Workspace $workspace, User $user, int $id, string $status, ?string $reason): EcommerceReview
    {
        DB::transaction(function () use ($workspace, $user, $id, $status, $reason) {
            $review = $this->reviews->forModerating($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such review.');

            if ($review->status === $status) {
                throw ValidationException::withMessages(['status' => "This review is {$status} already."]);
            }

            if ($status === EcommerceReview::ARCHIVED && $review->status !== EcommerceReview::PUBLISHED) {
                throw ValidationException::withMessages(['status' => 'Only a published review is archived: publish or reject this one.']);
            }

            $this->reviews->update($review, ['status' => $status, 'rejection_reason' => $reason, 'moderated_at' => now(), 'moderated_by' => $user->id]);

            $done = ['published' => 'Published', 'rejected' => 'Rejected', 'archived' => 'Archived'][$status];
            ActivityLogService::record('updated', "{$done} the review by {$review->customer_name} of {$review->product->title}".($reason !== null ? ": {$reason}" : ''), $review, ['source' => 'api']);
        });

        return $this->find($workspace, $id);
    }
}
