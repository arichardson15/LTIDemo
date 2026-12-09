<?php

namespace App\Policies;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\User;

class AssessmentPolicy
{
    public function discover(User $user): bool
    {
        return $user->role === UserRole::Student;
    }

    public function viewForStudent(User $user, Assessment $assessment): bool
    {
        return $user->role === UserRole::Student
            && $assessment->status === AssessmentStatus::Published;
    }

    public function startAttempt(User $user, Assessment $assessment): bool
    {
        return $user->role === UserRole::Student;
    }

    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function view(User $user, Assessment $assessment): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function createVersion(User $user, Assessment $assessment): bool
    {
        return $user->role === UserRole::Administrator;
    }

    public function archive(User $user, Assessment $assessment): bool
    {
        return $user->role === UserRole::Administrator;
    }
}
