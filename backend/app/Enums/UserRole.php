<?php

namespace App\Enums;

enum UserRole: string
{
    case Administrator = 'administrator';
    case Evaluator = 'evaluator';
    case Student = 'student';
}
