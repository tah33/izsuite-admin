<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase B3b: Settings' Audience fields (21.31) - the business's own
 * fields on its contacts for marketing, a sensitive one with the lawful basis
 * for using it (21.8) - and each contact's value in them: a row a value, kept
 * by its type, so a dynamic audience's rule on them (Phase B3c) compares
 * them as numbers and dates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audience_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('type', 10);                                  // text | number | date | choice | yes_no
            $table->json('options')->nullable();                         // a choice's, in order
            $table->boolean('is_sensitive')->default(false);             // a sensitive personal characteristic (21.8)
            $table->text('lawful_basis')->nullable();                    // what allows it to be used: a rule on a sensitive field needs it
            $table->boolean('is_active')->default(true);                 // off: asked no more, its values kept
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'position']);
        });

        Schema::create('contact_audience_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('audience_field_id')->constrained()->cascadeOnDelete();
            $table->string('value_text', 255)->nullable();               // text, a choice's option, yes or no
            $table->decimal('value_number', 17, 4)->nullable();
            $table->date('value_date')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['contact_id', 'audience_field_id']);
            $table->index(['audience_field_id', 'value_text']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_audience_values');
        Schema::dropIfExists('audience_fields');
    }
};
