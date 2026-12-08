<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Voice\MoxmlParser;
use Tests\TestCase;

final class DemoVoiceTest extends TestCase
{
    public function test_the_demo_endpoint_serves_a_menu_that_the_voice_parser_accepts(): void
    {
        $response = $this->get('/api/v1/voice/demo?From=%2B15551230000&To=4425293660')->assertOk();
        self::assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        $verbs = (new MoxmlParser())->parse($response->getContent());
        self::assertSame(['play', 'gather', 'play', 'hangup'], array_column($verbs, 'verb'));
        self::assertSame('/api/v1/voice/demo', $verbs[1]['action']);
    }

    public function test_the_demo_answers_each_key_and_works_for_post_too(): void
    {
        $parser = new MoxmlParser();
        $one = $parser->parse($this->post('/api/v1/voice/demo', ['Digits' => '1'])->assertOk()->getContent());
        self::assertSame(['play', 'enqueue', 'hangup'], array_column($one, 'verb'));
        $two = $parser->parse($this->post('/api/v1/voice/demo', ['Digits' => '2', 'From' => '+1 (555) 123-0000'])->assertOk()->getContent());
        self::assertSame(['say', 'play', 'hangup'], array_column($two, 'verb'));
        self::assertSame('15551230000', $two[0]['text']);
        $other = $parser->parse($this->post('/api/v1/voice/demo', ['Digits' => '9'])->assertOk()->getContent());
        self::assertSame(['play', 'redirect', 'hangup'], array_column($other, 'verb'));
    }

    public function test_the_demo_never_echoes_unexpected_input(): void
    {
        $body = $this->post('/api/v1/voice/demo', ['Digits' => '2', 'From' => '<Hangup/><script>x</script>'])->assertOk()->getContent();
        self::assertStringNotContainsString('script', $body);
        self::assertSame(['play', 'hangup'], array_column((new MoxmlParser())->parse($body), 'verb'));
    }
}
