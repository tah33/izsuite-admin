<?php

namespace Tests\Feature;

use App\Jobs\CheckImportRows;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\Import;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Transfer\ImportService;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase F3: usage imported from a CSV file (section 20.23) - each
 * row's metric code, subscription number, day, quantity and reference -
 * matched, checked as Record Usage checks it, possible duplicates found
 * among the usage recorded and the file's rows, and added as whoever
 * started the import, at their locations: under Import Usage, while
 * Subscriptions is on.
 */
class CustomerUsageImportTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chattogram;

    private Contact $karim;

    private Item $support;

    /** @var array<string, CustomerUsageMetric> */
    private array $metrics = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        Storage::fake('local');
        $this->offerSalesLite();

        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 2]);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'date_format' => 'd M Y'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->chattogram = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->support    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        foreach ([['CALLS', 'API Calls', 'call'], ['STORAGE', 'Storage', 'GB'], ['SMS', 'Text Messages', 'message']] as [$code, $name, $unit]) {
            $this->postJson('/api/v1/subscriptions/usage-metrics', ['code' => $code, 'name' => $name, 'unit' => $unit])->assertCreated();
            $this->metrics[$code] = CustomerUsageMetric::query()->where('code', $code)->sole();
        }

        $this->travelToDay('2027-01-01');
    }

    /** Usage: support at $50.00 monthly in advance, 1,000 API calls included at $0.02 a call - and an add-on, 10 GB of storage included at $0.50 a GB. */
    private function plan(): array
    {
        return $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'USE', 'name' => 'Usage', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
                ['item_id' => $this->support->id, 'description' => 'API calls', 'billing_model' => 'metered', 'usage_metric_id' => $this->metrics['CALLS']->id, 'included_quantity' => '1000', 'unit_price' => '0.02'],
            ],
            'addons' => [
                ['item_id' => $this->support->id, 'description' => 'Storage', 'billing_model' => 'metered', 'usage_metric_id' => $this->metrics['STORAGE']->id, 'included_quantity' => '10', 'unit_price' => '0.50'],
            ],
        ])->assertCreated()->json('data');
    }

    /** Karim on $plan at Dhaka from today, with its storage add-on, activated at once - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = []): array
    {
        $today = $this->today();

        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $today, 'anchor_date' => $today,
            'lines' => [['quantity' => null], ['quantity' => null]], 'addons' => [['index' => 0]],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    private function upload(string $content, string $name = 'usage.csv'): TestResponse
    {
        return $this->post('/api/v1/imports', ['kind' => 'usage', 'file' => UploadedFile::fake()->createWithContent($name, $content)], ['Accept' => 'application/json']);
    }

    /** The rows of a downloaded CSV: its byte-order mark gone, each line split into cells. */
    private function csv(TestResponse $response): array
    {
        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), preg_split('/\r?\n/', trim(substr($content, 3))));
    }

    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create(['first_name' => 'Rina', 'last_name' => 'Akter']);
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    private function today(): string
    {
        return app(BusinessCalendar::class)->today($this->business)->toDateString();
    }

    private function travelToDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 09:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    public function test_the_template_has_the_usage_columns_and_an_example_row(): void
    {
        $csv = $this->csv($this->get('/api/v1/imports/usage/template', ['Accept' => 'application/json'])->assertOk()->assertDownload('usage-import-template.csv'));

        $this->assertSame(['Metric Code', 'Subscription Number', 'Day', 'Quantity', 'Reference'], $csv[0]);
        $this->assertSame(['CALLS', 'SUB-00001', now()->toDateString(), '1250', 'LOG-0001'], $csv[1]);
    }

    public function test_usage_is_matched_checked_as_recording_it_is_and_added(): void
    {
        $this->subscribe($this->plan());
        $this->travelToDay('2027-01-20');
        $recorded = $this->postJson(self::SUBSCRIPTIONS.'/1/usage', ['usage_metric_id' => $this->metrics['CALLS']->id, 'used_on' => '2027-01-10', 'quantity' => '500', 'reference' => 'LOG-0110'])->assertCreated()->json('data');

        $import = $this->upload(implode("\n", [
            'Metric,Subscription,Date,Qty,Ref',
            'CALLS,SUB-00001,2027-01-14,"1,250",LOG-0114',
            'storage,SUB-00001,15 Jan 2027,2.5,',
            'SMS,SUB-00001,2027-01-14,10,',
            'MINUTES,SUB-00001,2027-01-14,10,',
            'CALLS,SUB-00009,2027-01-14,10,',
            'CALLS,SUB-00001,31/02/2027,10,',
            'CALLS,SUB-00001,2027-01-25,10,',
            'CALLS,SUB-00001,2027-01-15,0,',
            'CALLS,SUB-00001,2027-01-15,7,LOG-0110',
            'CALLS,SUB-00001,10/1/2027,500,',
            'CALLS,SUB-00001,2027-01-14,1250,LOG-0114B',
            'CALLS,SUB-00001,2027-01-16,30,log-0114',
        ]))->assertCreated()->assertJsonPath('data.row_count', 12)->json('data');

        // Matched by a word that means each field.
        $this->assertSame(['metric' => 0, 'subscription' => 1, 'used_on' => 2, 'quantity' => 3, 'reference' => 4], $import['mapping']);

        $this->putJson("/api/v1/imports/{$import['id']}/mapping", ['mapping' => $import['mapping']])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.summary', ['rows' => 12, 'ready' => 2, 'duplicates' => 2, 'errors' => 8]);

        $ready = $this->getJson("/api/v1/imports/{$import['id']}/rows?show=ready")->assertOk()->json('data');
        $this->assertSame(
            [[2, 'SUB-00001 · API Calls', '1,250 on 14 Jan 2027'], [3, 'SUB-00001 · Storage', '2.5 on 15 Jan 2027']],
            array_map(fn (array $row) => [$row['line'], $row['name'], $row['detail']], $ready),
        );

        // Every check Record Usage makes - and a reference once in a file, in any case.
        $errors = $this->getJson("/api/v1/imports/{$import['id']}/rows?show=errors")->json('data');
        $this->assertSame([
            4  => ['metric' => 'SUB-00001 does not meter that: choose one of the metrics it meters.'],
            5  => ['metric' => 'No usage metric has the code "MINUTES".'],
            6  => ['subscription' => 'No subscription at your locations has the number "SUB-00009".'],
            7  => ['used_on' => '"31/02/2027" is not a day this can read: write it as 2026-12-31.'],
            8  => ['used_on' => 'A day to come: usage is recorded once it is used.'],
            9  => ['quantity' => 'Enter more than 0.'],
            10 => ['reference' => "Usage 1 of SUB-00001's API Calls has this reference already."],
            13 => ['reference' => 'Row 2 of this file has the same Reference.'],
        ], array_combine(array_column($errors, 'line'), array_column($errors, 'errors')));

        // Usage recorded of the same metric, day and quantity - or another row of the file - may be the same usage.
        $duplicates = $this->getJson("/api/v1/imports/{$import['id']}/rows?show=duplicates")->json('data');
        $this->assertSame([11, 12], array_column($duplicates, 'line'));
        $this->assertSame([['id' => $recorded['id'], 'number' => 'SUB-00001/1', 'name' => 'API Calls, 500 on 10 Jan 2027', 'matched_on' => ['usage']]], $duplicates[0]['duplicates']);
        $this->assertSame([['row' => 2, 'matched_on' => ['usage']]], $duplicates[1]['duplicates']);
        $this->assertSame(1, CustomerUsageRecord::count());

        $this->postJson("/api/v1/imports/{$import['id']}/run", ['include' => [11]])
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.result', ['created' => 3, 'skipped' => 9, 'failed' => 0]);

        // Recorded as its owner records usage: approved at once, numbered on.
        $this->assertSame(
            [[1, 'CALLS', '2027-01-10', '500.000', 'LOG-0110'], [2, 'CALLS', '2027-01-14', '1250.000', 'LOG-0114'], [3, 'STORAGE', '2027-01-15', '2.500', null], [4, 'CALLS', '2027-01-10', '500.000', null]],
            CustomerUsageRecord::query()->with('metric')->orderBy('number')->get()->map(fn (CustomerUsageRecord $record) => [$record->number, $record->metric->code, $record->used_on->toDateString(), $record->quantity, $record->reference])->all(),
        );
        $added = CustomerUsageRecord::query()->where('number', '>', 1)->get();
        $this->assertSame([CustomerUsageRecord::APPROVED], $added->pluck('status')->unique()->values()->all());
        $this->assertSame([$this->user->id], $added->pluck('recorded_by')->merge($added->pluck('approved_by'))->unique()->values()->all());

        // The import logs once, not each row.
        $this->assertSame(
            ['Recorded usage 1 of subscription SUB-00001: API Calls (CALLS), 500 on 10 Jan 2027', 'Imported 3 usage records from "usage.csv"'],
            ActivityLog::query()->where(fn ($query) => $query->where('description', 'like', 'Recorded usage%')->orWhere('description', 'like', 'Imported%'))->orderBy('id')->pluck('description')->all(),
        );
        $this->assertSame($this->user->id, ActivityLog::query()->where('description', 'like', 'Imported%')->value('user_id'));
    }

    public function test_usage_is_checked_and_added_as_whoever_started_the_import_at_their_locations(): void
    {
        $plan = $this->plan();
        $this->subscribe($plan);
        $this->subscribe($plan, ['location_id' => $this->chattogram->id]);
        $this->travelToDay('2027-01-20');

        $importer = $this->member(['subscriptions.usage.import'], [$this->dhaka->id]);
        Sanctum::actingAs($importer);
        $import = $this->upload("Metric Code,Subscription Number,Day,Quantity\nCALLS,SUB-00001,2027-01-14,100\nCALLS,SUB-00002,2027-01-14,100")->assertCreated()->json('data');

        // Checked by the job with nobody signed in - as the queue checks it.
        Import::query()->findOrFail($import['id'])->forceFill(['mapping' => $import['mapping'], 'status' => Import::CHECKING])->save();
        $this->app['auth']->forgetGuards();
        $this->assertNull(auth()->id());
        (new CheckImportRows($import['id']))->handle(app(ImportService::class));

        Sanctum::actingAs($importer);
        $rows = $this->getJson("/api/v1/imports/{$import['id']}/rows")->assertOk()->json('data');
        $this->assertSame([[], ['subscription' => 'No subscription at your locations has the number "SUB-00002".']], array_column($rows, 'errors'));

        // Added as they record usage: waiting for approval, as they may not approve it.
        $this->postJson("/api/v1/imports/{$import['id']}/run", ['include' => []])->assertOk()->assertJsonPath('data.result', ['created' => 1, 'skipped' => 1, 'failed' => 0]);
        $record = CustomerUsageRecord::query()->with('subscription')->sole();
        $this->assertSame(['SUB-00001', CustomerUsageRecord::PENDING, $importer->id, null], [$record->subscription->number, $record->status, $record->recorded_by, $record->approved_by]);
    }

    public function test_usage_is_imported_only_under_import_usage_while_subscriptions_is_on(): void
    {
        $file = "Metric Code,Subscription Number,Day,Quantity\nCALLS,SUB-00001,2027-01-01,1";

        // Import Usage needs Record Usage - and, through it, View Subscriptions.
        $this->assertContains('subscriptions.usage.record', Permissions::expand(['subscriptions.usage.import']));
        $this->assertContains('subscriptions.subscriptions.view', Permissions::expand(['subscriptions.usage.import']));

        // Recording and approving usage is not importing it.
        Sanctum::actingAs($this->member(['subscriptions.usage.record', 'subscriptions.usage.approve']));
        $this->getJson('/api/v1/imports/usage/template')->assertForbidden();
        $this->upload($file)->assertForbidden();

        Sanctum::actingAs($this->user);
        $started = $this->upload($file)->assertCreated()->json('data');

        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->getJson('/api/v1/imports/usage/template')->assertForbidden()->assertJsonPath('message', 'This app is not turned on for your business.');
        $this->upload($file)->assertForbidden()->assertJsonPath('message', 'This app is not turned on for your business.');
        $this->getJson("/api/v1/imports/{$started['id']}")->assertForbidden();
    }
}
