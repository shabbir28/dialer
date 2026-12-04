<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FlowGraph
{
    public function validate(int $organization, array $graph): void
    {
        $nodes = [];
        $edges = [];
        $queues = [];
        foreach ($graph["nodes"] as $node) {
            $key = $node["key"];
            if (isset($nodes[$key])) {
                $this->invalid("Node keys must be unique.");
            }
            $allowed = match ($node["type"]) {
                "menu" => ["key", "type", "choices", "fallback"],
                "queue" => ["key", "type", "destination_id"],
                "stop" => ["key", "type"],
            };
            if (array_diff(array_keys($node), $allowed) || array_diff($allowed, array_keys($node))) {
                $this->invalid("Supply exactly the fields for each node type.");
            }
            $nodes[$key] = true;
            $edges[$key] = [];
            if ($node["type"] === "menu") {
                $digits = [];
                foreach ($node["choices"] as $choice) {
                    if (isset($digits[$choice["digit"]])) {
                        $this->invalid("Menu digits must be unique.");
                    }
                    $digits[$choice["digit"]] = true;
                    $edges[$key][] = $choice["to"];
                }
                $edges[$key][] = $node["fallback"];
            }
            if ($node["type"] === "queue") {
                $queues[] = $node["destination_id"];
            }
        }
        $needed = array_unique($queues);
        if (
            count($needed) !==
            DB::table("inbound_destinations")
                ->where("organization_id", $organization)
                ->where("kind", "queue")
                ->where("status", "approved")
                ->whereIn("id", $needed)
                ->count()
        ) {
            $this->invalid("Queue nodes require approved destinations in this organization.");
        }
        $visiting = [];
        $visited = [];
        $visit = function (string $key) use (&$visit, &$visited, &$visiting, $nodes, $edges): void {
            if (isset($visiting[$key])) {
                $this->invalid("Menu paths contain a cycle.");
            }
            if (isset($visited[$key])) {
                return;
            }
            if (!isset($nodes[$key])) {
                $this->invalid("A menu references a missing node.");
            }
            $visiting[$key] = true;
            foreach ($edges[$key] as $next) {
                $visit($next);
            }
            unset($visiting[$key]);
            $visited[$key] = true;
        };
        $visit($graph["entry"]);
        if (count($visited) !== count($nodes)) {
            $this->invalid("Every node must be reachable from the entry.");
        }
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(["graph" => [$message]]);
    }
}
