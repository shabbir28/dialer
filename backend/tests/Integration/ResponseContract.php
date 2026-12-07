<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Assert;
use SensitiveParameter;

/** Opt-in contract checks communicate with one local validator through anonymous pipes. */
final class ResponseContract
{
    private static $process = null;
    private static array $pipes = [];
    private static array $operations = [];
    private static array $successful = [];
    private static array $combinations = [];
    private static int $responses = 0;

    public static function enabled(): bool
    {
        return getenv('DIALER_VERIFY_OPENAPI') === '1';
    }

    public static function verify(
        string $method,
        string $template,
        int $status,
        ?string $contentType,
        ?string $requestId,
        #[SensitiveParameter] string $content,
    ): void {
        if (!self::enabled()) {
            return;
        }

        if (self::$process === null) {
            // Keep node's input and output off the terminal. Neither private headers nor bodies go into artifacts.
            $root = dirname(__DIR__, 3);
            self::$process = proc_open(
                ['node', $root.'/tests/verify-integration-response.mjs'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
                self::$pipes,
                $root,
                null,
                ['bypass_shell' => true],
            );
            Assert::assertIsResource(self::$process, 'Unable to start the local OpenAPI validator.');
            register_shutdown_function(self::finish(...));
        }

        $path = '/'.ltrim($template, '/');
        if (str_starts_with(strtolower((string) $contentType), 'audio/')) {
            $content = '';
        }
        $message = json_encode(compact('method', 'path', 'status', 'contentType', 'requestId', 'content'), JSON_THROW_ON_ERROR)."\n";
        $length = strlen($message);
        for ($position = 0; $position < $length;) {
            $written = @fwrite(self::$pipes[0], substr($message, $position));
            if ($written === false || $written === 0) {
                Assert::fail('The local OpenAPI validator stopped accepting input.');
            }
            $position += $written;
        }
        fflush(self::$pipes[0]);
        $reply = fgets(self::$pipes[1]);
        $operation = $method.' '.$path;
        $context = $operation.' '.$status;
        self::$operations[$operation] = true;
        if ($status >= 200 && $status < 300) {
            self::$successful[$operation] = true;
        }
        self::$combinations[$context] = true;
        self::$responses++;
        Assert::assertSame('ok', trim((string) $reply), 'OpenAPI response mismatch for '.$context);
    }

    private static function finish(): void
    {
        fclose(self::$pipes[0]);
        fclose(self::$pipes[1]);
        proc_close(self::$process);
        printf(
            "\nOpenAPI integration coverage: %d responses, %d operations (%d with success responses), %d operation/status combinations.\n",
            self::$responses, count(self::$operations), count(self::$successful), count(self::$combinations),
        );
        $document = json_decode(file_get_contents(dirname(__DIR__, 3).'/backend/resources/openapi/v1.json'), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];
        foreach ($document['paths'] as $template => $item) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                $operation = strtoupper($method).' '.$template;
                if (isset($item[$method]) && !isset(self::$operations[$operation])) {
                    $missing[] = $operation;
                }
            }
        }
        if ($missing) {
            printf("Outside this integration run: %s.\n", implode(', ', $missing));
        }
        $onlyErrors = array_keys(array_diff_key(self::$operations, self::$successful));
        if ($onlyErrors) {
            sort($onlyErrors);
            printf("Observed with error responses only: %s.\n", implode(', ', $onlyErrors));
        }
    }
}
