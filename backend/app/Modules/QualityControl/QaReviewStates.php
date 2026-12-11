<?php

declare(strict_types=1);

namespace App\Modules\QualityControl;

/** The review lifecycle: assigned -> submitted -> approved -> acknowledged, or approved -> disputed -> closed. */
final class QaReviewStates
{
    public const ALL = ['assigned', 'submitted', 'approved', 'acknowledged', 'disputed', 'closed'];
}
