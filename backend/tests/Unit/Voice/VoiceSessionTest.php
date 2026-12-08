<?php

declare(strict_types=1);

namespace Tests\Unit\Voice;

use App\Modules\Voice\AgiChannel;
use App\Modules\Voice\AgiReply;
use App\Modules\Voice\ChannelGone;
use App\Modules\Voice\VoiceCatalog;
use App\Modules\Voice\VoiceFetcher;
use App\Modules\Voice\VoiceRoute;
use App\Modules\Voice\VoiceSession;
use RuntimeException;
use Tests\TestCase;

final class VoiceSessionTest extends TestCase
{
    public function test_a_greeting_is_played_after_answering_and_the_call_then_ends(): void
    {
        [$call, $fetched] = $this->ring(['https://hooks.example.org/voice' => '<Response><Play>hello-world</Play><Hangup/></Response>']);
        self::assertSame(['ANSWER', 'STREAM FILE hello-world ""', 'HANGUP'], $call->sent);
        self::assertSame('4425293660', $fetched[0]['parameters']['To']);
        self::assertSame('+15551230000', $fetched[0]['parameters']['From']);
        self::assertSame('inbound', $fetched[0]['parameters']['Direction']);
        self::assertSame('1796.5', $fetched[0]['parameters']['CallSid']);
    }

    public function test_the_installed_sound_language_is_set_once_the_call_is_answered(): void
    {
        [$call] = $this->ring(['https://hooks.example.org/voice' => '<Response><Play>hello-world</Play><Play>vm-goodbye</Play></Response>'], language: 'en_US_f_Allison');
        self::assertSame(['ANSWER', 'EXEC Set CHANNEL(language)=en_US_f_Allison', 'STREAM FILE hello-world ""', 'STREAM FILE vm-goodbye ""', 'HANGUP'], $call->sent);
        [$bad] = $this->ring(['https://hooks.example.org/voice' => '<Response><Play>hello-world</Play></Response>'], language: 'en;Hangup()');
        self::assertSame(['ANSWER', 'STREAM FILE hello-world ""', 'HANGUP'], $bad->sent);
    }

    public function test_a_number_without_a_voice_route_is_not_answered(): void
    {
        [$call] = $this->ring([], dialed: '9999999999');
        self::assertSame(['EXEC Hangup 1'], $call->sent);
    }

    public function test_a_pressed_digit_is_sent_to_the_action_address_and_its_answer_is_carried_out(): void
    {
        [$call, $fetched] = $this->ring([
            'https://hooks.example.org/voice' => '<Response><Gather action="/menu" numDigits="1"><Play>press-1</Play></Gather><Hangup/></Response>',
            'https://hooks.example.org/menu' => '<Response><Dial timeout="25">1001</Dial><Hangup/></Response>',
        ], replies: ['WAIT FOR DIGIT 5000' => new AgiReply(200, '49'), 'GET VARIABLE DIALSTATUS' => new AgiReply(200, '1', 'ANSWER')]);
        self::assertSame('https://hooks.example.org/menu', $fetched[1]['url']);
        self::assertSame('1', $fetched[1]['parameters']['Digits']);
        self::assertSame('in-progress', $fetched[1]['parameters']['CallStatus']);
        self::assertContains('EXEC Dial PJSIP/1001,25', $call->sent);
    }

    public function test_a_prompt_can_be_interrupted_by_a_key_and_finish_on_key_is_not_part_of_the_digits(): void
    {
        [$call, $fetched] = $this->ring([
            'https://hooks.example.org/voice' => '<Response><Gather numDigits="4"><Play>press-1</Play></Gather><Hangup/></Response>',
            'https://hooks.example.org/voice#2' => '<Response><Hangup/></Response>',
        ], replies: ['STREAM FILE press-1 "0123456789*#"' => new AgiReply(200, '50')], digits: [ord('7'), ord('#')]);
        self::assertSame('27', $fetched[1]['parameters']['Digits']);
    }

    public function test_silence_in_a_gather_moves_on_to_the_next_instruction(): void
    {
        [$call, $fetched] = $this->ring([
            'https://hooks.example.org/voice' => '<Response><Gather numDigits="1"/><Play>goodbye</Play></Response>',
        ], replies: ['WAIT FOR DIGIT 5000' => new AgiReply(200, '0')]);
        self::assertCount(1, $fetched);
        self::assertContains('STREAM FILE goodbye ""', $call->sent);
    }

    public function test_the_endpoint_can_reach_only_the_workspace_own_extensions_and_queue(): void
    {
        [$call] = $this->ring(['https://hooks.example.org/voice' => '<Response><Dial>3333</Dial><Enqueue>support</Enqueue></Response>']);
        self::assertNotContains('EXEC Dial PJSIP/3333,30', $call->sent);
        self::assertContains('EXEC Queue org7support,,,,3600', $call->sent);

        [$other] = $this->ring(['https://hooks.example.org/voice' => '<Response><Enqueue>sales</Enqueue><Hangup/></Response>']);
        self::assertSame(['HANGUP'], $other->sent);
    }

    public function test_a_dial_that_is_not_answered_goes_on_to_the_next_instruction(): void
    {
        [$call] = $this->ring(['https://hooks.example.org/voice' => '<Response><Dial>1001</Dial><Play>vm-nobody</Play></Response>'],
            replies: ['GET VARIABLE DIALSTATUS' => new AgiReply(200, '1', 'NOANSWER')]);
        self::assertContains('STREAM FILE vm-nobody ""', $call->sent);
    }

    public function test_reject_hangs_up_with_the_chosen_reason(): void
    {
        [$call] = $this->ring(['https://hooks.example.org/voice' => '<Response><Reject reason="busy"/></Response>']);
        self::assertSame('EXEC Busy 5', $call->sent[0]);
        self::assertNotContains('ANSWER', $call->sent);
    }

    public function test_the_fallback_address_is_used_when_the_first_one_fails(): void
    {
        [$call, $fetched] = $this->ring([
            'https://hooks.example.org/voice' => new RuntimeException('down'),
            'https://hooks.example.org/backup' => '<Response><Play>backup-message</Play></Response>',
        ], fallback: 'https://hooks.example.org/backup');
        self::assertSame('1', $fetched[1]['parameters']['Fallback']);
        self::assertContains('STREAM FILE backup-message ""', $call->sent);
    }

    public function test_a_failure_without_a_usable_fallback_ends_the_call_without_answering(): void
    {
        [$call] = $this->ring(['https://hooks.example.org/voice' => '<Response><Record/></Response>']);
        self::assertSame(['HANGUP'], $call->sent);
    }

    public function test_a_caller_who_hangs_up_stops_the_session_quietly(): void
    {
        [$call] = $this->ring(['https://hooks.example.org/voice' => '<Response><Play>one</Play><Play>two</Play></Response>'], gone: 'STREAM FILE one ""');
        self::assertNotContains('STREAM FILE two ""', $call->sent);
        self::assertNotContains('HANGUP', $call->sent);
    }

    public function test_documents_that_keep_redirecting_are_cut_off(): void
    {
        [$call, $fetched] = $this->ring(['https://hooks.example.org/voice' => '<Response><Redirect>https://hooks.example.org/voice</Redirect></Response>']);
        self::assertCount(12, $fetched);
        self::assertSame(['HANGUP'], $call->sent);
    }

    public function test_a_relative_redirect_stays_on_the_endpoint_host(): void
    {
        [, $fetched] = $this->ring([
            'https://hooks.example.org/voice' => '<Response><Redirect>next/step</Redirect></Response>',
            'https://hooks.example.org/next/step' => '<Response><Hangup/></Response>',
        ]);
        self::assertSame('https://hooks.example.org/next/step', $fetched[1]['url']);
    }

    /**
     * @param array<string, string|\Throwable> $documents
     * @param array<string, AgiReply> $replies
     * @param list<int> $digits
     * @return array{0: object, 1: list<array{url: string, parameters: array<string, string>}>}
     */
    private function ring(array $documents, string $dialed = '4425293660', array $replies = [], ?string $fallback = null, ?string $gone = null, array $digits = [], string $language = ''): array
    {
        $call = new class($replies, $gone, $digits) implements AgiChannel {
            public array $sent = [];

            public function __construct(private array $replies, private ?string $gone, private array $digits) {}

            public function variables(): array
            {
                return ['uniqueid' => '1796.5', 'callerid' => '+15551230000', 'extension' => '4425293660'];
            }

            public function send(string $command): AgiReply
            {
                if ($command === $this->gone) {
                    throw new ChannelGone('hung up');
                }
                $this->sent[] = $command;
                if (str_starts_with($command, 'WAIT FOR DIGIT') && $this->digits !== []) {
                    return new AgiReply(200, (string) array_shift($this->digits));
                }

                return $this->replies[$command] ?? new AgiReply(200, '0');
            }
        };
        $fetched = new \ArrayObject();
        $fetcher = new class($documents, $fetched) implements VoiceFetcher {
            public function __construct(private array $documents, private \ArrayObject $log) {}

            public function fetch(VoiceRoute $route, string $url, string $method, array $parameters): string
            {
                $this->log[] = ['url' => $url, 'parameters' => $parameters];
                $document = $this->documents[$url] ?? $this->documents[$url.'#'.count($this->log)] ?? null;
                if ($document instanceof \Throwable) {
                    throw $document;
                }

                return $document ?? throw new RuntimeException('no document');
            }
        };
        $catalog = new class($fallback) implements VoiceCatalog {
            public function __construct(private ?string $fallback) {}

            public function route(string $dialed): ?VoiceRoute
            {
                return $dialed === '4425293660' ? new VoiceRoute(7, '4425293660', 'https://hooks.example.org/voice', 'POST', $this->fallback, null, 8000) : null;
            }

            public function extensionExists(int $organization, string $number): bool
            {
                return $organization === 7 && in_array($number, ['1001', '1002'], true);
            }

            public function queue(int $organization, string $name): ?string
            {
                return $name === 'support' ? 'org'.$organization.'support' : null;
            }
        };
        (new VoiceSession($call, $catalog, $fetcher, language: $language))->run($dialed);

        return [$call, $fetched->getArrayCopy()];
    }
}
