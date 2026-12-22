<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiRequest;

final class InboundRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        if ($this->routeIs('inbound.destinations.import')) {
            return ['csv'=>['required','string','max:32768'], 'apply'=>['required','boolean:strict']];
        }
        if ($this->routeIs('inbound.destinations.remove')) {
            return ['release'=>'sometimes|boolean:strict'];
        }
        if ($this->routeIs('inbound.destinations.index')) {
            return self::paginationRules() + ['with_settings'=>'sometimes|in:1'];
        }
        $key = 'required|string|regex:/^[a-z][a-z0-9_-]{0,47}$/D';
        $name = "required|string|max:100";
        if ($this->routeIs("inbound.destinations.store", "key.queues.create")) {
            return ["name" => $name, "code" => $key, "kind" => $this->routeIs("key.queues.create") ? "required|in:queue" : "required|in:did,queue",
                ...($this->routeIs('inbound.destinations.store') ? ['settings'=>'sometimes|array'] : [])];
        }
        if ($this->routeIs("inbound.flows.store", "inbound.flows.update", "key.ivr.create", "key.ivr.update")) {
            return [
                "name" => $name,
                "did_id" => "required|integer|min:1",
                "graph" => "required|array:entry,nodes",
                "graph.entry" => $key,
                "graph.nodes" => "required|array|list|min:1|max:50",
                "graph.nodes.*" => "required|array:key,type,choices,fallback,destination_id",
                "graph.nodes.*.key" => $key,
                "graph.nodes.*.type" => "required|in:menu,queue,stop",
                "graph.nodes.*.choices" => "sometimes|array|list|max:10",
                "graph.nodes.*.choices.*" => "required|array:digit,to",
                "graph.nodes.*.choices.*.digit" => 'required|string|regex:/^[0-9]$/D',
                "graph.nodes.*.choices.*.to" => $key,
                "graph.nodes.*.fallback" => 'sometimes|string|regex:/^[a-z][a-z0-9_-]{0,47}$/D',
                "graph.nodes.*.destination_id" => "sometimes|integer|min:1",
                ...$this->routeIs("inbound.flows.update", "key.ivr.update")
                    ? ["expected_version" => "required|integer|min:1"]
                    : [],
            ];
        }
        return $this->routeIs("*.index", "inbound.history") ? self::paginationRules() : [];
    }
}
