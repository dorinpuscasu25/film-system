<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'description', 'is_system', 'is_default', 'admin_panel_access'])]
class Role extends Model
{
    /**
     * The only roles of the platform. Creating others is refused (RoleController::store).
     *   Administrator — the whole admin panel;
     *   Client        — the storefront only: buys and watches films;
     *   Titular       — rights holder: in the admin only its own films and what they earn
     *                   (content.scope_assigned), and on the storefront the same as a client.
     */
    public const ADMINISTRATOR = 'Administrator';

    public const CLIENT = 'Client';

    public const TITULAR = 'Titular';

    public const NAMES = [self::ADMINISTRATOR, self::CLIENT, self::TITULAR];

    /** What a client can do on the storefront; the titular gets the same. */
    public const STOREFRONT_PERMISSIONS = ['storefront.access', 'wallet.top_up', 'content.purchase', 'content.watch', 'profile.manage'];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class)->withTimestamps();
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_default' => 'boolean',
            'admin_panel_access' => 'boolean',
        ];
    }
}
