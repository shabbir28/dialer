<?php

declare(strict_types=1);

namespace App\Modules\Provider;

final class MockLeadSnapshot implements LeadSnapshotReader
{
    public function leads(int $organization): array
    {
        return ['source'=>'synthetic','observed_at'=>MockProvider::AS_OF,'rows'=>[
            ['subject_ref'=>'sub_lab_'.$organization.'_sample', 'attributes'=>['region'=>'north']],
        ]];
    }
}
