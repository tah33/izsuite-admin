<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Repositories\User\LoyaltyReferralProgrammeRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H3a: Loyalty's referral programmes (21.28) - listed and seen
 * with View Loyalty; added, changed, made active, paused, resumed, ended and
 * deleted under Manage Referrals. Each side's reward is a code of their own
 * on one of the business's coupons' terms - not one customer's, not
 * disabled - or bonus points in one of its loyalty programmes not ended. A
 * programme changes until it is ended; one made active is kept, and a draft
 * never active is deleted. One is active at a time: made active, or
 * resumed, it gives someone something, its last day not passed.
 */
class LoyaltyReferralProgrammeService
{
    public function __construct(
        protected LoyaltyReferralProgrammeRepository $programmes,
        protected LoyaltyCouponRepository $coupons,
        protected LoyaltyProgrammeRepository $loyaltyProgrammes,
        protected BusinessCalendar $calendar,
    ) {}

    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        $today = $this->today($workspace);
        $page  = $this->programmes->list($workspace, $filters, $today, (int) ($filters['page'] ?? 1));

        foreach ($page->items() as $programme) {
            $programme->currentState = $programme->stateOn($today);
        }

        return $page;
    }

    /** What a programme's rewards are made from: the coupons whose terms a code may take, and the loyalty programmes giving points. */
    public function options(Workspace $workspace): array
    {
        return [
            'coupons'    => $this->coupons->termsFor($workspace),
            'programmes' => $this->loyaltyProgrammes->giving($workspace),
        ];
    }

    public function find(Workspace $workspace, int $id): LoyaltyReferralProgramme
    {
        $programme = $this->programmes->findFor($workspace, $id) ?? abort(404, 'Referral programme not found.');
        $programme->currentState = $programme->stateOn($this->today($workspace));

        return $programme;
    }

    /** A new programme, a draft. */
    public function create(Workspace $workspace, User $user, array $data): LoyaltyReferralProgramme
    {
        $fields = $this->fields($workspace, $data, null);

        return DB::transaction(function () use ($workspace, $user, $fields) {
            $programme = $this->programmes->create([
                ...$fields, 'workspace_id' => $workspace->id, 'status' => LoyaltyReferralProgramme::DRAFT, 'created_by' => $user->id, 'updated_by' => $user->id,
            ]);

            ActivityLogService::record('created', "Added referral programme {$programme->name}", $programme, ['source' => 'api']);

            return $this->find($workspace, $programme->id);
        });
    }

    /** Programme $id changed - until it is ended. */
    public function update(Workspace $workspace, User $user, int $id, array $data): LoyaltyReferralProgramme
    {
        $programme = $this->find($workspace, $id);

        if ($programme->status === LoyaltyReferralProgramme::ENDED) {
            throw ValidationException::withMessages(['status' => 'It has ended: it is kept as it was.']);
        }

        $fields = $this->fields($workspace, $data, $programme);

        if ($programme->status === LoyaltyReferralProgramme::ACTIVE) {
            $this->ready($workspace, new LoyaltyReferralProgramme([...$programme->getAttributes(), ...$fields]), $programme->ends_on?->toDateString());
        }

        return DB::transaction(function () use ($workspace, $user, $programme, $fields) {
            $this->programmes->update($programme, [...$fields, 'updated_by' => $user->id]);

            ActivityLogService::record('updated', "Changed referral programme {$programme->name}", $programme, ['source' => 'api']);

            return $this->find($workspace, $programme->id);
        });
    }

    public function delete(Workspace $workspace, int $id): void
    {
        $programme = $this->find($workspace, $id);

        if ($programme->activated_at !== null) {
            throw ValidationException::withMessages(['status' => 'It was active: it is kept, with its referrals. End it instead.']);
        }

        DB::transaction(function () use ($programme) {
            $this->programmes->delete($programme);

            ActivityLogService::record('deleted', "Deleted referral programme {$programme->name}", $programme, ['source' => 'api']);
        });
    }

    /** Draft programme $id made active - taking referrals from its first day. */
    public function activate(Workspace $workspace, User $user, int $id): LoyaltyReferralProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyReferralProgramme::DRAFT], 'Only a draft is made active.');
        $this->ready($workspace, $programme, null);

        $from = $programme->starts_on && $programme->starts_on->toDateString() > $this->today($workspace) ? ', from '.$programme->starts_on->format('j M Y') : '';

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyReferralProgramme::ACTIVE, 'activated_at' => now()], "Made referral programme {$programme->name} active{$from}");
    }

    /** Active programme $id paused: it takes no referrals until resumed. */
    public function pause(Workspace $workspace, User $user, int $id): LoyaltyReferralProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyReferralProgramme::ACTIVE], 'Only an active programme is paused.');

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyReferralProgramme::PAUSED], "Paused referral programme {$programme->name}: it takes no referrals until it is resumed");
    }

    /** Paused programme $id active again. */
    public function resume(Workspace $workspace, User $user, int $id): LoyaltyReferralProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyReferralProgramme::PAUSED], 'Only a paused programme is resumed.');
        $this->ready($workspace, $programme, null);

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyReferralProgramme::ACTIVE], "Resumed referral programme {$programme->name}");
    }

    /** Programme $id ended: it takes no more referrals. */
    public function end(Workspace $workspace, User $user, int $id): LoyaltyReferralProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyReferralProgramme::ACTIVE, LoyaltyReferralProgramme::PAUSED], 'Only an active or paused programme is ended.');

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyReferralProgramme::ENDED, 'ended_at' => now()], "Ended referral programme {$programme->name}: it takes no more referrals");
    }

    /** $data checked against the business: the fields to save. */
    private function fields(Workspace $workspace, array $data, ?LoyaltyReferralProgramme $programme): array
    {
        $perReferrer = $data['per_referrer_limit'] ?? null;
        $total       = $data['total_limit'] ?? null;

        if ($perReferrer !== null && $total !== null && (int) $perReferrer > (int) $total) {
            throw ValidationException::withMessages(['per_referrer_limit' => 'Allow one referrer no more referrals than the programme takes in all.']);
        }

        $fields = [
            'name'               => trim($data['name']),
            'qualification'      => $data['qualification'],
            'minimum_purchase'   => $data['minimum_purchase'] ?? null,
            'waiting_days'       => (int) $data['waiting_days'],
            'per_referrer_limit' => $perReferrer,
            'total_limit'        => $total,
            'starts_on'          => $data['starts_on'] ?? null,
            'ends_on'            => $data['ends_on'] ?? null,
        ];

        $options = $this->options($workspace);
        $errors  = [];

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $fields += $this->reward($side, $data, $options, $programme, $errors);
        }

        return $errors === [] ? $fields : throw ValidationException::withMessages($errors);
    }

    /** $side's reward in $data as fields: a coupon of the business's own, not disabled, for so many days - or points in a loyalty programme not ended - one it had already kept. */
    private function reward(string $side, array $data, array $options, ?LoyaltyReferralProgramme $programme, array &$errors): array
    {
        $kind   = $data["{$side}_reward"];
        $fields = [
            "{$side}_reward" => $kind, "{$side}_coupon_id" => null, "{$side}_valid_days" => null, "{$side}_programme_id" => null, "{$side}_points" => null,
        ];

        if ($kind === LoyaltyReferralProgramme::REWARD_COUPON) {
            $id = (int) $data["{$side}_coupon_id"];

            if (! $options['coupons']->contains('id', $id) && $programme?->{"{$side}_coupon_id"} !== $id) {
                $errors["{$side}_coupon_id"] = 'Choose one of your coupons that is not disabled.';
            }

            $fields["{$side}_coupon_id"]  = $id;
            $fields["{$side}_valid_days"] = (int) $data["{$side}_valid_days"];
        }

        if ($kind === LoyaltyReferralProgramme::REWARD_POINTS) {
            $id = (int) $data["{$side}_programme_id"];

            if (! $options['programmes']->contains('id', $id) && $programme?->{"{$side}_programme_id"} !== $id) {
                $errors["{$side}_programme_id"] = 'Choose one of your loyalty programmes that has not ended.';
            }

            $fields["{$side}_programme_id"] = $id;
            $fields["{$side}_points"]       = (int) $data["{$side}_points"];
        }

        return $fields;
    }

    /**
     * $programme refused unless it can take referrals: it gives someone
     * something there to give, its last day - unless that is $keptEnd, as it
     * was while active - not passed, and no other programme is active. One
     * whose last day has passed is ended as this one is made active.
     */
    private function ready(Workspace $workspace, LoyaltyReferralProgramme $programme, ?string $keptEnd): void
    {
        $today  = $this->today($workspace);
        $errors = [];

        if ($programme->referrer_reward === LoyaltyReferralProgramme::REWARD_NONE && $programme->referred_reward === LoyaltyReferralProgramme::REWARD_NONE) {
            $errors['referrer_reward'] = 'Give the referrer, or the new customer, something first.';
        }

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $problem = $this->unavailable($workspace, $programme, $side);

            if ($problem !== null) {
                $errors[$problem[0]] = $problem[1];
            }
        }

        $ends = $programme->ends_on?->toDateString();

        if ($ends !== null && $ends < $today && $ends !== $keptEnd) {
            $errors['ends_on'] = 'Its last day has passed: choose a later one, or none.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** What $side's reward of $programme lacks to be given - its field and why - or null. */
    private function unavailable(Workspace $workspace, LoyaltyReferralProgramme $programme, string $side): ?array
    {
        if ($programme->{"{$side}_reward"} === LoyaltyReferralProgramme::REWARD_COUPON) {
            $coupon = $this->coupons->findFor($workspace, (int) $programme->{"{$side}_coupon_id"});

            return match (true) {
                $coupon === null                            => ["{$side}_coupon_id", 'Its coupon was deleted: choose another.'],
                $coupon->status === LoyaltyCoupon::DISABLED => ["{$side}_coupon_id", "Its coupon, {$coupon->name}, is disabled: choose another."],
                default                                     => null,
            };
        }

        if ($programme->{"{$side}_reward"} === LoyaltyReferralProgramme::REWARD_POINTS) {
            $points = $this->loyaltyProgrammes->findFor($workspace, (int) $programme->{"{$side}_programme_id"}, null);

            return match (true) {
                $points === null                                                                                => ["{$side}_programme_id", 'Its loyalty programme was deleted: choose another.'],
                in_array($points->status, [LoyaltyProgramme::ENDED, LoyaltyProgramme::ARCHIVED], true) => ["{$side}_programme_id", "Its loyalty programme, {$points->name}, has ended: choose another."],
                default                                                                                         => null,
            };
        }

        return null;
    }

    /** $programme given $fields, made active or kept so only while no other is active - one whose last day passed ended as it is. */
    private function change(Workspace $workspace, User $user, LoyaltyReferralProgramme $programme, array $fields, string $what): LoyaltyReferralProgramme
    {
        return DB::transaction(function () use ($workspace, $user, $programme, $fields, $what) {
            if ($this->programmes->locked($programme)?->status !== $programme->status) {
                throw ValidationException::withMessages(['status' => 'It changed meanwhile: look at it again.']);
            }

            if (($fields['status'] ?? null) === LoyaltyReferralProgramme::ACTIVE) {
                $this->only($workspace, $user, $programme);
            }

            $this->programmes->update($programme, [...$fields, 'updated_by' => $user->id]);

            ActivityLogService::record('updated', $what, $programme, ['source' => 'api']);

            return $this->find($workspace, $programme->id);
        });
    }

    /** Refused while another programme is active and running; one whose last day passed is ended. */
    private function only(Workspace $workspace, User $user, LoyaltyReferralProgramme $programme): void
    {
        $other = $this->programmes->activeOther($workspace, $programme->id);

        if ($other === null) {
            return;
        }

        if ($other->stateOn($this->today($workspace)) !== LoyaltyReferralProgramme::OVER) {
            throw ValidationException::withMessages(['status' => "Referral programme {$other->name} is active: end it first - one takes referrals at a time."]);
        }

        $this->programmes->update($other, ['status' => LoyaltyReferralProgramme::ENDED, 'ended_at' => now(), 'updated_by' => $user->id]);

        ActivityLogService::record('updated', "Ended referral programme {$other->name}, its last day passed, as {$programme->name} was made active", $other, ['source' => 'api']);
    }

    /** Programme $id, refused unless it is in one of $statuses. */
    private function inStatus(Workspace $workspace, int $id, array $statuses, string $not): LoyaltyReferralProgramme
    {
        $programme = $this->find($workspace, $id);

        return in_array($programme->status, $statuses, true) ? $programme : throw ValidationException::withMessages(['status' => $not]);
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }
}
