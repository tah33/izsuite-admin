<?php

namespace Tests\Concerns;

use App\Models\Admin\FeatureFlag;
use App\Services\Shared\Features;

/** What izSuite does to a feature from Admin > Feature Flags (Doc 15 section 15.12), for tests of what stops while it is off and goes on once it is back. */
trait HoldsFeaturesBack
{
    /** $feature off for every business. */
    protected function holdBack(string $feature): void
    {
        $this->flagged($feature, FeatureFlag::OFF);
    }

    /** $feature on for every business again. */
    protected function giveBack(string $feature): void
    {
        $this->flagged($feature, FeatureFlag::ON);
    }

    private function flagged(string $feature, string $status): void
    {
        FeatureFlag::updateOrCreate(['key' => $feature], ['name' => $feature, 'status' => $status, 'percentage' => 100]);
        app(Features::class)->forget();
    }
}
