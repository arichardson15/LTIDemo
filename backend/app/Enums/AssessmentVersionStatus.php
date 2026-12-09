<?php

namespace App\Enums;

enum AssessmentVersionStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
