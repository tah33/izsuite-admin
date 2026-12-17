<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase E3a: journeys' triggers from other apps (21.19) - eCommerce's
 * Abandoned Cart, Subscriptions' Trial Ending and Renewal. A contact's time
 * through such a journey keeps what its event was about - the cart, or the
 * subscription - which its e-mails show and which, once gone, takes them out
 * of it: its journey's trigger says which it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_journey_enrolments', function (Blueprint $table) {
            $table->unsignedBigInteger('subject_id')->nullable()->after('event_key');  // the cart or subscription its event was about, by its journey's trigger
            $table->index(['journey_id', 'subject_id'], 'journey_enrolments_subject_index');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_journey_enrolments', function (Blueprint $table) {
            $table->dropIndex('journey_enrolments_subject_index');
            $table->dropColumn('subject_id');
        });
    }
};
