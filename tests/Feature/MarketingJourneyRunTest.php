<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Support\FeatureCatalog;
use Carbon\CarbonInterface;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase E1: journeys run (21.19) - what happened since the last run
 * entering contacts, each event once and a contact again only once out of
 * it where allowed; their e-mails sent as a campaign's, consent checked
 * first; waits and conditions; leaving on unsubscribing, on the
 * suppression list, on buying, once gone; paused journeys waiting.
 */
class MarketingJourneyRunTest extends TestCase
{
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const JOURNEYS = '/api/v1/marketing/journeys';

    private User $user;

    private Workspace $business;

    private int $newsletters;

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim', 'email' => 'nadia@main.test']));
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->newsletters = collect($this->getJson('/api/v1/marketing/campaigns/options')->assertOk()->json('data.purposes'))->firstWhere('name', 'Newsletters')['id'];
        $this->template    = $this->postJson('/api/v1/marketing/templates', [
            'name' => 'Welcome Letter', 'default_language' => 'en', 'status' => 'active', 'subject' => 'Welcome, {{first_name}}',
            'content' => '<p>Hello {{first_name}}. <a href="https://shop.example.test/new">See what is new</a>.</p>',
        ])->assertCreated()->json('data.id');
    }

    private function email(): array
    {
        return ['kind' => 'email', 'template_id' => $this->template, 'consent_purpose_id' => $this->newsletters];
    }

    private function wait(int $amount, string $unit = 'days'): array
    {
        return ['kind' => 'wait', 'wait_amount' => $amount, 'wait_unit' => $unit];
    }

    /** Journey $name, made active now. */
    private function journey(string $name, string $trigger, array $steps, array $more = []): int
    {
        $id = $this->postJson(self::JOURNEYS, ['name' => $name, 'trigger' => $trigger, 'steps' => $steps, ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertOk();

        return $id;
    }

    /** A contact of the business - agreed to Newsletters by e-mail, unless not. */
    private function contact(string $name, ?string $email, bool $agreed = true, array $fields = []): int
    {
        $id = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'email' => $email, 'is_active' => true, ...$fields])->id;

        if ($agreed) {
            DB::table('marketing_consents')->insert([
                'workspace_id' => $this->business->id, 'contact_id' => $id, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => 'given',
                'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    /** An invoice issued to $contact at $at - now, if not given. */
    private function invoice(int $contact, ?CarbonInterface $at = null): int
    {
        $at ??= now();

        return DB::table('sales_documents')->insertGetId([
            'workspace_id'  => $this->business->id, 'type' => 'invoice', 'status' => 'issued', 'contact_id' => $contact, 'document_date' => $at->toDateString(), 'currency' => 'BDT',
            'net_total'     => '100.00', 'grand_total' => '100.00', 'base_net_total' => '100.00', 'base_grand_total' => '100.00', 'issued_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    /** The scheduler's run, a quarter of an hour on: the e-mails it sent, by address. @return array<string, string> */
    private function runJourneys(): array
    {
        $this->travel(15)->minutes();
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->artisan('marketing:run-journeys')->assertSuccessful();

        return Mail::mailer('array')->getSymfonyTransport()->messages()->mapWithKeys(fn (SentMessage $mail) => [
            $mail->getOriginalMessage()->getTo()[0]->getAddress() => $mail->getOriginalMessage()->getHtmlBody(),
        ])->all();
    }

    /** Journey $id's enrolments, by contact: [status, the step they are at, why they left]. */
    private function enrolments(int $id): array
    {
        return DB::table('marketing_journey_enrolments')->where('journey_id', $id)->orderBy('contact_id')->orderBy('id')->get()
            ->map(fn ($row) => [(int) $row->contact_id, $row->status, (int) $row->position, $row->exit_reason])->all();
    }

    public function test_new_contacts_go_through_its_e_mails_waits_and_conditions(): void
    {
        $old = $this->contact('Old Customer', 'old@example.test');
        $this->travel(1)->minutes();
        $id  = $this->journey('Welcome Series', 'new_contact', [$this->email(), $this->wait(1), ['kind' => 'condition', 'condition' => 'opened'], $this->email()]);
        $this->travel(4)->minutes();
        $asha = $this->contact('Asha Rahman', 'ASHA@example.test ');
        $bina = $this->contact('Bina Roy', 'bina@example.test', agreed: false);
        $this->contact('Cara Das', null);

        // Those added since it was made active enter it - with an address to write to; consent checked before the e-mail.
        $sent = $this->runJourneys();
        $this->assertSame(['asha@example.test'], array_keys($sent));
        $this->assertSame([[$asha, 'active', 3, null], [$bina, 'active', 3, null]], $this->enrolments($id));
        $this->assertNotContains($old, DB::table('marketing_journey_enrolments')->pluck('contact_id')->all());
        $first = MarketingCampaignMessage::query()->orderBy('contact_id')->get();
        $this->assertSame([MarketingCampaignMessage::SENT, MarketingCampaignMessage::SKIPPED], $first->pluck('status')->all());
        $this->assertSame('No longer to be sent marketing by e-mail: unsubscribed, on the suppression list, or its consent withdrawn.', $first[1]->failure_reason);
        $this->assertSame(DB::table('marketing_journey_enrolments')->orderBy('contact_id')->pluck('id')->all(), $first->pluck('journey_enrolment_id')->all());
        $this->assertSame('2026-11-21 06:20:00', DB::table('marketing_journey_enrolments')->where('contact_id', $asha)->value('next_run_at'));

        // Each event enters them once.
        $this->assertSame([], $this->runJourneys());
        $this->assertCount(2, $this->enrolments($id));

        // Asha opens it; a day on, she goes on to the next e-mail and finishes; Bina did not open it, and leaves.
        $this->assertSame(1, preg_match('#/m/o/([A-Za-z0-9]{40})#', $sent['asha@example.test'], $open));
        $this->get("/m/o/{$open[1]}")->assertOk();
        $this->travel(1)->days();
        $this->assertSame(['asha@example.test'], array_keys($this->runJourneys()));
        $this->assertSame([[$asha, 'completed', 5, null], [$bina, 'exited', 3, 'condition_not_met']], $this->enrolments($id));

        // Its page counts what each e-mail did; who went in is listed.
        $journey = $this->getJson(self::JOURNEYS."/{$id}")->assertOk();
        $this->assertSame([['sent' => 1, 'skipped' => 1, 'opened' => 1, 'clicked' => 0], null, null, ['sent' => 1, 'skipped' => 0, 'opened' => 0, 'clicked' => 0]], array_column($journey->json('data.steps'), 'emails'));
        $this->assertSame([0, 1, 1, 2], [$journey->json('data.in_progress'), $journey->json('data.completed'), $journey->json('data.exited'), $journey->json('data.entered')]);
        $listed = $this->getJson(self::JOURNEYS."/{$id}/enrolments?status=exited")->assertOk();
        $this->assertSame([['Bina Roy', 'exited', 'condition_not_met', null]], array_map(fn ($row) => [$row['contact']['name'], $row['status'], $row['exit_reason'], $row['next_run_at']], $listed->json('data')));
        $this->assertSame(['Asha Rahman'], array_column(array_column($this->getJson(self::JOURNEYS."/{$id}/enrolments?search=asha")->assertOk()->json('data'), 'contact'), 'name'));
    }

    public function test_purchases_enter_a_contact_once_for_each_and_again_only_once_out_of_it(): void
    {
        $asha  = $this->contact('Asha Rahman', 'asha@example.test');
        $early = $this->contact('Early Buyer', 'early@example.test');
        $this->invoice($early, now()->subDays(10));
        $this->travel(1)->minutes();
        $thanks = $this->journey('Thank You', 'completed_purchase', [$this->email(), $this->wait(2)], ['allow_reentry' => true]);
        $first  = $this->journey('First Order', 'first_purchase', [$this->email()]);
        $this->travel(4)->minutes();
        $one = $this->invoice($asha);
        $this->invoice($early);

        // Each purchase enters its buyer; a first purchase only a first buyer.
        $this->runJourneys();
        $this->assertSame([[$asha, 'active', 3, null], [$early, 'active', 3, null]], $this->enrolments($thanks));
        $this->assertSame([[$asha, 'completed', 2, null]], $this->enrolments($first));
        $this->assertSame("invoice:{$one}", DB::table('marketing_journey_enrolments')->where('journey_id', $thanks)->where('contact_id', $asha)->value('event_key'));
        $this->assertSame(3, MarketingCampaignMessage::query()->where('status', MarketingCampaignMessage::SENT)->count());

        // A purchase while she is in it does not enter her - nor once she is out of it.
        $this->invoice($asha);
        $this->runJourneys();
        $this->travel(2)->days();
        $this->runJourneys();
        $this->runJourneys();
        $this->assertSame([[$asha, 'completed', 3, null], [$early, 'completed', 3, null]], $this->enrolments($thanks));

        // Out of it, her next purchase enters her again - its e-mail hers once more; a first purchase, never.
        $three = $this->invoice($asha);
        $this->assertSame(['asha@example.test'], array_keys($this->runJourneys()));
        $this->assertSame([[$asha, 'completed', 3, null], [$asha, 'active', 3, null], [$early, 'completed', 3, null]], $this->enrolments($thanks));
        $this->assertSame("invoice:{$three}", DB::table('marketing_journey_enrolments')->where('journey_id', $thanks)->orderByDesc('id')->value('event_key'));
        $this->assertSame(2, MarketingCampaignMessage::query()->where('contact_id', $asha)->whereIn('campaign_id', DB::table('marketing_campaigns')->where('journey_id', $thanks)->select('id'))->count());
        $this->assertCount(1, $this->enrolments($first));

        // Without re-entry, once is all.
        $once = $this->journey('Once Only', 'completed_purchase', [$this->email()]);
        $this->travel(1)->minutes();
        $this->invoice($asha);
        $this->runJourneys();
        $this->invoice($asha);
        $this->runJourneys();
        $this->assertSame([[$asha, 'completed', 2, null]], $this->enrolments($once));
    }

    public function test_contacts_leave_on_unsubscribing_on_the_suppression_list_on_buying_or_once_gone(): void
    {
        $this->travel(1)->minutes();
        $id = $this->journey('Nurture', 'new_contact', [$this->email(), $this->wait(1), $this->email()], ['exit_condition' => 'purchase']);
        $this->travel(4)->minutes();
        [$asha, $bina, $cara, $dina, $eva] = array_map(fn (string $name) => $this->contact("{$name} Khan", strtolower($name).'@example.test'), ['Asha', 'Bina', 'Cara', 'Dina', 'Eva']);
        $sent = $this->runJourneys();
        $this->assertCount(5, $sent);

        // Unsubscribing through the e-mail's link takes her out at once.
        $this->assertSame(1, preg_match('#/email/unsubscribe/([A-Za-z0-9]{48})#', $sent['asha@example.test'], $link));
        $this->post("/email/unsubscribe/{$link[1]}")->assertOk();
        $this->assertSame(['exited', 'unsubscribed'], [DB::table('marketing_journey_enrolments')->where('contact_id', $asha)->value('status'), DB::table('marketing_journey_enrolments')->where('contact_id', $asha)->value('exit_reason')]);

        // On the suppression list, buying - its exit condition - or deactivated, the others leave at their next step.
        DB::table('marketing_suppressions')->insert(['workspace_id' => $this->business->id, 'channel' => 'email', 'address' => 'bina@example.test', 'reason' => 'bounced', 'created_at' => now(), 'updated_at' => now()]);
        $this->travel(1)->hours();
        $this->invoice($cara);
        Contact::query()->whereKey($dina)->update(['is_active' => false]);
        $this->travel(1)->days();
        $this->assertSame(['eva@example.test'], array_keys($this->runJourneys()));
        $this->assertSame([
            [$asha, 'exited', 3, 'unsubscribed'], [$bina, 'exited', 3, 'suppressed'], [$cara, 'exited', 3, 'exit_condition'], [$dina, 'exited', 3, 'contact_removed'], [$eva, 'completed', 4, null],
        ], $this->enrolments($id));
    }

    public function test_birthdays_and_lapses_enter_contacts_on_their_day_and_a_paused_journey_waits(): void
    {
        // 12:00 in Dhaka: today's birthdays began before it was made active.
        $asha = $this->contact('Asha Rahman', 'asha@example.test', fields: ['birthday_day' => 21, 'birthday_month' => 11]);
        $this->contact('Bina Roy', 'bina@example.test', fields: ['birthday_day' => 20, 'birthday_month' => 11]);
        $cara = $this->contact('Cara Das', 'cara@example.test');
        $dina = $this->contact('Dina Akter', 'dina@example.test');
        $eva  = $this->contact('Eva Sen', 'eva@example.test');
        $fay  = $this->contact('Fay Noor', 'fay@example.test');
        $this->invoice($cara, now()->subDays(30)->addHour());
        $this->invoice($dina, now()->subDays(40));
        $this->invoice($eva, now()->subDays(30)->addHours(2));
        $this->invoice($eva, now()->subDay());
        $this->invoice($fay, now()->subDays(30)->addHours(13));
        $this->travel(1)->minutes();
        $birthday = $this->journey('Birthday Treat', 'birthday', [$this->email()], ['allow_reentry' => true]);
        $lapse    = $this->journey('We Miss You', 'no_purchase', [$this->email(), $this->wait(1), $this->email()], ['trigger_days' => 30]);

        // Cara has gone 30 days without a purchase since it was made active: she enters; Dina's lapse came before it, and Eva bought again.
        $this->travel(1)->hours();
        $this->assertSame(['cara@example.test'], array_keys($this->runJourneys()));
        $this->assertSame([[$cara, 'active', 3, null]], $this->enrolments($lapse));
        $this->assertStringStartsWith('lapse:2026-10-21', DB::table('marketing_journey_enrolments')->where('journey_id', $lapse)->value('event_key'));

        // Paused, it enters no one and moves no one on; resumed, what happened meanwhile does not enter it.
        $this->postJson(self::JOURNEYS."/{$lapse}/pause")->assertOk();
        $this->travel(1)->days();
        $sent = $this->runJourneys();
        $this->assertSame([[$cara, 'active', 3, null]], $this->enrolments($lapse));

        // Meanwhile, past midnight in Dhaka, Asha's birthday entered her into the other - once.
        $this->assertSame(['asha@example.test'], array_keys($sent));
        $this->assertSame([[$asha, 'completed', 2, null]], $this->enrolments($birthday));
        $this->assertSame('birthday:2026', DB::table('marketing_journey_enrolments')->where('journey_id', $birthday)->value('event_key'));
        $this->runJourneys();
        $this->assertCount(1, $this->enrolments($birthday));

        $this->postJson(self::JOURNEYS."/{$lapse}/resume")->assertOk();
        $this->assertSame(['cara@example.test'], array_keys($this->runJourneys()));
        $this->assertSame([[$cara, 'completed', 4, null]], $this->enrolments($lapse));
        $this->assertNotContains($fay, DB::table('marketing_journey_enrolments')->pluck('contact_id')->all());
    }

    /** Doc 21 Phase J5b: the sales made to a copy stay with it once it is merged, and are the kept one's to a journey. */
    public function test_held_back_by_izsuite_its_contacts_wait_where_they_are_and_go_on_from_there(): void
    {
        $id = $this->journey('Welcome Series', 'new_contact', [$this->email(), $this->wait(1), $this->email()]);
        $this->travel(1)->minutes();
        $asha = $this->contact('Asha Rahman', 'asha@example.test');
        $this->assertSame(['asha@example.test'], array_keys($this->runJourneys()));
        $before = $this->enrolments($id);

        // Asha's day passes and Bina is added: nobody moves, enters or is e-mailed.
        $this->holdBack(FeatureCatalog::JOURNEYS);
        $bina = $this->contact('Bina Roy', 'bina@example.test');
        $this->travel(2)->days();
        $this->assertSame([], $this->runJourneys());
        $this->assertSame($before, $this->enrolments($id));
        $this->getJson(self::JOURNEYS."/{$id}")->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);

        // Active as before, with nobody resuming it: Asha goes on to her second e-mail, Bina gets her first.
        $this->giveBack(FeatureCatalog::JOURNEYS);
        $this->assertEqualsCanonicalizing(['asha@example.test', 'bina@example.test'], array_keys($this->runJourneys()));
        $this->assertSame([[$asha, 'completed'], [$bina, 'active']], array_map(fn (array $row) => array_slice($row, 0, 2), $this->enrolments($id)));
        $this->getJson(self::JOURNEYS."/{$id}")->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_what_a_copy_bought_before_it_was_merged_counts_as_the_kept_ones(): void
    {
        [$cara, $dina, $eva, $fay, $gita] = array_map(fn (string $name) => $this->contact("{$name} Khan", strtolower($name).'@example.test'), ['Cara', 'Dina', 'Eva', 'Fay', 'Gita']);
        $merge = fn (int $kept, int $copy) => $this->postJson("/api/v1/contacts/{$kept}/merge", ['merged_id' => $copy])->assertOk();
        $copy  = fn (string $name) => $this->contact($name, null, false);

        // Cara and Eva last bought in their own names 30 days ago; a copy of a copy of Cara bought yesterday, a copy of Eva long before.
        $this->invoice($cara, now()->subDays(30)->addHour());
        $this->invoice($eva, now()->subDays(30)->addHour());
        [$first, $second, $third, $fourth, $fifth] = array_map($copy, ['C. Khan', 'C Khan', 'E. Khan', 'D. Khan', 'G. Khan']);
        $this->invoice($first, now()->subDay());
        $this->invoice($third, now()->subDays(60));
        $this->invoice($fourth, now()->subDays(60));
        $merge($second, $first);
        $merge($cara, $second);
        $merge($eva, $third);
        $merge($dina, $fourth);

        $this->travel(1)->minutes();
        $lapse  = $this->journey('We Miss You', 'no_purchase', [$this->email()], ['trigger_days' => 30]);
        $bought = $this->journey('Thank You', 'first_purchase', [$this->email()]);

        // Eva is missed, Cara is not. Dina's first purchase was made as her copy, Fay's is now.
        $this->travel(1)->hours();
        $this->invoice($dina);
        $this->invoice($fay);
        $this->assertSame(['eva@example.test', 'fay@example.test'], collect($this->runJourneys())->keys()->sort()->values()->all());
        $this->assertSame([[$eva, 'completed', 2, null]], $this->enrolments($lapse));
        $this->assertSame([[$fay, 'completed', 2, null]], $this->enrolments($bought));

        // Gita waits in a journey left on buying; her copy bought since she entered it, and is merged into her.
        $birthday = $this->journey('Birthday Treat', 'birthday', [$this->email(), $this->wait(1), $this->email()], ['exit_condition' => 'purchase']);
        Contact::query()->whereKey($gita)->update(['birthday_day' => 21, 'birthday_month' => 11]);
        $this->travel(1)->days();
        $this->assertSame(['gita@example.test'], array_keys($this->runJourneys()));
        $this->travel(1)->hours();
        $this->invoice($fifth);
        $merge($gita, $fifth);
        $this->travel(1)->days();
        $this->assertSame([], $this->runJourneys());
        $this->assertSame([[$gita, 'exited', 3, 'exit_condition']], $this->enrolments($birthday));
    }
}
