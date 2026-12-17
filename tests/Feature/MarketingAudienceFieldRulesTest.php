<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\AudienceField;
use App\Models\User\Contact;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase B3c: a dynamic audience's rules on the Audience fields - a
 * contact's value in each field named, by its type; any of the business's
 * fields, one switched off too, a sensitive one only once the lawful basis
 * for using it is recorded (21.8). Checked and kept tidy; offered with the
 * rules' other lists; and a field the rules use keeps its type, the options
 * they name and its lawful basis, and is not deleted.
 */
class MarketingAudienceFieldRulesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const FIELDS = '/api/v1/business-settings/marketing/audience-fields';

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

        $this->travelTo(Carbon::parse('2026-12-17 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
    }

    private function contact(string $name): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true])->id;
    }

    private function field(string $name, string $type, array $more = []): int
    {
        return $this->postJson(self::FIELDS, ['name' => $name, 'type' => $type, ...$more])->assertCreated()->json('data.id');
    }

    private function setValues(int $id, array $values): void
    {
        $this->putJson("/api/v1/marketing/contacts/{$id}/audience-fields", ['values' => $values])->assertOk();
    }

    private function audience(string $name, array $filters = []): int
    {
        return $this->postJson(self::AUDIENCES, ['name' => $name, 'type' => 'dynamic', 'filters' => $filters])->assertCreated()->json('data.id');
    }

    /** The names of the contacts audience $id's rules choose once they are $conditions on the Audience fields. */
    private function chosen(int $id, array $conditions): array
    {
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => ['audience_fields' => $conditions]])->assertOk();
        $names = array_column($this->getJson(self::AUDIENCES."/{$id}/contacts")->assertOk()->json('data'), 'name');
        sort($names);

        return $names;
    }

    public function test_values_in_the_audience_fields_choose_contacts(): void
    {
        $tier    = $this->field('Membership Tier', 'choice', ['options' => ['Gold', 'Silver', 'Bronze']]);
        $size    = $this->field('Household Size', 'number');
        $pets    = $this->field('Pet Owner', 'yes_no');
        $joined  = $this->field('Joined Club', 'date');
        $colour  = $this->field('Favourite Colour', 'text');

        $karim = $this->contact('Karim Rahman');
        $nadia = $this->contact('Nadia Islam');
        $rahim = $this->contact('Rahim Uddin');
        $this->contact('Salma Begum');
        $this->setValues($karim, [$tier => 'Gold', $size => '4', $pets => true, $joined => '2026-03-01', $colour => 'Blue']);
        $this->setValues($nadia, [$tier => 'Silver', $size => '2.5', $pets => false, $joined => '2025-11-20', $colour => 'green']);
        $this->setValues($rahim, [$tier => 'Bronze', $size => '1234567890123.4567', $joined => '2026-12-01']);

        $id = $this->audience('Members');

        // A choice: any of the options named; a contact without a value is not chosen.
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], $this->chosen($id, [['field_id' => $tier, 'values' => ['Gold', 'Silver']]]));
        // A number: at least, at most or between, compared as a number. (SQLite keeps 15 significant digits: the fourth decimal of the largest is replayed on MySQL.)
        $this->assertSame(['Karim Rahman', 'Rahim Uddin'], $this->chosen($id, [['field_id' => $size, 'min' => '3']]));
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], $this->chosen($id, [['field_id' => $size, 'min' => '2.5', 'max' => '4']]));
        $this->assertSame(['Rahim Uddin'], $this->chosen($id, [['field_id' => $size, 'min' => '1234567890123.4567']]));
        $this->assertSame([], $this->chosen($id, [['field_id' => $size, 'min' => '1234567890124']]));
        $this->assertSame([], $this->chosen($id, [['field_id' => $size, 'max' => '-1']]));
        // Yes or no: only who answered.
        $this->assertSame(['Nadia Islam'], $this->chosen($id, [['field_id' => $pets, 'value' => 'no']]));
        $this->assertSame(['Karim Rahman'], $this->chosen($id, [['field_id' => $pets, 'value' => 'yes']]));
        // A date: from, to or between, each day counted.
        $this->assertSame(['Karim Rahman', 'Rahim Uddin'], $this->chosen($id, [['field_id' => $joined, 'from' => '2026-01-01']]));
        $this->assertSame(['Nadia Islam'], $this->chosen($id, [['field_id' => $joined, 'to' => '2025-11-20']]));
        $this->assertSame(['Karim Rahman', 'Rahim Uddin'], $this->chosen($id, [['field_id' => $joined, 'from' => '2026-03-01', 'to' => '2026-12-01']]));
        // Text: any of the values, whatever their case.
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], $this->chosen($id, [['field_id' => $colour, 'values' => ['GREEN', ' blue ']]]));
        // Several: each met.
        $this->assertSame(['Karim Rahman'], $this->chosen($id, [['field_id' => $tier, 'values' => ['Gold', 'Silver']], ['field_id' => $pets, 'value' => 'yes']]));
        $this->assertSame([], $this->chosen($id, [['field_id' => $tier, 'values' => ['Bronze']], ['field_id' => $colour, 'values' => ['blue']]]));

        // A field switched off still chooses by the values kept in it.
        $this->putJson(self::FIELDS."/{$size}", ['name' => 'Household Size', 'type' => 'number', 'is_active' => false])->assertOk();
        $this->assertSame(['Karim Rahman', 'Rahim Uddin'], $this->chosen($id, [['field_id' => $size, 'min' => '3']]));

        // Kept tidy: options in their order, values once, numbers in one form, only each type's keys.
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => [
            'roles'           => ['customer'],
            'audience_fields' => [
                ['field_id' => $tier, 'values' => ['Silver', 'Gold', 'Silver'], 'min' => '3'],
                ['field_id' => $colour, 'values' => ['Blue', ' blue', '', 'Green ']],
                ['field_id' => $size, 'min' => '03.50', 'max' => '', 'values' => ['x']],
                ['field_id' => $joined, 'to' => '2026-06-30'],
                ['field_id' => $pets, 'value' => 'yes', 'from' => '2026-01-01'],
            ],
        ]])->assertOk()->assertJsonPath('data.filters.audience_fields', [
            ['field_id' => $tier, 'values' => ['Gold', 'Silver']],
            ['field_id' => $colour, 'values' => ['Blue', 'Green']],
            ['field_id' => $size, 'min' => '3.5'],
            ['field_id' => $joined, 'to' => '2026-06-30'],
            ['field_id' => $pets, 'value' => 'yes'],
        ])->assertJsonPath('data.filters.roles', ['customer'])->assertJsonPath('data.members_count', 1);

        // None at all are no rule: every active contact.
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => ['audience_fields' => []]])->assertOk()->assertJsonPath('data.filters', [])->assertJsonPath('data.members_count', 4);
    }

    public function test_the_rules_are_checked_and_a_sensitive_field_needs_its_lawful_basis(): void
    {
        $tier   = $this->field('Membership Tier', 'choice', ['options' => ['Gold', 'Silver']]);
        $size   = $this->field('Household Size', 'number');
        $pets   = $this->field('Pet Owner', 'yes_no');
        $joined = $this->field('Joined Club', 'date');
        $colour = $this->field('Favourite Colour', 'text');
        $health = $this->field('Health Condition', 'text', ['is_sensitive' => true]);
        $theirs = AudienceField::query()->create(['workspace_id' => $this->businessOf(User::factory()->create())->id, 'name' => 'Theirs', 'type' => 'text'])->id;
        $id     = $this->audience('Members');
        $put    = fn (array ...$conditions) => $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => ['audience_fields' => $conditions]])->assertUnprocessable();
        $at     = 'filters.audience_fields.0.';

        $put(['field_id' => $theirs, 'values' => ['x']])->assertJsonValidationErrors([$at.'field_id' => 'Choose one of your audience fields.']);
        $put(['values' => ['x']])->assertJsonValidationErrors([$at.'field_id' => 'Choose the audience field.']);
        $put(['field_id' => $tier, 'values' => ['Gold']], ['field_id' => $tier, 'values' => ['Silver']])->assertJsonValidationErrors(['filters.audience_fields.1.field_id' => 'Use each audience field once.']);
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => ['audience_fields' => array_fill(0, 11, ['field_id' => $tier, 'values' => ['Gold']])]])
            ->assertUnprocessable()->assertJsonValidationErrors(['filters.audience_fields' => 'Use up to 10 audience fields.']);
        $put(['field_id' => $tier, 'values' => ['Gold', 'Platinum']])->assertJsonValidationErrors([$at.'values' => 'Choose from its options.']);
        $put(['field_id' => $tier, 'values' => []])->assertJsonValidationErrors([$at.'values' => 'Choose at least one option.']);
        $put(['field_id' => $colour, 'values' => ['  ', '']])->assertJsonValidationErrors([$at.'values' => 'Give at least one value.']);
        $put(['field_id' => $colour, 'values' => array_map(fn (int $n) => "Colour {$n}", range(1, 21))])->assertJsonValidationErrors([$at.'values' => 'Give at most 20 values.']);
        $put(['field_id' => $colour, 'values' => [str_repeat('a', 256)]])->assertJsonValidationErrors([$at.'values.0' => 'A value can be at most 255 characters.']);
        $put(['field_id' => $pets, 'value' => 'maybe'])->assertJsonValidationErrors([$at.'value' => 'Choose yes or no.']);
        $put(['field_id' => $pets, 'value' => true])->assertJsonValidationErrors([$at.'value' => 'Choose yes or no.']);
        $put(['field_id' => $size, 'min' => '1,000'])->assertJsonValidationErrors([$at.'min' => 'Give a number, with up to 4 decimals.']);
        $put(['field_id' => $size, 'max' => ['5']])->assertJsonValidationErrors([$at.'max' => 'Give a number, with up to 4 decimals.']);
        $put(['field_id' => $size, 'min' => '10', 'max' => '9.9999'])->assertJsonValidationErrors([$at.'max' => "At most can't be below at least."]);
        $put(['field_id' => $size, 'min' => '', 'max' => null])->assertJsonValidationErrors([$at.'min' => 'Give one end or both.']);
        $put(['field_id' => $joined, 'from' => '2026-02-30'])->assertJsonValidationErrors([$at.'from' => 'Give a date.']);
        $put(['field_id' => $joined, 'from' => '2026-05-01', 'to' => '2026-04-30'])->assertJsonValidationErrors([$at.'to' => "To can't be before from."]);

        // Each refused one is named where it is; the rest of the rules are not saved either.
        $put(['field_id' => $tier, 'values' => ['Gold']], ['field_id' => $pets, 'value' => 'perhaps'], ['field_id' => $size])
            ->assertJsonValidationErrors(['filters.audience_fields.1.value' => 'Choose yes or no.', 'filters.audience_fields.2.min' => 'Give one end or both.'])
            ->assertJsonMissingValidationErrors(['filters.audience_fields.0.values']);
        $this->getJson(self::AUDIENCES."/{$id}")->assertJsonPath('data.filters', []);

        // A sensitive personal characteristic: only once the lawful basis for using it is recorded.
        $refused = 'Health Condition is sensitive: record the lawful basis for using it, in Settings → Marketing, first.';
        $put(['field_id' => $health, 'values' => ['Diabetes']])->assertJsonValidationErrors([$at.'field_id' => $refused]);
        $this->postJson(self::AUDIENCES, ['name' => 'Care', 'type' => 'dynamic', 'filters' => ['audience_fields' => [['field_id' => $health, 'values' => ['Diabetes']]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['filters.audience_fields.0.field_id' => $refused]);
        $this->assertDatabaseMissing('audiences', ['name' => 'Care']);

        $this->putJson(self::FIELDS."/{$health}", ['name' => 'Health Condition', 'type' => 'text', 'is_sensitive' => true, 'lawful_basis' => 'Explicit consent, given at sign-up.'])->assertOk();
        $this->postJson(self::AUDIENCES, ['name' => 'Care', 'type' => 'dynamic', 'filters' => ['audience_fields' => [['field_id' => $health, 'values' => ['Diabetes']]]]])
            ->assertCreated()->assertJsonPath('data.filters.audience_fields', [['field_id' => $health, 'values' => ['Diabetes']]]);

        // A static audience has no rules, whatever is sent.
        $this->postJson(self::AUDIENCES, ['name' => 'By Hand', 'filters' => ['audience_fields' => [['field_id' => $pets, 'value' => 'yes']]]])->assertCreated()->assertJsonPath('data.filters', null);

        // What the rules pick from: every field of the business, in its order, one switched off too - a sensitive one with whether its basis is recorded, not the basis.
        $this->putJson(self::FIELDS."/{$pets}", ['name' => 'Pet Owner', 'type' => 'yes_no', 'is_active' => false])->assertOk();
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view']));
        $options = $this->getJson(self::AUDIENCES.'/filter-options')->assertOk()->json('data.audience_fields');
        $this->assertSame(['Membership Tier', 'Household Size', 'Pet Owner', 'Joined Club', 'Favourite Colour', 'Health Condition'], array_column($options, 'name'));
        $this->assertSame(['id' => $tier, 'name' => 'Membership Tier', 'type' => 'choice', 'options' => ['Gold', 'Silver'], 'is_sensitive' => false, 'has_basis' => false, 'is_active' => true], $options[0]);
        $this->assertSame(['id' => $pets, 'name' => 'Pet Owner', 'type' => 'yes_no', 'options' => [], 'is_sensitive' => false, 'has_basis' => false, 'is_active' => false], $options[2]);
        $this->assertSame(['id' => $health, 'name' => 'Health Condition', 'type' => 'text', 'options' => [], 'is_sensitive' => true, 'has_basis' => true, 'is_active' => true], $options[5]);
    }

    public function test_a_field_in_a_rule_keeps_its_type_options_and_lawful_basis(): void
    {
        $tier   = $this->field('Membership Tier', 'choice', ['options' => ['Gold', 'Silver', 'Bronze']]);
        $health = $this->field('Health Condition', 'text', ['is_sensitive' => true, 'lawful_basis' => 'Explicit consent.']);
        $spare  = $this->field('Spare', 'text');
        $gold   = $this->audience('Gold Members', ['audience_fields' => [['field_id' => $tier, 'values' => ['Gold', 'Silver']]]]);
        $care   = $this->audience('Care Plan', ['audience_fields' => [['field_id' => $health, 'values' => ['Diabetes']]]]);
        $choice = fn (array $options, array $more = []) => $this->putJson(self::FIELDS."/{$tier}", ['name' => 'Membership Tier', 'type' => 'choice', 'options' => $options, ...$more]);

        $this->deleteJson(self::FIELDS."/{$tier}")->assertStatus(409)->assertJsonPath('message', 'Audience Gold Members uses it in its rules, so it stays.');
        $choice(['Gold', 'Silver'], ['type' => 'text', 'options' => null])->assertUnprocessable()->assertJsonValidationErrors(['type' => 'Audience Gold Members uses it in its rules, so its type stays.']);
        $choice(['Gold', 'Bronze'])->assertUnprocessable()->assertJsonValidationErrors(['options' => 'Audience Gold Members uses Silver in its rules: keep it, or change those rules first.']);
        $choice(['Bronze'])->assertUnprocessable()->assertJsonValidationErrors(['options' => 'Audience Gold Members uses Gold, Silver in its rules: keep them, or change those rules first.']);

        // An option no rule names may go; the field may be renamed or switched off.
        $choice(['Silver', 'Gold', 'Platinum'], ['name' => 'Tier', 'is_active' => false])->assertOk()->assertJsonPath('data.options', ['Silver', 'Gold', 'Platinum']);

        // A sensitive one keeps its lawful basis while a rule uses it; one made not sensitive needs none.
        $sensitive = fn (array $more) => $this->putJson(self::FIELDS."/{$health}", ['name' => 'Health Condition', 'type' => 'text', ...$more]);
        $sensitive(['is_sensitive' => true, 'lawful_basis' => '  '])->assertUnprocessable()->assertJsonValidationErrors(['lawful_basis' => 'Audience Care Plan uses it in its rules: give the lawful basis for using it.']);
        $sensitive(['is_sensitive' => true, 'lawful_basis' => 'Explicit consent, recorded.'])->assertOk();
        $sensitive(['is_sensitive' => false])->assertOk()->assertJsonPath('data.lawful_basis', null);
        $sensitive(['is_sensitive' => true])->assertUnprocessable()->assertJsonValidationErrors(['lawful_basis' => 'Audience Care Plan uses it in its rules: give the lawful basis for using it.']);

        // A field no rule uses goes; one goes once its rules stop using it.
        $this->deleteJson(self::FIELDS."/{$spare}")->assertOk();
        $this->putJson(self::AUDIENCES."/{$gold}/filters", ['filters' => ['roles' => ['customer']]])->assertOk();
        $this->deleteJson(self::FIELDS."/{$tier}")->assertOk();
        $this->deleteJson(self::AUDIENCES."/{$care}")->assertOk();
        $this->deleteJson(self::FIELDS."/{$health}")->assertOk();
        $this->assertSame(0, AudienceField::query()->count());
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }
}
