<?php

namespace App\Models;

use App\Enums\WorkspaceRole;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A link-based invitation. Only a hash of the secret is stored, so the link can be shown
 * once, when it is created, and never again.
 */
class WorkspaceInvitation extends Model
{
    use HasUlids;

    public const VALID_DAYS = 7;

    protected $fillable = ['workspace_id', 'email', 'role', 'token_hash', 'invited_by', 'expires_at', 'accepted_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at'  => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * @return array{0: WorkspaceInvitation, 1: string} the invitation and the secret token
     */
    public static function issue(Workspace $workspace, string $email, WorkspaceRole $role, User $by): array
    {
        $token = Str::random(48);

        $invitation = static::create([
            'workspace_id' => $workspace->id,
            'email'        => strtolower($email),
            'role'         => $role->value,
            'token_hash'   => hash('sha256', $token),
            'invited_by'   => $by->id,
            'expires_at'   => now()->addDays(self::VALID_DAYS),
        ]);

        return [$invitation, $token];
    }

    /** The open, unexpired invitation behind a link token, if any. */
    public static function findValid(mixed $token): ?static
    {
        if (! is_string($token) || $token === '') {
            return null;
        }

        return static::query()
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * Use the invitation for this user. Returns null when someone else used it first.
     * People who already belong to the workspace keep the role they have.
     */
    public function acceptFor(User $user): ?Workspace
    {
        // Atomic claim: two people racing for the same link cannot both win
        $claimed = static::query()
            ->whereKey($this->id)
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->update(['accepted_at' => now()]);

        if ($claimed === 0) {
            return null;
        }

        $workspace = $this->workspace;

        if (! $workspace->members()->where('users.id', $user->id)->exists()) {
            $workspace->members()->attach($user->id, ['role' => $this->role]);
        }

        return $workspace;
    }
}
