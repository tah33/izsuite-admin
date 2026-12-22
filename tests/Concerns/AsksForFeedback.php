<?php

namespace Tests\Concerns;

use App\Mail\MarketingCampaignMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\User;
use App\Models\User\WorkspaceMember;
use App\Support\Permissions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/**
 * Feedback asked for in tests (Doc 21 Phase I1a): Marketing on for
 * $this->business, a template, a contact asked, and the link their e-mail
 * brought. The test fakes Mail.
 */
trait AsksForFeedback
{
    protected const TEMPLATES = '/api/v1/business-settings/marketing/feedback-templates';

    protected const REQUESTS = '/api/v1/marketing/feedback-requests';

    protected const FEEDBACK = '/api/v1/marketing/feedback';

    /** Marketing offered in every plan and turned on, the business's profile in Dhaka, and its consent purposes started. */
    protected function turnMarketingOn(): void
    {
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::query()->value('category_id'), 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Rahman Shop', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->getJson('/api/v1/business-settings/marketing/purposes')->assertOk();
    }

    protected function purpose(string $name = 'Feedback and Surveys'): int
    {
        return CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'consent_purpose')->where('name', $name)->sole()->id;
    }

    /** What the form sends for a template asking everything, its answers with or without a name - but for $fields. */
    protected function templateFields(array $fields = []): array
    {
        return [
            'name'      => 'After a Sale', 'subject' => 'How did we do, {{first_name}}?',
            'message'   => "Hello {{first_name}},\n\nThank you for {{about}}.\nWould you tell {{business_name}} how it went?",
            'questions' => ['rating', 'csat', 'nps', 'comment', 'follow_up'], 'allow_anonymous' => true, 'purpose_id' => $this->purpose(), 'agreed_only' => false,
            'valid_days' => 30, 'thanks' => null, 'is_active' => true, ...$fields,
        ];
    }

    protected function template(array $fields = []): int
    {
        return $this->postJson(self::TEMPLATES, $this->templateFields($fields))->assertCreated()->json('data.id');
    }

    /** A customer of the business called $name, with an e-mail address of theirs. */
    protected function person(string $name, array $fields = []): int
    {
        return Contact::query()->create([
            'workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name,
            'email'        => strtolower(explode(' ', $name)[0]).'@example.test', 'is_active' => true, ...$fields,
        ])->id;
    }

    protected function ask(int $template, int $contact, array $about = ['about' => 'business']): TestResponse
    {
        return $this->postJson(self::REQUESTS, ['template_id' => $template, 'contact_id' => $contact, ...$about]);
    }

    protected function lastMail(): MarketingCampaignMail
    {
        return Mail::sent(MarketingCampaignMail::class)->last();
    }

    /** The path of the link in the last e-mail sent. */
    protected function link(): string
    {
        $this->assertSame(1, preg_match('~"'.preg_quote(rtrim((string) config('app.url'), '/'), '~').'(/feedback/[a-f0-9]{48})"~', $this->lastMail()->htmlBody, $found));

        return $found[1];
    }

    /** $contact asked with $template, and the path of their link. */
    protected function linkFor(int $template, int $contact, array $about = ['about' => 'business']): string
    {
        $this->ask($template, $contact, $about)->assertCreated();

        return $this->link();
    }

    /** A member whose role holds $permissions and what they need, at $locations alone - or, for null, at them all. */
    protected function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }
}
