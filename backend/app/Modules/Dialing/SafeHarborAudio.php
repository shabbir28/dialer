<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Recordings\PcmClip;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Safe Harbor Audio of a campaign as a file the call server can play (VICIdial's safe_harbor_audio, played to a customer nobody
 * took within Drop Call Seconds). The value is "safe-harbor" (the built-in message, also used for VICIdial's old default "buzz") or
 * the id of a clip of the workspace's Audio Library. The same goes for the Answering Machine Message (am_message_exten), whose built-in
 * message is "am-message" (also used for VICIdial's default "vm-goodbye").
 *
 * Asterisk plays raw 16-bit mono audio (sln at 8 kHz, sln16 at 16 kHz...), so each clip is written once as such a file into the sounds
 * directory next to the generated call server files, readable by the call server's group. The file name carries a checksum of the
 * audio, so a clip that was replaced is written again under a new name.
 */
final class SafeHarborAudio
{
    public const BUILT_IN = 'safe-harbor';
    public const MACHINE = 'am-message';

    /** The built-in messages (backend/resources/sounds). */
    private const BUILT_INS = [self::BUILT_IN => 'sounds/safe-harbor.wav', self::MACHINE => 'sounds/am-message.wav'];

    /** Sample rates Asterisk plays as raw signed linear audio, with the file extension of each. */
    private const RATES = [8000 => 'sln', 12000 => 'sln12', 16000 => 'sln16', 24000 => 'sln24', 32000 => 'sln32', 44100 => 'sln44', 48000 => 'sln48'];

    /** @var array<string, array{0: int, 1: string}> organization:value => when it was found, and the path (the dialer asks every round) */
    private array $found = [];

    /** The directory the files are written to; empty when the call server takes no files from the dialer (playing is then off). */
    public function directory(): string
    {
        $configured = (string) config('dialer.asterisk.sounds_directory', '');
        if ($configured !== '') {
            return rtrim($configured, '/\\');
        }
        $queues = (string) config('dialer.softphone.queues_file', '');

        return $queues === '' ? '' : dirname($queues).'/sounds';
    }

    /**
     * What Playback() is given (the file's path without its extension), or null when the audio cannot be played: no sounds directory,
     * or the file could not be written. A clip that no longer exists, or any other value, plays the built-in message $builtIn.
     */
    public function path(int $organization, string $value, string $builtIn = self::BUILT_IN): ?string
    {
        $builtIn = isset(self::BUILT_INS[$builtIn]) ? $builtIn : self::BUILT_IN;
        if (! ctype_digit($value)) {
            $value = isset(self::BUILT_INS[$value]) ? $value : $builtIn;
        }
        $directory = $this->directory();
        if ($directory === '') {
            return null;
        }
        $known = $this->found[$organization.':'.$value] ?? null;
        if ($known !== null && $known[0] > time() - 60 && glob($known[1].'.sln*') !== []) {
            return $known[1];
        }
        $path = $this->resolve($directory, $organization, $value, $builtIn);
        if ($path !== null) {
            $this->found[$organization.':'.$value] = [time(), $path];
        }

        return $path;
    }

    private function resolve(string $directory, int $organization, string $value, string $builtIn): ?string
    {
        try {
            $clip = ctype_digit($value) ? DB::table('configuration_records as r')->join('local_audio_clips as a', 'a.record_id', '=', 'r.id')
                ->where('r.organization_id', $organization)->where('r.kind', 'audio-library')->whereNull('r.deleted_at')->where('r.id', (int) $value)
                ->first(['r.id', 'a.pcm_wave']) : null;
            if ($clip !== null) {
                return $this->written($directory, 'org'.$organization.'-clip'.$clip->id, (string) base64_decode((string) $clip->pcm_wave, true));
            }

            $name = isset(self::BUILT_INS[$value]) ? $value : $builtIn;

            return $this->written($directory, $name, (string) base64_decode(PcmClip::normalize(base64_encode((string) file_get_contents(resource_path(self::BUILT_INS[$name])))), true));
        } catch (Throwable $error) {
            Log::warning('safe_harbor.audio_unavailable', ['organization' => $organization, 'error' => class_basename($error)]);

            return null;
        }
    }

    /**
     * A normalized PCM WAV (see PcmClip) as raw 16-bit mono at a rate Asterisk plays; other rates are resampled to 8 kHz.
     *
     * @return array{0: string, 1: string} the file extension and the audio
     */
    public static function signedLinear(string $wave): array
    {
        $format = unpack('vencoding/vchannels/Vrate/Vbytes/valign/vbits', substr($wave, 20, 16));
        $data = substr($wave, 44, (int) unpack('V', substr($wave, 40, 4))[1]);
        $channels = (int) $format['channels'];
        if ((int) $format['bits'] === 8) {
            $samples = array_map(fn (int $b): int => ($b - 128) << 8, array_values(unpack('C*', $data) ?: []));
        } else {
            $samples = array_values(unpack('v*', $data) ?: []);
            foreach ($samples as $i => $s) {
                $samples[$i] = $s >= 0x8000 ? $s - 0x10000 : $s;
            }
        }
        if ($channels === 2) {
            $mono = [];
            for ($i = 0, $n = count($samples) - 1; $i < $n; $i += 2) {
                $mono[] = intdiv($samples[$i] + $samples[$i + 1], 2);
            }
            $samples = $mono;
        }
        $rate = (int) $format['rate'];
        if (! isset(self::RATES[$rate])) {
            // Linear interpolation down (or up) to 8 kHz.
            $step = $rate / 8000;
            $out = [];
            $last = count($samples) - 1;
            for ($t = 0.0; $last >= 0 && $t <= $last; $t += $step) {
                $i = (int) $t;
                $next = $samples[min($i + 1, $last)];
                $out[] = (int) round($samples[$i] + ($next - $samples[$i]) * ($t - $i));
            }
            $samples = $out;
            $rate = 8000;
        }

        return [self::RATES[$rate], $samples === [] ? '' : pack('v*', ...$samples)];
    }

    private function written(string $directory, string $name, string $wave): ?string
    {
        if (strlen($wave) < 44) {
            return null;
        }
        $base = $directory.'/'.$name.'-'.hash('crc32b', $wave);
        foreach (self::RATES as $extension) {
            if (is_file($base.'.'.$extension)) {
                return $base;
            }
        }
        [$extension, $audio] = self::signedLinear($wave);
        if ($audio === '' || ! $this->ensureDirectory($directory)) {
            return null;
        }
        $temporary = $base.'.'.$extension.'.tmp';
        if (file_put_contents($temporary, $audio) === false) {
            return null;
        }
        @chmod($temporary, 0640);
        $group = @filegroup($directory);
        if (is_int($group) && function_exists('chgrp')) {
            @chgrp($temporary, $group);
        }

        return rename($temporary, $base.'.'.$extension) ? $base : null;
    }

    /** The sounds directory, made in the call server's group (that of its parent, the generated files directory) when it is missing. */
    private function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return true;
        }
        if (! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            return false;
        }
        $group = @filegroup(dirname($directory));
        if (is_int($group)) {
            @chgrp($directory, $group);
        }
        @chmod($directory, 02750);

        return true;
    }
}
