<?php

namespace App\Enums;

enum WorkspaceRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';

    /** Create, edit and delete sources and destinations. */
    public function canManageSources(): bool
    {
        return $this !== self::Member;
    }

    /** Invite people and remove members (within the limits set by the controllers). */
    public function canManageMembers(): bool
    {
        return $this !== self::Member;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
