<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase B2a: audiences (21.8) - static ones, their contacts put in by
 * hand - made, filled and deleted under Manage Audiences, seen with View
 * Marketing, with the preview of who they would reach: on each channel how
 * their active contacts stand, as the Overview counts them, and how many are
 * eligible - subscribed, not suppressed, with an address, each address once.
 * Moved by a merge, in the business data export, read only with Marketing off.
 */
class MarketingAudiencesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const AUDIENCES = '/api/v1/marketing/audiences';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->getJson('/api/v1/business-settings/marketing/purposes')->assertOk();
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function contact(string $name, array $details = [], ?Workspace $business = null): int
    {
        return Contact::query()->create(['workspace_id' => ($business ?? $this->business)->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true, ...$details])->id;
    }

    private function audience(string $name): int
    {
        return $this->postJson(self::AUDIENCES, ['name' => $name])->assertCreated()->json('data.id');
    }

    private function fill(int $audience, int ...$contacts): void
    {
        foreach ($contacts as $contact) {
            $this->postJson(self::AUDIENCES."/{$audience}/contacts", ['contact_id' => $contact])->assertCreated();
        }
    }

    /** Contact $contact's answer for Newsletters on $channel. */
    private function answer(int $contact, string $channel, string $status = 'given'): void
    {
        $purpose = CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'consent_purpose')->where('name', 'Newsletters')->value('id');
        $this->postJson("/api/v1/marketing/contacts/{$contact}/consents", ['purpose_id' => $purpose, 'channel' => $channel, 'status' => $status, 'source' => 'web_form'])->assertCreated();
    }

    private function logged(string $description): bool
    {
        return ActivityLog::query()->where('description', $description)->exists();
    }

    public function test_static_audiences_are_made_filled_renamed_and_deleted(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test', 'phone' => '+8801711000001']);
        $nadia = $this->contact('Nadia Islam', ['email' => 'nadia@example.test', 'phone' => '+8801711000002']);

        // Added: static and empty, its name trimmed, logged; a name taken refused, whatever its case.
        $this->postJson(self::AUDIENCES, ['name' => '  Newsletter  ', 'description' => 'Monthly news.'])->assertCreated()
            ->assertExactJson(['message' => 'Audience added.', 'data' => ['id' => 1, 'name' => 'Newsletter', 'description' => 'Monthly news.', 'type' => 'static', 'members_count' => 0, 'filters' => null]]);
        $this->assertTrue($this->logged('Added audience Newsletter'));
        $this->postJson(self::AUDIENCES, ['name' => 'newsletter'])->assertUnprocessable()->assertJsonPath('errors.name.0', 'An audience named newsletter exists already.');
        $this->postJson(self::AUDIENCES, ['name' => ''])->assertUnprocessable()->assertJsonPath('errors.name.0', 'Give the audience a name.');
        $this->postJson(self::AUDIENCES, ['name' => str_repeat('a', 101)])->assertUnprocessable()->assertJsonPath('errors.name.0', "An audience's name can be at most 100 characters.");
        $this->audience('VIP Launch');

        // Listed by name, a page at a time, and searched.
        $this->getJson(self::AUDIENCES)->assertOk()
            ->assertJsonPath('data.0.name', 'Newsletter')->assertJsonPath('data.1.name', 'VIP Launch')->assertJsonPath('pagination.total', 2);
        $this->assertSame(['VIP Launch'], array_column($this->getJson(self::AUDIENCES.'?search=vip')->json('data'), 'name'));

        // Contacts put in: each once, the business's own, not one merged into another - each logged on the contact.
        $this->postJson(self::AUDIENCES.'/1/contacts', ['contact_id' => $karim])->assertCreated()
            ->assertExactJson(['message' => 'Added to the audience.', 'data' => ['id' => 1, 'name' => 'Newsletter', 'description' => 'Monthly news.', 'type' => 'static', 'members_count' => 1]]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Added Karim Rahman to audience Newsletter')->where('model_id', $karim)->exists());
        $this->postJson(self::AUDIENCES.'/1/contacts', ['contact_id' => $karim])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Karim Rahman is in this audience already.');
        $other = $this->contact('Somebody Else', [], $this->businessOf(User::factory()->create()));
        $this->postJson(self::AUDIENCES.'/1/contacts', ['contact_id' => $other])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Choose one of your contacts.');
        $merged = $this->contact('Karim R.', ['is_active' => false]);
        Contact::query()->whereKey($merged)->update(['merged_into_id' => $karim]);
        $this->postJson(self::AUDIENCES.'/1/contacts', ['contact_id' => $merged])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Karim R. was merged into another contact: add that one.');
        $this->postJson(self::AUDIENCES.'/1/contacts', [])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Choose a contact to add.');
        $this->travel(1)->hours();
        $this->postJson(self::AUDIENCES.'/1/contacts', ['contact_id' => $nadia])->assertCreated()->assertJsonPath('data.members_count', 2);

        // Its contacts by name, a page at a time, each with when it was put in; searched by name, e-mail or phone.
        $this->getJson(self::AUDIENCES.'/1/contacts')->assertOk()
            ->assertJsonPath('data.0', ['id' => $karim, 'name' => 'Karim Rahman', 'email' => 'karim@example.test', 'phone' => '+8801711000001', 'contact_type' => 'individual', 'is_active' => true, 'added_at' => '2026-11-20T06:00:00+00:00'])
            ->assertJsonPath('data.1.name', 'Nadia Islam')->assertJsonPath('pagination.total', 2);
        $this->assertSame(['Nadia Islam'], array_column($this->getJson(self::AUDIENCES.'/1/contacts?search=000002')->json('data'), 'name'));

        // Renamed and described anew, logged with what changed; a name taken refused.
        $this->putJson(self::AUDIENCES.'/1', ['name' => 'vip launch'])->assertUnprocessable()->assertJsonPath('errors.name.0', 'An audience named vip launch exists already.');
        $this->putJson(self::AUDIENCES.'/1', ['name' => 'Monthly Newsletter', 'description' => ''])->assertOk()
            ->assertExactJson(['message' => 'Audience saved.', 'data' => ['id' => 1, 'name' => 'Monthly Newsletter', 'description' => null, 'type' => 'static', 'members_count' => 2, 'filters' => null]]);
        $this->assertSame(['name', 'description'], ActivityLog::query()->where('description', 'Renamed audience Newsletter to Monthly Newsletter')->sole()->properties['fields']);

        // Taken out, logged; one not in it is not found.
        $this->deleteJson(self::AUDIENCES."/1/contacts/{$nadia}")->assertOk()
            ->assertJsonPath('message', 'Taken out of the audience.')->assertJsonPath('data.members_count', 1);
        $this->assertTrue($this->logged('Removed Nadia Islam from audience Monthly Newsletter'));
        $this->deleteJson(self::AUDIENCES."/1/contacts/{$nadia}")->assertNotFound();

        // Deleted: its contacts stay as they were; logged with how many were in it.
        $this->deleteJson(self::AUDIENCES.'/1')->assertOk()->assertExactJson(['message' => 'Audience deleted. Its contacts stay as they were.']);
        $this->assertTrue($this->logged('Deleted audience Monthly Newsletter (1 contact was in it)'));
        $this->assertNotNull(Contact::query()->find($karim));
        $this->assertSame(0, DB::table('audience_contacts')->where('audience_id', 1)->count());
        $this->getJson(self::AUDIENCES.'/1')->assertNotFound();
    }

    public function test_the_preview_counts_who_is_eligible_on_each_channel(): void
    {
        $karim    = $this->contact('Karim Rahman', ['email' => 'karim@example.test', 'phone' => '+8801711000001']);
        $copy     = $this->contact('Karim R.', ['email' => ' KARIM@example.test', 'phone' => '+880 1711-000001']);
        $salma    = $this->contact('Salma Begum', ['phone' => '+8801711000003']);
        $nadia    = $this->contact('Nadia Islam', ['email' => 'nadia@example.test']);
        $rahim    = $this->contact('Rahim Uddin', ['email' => 'rahim@example.test']);
        $archived = $this->contact('Old Customer', ['email' => 'old@example.test']);
        $outside  = $this->contact('Not In It', ['email' => 'outside@example.test']);

        foreach ([$karim, $copy, $salma, $nadia, $archived, $outside] as $contact) {
            $this->answer($contact, 'email');
        }
        $this->answer($karim, 'sms');
        $this->answer($copy, 'sms');
        $this->answer($salma, 'push');
        $this->answer($rahim, 'email', 'refused');
        $this->postJson('/api/v1/business-settings/marketing/suppressions', ['channel' => 'email', 'address' => 'nadia@example.test', 'reason' => 'blocked'])->assertCreated();
        Contact::query()->whereKey($archived)->update(['is_active' => false]);

        $audience = $this->audience('Everyone Who Bought');
        $this->fill($audience, $karim, $copy, $salma, $nadia, $rahim, $archived);

        // Six in it, five active. E-mail: three subscribed, but Salma has no address and the two Karims share one - one eligible.
        $preview = $this->getJson(self::AUDIENCES."/{$audience}/preview")->assertOk();
        $this->assertSame(6, $preview->json('data.contacts'));
        $this->assertSame(5, $preview->json('data.active'));
        $channels = collect($preview->json('data.channels'))->keyBy('channel');
        $this->assertSame(['channel' => 'email', 'eligible' => 1, 'subscribed' => 3, 'pending' => 0, 'unsubscribed' => 1, 'suppressed' => 1, 'invalid' => 0, 'not_set' => 0], $channels['email']);
        // SMS: the two Karims' phones are one number, typed two ways.
        $this->assertSame(['channel' => 'sms', 'eligible' => 1, 'subscribed' => 2, 'pending' => 0, 'unsubscribed' => 0, 'suppressed' => 0, 'invalid' => 0, 'not_set' => 3], $channels['sms']);
        // Push needs no address.
        $this->assertSame(1, $channels['push']['eligible']);
        $this->assertSame(['email', 'sms', 'messaging', 'push', 'phone'], $channels->keys()->all());
        $this->assertSame(5, $channels['phone']['not_set']);

        // The Overview still counts every active contact - the one outside the audience too.
        $overview = collect($this->getJson('/api/v1/marketing/overview')->assertOk()->json('data.channels'))->keyBy('channel');
        $this->assertSame(4, $overview['email']['subscribed']);

        // An empty audience: nothing to count.
        $empty = $this->audience('Nobody Yet');
        $this->getJson(self::AUDIENCES."/{$empty}/preview")->assertOk()->assertJsonPath('data.contacts', 0)->assertJsonPath('data.active', 0)
            ->assertJsonPath('data.channels.0', ['channel' => 'email', 'eligible' => 0, 'subscribed' => 0, 'pending' => 0, 'unsubscribed' => 0, 'suppressed' => 0, 'invalid' => 0, 'not_set' => 0]);
    }

    public function test_permissions_merges_and_marketing_off(): void
    {
        $karim      = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);
        $copy       = $this->contact('Karim Rahman', ['phone' => '+8801711000001']);
        $newsletter = $this->audience('Newsletter');
        $launch     = $this->audience('Launch');
        $this->fill($newsletter, $karim, $copy);
        $this->fill($launch, $copy);

        // View Marketing sees them; changing them takes Manage Audiences.
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view']));
        $this->getJson(self::AUDIENCES)->assertOk();
        $this->getJson(self::AUDIENCES."/{$newsletter}")->assertOk();
        $this->getJson(self::AUDIENCES."/{$newsletter}/contacts")->assertOk();
        $this->getJson(self::AUDIENCES."/{$newsletter}/preview")->assertOk();
        $this->postJson(self::AUDIENCES, ['name' => 'Staff'])->assertForbidden();
        $this->putJson(self::AUDIENCES."/{$newsletter}", ['name' => 'News'])->assertForbidden();
        $this->deleteJson(self::AUDIENCES."/{$newsletter}")->assertForbidden();
        $this->postJson(self::AUDIENCES."/{$launch}/contacts", ['contact_id' => $karim])->assertForbidden();
        $this->deleteJson(self::AUDIENCES."/{$newsletter}/contacts/{$karim}")->assertForbidden();
        Sanctum::actingAs($this->member(['contacts.view']));
        $this->getJson(self::AUDIENCES)->assertForbidden();
        $this->getJson(self::AUDIENCES."/{$newsletter}/preview")->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view', 'marketing.audiences.manage']));
        $this->postJson(self::AUDIENCES, ['name' => 'Staff'])->assertCreated();
        Sanctum::actingAs($this->user);

        // Merged: the copy's places go to the one kept - Newsletter, which it is in, once.
        $preview = $this->getJson("/api/v1/contacts/{$karim}/merge?merged_id={$copy}")->assertOk();
        $this->assertSame(1, $preview->json('data.moving.audiences'));
        $this->postJson("/api/v1/contacts/{$karim}/merge", ['merged_id' => $copy])->assertOk();
        $this->assertSame([$karim], array_column($this->getJson(self::AUDIENCES."/{$launch}/contacts")->json('data'), 'id'));
        $this->getJson(self::AUDIENCES."/{$newsletter}")->assertJsonPath('data.members_count', 1);

        // Marketing off: still seen and previewed, no longer changed.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::AUDIENCES)->assertOk()->assertJsonCount(3, 'data');
        $this->getJson(self::AUDIENCES."/{$newsletter}/preview")->assertOk()->assertJsonPath('data.contacts', 1);
        $this->postJson(self::AUDIENCES, ['name' => 'Later'])->assertForbidden();
        $this->deleteJson(self::AUDIENCES."/{$newsletter}/contacts/{$karim}")->assertForbidden();
    }
}
