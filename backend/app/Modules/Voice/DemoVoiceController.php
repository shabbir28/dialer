<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A ready-made voice endpoint so programmable voice can be tried without hosting anything. It knows nothing about the
 * caller's workspace: it greets, offers a small menu, and sends the caller to the workspace queue or reads their number back.
 * It reads only the digits it is sent and never echoes any other input.
 */
final class DemoVoiceController
{
    public function __invoke(Request $request): Response
    {
        $digits = preg_replace('/\D/', '', (string) $request->input('Digits', '')) ?? '';
        $document = match (substr($digits, 0, 1)) {
            '' => '<Play>hello-world</Play><Gather action="/api/v1/voice/demo" numDigits="1" timeout="6">'
                .'<Play>vm-press</Play><Play>digits/1</Play><Play>vm-press</Play><Play>digits/2</Play></Gather><Play>goodbye</Play>',
            '1' => '<Play>one-moment-please</Play><Enqueue>support</Enqueue>',
            '2' => $this->number((string) $request->input('From', '')).'<Play>vm-goodbye</Play>',
            default => '<Play>invalid</Play><Redirect method="GET">/api/v1/voice/demo</Redirect>',
        };

        return new Response('<?xml version="1.0" encoding="UTF-8"?><Response>'.$document.'<Hangup/></Response>', 200, [
            'Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'no-store',
        ]);
    }

    /** The caller's own number, spoken back digit by digit; nothing when it is withheld or not a number. */
    private function number(string $from): string
    {
        $digits = preg_replace('/\D/', '', $from) ?? '';

        return $digits !== '' && strlen($digits) <= 20 ? '<Say as="digits">'.$digits.'</Say>' : '';
    }
}
