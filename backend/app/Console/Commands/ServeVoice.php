<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Voice\AgiConnection;
use App\Modules\Voice\ChannelGone;
use App\Modules\Voice\DatabaseVoiceCatalog;
use App\Modules\Voice\HttpVoiceFetcher;
use App\Modules\Voice\VoiceSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Long-running loopback service for programmable voice. The call server hands a routed call to it over AGI; each call is
 * served in its own process so a slow endpoint never holds up another caller.
 */
final class ServeVoice extends Command
{
    protected $signature = 'dialer:serve-voice {--listen= : Loopback address, default from DIALER_VOICE_AGI}';
    protected $description = 'Serve programmable voice calls from the local call server';

    public function handle(): int
    {
        $listen = (string) ($this->option('listen') ?: config('dialer.voice.agi'));
        if (preg_match('/^(127\.0\.0\.1|\[::1\]):[0-9]{2,5}$/D', $listen) !== 1) {
            $this->error('The voice service listens on a loopback address only, for example 127.0.0.1:4574.');

            return self::FAILURE;
        }
        if (!function_exists('pcntl_fork')) {
            $this->error('The pcntl extension is needed to serve calls in separate processes.');

            return self::FAILURE;
        }
        $server = @stream_socket_server('tcp://'.$listen, $code, $message);
        if ($server === false) {
            $this->error('Could not listen on '.$listen.'.');

            return self::FAILURE;
        }
        pcntl_signal(SIGCHLD, SIG_IGN);
        while (true) {
            $connection = @stream_socket_accept($server, 30);
            if ($connection === false) {
                continue;
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                fclose($connection);
            } elseif ($pid === 0) {
                fclose($server);
                DB::purge();
                $this->serve($connection);
                exit(0);
            } else {
                fclose($connection);
            }
        }
    }

    /** @param resource $connection */
    private function serve($connection): void
    {
        stream_set_timeout($connection, 3700);
        try {
            $channel = new AgiConnection($connection);
            $arguments = $channel->variables()['arg_1'] ?? '';
            (new VoiceSession($channel, new DatabaseVoiceCatalog(), new HttpVoiceFetcher(), language: (string) config('dialer.voice.language')))->run($arguments);
        } catch (ChannelGone) {
            // The caller left before the call was handed over.
        } catch (Throwable $failure) {
            Log::error('voice.session_failed', ['reason' => class_basename($failure)]);
        } finally {
            fclose($connection);
        }
    }
}
