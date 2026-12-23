<?php

namespace App\Services\Api\Ecommerce;

use App\Jobs\SendStoreCartRecoveryEmail;
use App\Mail\StoreCartRecoveryMail;
use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceCartLine;
use App\Models\User\MarketingSuppression;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceCartRepository;
use App\Repositories\User\MarketingSuppressionRepository;
use App\Services\Api\Marketing\MarketingOptInConfirmations;
use App\Services\Api\Marketing\MarketingUnsubscribeLinks;
use App\Services\Documents\DocumentFormat;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\Features;
use App\Services\Shared\WorkspaceAccess;
use App\Support\EmailSentence;
use App\Support\FeatureCatalog;
use App\Support\StoreLanguage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An abandoned cart's recovery e-mail (Doc 19 section 19.32 - Phase H3b),
 * sent by hand under Confirm Orders - as a payment link is - once a cart: to
 * its customer, while it is abandoned and they agreed to marketing by e-mail,
 * asked again as it is sent (agreed()). It lists the cart's products with a
 * link back to it - its token's hash kept on the cart, the token carried
 * encrypted by the queue - and is in the Activity Log. Since Doc 21 Phase
 * E3a, Marketing's journeys on Abandoned Cart e-mail it as their steps say,
 * each e-mail listing it as this one does (summary()) with a link of its
 * own (journeyLink()): this e-mail stays once a cart, by hand.
 */
class EcommerceCartRecovery
{
    public function __construct(
        protected EcommerceCartRepository $carts,
        protected WorkspaceAccess $access,
        protected StorefrontCustomerContacts $contacts,
        protected MarketingSuppressionRepository $suppressions,
        protected MarketingUnsubscribeLinks $unsubscribes,
        protected MarketingOptInConfirmations $optIn,
        protected StorefrontAddress $address,
        protected StorefrontLanguages $languages,
    ) {}

    /** $workspace's abandoned cart $id e-mailed its recovery by $user: the cart, as the page shows it. */
    public function send(Workspace $workspace, User $user, int $id): EcommerceCart
    {
        $cart = $this->carts->findAbandonedFor($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such cart.');

        if ($cart->recovery_sent_at !== null) {
            throw ValidationException::withMessages(['cart' => 'Its recovery e-mail was sent already: a cart is e-mailed once.']);
        }

        if ($cart->status !== EcommerceCart::ABANDONED) {
            throw ValidationException::withMessages(['cart' => 'Only an abandoned cart is e-mailed: this one is '.[
                EcommerceCart::ACTIVE => 'in use again', EcommerceCart::CONVERTED => 'an order already', EcommerceCart::EXPIRED => 'expired',
            ][$cart->status].'.']);
        }

        if (! $this->agreed($cart)) {
            throw ValidationException::withMessages(['cart' => $this->optIn->asked($workspace)
                ? 'Its customer has not confirmed they want marketing by e-mail, so it is not e-mailed.'
                : 'Its customer has not agreed to marketing by e-mail, so it is not e-mailed.']);
        }

        // Doc 21 Phase A2a: the suppression list is enforced before sending, Marketing on or not.
        if ($blocked = $this->blocked($workspace, $cart)) {
            throw ValidationException::withMessages(['cart' => 'Its customer\'s e-mail is on the suppression list ('.MarketingSuppression::REASONS[$blocked->reason].'), so it is not e-mailed.']);
        }

        $token = Str::random(48);

        $this->carts->update($cart, ['recovery_token_hash' => hash('sha256', $token), 'recovery_sent_at' => now(), 'recovery_sent_by' => $user->id]);
        SendStoreCartRecoveryEmail::dispatch($cart->id, $this->url($cart, $token))->afterCommit();

        ActivityLogService::record('updated', "Sent a recovery e-mail for the abandoned cart of {$this->who($cart)} on {$cart->storefront->name}", $cart, ['source' => 'api']);

        return $cart;
    }

    /** Sends the cart $cartId's recovery e-mail, with $link - the queue job's work - while the cart is open and its customer known. */
    public function deliver(int $cartId, string $link): void
    {
        $cart = $this->carts->findForRecoveryEmail($cartId);

        if (! $cart || ! $cart->customer_email || ! in_array($cart->status, EcommerceCart::OPEN, true)) {
            return;
        }

        $storefront = $cart->storefront;
        $workspace  = $storefront->workspace;

        // Held back by izSuite since (Doc 15 section 15.12): not e-mailed, and may be again.
        if (! Features::enabled(FeatureCatalog::CART_RECOVERY, $workspace)) {
            $this->carts->unsendRecovery($cart);

            return;
        }

        // Put on the suppression list since it was sent for (Doc 21 Phase A2a): not e-mailed.
        if ($this->blocked($workspace, $cart)) {
            return;
        }

        StoreLanguage::speak($this->languageOf($cart), fn () => Mail::to($cart->customer_email)->locale(StoreLanguage::current())->send(new StoreCartRecoveryMail(
            __('Your cart at :store is waiting for you', ['store' => $storefront->name]),
            $storefront->name,
            $storefront->support_email,
            [
                'name'    => $cart->customer_name,
                ...$this->summary($cart, DocumentFormat::spoken($workspace)),
                'link'    => $link,
                'account' => $cart->storefront_customer_id ? $this->address->to($storefront, '/account', StoreLanguage::current()) : null,
                // Doc 21 Phase A2b: one click off the business's marketing e-mails.
                'unsubscribe' => $this->unsubscribes->make($workspace, $cart->customer_email, $cart->account?->contact_id, $storefront->name, 'cart_recovery'),
            ],
        )));
    }

    /** Section 19.4: the language $cart's customer is written to in. */
    private function languageOf(EcommerceCart $cart): string
    {
        return $this->languages->toWriteIn($cart->storefront, $cart->account, $cart->language);
    }

    /**
     * What an e-mail lists of $cart - its lines' products, each with its
     * quantity and amount, and its total - as $format shows money. Its
     * lines' products loaded.
     *
     * @return array{lines: list<array{quantity: string, title: string, amount: string}>, total: string}
     */
    public function summary(EcommerceCart $cart, DocumentFormat $format): array
    {
        $money = fn (?string $amount) => $amount === null ? '' : $format->money($amount, $cart->currency);

        return [
            'lines' => $cart->lines->map(fn (EcommerceCartLine $line) => [
                'quantity' => rtrim(rtrim((string) $line->quantity, '0'), '.'),
                'title'    => $line->product ? EmailSentence::own($line->product->title) : __('A product no longer listed'),
                'amount'   => $money($line->unit_price === null ? null : bcmul((string) $line->unit_price, (string) $line->quantity, 2)),
            ])->all(),
            'total' => $money((string) $cart->grand_total),
        ];
    }

    /** The link back to $cart: its store's cart page, in its customer's language, opening the cart in the browser by $token. */
    private function url(EcommerceCart $cart, string $token): string
    {
        return $this->address->to($cart->storefront, "/cart?recover={$token}", $this->languageOf($cart));
    }

    /**
     * Doc 21 Phase E3a: the link back to $cart (its storefront loaded) in a
     * journey's e-mails - each of them its own, whenever it is sent - by a
     * token signed with the app's key rather than kept: the cart's id, then
     * its signature.
     */
    public function journeyLink(EcommerceCart $cart): string
    {
        return $this->url($cart, $cart->id.'-'.self::signature($cart->id));
    }

    /** Doc 21 Phase E3a: the cart a journey's link names by $token, if its signature holds. */
    public static function journeyCartId(string $token): ?int
    {
        if (! preg_match('/^([1-9][0-9]{0,18})-([0-9a-f]{40})$/', $token, $match)) {
            return null;
        }

        return hash_equals(self::signature((int) $match[1]), $match[2]) ? (int) $match[1] : null;
    }

    private static function signature(int $cartId): string
    {
        return substr(hash_hmac('sha256', "ecommerce-cart-journey:{$cartId}", (string) config('app.key')), 0, 40);
    }

    /**
     * Whether $cart's customer agreed to marketing by e-mail, by their latest
     * word: a guest's box ticked at checkout; a signed-in customer's account
     * consent given, or the box ticked - unless they refused or withdrew it
     * from their account since that checkout. From Doc 21 Phase A2c, with
     * confirmed opt-in asked for, only a consent given counts - a box ticked
     * waits to be confirmed - a guest's their e-mail's contact's.
     */
    private function agreed(EcommerceCart $cart): bool
    {
        if ($this->optIn->asked($cart->storefront->workspace)) {
            return $this->contacts->confirmedFor($cart->storefront, $cart->account, (string) $cart->customer_email);
        }

        if (! $cart->account) {
            return (bool) $cart->marketing;
        }

        if ($this->contacts->marketingOf($cart->storefront, $cart->account) === true) {
            return true;
        }

        return (bool) $cart->marketing && ! $this->contacts->refusedSince($cart->storefront, $cart->account, $cart->last_activity_at ?? $cart->updated_at);
    }

    /** The entry standing on $workspace's suppression list for $cart's e-mail, if one is. */
    private function blocked(Workspace $workspace, EcommerceCart $cart): ?MarketingSuppression
    {
        $address = MarketingSuppression::normalize('email', $cart->customer_email);

        return $address === null ? null : $this->suppressions->standing($workspace, 'email', $address, null);
    }

    /** How the Activity Log names $cart's customer: their name, with their e-mail. */
    private function who(EcommerceCart $cart): string
    {
        return $cart->customer_name ? "{$cart->customer_name} ({$cart->customer_email})" : (string) $cart->customer_email;
    }
}
