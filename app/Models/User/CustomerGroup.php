<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A customer group (Doc 21 Phase B1): a named group of the business's
 * contacts - Wholesale, VIP - a contact in any number of them, which
 * audiences filter by (21.8). From Phase K, price lists, and the online
 * store's products and collections, may be for some of them. Kept with
 * Marketing's audiences; its contacts in customer_group_contacts, with who
 * added each and when.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property ?string $description
 * @property ?int $created_by
 * @property ?int $members_count
 */
class CustomerGroup extends Model
{
    public const MAX_NAME = 100;

    public const MAX_DESCRIPTION = 500;

    protected $fillable = [
        'workspace_id',
        'name',
        'description',
        'created_by',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'customer_group_contacts')->withPivot('added_by', 'added_at');
    }
}
