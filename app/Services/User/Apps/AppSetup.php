<?php

namespace App\Services\User\Apps;

use App\Models\User\Workspace;
use App\Repositories\User\AppSetupRepository;

/**
 * What an app needs before its first use (Doc 13 sections 6 and 7), step by
 * step: what to do, a word on it, the page that does it, and whether it is
 * done. Read from the business's own records, so a step done anywhere counts,
 * and one undone - its only register deleted - asks again; one set aside for
 * a while - that register under maintenance - does not.
 *
 * An app on with a step left is "Setup Required": its page opens on the steps.
 * Sales, Purchases, Expenses, CRM and Marketing work from the day they are
 * turned on - CRM's pipeline and lists, and Marketing's sender, come ready -
 * so they have none.
 */
class AppSetup
{
    public function __construct(
        private AppSetupRepository $records,
    ) {}

    /** @return list<array{label: string, help: string, route: string, done: bool}> in the order they are best done */
    public function steps(Workspace $workspace, string $family): array
    {
        return match ($family) {
            'pos'           => [
                $this->step('Add an item to sell', 'Its name and its price are enough.', '/items', $this->records->sellsSomething($workspace)),
                $this->step('Add a register', 'Where it stands, its currency, the payments it takes and its cashiers.', '/pos/registers', $this->records->hasRegister($workspace)),
            ],
            'ecommerce'     => [
                $this->step('Make a storefront', 'Its name, its address, its currency and the countries it sells to.', '/ecommerce/storefronts', $this->records->hasStorefront($workspace)),
                $this->step('Publish a product', 'Choose items to sell online, and give each its words and photos.', '/ecommerce/catalog', $this->records->hasPublishedProduct($workspace)),
                $this->step('Add a way to pay', 'Bank transfer, mobile money, cash on delivery or payment on pickup.', '/settings?tab=ecommerce', $this->records->hasStorePayment($workspace)),
                $this->step('Add a way to deliver', 'A shipping zone with a method, or a location customers collect from.', '/settings?tab=ecommerce', $this->records->canDeliver($workspace)),
                $this->step('Open the storefront', 'Make it Live once it is ready for visitors.', '/ecommerce/storefronts', $this->records->hasOpenedStorefront($workspace)),
            ],
            'subscriptions' => [
                $this->step('Make a plan', 'What it bills, how much and how often - then make it active.', '/subscriptions/plans', $this->records->hasPlan($workspace)),
            ],
            'loyalty'       => [
                $this->step('Start a programme, or make a coupon or a gift card', 'Whichever you begin with: each works without the others.', '/loyalty/programmes', $this->records->rewardsCustomers($workspace)),
            ],
            default         => [],
        };
    }

    /** @return list<string> what is still to do, in words: none for an app ready to use */
    public function left(Workspace $workspace, string $family): array
    {
        return array_values(array_column(array_filter($this->steps($workspace, $family), fn (array $step) => ! $step['done']), 'label'));
    }

    private function step(string $label, string $help, string $route, bool $done): array
    {
        return ['label' => $label, 'help' => $help, 'route' => $route, 'done' => $done];
    }
}
