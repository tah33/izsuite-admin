<?php

namespace App\Models\User;

use App\Models\Concerns\AtLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase I2a: a feedback template's own link (21.29), for whoever opens
 * it - under a receipt, on a table, as a QR code at the counter. Its page
 * asks the template's questions about the business; what they say keeps the
 * link and its location, and their name only if they give one. It works while
 * it, its template and Marketing are on.
 */
class FeedbackLink extends Model
{
    use AtLocation;

    public const MAX_LINKS = 50;

    public const MAX_NAME = 100;

    /** How many letters and digits its address has: enough not to be guessed, few enough for a small QR code. */
    public const CODE_LENGTH = 16;

    protected $fillable = [
        'workspace_id',
        'template_id',
        'name',
        'location_id',
        'code',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'template_id'  => 'integer',
        'location_id'  => 'integer',
        'is_active'    => 'boolean',
        'created_by'   => 'integer',
        'updated_by'   => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(FeedbackTemplate::class, 'template_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(FeedbackAnswer::class, 'link_id');
    }

    /** Its page's address, as a customer opens it. */
    public function address(): string
    {
        return rtrim((string) config('app.url'), '/').route('feedback.link.show', $this->code, false);
    }
}
