<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase A2b: the unsubscribe link in each marketing e-mail - the
 * address it was sent to, whose name it came under and what sent it - which
 * puts that address on the suppression list as Unsubscribed. Its token is
 * kept only as a hash: the e-mail has the token itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_unsubscribe_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20)->default('email');
            $table->string('address');                                                      // as the suppression list keeps it: an e-mail lower-cased
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('sender', 150);                                                  // the name the e-mail came under: the store's, later the business's
            $table->string('source', 30);                                                   // cart_recovery - later campaigns and journeys
            $table->string('token_hash', 64)->unique();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_unsubscribe_links');
    }
};
