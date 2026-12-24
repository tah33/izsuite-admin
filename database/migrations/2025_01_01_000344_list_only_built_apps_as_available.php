<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The apps list, on the website and in the Apps Center, says only what is
 * built. Inventory and the Full editions of Purchases and Expenses go to
 * coming soon: their pages say they are not built yet, and the API has
 * nothing for them. A business that has one on keeps it on (Doc 15 section
 * 15.10). Three descriptions no longer name what their apps do not do: no
 * sale moves stock, and there are no purchase orders, vendor credits or
 * recurring expenses.
 *
 * It changes only what is still as AppCatalogSeeder first made it, so an
 * admin's own words and statuses are kept. A fresh install gets all of it
 * from the seeder.
 */
return new class extends Migration
{
    /** By app_key: a Full edition's is its family's. */
    private const NOT_BUILT = ['inventory', 'purchases', 'expenses'];

    /** family => [what its description said, what it says now] */
    private const DESCRIPTIONS = [
        'ecommerce' => ['An online store that shares your items and stock.', 'An online store that shares your items, prices and customers.'],
        'purchases' => ['Bills, purchase orders and vendor credits.', 'Supplier bills, the payments you make, and what you still owe.'],
        'expenses'  => ['Record spending, receipts and recurring costs.', 'Record spending by category, with its receipts.'],
    ];

    public function up(): void
    {
        $this->setStatus('available', 'coming_soon');

        foreach (self::DESCRIPTIONS as $family => [$was, $is]) {
            $this->setDescription($family, $was, $is);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        $this->setStatus('coming_soon', 'available');

        foreach (self::DESCRIPTIONS as $family => [$was, $is]) {
            $this->setDescription($family, $is, $was);
        }

        CatalogVersion::bump();
    }

    private function setStatus(string $from, string $to): void
    {
        DB::table('apps')->whereIn('app_key', self::NOT_BUILT)->where('status', $from)->update(['status' => $to, 'updated_at' => now()]);
    }

    private function setDescription(string $family, string $from, string $to): void
    {
        DB::table('apps')->where('family_key', $family)->where('description', $from)->update(['description' => $to, 'updated_at' => now()]);
    }
};
