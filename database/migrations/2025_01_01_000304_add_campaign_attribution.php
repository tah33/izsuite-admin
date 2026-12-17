<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase D2a: campaign attribution (21.17). The campaign e-mail whose
 * link brought a storefront order - kept with the order, the sale itself
 * never changed; everything else about a campaign's results is worked out
 * from the sales records when they are asked for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_orders', function (Blueprint $table) {
            $table->foreignId('marketing_message_id')->nullable()->after('campaign')->constrained('marketing_campaign_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marketing_message_id');
        });
    }
};
