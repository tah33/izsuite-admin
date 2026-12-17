<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A contact's value in one of the business's Audience fields (Doc 21 Phase
 * B3b), in the column of its type: text, a choice's option and yes or no in
 * value_text, a number in value_number, a date in value_date.
 */
class ContactAudienceValue extends Model
{
    protected $fillable = [
        'contact_id',
        'audience_field_id',
        'value_text',
        'value_number',
        'value_date',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'value_number' => 'decimal:4',
            'value_date'   => 'date:Y-m-d',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(AudienceField::class, 'audience_field_id');
    }
}
