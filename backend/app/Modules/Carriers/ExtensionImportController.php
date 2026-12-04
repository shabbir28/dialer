<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

final class ExtensionImportController
{
    public function __construct(private DirectoryAccess $access) {}

    public function __invoke(ExtensionImportRequest $r,int $organization): JsonResponse
    {
        $apply=$r->boolean('apply');
        DirectoryAccess::scope($r->user(),$organization,'manage');
        $file=fopen('php://temp','w+');
        try {
            fwrite($file,preg_replace('/^\xEF\xBB\xBF/', '', $r->validated('csv')));
            rewind($file);
            $header=fgetcsv($file,escape:'');
            if ($header!==['Code','Name'] && $header!==['Code','Name','Status']) {
                throw ValidationException::withMessages(['csv'=>['Use the columns Code, Name and optionally Status.']]);
            }
            $records=[];
            $total=0;
            while (($row=fgetcsv($file,escape:''))!==false) {
                if (++$total>250) throw ValidationException::withMessages(['csv'=>['Import at most 250 rows.']]);
                $code=trim($row[0]??'');
                $name=trim($row[1]??'');
                if (count($row)!==count($header)||!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,47}$/D',$code)||$name===''||mb_strlen($name)>100||
                    (isset($row[2])&&!in_array($row[2],['Current','Archived'],true))) {
                    throw ValidationException::withMessages(['csv'=>['Check inventory row '.($total+1).'.']]);
                }
                if (($row[2]??'Current')==='Current') $records[$code]??=$name;
            }
            if (!$total) throw ValidationException::withMessages(['csv'=>['Add at least one inventory row.']]);
        } finally { fclose($file); }
        $run=static function () use ($records,$organization,$total,$apply) {
            $existing=CarrierAsset::where('organization_id',$organization)->whereIn('code',array_keys($records))->pluck('code')->all();
            $new=array_diff_key($records,array_flip($existing));
            if ($apply) foreach ($new as $code=>$name) CarrierAsset::create(['organization_id'=>$organization,'code'=>(string)$code,'name'=>$name,'kind'=>'endpoint']);
            return ['accepted'=>count($new),'skipped'=>$total-count($new),'applied'=>$apply];
        };
        return ApiResponse::success($r,$apply?$this->access->change($r,$organization,'manage','extensions.imported',$run):$run());
    }
}
