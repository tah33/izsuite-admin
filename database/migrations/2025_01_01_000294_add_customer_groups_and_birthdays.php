<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase B1: customer groups - named groups of a business's contacts,
 * a contact in any number of them, which audiences filter by (21.8) - and
 * a contact's birthday: the day and month, the year if known, for 21.19's
 * birthday trigger and 21.22's birthday points. Marketing's menu gains
 * Customer Groups after its Overview, with room between them for 21.3's
 * Audiences.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'name']);
        });

        Schema::create('customer_group_contacts', function (Blueprint $table) {
            $table->foreignId('customer_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('added_at')->nullable();

            $table->primary(['customer_group_id', 'contact_id']);
            $table->index('contact_id');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->unsignedTinyInteger('birthday_day')->nullable()->after('tags');
            $table->unsignedTinyInteger('birthday_month')->nullable()->after('birthday_day');
            $table->unsignedSmallInteger('birth_year')->nullable()->after('birthday_month');

            $table->index(['workspace_id', 'birthday_month', 'birthday_day'], 'contacts_birthday_index');
        });

        // After the Overview, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $overview = DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing')->value('sort_order');

        if ($overview !== null && ! DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/customer-groups')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'marketing', 'label' => 'Customer Groups', 'icon' => 'users-round', 'route' => '/marketing/customer-groups', 'min_edition' => 'lite',
                'permission_key' => 'marketing.marketing.view', 'sort_order' => $overview + 5, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/customer-groups')->delete();

        CatalogVersion::bump();

        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex('contacts_birthday_index');
            $table->dropColumn(['birthday_day', 'birthday_month', 'birth_year']);
        });

        Schema::dropIfExists('customer_group_contacts');
        Schema::dropIfExists('customer_groups');
    }
};
