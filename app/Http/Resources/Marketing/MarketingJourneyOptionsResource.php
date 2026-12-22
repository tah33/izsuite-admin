<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase E1: what a journey is made from - the templates, consent purposes, customer groups and locations to choose from; from Phase E3a, the triggers it may be given now. */
class MarketingJourneyOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $options = $this->resource;

        return [
            'templates'      => $options['templates']->map(fn ($template) => ['id' => $template->id, 'name' => $template->name, 'status' => $template->status])->values(),
            'purposes'       => $options['purposes']->map(fn ($purpose) => ['id' => $purpose->id, 'name' => $purpose->name])->values(),
            'groups'         => $options['groups']->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])->values(),
            'locations'      => $options['locations']->map(fn ($location) => ['id' => $location->id, 'name' => $location->name])->values(),
            'location_id'    => $options['location_id'],
            'whole_business' => $options['whole_business'],
            'triggers'       => $options['triggers'],
            // Doc 21 Phase G4c: what a coupon or reward step may give - none while Loyalty is off.
            'coupons'        => $options['coupons']->map(fn ($coupon) => ['id' => $coupon->id, 'name' => $coupon->name, 'code' => $coupon->code])->values(),
            'programmes'     => $options['programmes']->map(fn ($programme) => ['id' => $programme->id, 'name' => $programme->name, 'points_name' => $programme->points_name])->values(),
            // Doc 21 Phase I2a: what a step may ask for feedback with.
            'feedback_templates' => $options['feedback_templates']->map(fn ($template) => ['id' => $template->id, 'name' => $template->name])->values(),
        ];
    }
}
