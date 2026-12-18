<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase G4c: journeys' coupon or reward step (21.19) - a code of the
 * contact's own on the terms of one of the business's coupons, lasting so
 * many days, or bonus points in a loyalty programme - and the code an
 * enrolment was given last, which the journey's later e-mails show.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_journey_steps', function (Blueprint $table) {
            $table->string('offer', 20)->nullable()->after('tag');
            $table->foreignId('coupon_id')->nullable()->after('offer')->constrained('loyalty_coupons')->nullOnDelete();
            $table->unsignedSmallInteger('valid_days')->nullable()->after('coupon_id');
            $table->foreignId('programme_id')->nullable()->after('valid_days')->constrained('loyalty_programmes')->nullOnDelete();
            $table->unsignedInteger('points')->nullable()->after('programme_id');
        });

        Schema::table('marketing_journey_enrolments', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('subject_id')->constrained('loyalty_coupons')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_journey_enrolments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
        });

        Schema::table('marketing_journey_steps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('programme_id');
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn(['offer', 'valid_days', 'points']);
        });
    }
};
