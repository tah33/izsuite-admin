<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase A2a: the suppression list (section 21.7) - the addresses,
 * numbers and contacts no marketing reaches on a channel, and why: an
 * unsubscribe, an invalid address, a hard bounce, an abuse complaint, a
 * block by hand or a legal restriction. An entry is removed only with a
 * reason, and kept with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_suppressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);                                                  // email | sms | messaging | push | phone

            // What it blocks: the address - an e-mail lower-cased, a number without its spaces, dashes, brackets and dots - the contact, or both.
            $table->string('address')->nullable();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();

            $table->string('reason', 20);                                                   // unsubscribed | invalid | bounced | complaint | blocked | legal
            $table->string('note', 500)->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('removal_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'channel', 'address']);
            $table->index(['workspace_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_suppressions');
    }
};
