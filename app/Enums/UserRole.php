<?php

namespace App\Enums;

enum UserRole: string
{
    case User = 'user';
    case Moderator = 'moderator';
    case Agent = 'agent';
    case Admin = 'admin';
    case Franchise = 'franchise';
    case FranchiseStaff = 'franchise_staff';

    public function isAdmin(): bool
    {
        return $this === self::Admin;
    }

    public function isModerator(): bool
    {
        return $this === self::Moderator || $this === self::Admin;
    }

    public function isAgent(): bool
    {
        return $this === self::Agent;
    }

    /** A franchise owner (created by the admin). */
    public function isFranchise(): bool
    {
        return $this === self::Franchise;
    }

    /** A worker added by a franchise owner. */
    public function isFranchiseStaff(): bool
    {
        return $this === self::FranchiseStaff;
    }
}
