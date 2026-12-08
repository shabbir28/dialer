<?php

declare(strict_types=1);

namespace Tests\Unit\Voice;

use App\Modules\Voice\MoxmlParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoxmlParserTest extends TestCase
{
    public function test_every_supported_instruction_is_read(): void
    {
        $xml = '<Response><Play>hello-world</Play><Say as="digits">1234</Say><Pause length="2"/>'
            .'<Gather action="/menu" numDigits="1" timeout="8" finishOnKey=""><Play>vm-enter-num-to-call</Play></Gather>'
            .'<Dial timeout="20"><Number>1001</Number><Number>1002</Number></Dial><Enqueue>support</Enqueue>'
            .'<Redirect method="GET">https://hooks.example.org/next</Redirect><Reject reason="busy"/><Hangup/></Response>';
        $verbs = (new MoxmlParser())->parse($xml);
        self::assertSame(['play', 'say', 'pause', 'gather', 'dial', 'enqueue', 'redirect', 'reject', 'hangup'], array_column($verbs, 'verb'));
        self::assertSame(['verb' => 'play', 'sound' => 'hello-world'], $verbs[0]);
        self::assertSame(2, $verbs[2]['length']);
        self::assertSame('/menu', $verbs[3]['action']);
        self::assertSame('', $verbs[3]['finishOnKey']);
        self::assertSame(8, $verbs[3]['timeout']);
        self::assertSame('vm-enter-num-to-call', $verbs[3]['prompts'][0]['sound']);
        self::assertSame(['1001', '1002'], $verbs[4]['numbers']);
        self::assertSame(20, $verbs[4]['timeout']);
        self::assertSame('GET', $verbs[6]['method']);
        self::assertSame('busy', $verbs[7]['reason']);
    }

    #[DataProvider('refused')]
    public function test_unsafe_or_unknown_documents_are_refused_whole(string $xml): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MoxmlParser())->parse($xml);
    }

    public static function refused(): array
    {
        return [
            'not xml' => ['hello'],
            'wrong root' => ['<Document/>'],
            'entity' => ['<!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><Response><Say>&x;</Say></Response>'],
            'unknown instruction' => ['<Response><Record/></Response>'],
            'dial an outside number' => ['<Response><Dial>+442071234567</Dial></Response>'],
            'dial nobody' => ['<Response><Dial/></Response>'],
            'sound path' => ['<Response><Play>../../etc/passwd</Play></Response>'],
            'absolute sound path' => ['<Response><Play>/etc/passwd</Play></Response>'],
            'bad digits' => ['<Response><Say as="digits">12a</Say></Response>'],
            'bad timeout' => ['<Response><Gather timeout="99"/></Response>'],
            'bad method' => ['<Response><Redirect method="PUT">https://hooks.example.org/x</Redirect></Response>'],
            'bad reject reason' => ['<Response><Reject reason="chaos"/></Response>'],
            'verb inside gather' => ['<Response><Gather><Hangup/></Gather></Response>'],
            'address with spaces' => ['<Response><Redirect>https://hooks.example.org/a b</Redirect></Response>'],
            'too large' => ['<Response><Say>'.str_repeat('a', 70000).'</Say></Response>'],
            'too many instructions' => ['<Response>'.str_repeat('<Hangup/>', 51).'</Response>'],
        ];
    }
}
