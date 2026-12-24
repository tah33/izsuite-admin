<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\MarketingTemplate;
use App\Models\User\MarketingTemplateVersion;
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
 * Doc 21 Phase C1a: e-mail templates (21.14) - written under Manage
 * Templates, seen with View Marketing. A language's message is kept clean -
 * links to the web or to an address only - its variables ones there are, a
 * fallback kept for each used that can be missing; each change of a language
 * is its next version, the earlier ones kept. The preview fills the
 * variables for a contact, or made-up ones, and adds the footer every
 * marketing e-mail carries. Read only with Marketing off.
 */
class MarketingTemplatesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const TEMPLATES = '/api/v1/marketing/templates';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);
        Language::create(['name' => 'Spanish', 'code' => 'es', 'native_name' => 'Español', 'is_default' => false, 'is_active' => true]);
        Language::create(['name' => 'French', 'code' => 'fr', 'native_name' => 'Français', 'is_default' => false, 'is_active' => false]);

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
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

    private function contact(string $name, array $details = []): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true, ...$details])->id;
    }

    private function template(string $name, array $data = []): array
    {
        return $this->postJson(self::TEMPLATES, ['name' => $name, 'default_language' => 'en', 'subject' => 'News', 'content' => '<p>Hello.</p>', ...$data])->assertCreated()->json('data');
    }

    private function logged(): array
    {
        return ActivityLog::query()->where('model_type', MarketingTemplate::class)->orderBy('id')->pluck('description')->all();
    }

    public function test_a_template_is_written_versioned_and_kept_tidy(): void
    {
        $sent = $this->postJson(self::TEMPLATES, [
            'name'             => ' Spring Sale ',
            'default_language' => 'en',
            'subject'          => '  Hello {{ First_Name }},   spring is here ',
            'content'          => '<p>Hi {{first_name}},</p><p>Our <strong>spring sale</strong> starts: <a href="https://shop.example/sale" target="_blank" onclick="steal()">shop now</a> <a href="javascript:alert(1)">or not</a> <a href="mailto:help@shop.example">ask</a></p><script>alert(1)</script>',
            'fallbacks'        => ['first_name' => ' there ', 'city' => 'your city', 'name' => ''],
        ])->assertCreated()->assertJsonPath('message', 'Template added.');

        $id = $sent->json('data.id');
        $sent->assertJsonPath('data.name', 'Spring Sale')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.channel', 'email')
            ->assertJsonPath('data.default_language', 'en')
            ->assertJsonPath('data.versions.0.language', 'en')
            ->assertJsonPath('data.versions.0.version', 1)
            ->assertJsonPath('data.versions.0.subject', 'Hello {{ First_Name }}, spring is here')
            ->assertJsonPath('data.versions.0.content', '<p>Hi {{first_name}},</p><p>Our <strong>spring sale</strong> starts: <a href="https://shop.example/sale">shop now</a> or not <a href="mailto:help@shop.example">ask</a></p>')
            ->assertJsonPath('data.versions.0.fallbacks', ['first_name' => 'there']);

        // Each refused under its field.
        $this->template('Other');
        $this->postJson(self::TEMPLATES, ['name' => 'spring sale', 'default_language' => 'en', 'subject' => 'x', 'content' => '<p>x</p>'])
            ->assertJsonValidationErrors(['name' => 'A template named spring sale exists already.']);
        $this->postJson(self::TEMPLATES, ['name' => 'Coupon', 'default_language' => 'en', 'subject' => 'Your {{coupon}}', 'content' => '<p>x</p>'])
            ->assertJsonValidationErrors(['subject' => '{{coupon}} is not a variable: use one from the list.']);
        $this->postJson(self::TEMPLATES, ['name' => 'Empty', 'default_language' => 'en', 'subject' => 'x', 'content' => '<p> </p><script>x</script>'])
            ->assertJsonValidationErrors(['content' => 'Write the message.']);
        $this->postJson(self::TEMPLATES, ['name' => 'French', 'default_language' => 'fr', 'subject' => 'x', 'content' => '<p>x</p>', 'reply_to' => 'not an address'])
            ->assertJsonValidationErrors(['default_language' => 'Choose one of the languages izSuite offers.', 'reply_to' => 'Enter an e-mail address replies go to.']);

        // The same again is no new version; a change is the next.
        $first = $sent->json('data.versions.0');
        $this->putJson(self::TEMPLATES."/{$id}/languages/en", ['subject' => $first['subject'], 'content' => $first['content'], 'fallbacks' => ['first_name' => 'there']])
            ->assertOk()->assertJsonPath('data.versions.0.version', 1);
        $this->putJson(self::TEMPLATES."/{$id}/languages/en", ['subject' => 'Spring is here, {{first_name}}', 'content' => $first['content'], 'fallbacks' => ['first_name' => 'there']])
            ->assertOk()->assertJsonPath('message', 'Saved.')->assertJsonPath('data.versions.0.version', 2);
        $this->putJson(self::TEMPLATES."/{$id}/languages/es", ['subject' => 'Hola {{first_name}}', 'content' => '<p>Hola.</p>', 'fallbacks' => ['first_name' => 'amigo']])
            ->assertOk()->assertJsonPath('data.versions.1.language', 'es')->assertJsonPath('data.versions.1.version', 1);
        $this->putJson(self::TEMPLATES."/{$id}/languages/fr", ['subject' => 'Bonjour', 'content' => '<p>Bonjour.</p>'])
            ->assertJsonValidationErrors(['language' => 'Choose one of the languages izSuite offers.']);

        $versions = $this->getJson(self::TEMPLATES."/{$id}/versions?language=en")->assertOk();
        $this->assertSame([2, 1], array_column($versions->json('data'), 'version'));
        $this->assertSame($this->user->name, $versions->json('data.0.saved_by'));
        $this->assertArrayNotHasKey('content', $versions->json('data.0'));
        $this->getJson(self::TEMPLATES."/{$id}/versions/{$versions->json('data.1.id')}")
            ->assertOk()->assertJsonPath('data.subject', 'Hello {{ First_Name }}, spring is here')->assertJsonPath('data.content', $first['content']);

        // Its first language stays; another goes, with its versions.
        $this->deleteJson(self::TEMPLATES."/{$id}/languages/en")->assertJsonValidationErrors(['language' => 'The template is first written in English: it keeps that language.']);
        $this->deleteJson(self::TEMPLATES."/{$id}/languages/es")->assertOk()->assertJsonCount(1, 'data.versions');
        $this->assertSame(0, MarketingTemplateVersion::query()->where('language', 'es')->count());

        // Renamed, made active, its own sender: no version; the same again changes nothing.
        $saved = ['name' => 'Spring Sale 2027', 'status' => 'active', 'sender_name' => 'Rahman News', 'reply_to' => 'news@shop.example'];
        $this->putJson(self::TEMPLATES."/{$id}", $saved)->assertOk()
            ->assertJsonPath('data.name', 'Spring Sale 2027')->assertJsonPath('data.status', 'active')->assertJsonPath('data.sender_name', 'Rahman News')->assertJsonPath('data.versions.0.version', 2);
        $this->putJson(self::TEMPLATES."/{$id}", $saved)->assertOk();
        $this->putJson(self::TEMPLATES."/{$id}", [...$saved, 'status' => 'inactive'])->assertOk();

        // Listed by name, with its languages; by status.
        $list = $this->getJson(self::TEMPLATES)->assertOk();
        $this->assertSame(['Other', 'Spring Sale 2027'], array_column($list->json('data'), 'name'));
        $list->assertJsonPath('data.1.languages', ['en'])->assertJsonPath('data.1.updated_by', $this->user->name);
        $this->assertArrayNotHasKey('versions', $list->json('data.0'));
        $this->assertSame(['Spring Sale 2027'], array_column($this->getJson(self::TEMPLATES.'?status=inactive')->json('data'), 'name'));
        $this->assertSame(['Other'], array_column($this->getJson(self::TEMPLATES.'?search=oth')->json('data'), 'name'));

        $this->deleteJson(self::TEMPLATES."/{$id}")->assertOk()->assertJsonPath('message', 'Template deleted.');
        $this->getJson(self::TEMPLATES."/{$id}")->assertNotFound();
        $this->assertSame(0, MarketingTemplateVersion::query()->where('template_id', $id)->count());

        $this->assertSame([
            'Added template Spring Sale',
            'Added template Other',
            'Saved version 2 of template Spring Sale (English)',
            'Added Spanish to template Spring Sale',
            'Removed Spanish from template Spring Sale',
            'Renamed template Spring Sale to Spring Sale 2027',
            'Made template Spring Sale 2027 Inactive',
            'Deleted template Spring Sale 2027',
        ], $this->logged());
        // Saved the same again, it leaves no raw line either.
        $this->assertFalse(ActivityLog::query()->where('description', 'like', 'PUT api/%')->exists());
    }

    public function test_the_preview_fills_the_variables_and_carries_the_footer(): void
    {
        $nadia = $this->contact('Nadia Islam', ['email' => 'nadia@example.test', 'billing_city' => 'Chattogram', 'billing_country' => 'BD']);
        $acme  = $this->contact('<b>Acme</b> Ltd', ['contact_type' => 'business', 'contact_person' => 'Karim Hasan']);
        $id    = $this->template('Welcome', [
            'subject'   => 'Hi {{first_name}}',
            'content'   => '<p>Dear {{name}} of {{city}}, {{country}}.</p><p>From {{business_name}}</p>',
            'fallbacks' => ['first_name' => 'friend'],
        ])['id'];

        $preview = $this->postJson(self::TEMPLATES."/{$id}/preview", ['contact_id' => $nadia])->assertOk()
            ->assertJsonPath('data.subject', 'Hi Nadia')
            ->assertJsonPath('data.contact', 'Nadia Islam')
            ->assertJsonPath('data.sender_name', 'Main Business')
            ->assertJsonPath('data.reply_to', 'hello@main.test')
            ->assertJsonPath('data.missing', []);
        $html = $preview->json('data.html');
        $this->assertStringContainsString('<p>Dear Nadia Islam of Chattogram, Bangladesh.</p><p>From Main Business</p>', $html);
        $this->assertStringContainsString('You get this e-mail because you agreed to news and offers by e-mail from Main Business.', preg_replace('/\s+/', ' ', strip_tags($html)));
        $this->assertStringContainsString('Main Business · Road 1, Dhaka, Dhaka 1207, Bangladesh', $html);

        // A business's first name is its contact person's; its values escaped; one with no value nor fallback reported.
        $acmePreview = $this->postJson(self::TEMPLATES."/{$id}/preview", ['contact_id' => $acme])->assertOk()
            ->assertJsonPath('data.subject', 'Hi Karim')
            ->assertJsonPath('data.missing', ['city', 'country']);
        $this->assertStringContainsString('<p>Dear &lt;b&gt;Acme&lt;/b&gt; Ltd of , .</p>', $acmePreview->json('data.html'));

        // Without a contact: made-up values, in the business's own city; the template's own sender.
        $this->putJson(self::TEMPLATES."/{$id}", ['name' => 'Welcome', 'sender_name' => 'Rahman News', 'reply_to' => 'news@shop.example'])->assertOk();
        $sample = $this->postJson(self::TEMPLATES."/{$id}/preview")->assertOk()
            ->assertJsonPath('data.subject', 'Hi Alex')->assertJsonPath('data.sender_name', 'Rahman News')->assertJsonPath('data.reply_to', 'news@shop.example')->assertJsonPath('data.contact', null);
        $this->assertStringContainsString('<p>Dear Alex Morgan of Dhaka, Bangladesh.</p><p>From Rahman News</p>', $sample->json('data.html'));

        // What is being written, before it is saved - kept clean as it would be.
        $draft = $this->postJson(self::TEMPLATES."/{$id}/preview", ['contact_id' => $nadia, 'subject' => 'For {{first_name}}', 'content' => '<p>New <a href="https://x.test/?a=1&b=2" style="x">deals</a> for {{email}}<img src="https://x.test/t.gif"></p>'])
            ->assertOk()->assertJsonPath('data.subject', 'For Nadia');
        $this->assertStringContainsString('<p>New <a href="https://x.test/?a=1&amp;b=2">deals</a> for nadia@example.test</p>', $draft->json('data.html'));
        $this->postJson(self::TEMPLATES."/{$id}/preview", ['content' => '<p>x</p>'])->assertJsonValidationErrors(['subject' => 'Write the subject.']);
        $this->postJson(self::TEMPLATES."/{$id}/preview", ['subject' => '{{bogus}}', 'content' => '<p>x</p>'])->assertJsonValidationErrors(['subject']);

        // Not written in Spanish; another business's contact is no contact here.
        $this->postJson(self::TEMPLATES."/{$id}/preview", ['language' => 'es'])->assertNotFound();
        $other = Contact::query()->create(['workspace_id' => $this->businessOf(User::factory()->create())->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => 'Elsewhere', 'is_active' => true])->id;
        $this->postJson(self::TEMPLATES."/{$id}/preview", ['contact_id' => $other])->assertNotFound();
    }

    public function test_a_new_template_starts_from_marketings_language_and_sender(): void
    {
        // The business's own: its language, its name and its e-mail.
        $this->getJson(self::TEMPLATES.'/options')->assertOk()
            ->assertExactJson(['data' => ['language' => 'en', 'sender_name' => 'Main Business', 'reply_to' => 'hello@main.test']]);

        // Marketing's, once set; a language izSuite no longer offers is none.
        $this->putJson('/api/v1/business-settings/marketing', ['sender_name' => 'Rahman News', 'reply_to' => 'news@shop.example', 'default_language' => 'es'])->assertOk();
        $this->getJson(self::TEMPLATES.'/options')
            ->assertExactJson(['data' => ['language' => 'es', 'sender_name' => 'Rahman News', 'reply_to' => 'news@shop.example']]);
        Language::query()->where('code', 'es')->update(['is_active' => false]);
        $this->getJson(self::TEMPLATES.'/options')->assertJsonPath('data.language', null);

        // Read with View Marketing, as the templates are.
        Sanctum::actingAs($this->member(['marketing.marketing.view']));
        $this->getJson(self::TEMPLATES.'/options')->assertOk();
        Sanctum::actingAs($this->member(['contacts.view']));
        $this->getJson(self::TEMPLATES.'/options')->assertForbidden();
    }

    public function test_permissions_and_marketing_off(): void
    {
        $id      = $this->template('Welcome')['id'];
        $version = $this->getJson(self::TEMPLATES."/{$id}/versions?language=en")->json('data.0.id');

        // View Marketing reads and previews them; writing them takes Manage Templates.
        Sanctum::actingAs($this->member(['marketing.marketing.view']));
        $this->getJson(self::TEMPLATES)->assertOk();
        $this->getJson(self::TEMPLATES."/{$id}")->assertOk();
        $this->getJson(self::TEMPLATES."/{$id}/versions?language=en")->assertOk();
        $this->getJson(self::TEMPLATES."/{$id}/versions/{$version}")->assertOk();
        $this->postJson(self::TEMPLATES."/{$id}/preview")->assertOk();
        $this->postJson(self::TEMPLATES, ['name' => 'Mine', 'default_language' => 'en', 'subject' => 'x', 'content' => '<p>x</p>'])->assertForbidden();
        $this->putJson(self::TEMPLATES."/{$id}", ['name' => 'Renamed'])->assertForbidden();
        $this->putJson(self::TEMPLATES."/{$id}/languages/es", ['subject' => 'x', 'content' => '<p>x</p>'])->assertForbidden();
        $this->deleteJson(self::TEMPLATES."/{$id}/languages/es")->assertForbidden();
        $this->deleteJson(self::TEMPLATES."/{$id}")->assertForbidden();
        Sanctum::actingAs($this->member(['contacts.view']));
        $this->getJson(self::TEMPLATES)->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'marketing.templates.manage']));
        $this->postJson(self::TEMPLATES, ['name' => 'Mine', 'default_language' => 'en', 'subject' => 'x', 'content' => '<p>x</p>'])->assertCreated();
        Sanctum::actingAs($this->user);

        // Marketing off: still read, no longer written - nor previewed, which goes by Marketing's sender.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::TEMPLATES)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::TEMPLATES."/{$id}")->assertOk()->assertJsonPath('data.versions.0.content', '<p>Hello.</p>');
        $this->postJson(self::TEMPLATES, ['name' => 'Later', 'default_language' => 'en', 'subject' => 'x', 'content' => '<p>x</p>'])->assertForbidden();
        $this->putJson(self::TEMPLATES."/{$id}/languages/en", ['subject' => 'x', 'content' => '<p>x</p>'])->assertForbidden();
        $this->postJson(self::TEMPLATES."/{$id}/preview")->assertForbidden();
    }
}
