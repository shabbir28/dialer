<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use App\Modules\Foundation\Http\ApiRequest;

final class ExtensionImportRequest extends ApiRequest
{
    public function authorize(): bool { return true; }
    public function rules(): array { return ['csv'=>'required|string|max:65536','apply'=>'required|boolean:strict']; }
}
