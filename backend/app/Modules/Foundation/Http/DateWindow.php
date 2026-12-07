<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use Illuminate\Http\Request;

final class DateWindow
{
    /**
     * Limits a list query to the window accepted by ApiRequest::windowRules().
     *
     * @template T of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     * @param T $query
     * @return T
     */
    public static function apply(object $query, Request $request, string $column): object
    {
        if ($request->filled('from')) {
            $query->where($column, '>=', $request->string('from')->toString())
                ->where($column, '<', $request->string('to')->toString());
        }

        return $query;
    }
}
