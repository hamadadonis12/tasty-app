<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Accounts\AdminRole;
use Database\Factories\AdministratorRoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * An administrator role as the console shows it (tracker B1): a name, a plain
 * description, and the permission-table role ("admin:<key>") that holds its
 * permissions and its members.
 *
 * @property int $id
 * @property string $public_id
 * @property int $role_id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property bool $is_system
 */
class AdministratorRole extends Model
{
    /** @use HasFactory<AdministratorRoleFactory> */
    use HasFactory;

    protected $table = 'admin_roles';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** The ready-made role this is, or null for a team's own. */
    public function system(): ?AdminRole
    {
        return $this->is_system ? AdminRole::tryFrom($this->key) : null;
    }

    /** The name in the reader's language for a ready-made role; as typed for a team's own. */
    public function displayName(): string
    {
        return $this->system()?->label() ?? $this->name;
    }

    public function displayDescription(): ?string
    {
        return $this->system()?->description() ?? $this->description;
    }
}
