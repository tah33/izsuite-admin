<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase J4a - Payment Failures (section 19.41): each time an online
 * order's payment is marked failed (Phase F3) - or not received after its
 * customer reported paying through its payment link (F6b) - kept with its
 * day, the payment method it was by, what the order still owed, why and by
 * whom. An order kept only how many and the last why until now: those are
 * filled in from it, one for each it counted, dated as its "not received"
 * e-mails went - always sent - oldest first, else as it last changed; the
 * latest with its why, the earlier ones without one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecommerce_payment_failures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ecommerce_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ecommerce_payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method_name', 100)->nullable();                                 // as it was then
            $table->string('method_type', 30)->nullable();
            $table->boolean('reported')->default(false);                                    // its customer had reported paying through the payment link
            $table->decimal('owed', 15, 2)->nullable();                                     // in the order's currency; none for one filled in
            $table->string('currency', 3);
            $table->string('reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });

        $orders = DB::table('ecommerce_orders')->where('payment_failures', '>', 0)->orderBy('id')
            ->get(['id', 'workspace_id', 'ecommerce_payment_method_id', 'payment_snapshot', 'currency', 'payment_failures', 'payment_failure_reason', 'updated_at']);

        foreach ($orders as $order) {
            $method = json_decode((string) $order->payment_snapshot, true) ?: [];
            $sent   = DB::table('ecommerce_order_emails')->where('ecommerce_order_id', $order->id)->where('kind', 'payment_failed')->orderBy('id')->pluck('created_at')->all();

            for ($index = 0; $index < $order->payment_failures; $index++) {
                $at   = $sent[$index] ?? $order->updated_at;
                $last = $index === $order->payment_failures - 1;

                DB::table('ecommerce_payment_failures')->insert([
                    'workspace_id'                => $order->workspace_id,
                    'ecommerce_order_id'          => $order->id,
                    'ecommerce_payment_method_id' => $order->ecommerce_payment_method_id,
                    'method_name'                 => $method['name'] ?? null,
                    'method_type'                 => $method['type'] ?? null,
                    'currency'                    => $order->currency,
                    'reason'                      => $last ? $order->payment_failure_reason : null,
                    'created_at'                  => $at,
                    'updated_at'                  => $at,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_payment_failures');
    }
};
