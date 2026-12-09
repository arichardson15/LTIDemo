<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Submission;
use App\Models\User;

class SubmissionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Student;
    }

    public function view(User $user, Submission $submission): bool
    {
        return $this->owns($user, $submission);
    }

    public function answer(User $user, Submission $submission): bool
    {
        return $this->owns($user, $submission);
    }

    public function submit(User $user, Submission $submission): bool
    {
        return $this->owns($user, $submission);
    }

    public function cancel(User $user, Submission $submission): bool
    {
        return $this->owns($user, $submission);
    }

    private function owns(User $user, Submission $submission): bool
    {
        return $user->role === UserRole::Student
            && $submission->student_id === $user->id;
    }
}
