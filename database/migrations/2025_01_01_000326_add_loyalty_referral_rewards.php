<?php

use App\Enums\SalesDocumentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H3c: referrals qualified and rewarded (21.28). Each keeps the
 * day its purchase was paid in full, from which its programme's days to wait
 * run; when it qualified and was rewarded; why it is held for the business's
 * review, and who reviewed it; and what each side was given - a code of their
 * own or an entry of points - or why nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_referrals', function (Blueprint $table) {
            $table->date('paid_on')->nullable()->after('sales_document_id');
            $table->timestamp('qualified_at')->nullable()->after('reason');
            $table->timestamp('rewarded_at')->nullable()->after('qualified_at');
            $table->json('review')->nullable()->after('rewarded_at');
            $table->foreignId('reviewed_by')->nullable()->after('review')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');

            foreach (['referrer', 'referred'] as $side) {
                $table->foreignId("{$side}_coupon_id")->nullable()->constrained('loyalty_coupons')->nullOnDelete();
                $table->foreignId("{$side}_entry_id")->nullable()->constrained('loyalty_point_entries')->nullOnDelete();
                $table->string("{$side}_note", 500)->nullable();
            }

            // Not led by the programme: MySQL would then keep its foreign key on it, and refuse to drop it again.
            $table->index(['status', 'referral_programme_id', 'paid_on'], 'loyalty_referrals_due_index');
        });

        // Those whose purchase is paid in full already: from its last payment's day - or, settled some other way, its invoice's.
        DB::table('loyalty_referrals as r')
            ->join('sales_documents as d', 'd.id', '=', 'r.sales_document_id')
            ->where('r.status', 'pending')
            ->where('d.status', SalesDocumentStatus::Issued->value)
            ->where('d.payment_status', 'paid')
            ->orderBy('r.id')
            ->get(['r.id', 'd.id as invoice_id', 'd.document_date'])
            ->each(function (object $row) {
                $paid = DB::table('sales_payments')->where('sales_document_id', $row->invoice_id)->where('kind', 'payment')->where('status', 'completed')->max('payment_date');

                DB::table('loyalty_referrals')->where('id', $row->id)->update(['paid_on' => substr((string) ($paid ?? $row->document_date), 0, 10)]);
            });
    }

    public function down(): void
    {
        Schema::table('loyalty_referrals', function (Blueprint $table) {
            foreach (['reviewed_by', 'referrer_coupon_id', 'referrer_entry_id', 'referred_coupon_id', 'referred_entry_id'] as $column) {
                $table->dropForeign([$column]);
            }

            $table->dropIndex('loyalty_referrals_due_index');
            $table->dropColumn(['paid_on', 'qualified_at', 'rewarded_at', 'review', 'reviewed_by', 'reviewed_at', 'referrer_coupon_id', 'referrer_entry_id', 'referrer_note', 'referred_coupon_id', 'referred_entry_id', 'referred_note']);
        });
    }
};
