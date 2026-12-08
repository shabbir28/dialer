<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Runs one inbound call that is routed to programmable voice: asks the number's endpoint what to do, then carries out its
 * instructions on the call, one at a time. A Gather or Redirect fetches the next document and carries on with that.
 * Anything the endpoint cannot be trusted with is refused: it can reach only the workspace's own extensions and queue.
 */
final class VoiceSession
{
    private const MAX_STEPS = 100;
    private const MAX_FETCHES = 12;

    private bool $answered = false;
    private int $fetches = 0;

    public function __construct(
        private readonly AgiChannel $channel,
        private readonly VoiceCatalog $catalog,
        private readonly VoiceFetcher $fetcher,
        private readonly MoxmlParser $parser = new MoxmlParser(),
        private readonly string $language = '',
    ) {}

    public function run(string $dialed = ''): void
    {
        $vars = $this->channel->variables();
        $number = $dialed !== '' ? $dialed : ($vars['extension'] ?? '');
        $route = $this->catalog->route($number);
        if ($route === null) {
            Log::warning('voice.no_route');
            $this->safely(fn () => $this->channel->send('EXEC Hangup 1'));

            return;
        }
        $context = ['CallSid' => (string) ($vars['uniqueid'] ?? ''), 'From' => (string) ($vars['callerid'] ?? ''), 'To' => $route->number,
            'Direction' => 'inbound', 'CallStatus' => 'ringing'];
        try {
            $verbs = $this->load($route, $route->url, $route->method, $context);
            for ($steps = 0; $verbs !== null && $steps < self::MAX_STEPS; $steps++) {
                if ($verbs === []) {
                    break;
                }
                $verb = array_shift($verbs);
                $next = $this->perform($route, $verb, $context);
                if ($next === false) {
                    break;
                }
                if ($next !== true) {
                    $verbs = $next;
                }
            }
        } catch (ChannelGone) {
            Log::info('voice.caller_left');

            return;
        }
        $this->safely(fn () => $this->channel->send('HANGUP'));
    }

    /**
     * @param array<string, mixed> $verb
     * @param array<string, string> $context
     * @return bool|list<array<string, mixed>> true to go on, false to end the call, a list to continue with a new document
     */
    private function perform(VoiceRoute $route, array $verb, array $context): bool|array
    {
        switch ($verb['verb']) {
            case 'hangup':
                return false;
            case 'reject':
                $this->channel->send($verb['reason'] === 'busy' ? 'EXEC Busy 5' : 'EXEC Hangup 21');

                return false;
            case 'say':
            case 'play':
                $this->answer();
                $this->speak($verb, '""');

                return true;
            case 'pause':
                $this->answer();
                $this->channel->send('EXEC Wait '.$verb['length']);

                return true;
            case 'gather':
                return $this->gather($route, $verb, $context);
            case 'redirect':
                return $this->load($route, $this->resolve($route, $verb['url']), $verb['method'], $context) ?? false;
            case 'dial':
                return $this->dial($route, $verb);
            case 'enqueue':
                $queue = $this->catalog->queue($route->organizationId, $verb['name']);
                if ($queue === null) {
                    Log::warning('voice.queue_refused');

                    return true;
                }
                $this->channel->send('EXEC Queue '.$queue.',,,,3600');

                return false;
        }

        return true;
    }

    /** @param array<string, mixed> $verb */
    private function dial(VoiceRoute $route, array $verb): bool
    {
        $targets = [];
        foreach ($verb['numbers'] as $number) {
            if ($this->catalog->extensionExists($route->organizationId, $number)) {
                $targets[] = 'PJSIP/'.$number;
            } else {
                Log::warning('voice.dial_refused');
            }
        }
        if ($targets === []) {
            return true;
        }
        $this->channel->send('EXEC Dial '.implode('&', $targets).','.$verb['timeout']);
        $status = $this->channel->send('GET VARIABLE DIALSTATUS');

        // A call that was answered and bridged has already run its course; otherwise carry on with the next instruction.
        return $status->data !== 'ANSWER';
    }

    /**
     * @param array<string, mixed> $verb
     * @param array<string, string> $context
     * @return bool|list<array<string, mixed>>
     */
    private function gather(VoiceRoute $route, array $verb, array $context): bool|array
    {
        $this->answer();
        $digits = '';
        foreach ($verb['prompts'] as $prompt) {
            $pressed = $this->speak($prompt, '"0123456789*#"');
            if ($pressed !== null) {
                $digits .= $pressed;
                break;
            }
        }
        $finish = $verb['finishOnKey'];
        while (strlen($digits) < $verb['numDigits']) {
            $reply = $this->channel->send('WAIT FOR DIGIT '.($verb['timeout'] * 1000));
            $key = $reply->number() > 0 ? chr($reply->number()) : '';
            if ($key === '') {
                break;
            }
            if ($key === $finish) {
                break;
            }
            $digits .= $key;
        }
        if ($digits === '') {
            return true;
        }

        $url = $verb['action'] === null ? $route->url : $this->resolve($route, $verb['action']);

        return $this->load($route, $url, $verb['method'], [...$context, 'Digits' => $digits, 'CallStatus' => 'in-progress']) ?? false;
    }

    /**
     * Plays a sound or speaks digits. Returns a key the caller pressed to interrupt it, when interruption was allowed.
     *
     * @param array<string, mixed> $verb
     */
    private function speak(array $verb, string $escape): ?string
    {
        if ($verb['verb'] === 'play' && isset($verb['sound'])) {
            $reply = $this->channel->send('STREAM FILE '.$verb['sound'].' '.$escape);
        } elseif ($verb['verb'] === 'play') {
            $reply = $this->channel->send('SAY DIGITS '.$verb['digits'].' '.$escape);
        } else {
            $reply = match ($verb['as']) {
                'digits' => $this->channel->send('SAY DIGITS '.$verb['text'].' '.$escape),
                'number' => $this->channel->send('SAY NUMBER '.$verb['text'].' '.$escape),
                'alpha' => $this->channel->send('SAY ALPHA '.$verb['text'].' '.$escape),
                default => null,
            };
            if ($reply === null) {
                // No speech engine is installed on the call server, so free text cannot be spoken.
                Log::warning('voice.say_text_skipped');

                return null;
            }
        }
        $code = $reply->number();

        return $escape !== '""' && $code > 0 ? chr($code) : null;
    }

    private function answer(): void
    {
        if (!$this->answered) {
            $this->channel->send('ANSWER');
            $this->answered = true;
            // The call server keeps its sounds in a folder per language, so the call must speak the installed one.
            if (preg_match('/^[A-Za-z]{2}(?:_[A-Za-z0-9]{1,20}){0,3}$/D', $this->language) === 1) {
                $this->channel->send('EXEC Set CHANNEL(language)='.$this->language);
            }
        }
    }

    /** A relative address is taken relative to the number's own voice URL. */
    private function resolve(VoiceRoute $route, string $address): string
    {
        if (preg_match('#^https?://#i', $address) === 1) {
            return $address;
        }
        $base = parse_url($route->url);
        $origin = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '').(isset($base['port']) ? ':'.$base['port'] : '');
        if (str_starts_with($address, '/')) {
            return $origin.$address;
        }

        $directory = substr($base['path'] ?? '/', 0, strrpos($base['path'] ?? '/', '/') + 1);

        return $origin.$directory.$address;
    }

    /**
     * Fetches and reads a document: the address first, then the number's fallback address if that fails.
     *
     * @param array<string, string> $context
     * @return list<array<string, mixed>>|null null when no usable document could be had
     */
    private function load(VoiceRoute $route, string $url, string $method, array $context): ?array
    {
        $attempts = [[$url, $method, $context]];
        if ($route->fallbackUrl !== null && $route->fallbackUrl !== $url) {
            $attempts[] = [$route->fallbackUrl, $route->method, [...$context, 'Fallback' => '1']];
        }
        foreach ($attempts as [$address, $verb, $parameters]) {
            if (++$this->fetches > self::MAX_FETCHES) {
                Log::warning('voice.too_many_fetches');

                return null;
            }
            try {
                return $this->parser->parse($this->fetcher->fetch($route, $address, $verb, $parameters));
            } catch (InvalidArgumentException|\RuntimeException $failure) {
                Log::warning('voice.webhook_failed', ['reason' => class_basename($failure)]);
            }
        }

        return null;
    }

    private function safely(callable $action): void
    {
        try {
            $action();
        } catch (Throwable) {
            // The caller is already gone.
        }
    }
}
