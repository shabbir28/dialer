<?php

declare(strict_types=1);

use App\Modules\Foundation\OpenApiDocument;
use Illuminate\Support\Facades\Artisan;

Artisan::command('openapi:export', function (OpenApiDocument $document): void {
    $this->output->write($document->contents());
})->purpose('Write the API v1 OpenAPI document to standard output');

Artisan::command('reports:dispatch-pending', function (): void {
    $ids = \Illuminate\Support\Facades\DB::table('report_exports')->where('state','pending')->orderBy('id')->limit(100)->pluck('id');
    foreach ($ids as $id) {
        \App\Modules\Reports\BuildReportExport::dispatch($id);
    }
    $this->info('Submitted '.count($ids).' pending aggregate exports.');
})->purpose('Retry delivery of pending local report exports');
