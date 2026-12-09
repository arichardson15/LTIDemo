<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\AssessmentVersion;
use App\Models\User;

class AssessmentVersionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function view(User $user, AssessmentVersion $assessmentVersion): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function update(User $user, AssessmentVersion $assessmentVersion): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function publish(User $user, AssessmentVersion $assessmentVersion): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function discard(User $user, AssessmentVersion $assessmentVersion): bool
    {
        return $user->role === UserRole::Administrator;
    }
}
