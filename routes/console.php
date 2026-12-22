<?php

use App\Models\Admin\ServiceEvent;
use App\Models\Shared\IdempotencyKey;
use App\Models\User\Import;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Imports left a week ago - finished or not - with their uploaded files; create requests' keys a day old (Doc 14 Phase A);
// outside services' events after 30 days (Doc 15 Phase D3a).
Schedule::command('model:prune', ['--model' => [Import::class, IdempotencyKey::class, ServiceEvent::class]])->daily();

// The scheduler's heartbeat, and a queued one for the workers, for Admin > Service Health (Doc 15 Phase D3a).
Schedule::command('health:heartbeat')->everyMinute();

// Subscriptions' renewals, grace and trials, each business by its own day (Doc 13 Phase C2a).
Schedule::command('subscriptions:advance')->hourly()->withoutOverlapping();

// Plan versions whose day has come, by UTC (Doc 15 Phase E3b).
Schedule::command('plans:advance')->hourly()->withoutOverlapping();

// Versions of a country's defaults whose day has come, by UTC (Doc 15 Phase F3a).
Schedule::command('countries:advance')->hourly()->withoutOverlapping();

// Privacy requests' data exports whose link has expired, deleted (Doc 15 Phase G1).
Schedule::command('privacy:purge-exports')->hourly()->withoutOverlapping();

// The plan's limits nearly reached, reached or passed, each state once (Doc 14 Phase B2).
Schedule::command('notifications:usage')->hourly()->withoutOverlapping();

// Businesses closed on their scheduled closing day (Doc 15 Phase B1).
Schedule::command('businesses:close-due')->hourly()->withoutOverlapping();

// Each business's usage today, for Admin > Usage's history (Doc 15 Phase D2), late in the UTC day.
Schedule::command('usage:snapshot')->dailyAt('23:50')->timezone('UTC')->withoutOverlapping();

// CRM activities' reminders whose moment has come (Doc 17 Phase E2).
Schedule::command('crm:remind-activities')->everyMinute()->withoutOverlapping();
// Open CRM leads scored again, as time without activity and late first contacts change by themselves (Doc 17 Phase I2).
Schedule::command('crm:score-leads')->hourly()->withoutOverlapping();

// Support sessions past their end, recorded as ended in the business's Activity Log (Doc 15 Phase B4).
Schedule::command('support-sessions:close-expired')->everyFiveMinutes()->withoutOverlapping();

// POS orders held past Settings → Point of Sale's hours, expired (Doc 18 Phase D1).
Schedule::command('pos:expire-held-orders')->hourly()->withoutOverlapping();

// Storefront carts unused past Settings → eCommerce's days, expired (Doc 19 Phase D3).
Schedule::command('ecommerce:expire-carts')->hourly()->withoutOverlapping();

// Storefront carts whose customer is known, unused past Settings → eCommerce's hours, abandoned (Doc 19 Phase H3a).
Schedule::command('ecommerce:abandon-carts')->hourly()->withoutOverlapping();
// Customer subscriptions' recurring invoices whose day has come, each business by its own today (Doc 20 Phase C1).
Schedule::command('customer-subscriptions:invoice')->hourly()->withoutOverlapping();

// Scheduled marketing campaigns whose time has come start going out (Doc 21 Phase C3a).
Schedule::command('marketing:send-scheduled')->everyMinute()->withoutOverlapping();

// Doc 21 Phase E1: the journeys' contacts entered and moved on, a run of each queued.
Schedule::command('marketing:run-journeys')->everyFifteenMinutes()->withoutOverlapping();

// Doc 21 Phase F1a: loyalty programmes whose last day passed, each business by its own today, ended.
Schedule::command('loyalty:end-programmes')->hourly()->withoutOverlapping();

// Doc 21 Phase F2a: loyalty points expired on their day, and birthday points given - each business by its own today.
Schedule::command('loyalty:expire-points')->hourly()->withoutOverlapping();
Schedule::command('loyalty:birthday-points')->hourly()->withoutOverlapping();

// Doc 21 Phase F2c: sales' loyalty points made available once paid in full and their days to return passed.
Schedule::command('loyalty:settle-sale-points')->hourly()->withoutOverlapping();

// Doc 21 Phase H3c: referrals rewarded, held for review or ruled out once their purchase is paid in full and their days to wait have passed.
Schedule::command('loyalty:settle-referrals')->hourly()->withoutOverlapping();

// Doc 21 Phase F3a: loyalty members' tiers reviewed once a day, each business by its own today.
Schedule::command('loyalty:review-tiers')->hourly()->withoutOverlapping();
