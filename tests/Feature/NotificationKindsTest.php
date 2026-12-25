<?php

namespace Tests\Feature;

use App\Support\NotificationKinds;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Every notice there is belongs to a kind people choose about (Doc 14 section
 * 15): one of a kind that is not listed would reach them whatever they chose.
 */
class NotificationKindsTest extends TestCase
{
    public function test_every_trigger_has_its_kind(): void
    {
        $kinds = [];

        foreach (File::allFiles(app_path()) as $file) {
            // trigger: 'apps.activated', trigger: "usage.{$limit}", trigger: $receipt ? 'subscription.paid' : ...
            preg_match_all('/\btrigger: [^,\n]*?[\'"]([a-z_]+)\./', $file->getContents(), $found);
            array_push($kinds, ...$found[1]);
        }

        // Read right: each of these is there, and as many as the code has.
        $this->assertGreaterThan(20, count($kinds));
        $this->assertContains('subscriptions', $kinds);
        $this->assertContains('usage', $kinds);
        $this->assertSame([], array_values(array_diff(array_unique($kinds), array_keys(NotificationKinds::KINDS))), 'Add the kind to NotificationKinds::KINDS, or nobody can turn it off.');
    }
}
