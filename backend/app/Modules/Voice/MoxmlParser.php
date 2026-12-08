<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use InvalidArgumentException;

/**
 * Reads a programmable voice document (MoXML): a <Response> holding Say, Play, Pause, Gather, Dial, Enqueue, Redirect,
 * Hangup and Reject. The result is a plain list of verbs; nothing here touches a call. A document that is too large,
 * declares entities or holds anything unknown is refused as a whole, so a half-understood document never runs.
 */
final class MoxmlParser
{
    public const MAX_BYTES = 65536;
    private const MAX_VERBS = 50;
    private const SOUND = '/^[A-Za-z0-9][A-Za-z0-9_\/-]{0,63}$/D';

    /** @return list<array<string, mixed>> */
    public function parse(string $xml): array
    {
        if (strlen($xml) > self::MAX_BYTES || preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw new InvalidArgumentException('The voice document is too large or declares entities.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($root === false || $root->getName() !== 'Response') {
            throw new InvalidArgumentException('The voice document must be a <Response>.');
        }
        $verbs = [];
        foreach ($root->children() as $element) {
            $verbs[] = $this->verb($element, false);
            if (count($verbs) > self::MAX_VERBS) {
                throw new InvalidArgumentException('The voice document has too many instructions.');
            }
        }

        return $verbs;
    }

    /** @return array<string, mixed> */
    private function verb(\SimpleXMLElement $element, bool $prompt): array
    {
        $name = $element->getName();
        $text = trim((string) $element);
        if ($prompt && !in_array($name, ['Say', 'Play'], true)) {
            throw new InvalidArgumentException('Only Say and Play may sit inside Gather.');
        }

        return match ($name) {
            'Say' => $this->say($element, $text),
            'Play' => $this->play($element, $text),
            'Pause' => ['verb' => 'pause', 'length' => $this->number($element, 'length', 1, 1, 30)],
            'Gather' => $this->gather($element),
            'Dial' => $this->dial($element, $text),
            'Enqueue' => $this->enqueue($text),
            'Redirect' => ['verb' => 'redirect', 'url' => $this->url($text), 'method' => $this->method($element)],
            'Hangup' => ['verb' => 'hangup'],
            'Reject' => ['verb' => 'reject', 'reason' => in_array((string) $element['reason'], ['busy', 'rejected', ''], true)
                ? ((string) $element['reason'] ?: 'rejected') : throw new InvalidArgumentException('Reject reason must be busy or rejected.')],
            default => throw new InvalidArgumentException('Unknown instruction <'.$name.'>.'),
        };
    }

    /** @return array<string, mixed> */
    private function say(\SimpleXMLElement $element, string $text): array
    {
        $as = (string) $element['as'] ?: 'text';
        $valid = match ($as) {
            'digits', 'number' => preg_match('/^[0-9]{1,20}$/D', $text) === 1,
            'alpha' => preg_match('/^[A-Za-z0-9]{1,30}$/D', $text) === 1,
            'text' => $text !== '' && strlen($text) <= 1000,
            default => false,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Check the content of <Say>.');
        }

        return ['verb' => 'say', 'as' => $as, 'text' => $text];
    }

    /** @return array<string, mixed> */
    private function play(\SimpleXMLElement $element, string $text): array
    {
        $digits = (string) $element['digits'];
        if ($digits !== '') {
            if (preg_match('/^[0-9]{1,20}$/D', $digits) !== 1) {
                throw new InvalidArgumentException('Check the digits of <Play>.');
            }

            return ['verb' => 'play', 'digits' => $digits];
        }
        if (preg_match(self::SOUND, $text) !== 1 || str_contains($text, '//')) {
            throw new InvalidArgumentException('<Play> takes the name of a sound on the call server.');
        }

        return ['verb' => 'play', 'sound' => $text];
    }

    /** @return array<string, mixed> */
    private function gather(\SimpleXMLElement $element): array
    {
        $prompts = [];
        foreach ($element->children() as $child) {
            $prompts[] = $this->verb($child, true);
        }
        if (count($prompts) > 5) {
            throw new InvalidArgumentException('Gather holds at most five prompts.');
        }
        $finish = isset($element['finishOnKey']) ? (string) $element['finishOnKey'] : '#';
        if (preg_match('/^[0-9*#]?$/D', $finish) !== 1) {
            throw new InvalidArgumentException('Check finishOnKey.');
        }
        $action = (string) $element['action'];

        return ['verb' => 'gather', 'action' => $action === '' ? null : $this->url($action), 'method' => $this->method($element),
            'numDigits' => $this->number($element, 'numDigits', 1, 1, 20), 'timeout' => $this->number($element, 'timeout', 5, 1, 30),
            'finishOnKey' => $finish, 'prompts' => $prompts];
    }

    /** @return array<string, mixed> */
    private function dial(\SimpleXMLElement $element, string $text): array
    {
        $numbers = [];
        foreach ($element->Number as $number) {
            $numbers[] = trim((string) $number);
        }
        if ($numbers === [] && $text !== '') {
            $numbers[] = $text;
        }
        foreach ($numbers as $number) {
            if (preg_match('/^[0-9]{2,8}$/D', $number) !== 1) {
                throw new InvalidArgumentException('<Dial> reaches workspace extensions only.');
            }
        }
        if ($numbers === [] || count($numbers) > 5) {
            throw new InvalidArgumentException('<Dial> needs one to five extensions.');
        }

        return ['verb' => 'dial', 'numbers' => array_values(array_unique($numbers)), 'timeout' => $this->number($element, 'timeout', 30, 5, 60)];
    }

    /** @return array<string, mixed> */
    private function enqueue(string $text): array
    {
        if (preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $text) !== 1) {
            throw new InvalidArgumentException('Check the queue name of <Enqueue>.');
        }

        return ['verb' => 'enqueue', 'name' => $text];
    }

    private function number(\SimpleXMLElement $element, string $attribute, int $default, int $min, int $max): int
    {
        $raw = (string) $element[$attribute];
        if ($raw === '') {
            return $default;
        }
        if (preg_match('/^[0-9]{1,4}$/D', $raw) !== 1 || (int) $raw < $min || (int) $raw > $max) {
            throw new InvalidArgumentException('Check '.$attribute.'.');
        }

        return (int) $raw;
    }

    private function method(\SimpleXMLElement $element): string
    {
        $method = strtoupper((string) $element['method'] ?: 'POST');
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException('The method must be GET or POST.');
        }

        return $method;
    }

    private function url(string $value): string
    {
        if ($value === '' || strlen($value) > 500 || preg_match('/[\x00-\x20]/', $value) === 1) {
            throw new InvalidArgumentException('Check the address.');
        }

        return $value;
    }
}
