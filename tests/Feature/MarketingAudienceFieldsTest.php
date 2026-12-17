<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\AudienceField;
use App\Models\User\Contact;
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
 * Doc 21 Phase B3b: Settings' Audience fields (21.31) - the business's own
 * fields on its contacts, a sensitive one with the lawful basis for using it
 * (21.8) - added, changed, ordered, switched off and deleted under the
 * Marketing settings; each contact's values in them, checked as their type,
 * seen with View Marketing and changed under Manage Audiences, a sensitive
 * one's values kept out of the log; moved by a merge, gone with the contact,
 * and read only while Marketing is off.
 */
class MarketingAudienceFieldsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const FIELDS = '/api/v1/business-settings/marketing/audience-fields';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-12-17 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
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

    private function field(string $name, string $type, array $more = []): int
    {
        return $this->postJson(self::FIELDS, ['name' => $name, 'type' => $type, ...$more])->assertCreated()->json('data.id');
    }

    /** Contact $id's values as their page shows them, by field name. */
    private function valuesOf(int $id): array
    {
        return array_column($this->getJson("/api/v1/marketing/contacts/{$id}/audience-fields")->assertOk()->json('data'), 'value', 'name');
    }

    private function setValues(int $id, array $values)
    {
        return $this->putJson("/api/v1/marketing/contacts/{$id}/audience-fields", ['values' => $values]);
    }

    private function names(): array
    {
        return array_column($this->getJson(self::FIELDS)->assertOk()->json('data'), 'name');
    }

    private function logged(string $description): bool
    {
        return ActivityLog::query()->where('description', $description)->exists();
    }

    public function test_fields_are_added_changed_ordered_switched_off_and_deleted(): void
    {
        $this->getJson(self::FIELDS)->assertOk()->assertExactJson(['data' => []]);

        // Each type; a choice with its options and no other with any; a name the business's own whatever its case.
        $colour = $this->field('Favourite Colour', 'text');
        $tier   = $this->postJson(self::FIELDS, ['name' => 'Membership Tier', 'type' => 'choice', 'options' => ['Gold', 'Silver', 'Bronze']])
            ->assertCreated()->assertJsonPath('message', 'Field added.')
            ->assertJsonPath('data', ['id' => $colour + 1, 'name' => 'Membership Tier', 'type' => 'choice', 'options' => ['Gold', 'Silver', 'Bronze'], 'is_sensitive' => false, 'lawful_basis' => null, 'is_active' => true, 'contacts' => 0])
            ->json('data.id');
        $this->assertTrue($this->logged('Added the audience field "Membership Tier"'));
        $this->postJson(self::FIELDS, ['name' => 'Size', 'type' => 'choice'])->assertJsonValidationErrors(['options' => 'Give the choice its options, one to a line.']);
        $this->postJson(self::FIELDS, ['name' => 'Size', 'type' => 'number', 'options' => ['1']])->assertJsonValidationErrors(['options' => 'Only a choice has options.']);
        $this->postJson(self::FIELDS, ['name' => 'Size', 'type' => 'choice', 'options' => ['Small', 'small']])->assertJsonValidationErrors(['options.1' => 'Name each option once.']);
        $this->postJson(self::FIELDS, ['name' => 'Size', 'type' => 'colour'])->assertJsonValidationErrors('type');
        $this->postJson(self::FIELDS, ['name' => 'favourite colour', 'type' => 'text'])->assertJsonValidationErrors(['name' => 'Another audience field has this name.']);

        // A sensitive one keeps the lawful basis for using it; another drops one given.
        $health = $this->postJson(self::FIELDS, ['name' => 'Health Condition', 'type' => 'text', 'is_sensitive' => true, 'lawful_basis' => '  Explicit consent, recorded at sign-up.  '])
            ->assertCreated()->assertJsonPath('data.is_sensitive', true)->assertJsonPath('data.lawful_basis', 'Explicit consent, recorded at sign-up.')->json('data.id');
        $this->postJson(self::FIELDS, ['name' => 'Preferred Store', 'type' => 'text', 'lawful_basis' => 'Not needed'])->assertCreated()->assertJsonPath('data.lawful_basis', null);
        $this->field('Has Children', 'yes_no');
        $this->field('Anniversary', 'date');
        $this->assertSame(['Favourite Colour', 'Membership Tier', 'Health Condition', 'Preferred Store', 'Has Children', 'Anniversary'], $this->names());

        // Put in order: every one of the business's, once each.
        $ids = array_column($this->getJson(self::FIELDS)->json('data'), 'id');
        $this->putJson(self::FIELDS.'/order', ['ids' => array_reverse($ids)])->assertOk()->assertJsonPath('message', 'Order saved.')->assertJsonPath('data.0.name', 'Anniversary');
        $this->assertSame(['Anniversary', 'Has Children', 'Preferred Store', 'Health Condition', 'Membership Tier', 'Favourite Colour'], $this->names());
        $this->assertTrue($this->logged('Changed the order of the audience fields'));
        $this->putJson(self::FIELDS.'/order', ['ids' => array_slice($ids, 1)])->assertJsonValidationErrors(['ids' => 'Put every field in the order, once each.']);
        $this->putJson(self::FIELDS.'/order', ['ids' => [...array_slice($ids, 1), 999]])->assertJsonValidationErrors('ids');

        // Changed - its type too while no contact has a value in it - and deleted then.
        $store = $ids[3];
        $this->putJson(self::FIELDS."/{$store}", ['name' => 'Home Store', 'type' => 'choice', 'options' => ['Dhanmondi', 'Gulshan']])
            ->assertOk()->assertJsonPath('message', 'Field saved.')->assertJsonPath('data.type', 'choice')->assertJsonPath('data.options', ['Dhanmondi', 'Gulshan']);
        $this->assertTrue($this->logged('Updated the audience field "Home Store"'));
        $this->deleteJson(self::FIELDS."/{$store}")->assertOk()->assertJsonPath('message', 'Field deleted.');
        $this->assertTrue($this->logged('Deleted the audience field "Home Store"'));

        // Once a contact has a value: its type stays and it is switched off, not deleted - its values kept.
        $nadia = $this->contact('Nadia Rahman');
        $this->setValues($nadia, [$tier => 'Gold', $colour => 'Blue'])->assertOk();
        $this->getJson(self::FIELDS)->assertJsonPath('data.3.name', 'Membership Tier')->assertJsonPath('data.3.contacts', 1);
        $this->putJson(self::FIELDS."/{$tier}", ['name' => 'Tier', 'type' => 'text'])->assertJsonValidationErrors(['type' => 'Contacts have values in it, so its type stays.']);
        $this->deleteJson(self::FIELDS."/{$tier}")->assertStatus(409)->assertJsonPath('message', 'Contacts have values in it, so it stays. Switch it off instead.');
        $this->putJson(self::FIELDS."/{$tier}", ['name' => 'Tier', 'type' => 'choice', 'options' => ['Gold', 'Silver'], 'is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(['Anniversary', 'Has Children', 'Health Condition', 'Favourite Colour'], array_keys($this->valuesOf($nadia)));
        $this->setValues($nadia, [$tier => 'Silver'])->assertJsonValidationErrors(["values.{$tier}" => 'Choose one of your audience fields.']);
        $this->putJson(self::FIELDS."/{$tier}", ['name' => 'Tier', 'type' => 'choice', 'options' => ['Gold', 'Silver'], 'is_active' => true])->assertOk();
        $this->assertSame('Gold', $this->valuesOf($nadia)['Tier']);

        // Another business's fields are not this one's, nor is their name taken here.
        $theirs = AudienceField::query()->create(['workspace_id' => $this->businessOf(User::factory()->create())->id, 'name' => 'Loyalty Number', 'type' => 'text']);
        $this->putJson(self::FIELDS."/{$theirs->id}", ['name' => 'Mine', 'type' => 'text'])->assertNotFound();
        $this->deleteJson(self::FIELDS."/{$theirs->id}")->assertNotFound();
        $this->putJson(self::FIELDS.'/order', ['ids' => [...array_column($this->getJson(self::FIELDS)->json('data'), 'id'), $theirs->id]])->assertJsonValidationErrors('ids');
        $this->field('Loyalty Number', 'text');

        // Up to 30 a business.
        foreach (range(1, AudienceField::MAX_FIELDS - 6) as $n) {
            AudienceField::query()->create(['workspace_id' => $this->business->id, 'name' => "Extra {$n}", 'type' => 'text', 'position' => 10 + $n]);
        }
        $this->postJson(self::FIELDS, ['name' => 'One Too Many', 'type' => 'text'])->assertJsonValidationErrors(['name' => 'A business has up to 30 audience fields: delete one no contact has a value in first.']);
        $this->assertCount(AudienceField::MAX_FIELDS, $this->names());
    }

    public function test_a_contacts_values_are_checked_saved_and_cleared(): void
    {
        $colour = $this->field('Favourite Colour', 'text');
        $size   = $this->field('Household Size', 'number');
        $date   = $this->field('Anniversary', 'date');
        $tier   = $this->field('Membership Tier', 'choice', ['options' => ['Gold', 'Silver']]);
        $kids   = $this->field('Has Children', 'yes_no');
        $health = $this->field('Health Condition', 'text', ['is_sensitive' => true, 'lawful_basis' => 'Explicit consent.']);
        $nadia  = $this->contact('Nadia Rahman');

        $this->getJson("/api/v1/marketing/contacts/{$nadia}/audience-fields")->assertOk()
            ->assertJsonPath('data.0', ['id' => $colour, 'name' => 'Favourite Colour', 'type' => 'text', 'options' => [], 'is_sensitive' => false, 'value' => null])
            ->assertJsonPath('data.3.options', ['Gold', 'Silver'])
            ->assertJsonPath('data.5.is_sensitive', true);

        // Each value as its type: a number in one form, a date, a choice's option, yes or no.
        $this->setValues($nadia, [$colour => ' Blue ', $size => '012.50', $date => '2026-02-14', $tier => 'Gold', $kids => true, $health => 'Asthma'])
            ->assertOk()->assertJsonPath('message', 'Audience fields saved.');
        $this->assertSame(['Favourite Colour' => 'Blue', 'Household Size' => '12.5', 'Anniversary' => '2026-02-14', 'Membership Tier' => 'Gold', 'Has Children' => true, 'Health Condition' => 'Asthma'], $this->valuesOf($nadia));

        // Logged on the contact, each field named - a sensitive one's value left out.
        $entry = ActivityLog::query()->where('description', "Changed Nadia Rahman's audience fields: Favourite Colour, Household Size, Anniversary, Membership Tier, Has Children, Health Condition")->sole();
        $this->assertSame([Contact::class, $nadia], [$entry->model_type, $entry->model_id]);
        $this->assertSame(['setting' => 'Has Children', 'from' => null, 'to' => 'Yes'], $entry->properties['changes'][4]);
        $this->assertCount(5, $entry->properties['changes']);
        $this->assertStringNotContainsString('Asthma', json_encode(ActivityLog::query()->pluck('properties')->all()));

        // Refused: each field's own error, and nothing saved.
        $this->setValues($nadia, [$colour => str_repeat('a', 256), $size => '1,000', $date => '2026-02-30', $tier => 'Platinum', $kids => 'maybe', 999 => 'x'])
            ->assertJsonValidationErrors([
                "values.{$colour}" => 'Keep it to 255 characters.',
                "values.{$size}"   => 'Enter a number, with up to 4 decimals.',
                "values.{$date}"   => 'Enter a date.',
                "values.{$tier}"   => 'Choose one of its options.',
                "values.{$kids}"   => 'Answer yes or no.',
                'values.999'       => 'Choose one of your audience fields.',
            ]);
        $this->setValues($nadia, [$size => '12345678901234'])->assertJsonValidationErrors("values.{$size}");
        $this->putJson("/api/v1/marketing/contacts/{$nadia}/audience-fields", [])->assertJsonValidationErrors(['values' => 'Give the values, by field.']);
        $this->assertSame('Blue', $this->valuesOf($nadia)['Favourite Colour']);

        // One field changed, the rest as they were; the same values again change nothing, and log no change.
        $logs = ActivityLog::query()->where('description', 'like', 'Changed %')->count();
        $this->setValues($nadia, [$size => '-0'])->assertOk()->assertJsonPath('data.1.value', '0');
        $this->setValues($nadia, [$size => '1000000.25', $kids => false, $colour => 'Blue'])->assertOk();
        $this->assertSame(['Favourite Colour' => 'Blue', 'Household Size' => '1000000.25', 'Anniversary' => '2026-02-14', 'Membership Tier' => 'Gold', 'Has Children' => false, 'Health Condition' => 'Asthma'], $this->valuesOf($nadia));
        $this->setValues($nadia, [$size => '1000000.2500', $kids => 0, $colour => 'Blue', $date => '2026-02-14'])->assertOk();
        $this->assertSame($logs + 2, ActivityLog::query()->where('description', 'like', 'Changed %')->count());
        $this->assertTrue($this->logged("Changed Nadia Rahman's audience fields: Household Size, Has Children"));

        // Cleared with nothing or an empty value.
        $this->setValues($nadia, [$colour => null, $tier => '', $health => null])->assertOk()->assertJsonPath('data.0.value', null);
        $this->assertSame(3, DB::table('contact_audience_values')->where('contact_id', $nadia)->count());
        $this->assertTrue($this->logged("Changed Nadia Rahman's audience fields: Favourite Colour, Membership Tier, Health Condition"));

        // A choice keeps the value its field no longer offers - this contact's only.
        $this->setValues($nadia, [$tier => 'Silver'])->assertOk();
        $this->putJson(self::FIELDS."/{$tier}", ['name' => 'Membership Tier', 'type' => 'choice', 'options' => ['Gold', 'Platinum']])->assertOk();
        $this->assertSame('Silver', $this->valuesOf($nadia)['Membership Tier']);
        $this->setValues($nadia, [$tier => 'Silver', $colour => 'Green'])->assertOk();
        $karim = $this->contact('Karim Rahman');
        $this->setValues($karim, [$tier => 'Silver'])->assertJsonValidationErrors(["values.{$tier}" => 'Choose one of its options.']);
        $this->setValues($karim, [$tier => 'Platinum'])->assertOk();

        // Not a contact merged into another, nor another business's.
        $merged = $this->contact('Karim R.', ['is_active' => false]);
        Contact::query()->whereKey($merged)->update(['merged_into_id' => $karim]);
        $this->setValues($merged, [$colour => 'Red'])->assertStatus(409)->assertJsonPath('message', 'This contact was merged into another: change that one\'s fields.');
        $theirs = $this->contact('Someone Else', [], $this->businessOf($this->signIn()));
        Sanctum::actingAs($this->user);
        $this->getJson("/api/v1/marketing/contacts/{$theirs}/audience-fields")->assertNotFound();
        $this->setValues($theirs, [$colour => 'Red'])->assertNotFound();
    }

    public function test_permissions_merges_deletion_and_marketing_off(): void
    {
        $colour = $this->field('Favourite Colour', 'text');
        $tier   = $this->field('Membership Tier', 'choice', ['options' => ['Gold', 'Silver']]);
        $karim  = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);
        $copy   = $this->contact('Karim Rahman', ['phone' => '+8801711000001']);
        $this->setValues($karim, [$tier => 'Gold'])->assertOk();
        $this->setValues($copy, [$tier => 'Silver', $colour => 'Red'])->assertOk();

        // Settings' fields take the Marketing settings; a contact's values are seen with View Marketing, changed under Manage Audiences.
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view']));
        $this->getJson(self::FIELDS)->assertForbidden();
        $this->assertSame('Gold', $this->valuesOf($karim)['Membership Tier']);
        $this->setValues($karim, [$colour => 'Blue'])->assertForbidden();
        Sanctum::actingAs($this->member(['contacts.view']));
        $this->getJson("/api/v1/marketing/contacts/{$karim}/audience-fields")->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view', 'marketing.audiences.manage']));
        $this->setValues($karim, [$colour => 'Blue'])->assertOk();
        $this->postJson(self::FIELDS, ['name' => 'Staff', 'type' => 'text'])->assertForbidden();
        Sanctum::actingAs($this->member(['settings.view', 'marketing.settings.manage']));
        $this->getJson(self::FIELDS)->assertOk()->assertJsonCount(2, 'data');
        $this->postJson(self::FIELDS, ['name' => 'Staff', 'type' => 'text'])->assertCreated();
        Sanctum::actingAs($this->user);

        // Merged: the one kept keeps its own values and gains the copy's for fields it has none in.
        $this->setValues($karim, [$colour => null])->assertOk();
        $preview = $this->getJson("/api/v1/contacts/{$karim}/merge?merged_id={$copy}")->assertOk();
        $this->assertSame(1, $preview->json('data.moving.audience_fields'));
        $this->postJson("/api/v1/contacts/{$karim}/merge", ['merged_id' => $copy])->assertOk();
        $this->assertSame(['Favourite Colour' => 'Red', 'Membership Tier' => 'Gold', 'Staff' => null], $this->valuesOf($karim));
        $this->assertSame(0, DB::table('contact_audience_values')->where('contact_id', $copy)->count());

        // A contact deleted takes its values with it.
        $nadia = $this->contact('Nadia Rahman');
        $this->setValues($nadia, [$colour => 'Blue'])->assertOk();
        $this->deleteJson("/api/v1/contacts/{$nadia}")->assertOk();
        $this->assertSame(0, DB::table('contact_audience_values')->where('contact_id', $nadia)->count());

        // Marketing off: still seen, no longer changed.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::FIELDS)->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame('Gold', $this->valuesOf($karim)['Membership Tier']);
        $this->setValues($karim, [$colour => 'Blue'])->assertForbidden();
        $this->postJson(self::FIELDS, ['name' => 'Later', 'type' => 'text'])->assertForbidden();
        $this->putJson(self::FIELDS.'/order', ['ids' => [$tier, $colour]])->assertForbidden();
    }
}
