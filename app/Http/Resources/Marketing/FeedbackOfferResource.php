<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What asking a contact for feedback offers (Doc 21 Phase I1a): each active
 * template, with why they are not to be asked with it, if so, and the
 * records they can be asked about, by what each is.
 */
class FeedbackOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'contact'   => ['id' => $this->resource['contact']->id, 'name' => $this->resource['contact']->name, 'email' => $this->resource['contact']->email],
            'templates' => array_map(fn (array $row) => ['id' => $row['template']->id, 'name' => $row['template']->name, 'refused' => $row['refused']], $this->resource['templates']),
            // An object, by what each is, though they have none.
            'subjects'  => (object) array_map(
                fn (array $records) => array_map(fn (array $record) => ['type' => $record['type'], 'id' => $record['id'], 'label' => $record['label']], $records),
                $this->resource['subjects'],
            ),
        ];
    }
}
