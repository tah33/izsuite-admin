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
 * - published - waiting, rejected or archived - on its product's page;
 * - rejected - from any other status - with its reason, kept and shown to
 *   its writer alone;
 * - archived - once published - taken off its product's page and kept;
 * - from Phase I4b, a reported one - published, with customers' reports - is
 *   answered: kept (Published again), rejected or archived, which answers
 *   its open reports.
 *
 * Each keeps who moderated it last and when, and is in the Activity Log.
 */
class EcommerceReviewService
{
    /** What each action makes a review, from which statuses, and the log's word for it. */
    private const ACTIONS = [
        'publish' => [EcommerceReview::PUBLISHED, [EcommerceReview::PENDING, EcommerceReview::REJECTED, EcommerceReview::ARCHIVED], 'Published'],
        'keep'    => [EcommerceReview::PUBLISHED, [EcommerceReview::REPORTED], 'Kept'],
        'reject'  => [EcommerceReview::REJECTED, [EcommerceReview::PENDING, EcommerceReview::PUBLISHED, EcommerceReview::REPORTED, EcommerceReview::ARCHIVED], 'Rejected'],
        'archive' => [EcommerceReview::ARCHIVED, [EcommerceReview::PUBLISHED, EcommerceReview::REPORTED], 'Archived'],
    ];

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
        return $this->moderate($workspace, $user, $id, 'publish', null);
    }

    /** Phase I4b: a reported review kept on its product's page. */
    public function keep(Workspace $workspace, User $user, int $id): EcommerceReview
    {
        return $this->moderate($workspace, $user, $id, 'keep', null);
    }

    public function reject(Workspace $workspace, User $user, int $id, string $reason): EcommerceReview
    {
        return $this->moderate($workspace, $user, $id, 'reject', trim($reason));
    }

    public function archive(Workspace $workspace, User $user, int $id): EcommerceReview
    {
        return $this->moderate($workspace, $user, $id, 'archive', null);
    }

    /**
     * The review $id, read again locked so it moves once, as $action makes it
     * (ACTIONS) - with $reason when it is rejected, none otherwise - who did it
     * and when kept; a reported one's open reports answered; logged.
     */
    private function moderate(Workspace $workspace, User $user, int $id, string $action, ?string $reason): EcommerceReview
    {
        [$status, $from, $done] = self::ACTIONS[$action];

        DB::transaction(function () use ($workspace, $user, $id, $action, $reason, $status, $from, $done) {
            $review = $this->reviews->forModerating($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such review.');

            if (! in_array($review->status, $from, true)) {
                throw ValidationException::withMessages(['status' => match (true) {
                    $action === 'keep'                            => "Only a reported review is kept: this one is {$review->status}.",
                    $review->status === $status                   => "This review is {$status} already.",
                    $review->status === EcommerceReview::REPORTED => 'This review is reported: keep it, reject it or archive it.',
                    default                                       => 'Only a published review is archived: publish or reject this one.',
                }]);
            }

            $reported = $review->status === EcommerceReview::REPORTED;

            if ($reported) {
                $this->reviews->answerReports($review, $user);
            }

            $this->reviews->update($review, ['status' => $status, 'rejection_reason' => $reason, 'moderated_at' => now(), 'moderated_by' => $user->id]);

            ActivityLogService::record('updated', "{$done} the review by {$review->customer_name} of {$review->product->title}".($reported ? ', answering its reports' : '').($reason !== null ? ": {$reason}" : ''), $review, ['source' => 'api']);
        });

        return $this->find($workspace, $id);
    }
}
