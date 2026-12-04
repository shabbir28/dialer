<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use Illuminate\Validation\ValidationException;

final class OpenSipsSnapshot
{
    /** Normalize synthetic OpenSIPS 3.6 CLI lb_list text. One SIP dialog needs one free dialog slot. */
    public static function parse(string $text): array
    {
        $nodes = [];
        $uri = null;
        $enabled = false;
        $seenDialogs = false;
        foreach (preg_split('/\R/', trim($text)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^Destination::\s+(sip:[a-z0-9.-]+:[0-9]{1,5})\s+id=\d+\s+enabled=(yes|no)\s+auto-re=(on|off)$/iD', $line, $m)) {
                $uri = strtolower($m[1]);
                if (array_key_exists($uri, $nodes)) {
                    self::invalid();
                }
                $nodes[$uri] = 0;
                $enabled = strtolower($m[2]) === 'yes';
                $seenDialogs = false;
            } elseif ($uri !== null && preg_match('/^Resource::\s+([a-zA-Z0-9_-]+)\s+max=(\d{1,9})\s+load=(\d{1,9})$/D', $line, $m)) {
                if ($m[1] === 'dialogs') {
                    if ($seenDialogs) {
                        self::invalid();
                    }
                    $seenDialogs = true;
                    $nodes[$uri] = $enabled ? max(0, (int) $m[2] - (int) $m[3]) : 0;
                }
            } else {
                self::invalid();
            }
        }
        if (!$nodes) {
            self::invalid();
        }
        return $nodes;
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['opensips_sample' => ['Enter a valid, unambiguous OpenSIPS 3.6 lb_list text fixture.']]);
    }
}
