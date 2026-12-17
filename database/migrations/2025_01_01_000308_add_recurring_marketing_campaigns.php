<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase E3c: recurring campaigns (21.10). A campaign scheduled to go
 * out again and again - every so many days, weeks or months from its first
 * time, until a day or for so many times, or until it is stopped - makes, at
 * each of its times, a campaign of its own that goes out to its audience as
 * it then stands: `recurring_id` names the recurring campaign it came from,
 * `occurrence` its number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->foreignId('recurring_id')->nullable()->after('journey_id')->constrained('marketing_campaigns')->nullOnDelete();
            $table->unsignedSmallInteger('occurrence')->nullable()->after('recurring_id');       // 1, 2... its number among them
            $table->unsignedTinyInteger('repeat_every')->nullable()->after('scheduled_for');   // 1 to 12
            $table->string('repeat_unit', 10)->nullable()->after('repeat_every');               // day, week, month: none for a campaign that goes out once
            $table->timestamp('repeat_from')->nullable()->after('repeat_unit');                 // its first time: the others are counted from it
            $table->date('repeat_until')->nullable()->after('repeat_from');                     // the last day one goes out, in the business's time zone
            $table->unsignedSmallInteger('repeat_times')->nullable()->after('repeat_until');    // how many it makes, at most
            $table->unsignedSmallInteger('repeat_made')->default(0)->after('repeat_times');     // how many it made
        });
    }

    public function down(): void
    {
        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recurring_id');
            $table->dropColumn(['occurrence', 'repeat_every', 'repeat_unit', 'repeat_from', 'repeat_until', 'repeat_times', 'repeat_made']);
        });
    }
};
