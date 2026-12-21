<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * An audio library clip as audio/wav, for an audio element: playback starts while the rest arrives (byte ranges), and
 * the browser keeps the clip and only checks that its version (part of the ETag) is unchanged, so playing it again is instant.
 */
final class LocalMediaAudioController
{
    public function __invoke(LocalMediaRequest $request, int $organization, int $record): Response
    {
        DirectoryAccess::scope($request->user(), $organization);
        $clip = DB::table('local_audio_clips as c')->join('configuration_records as r', 'r.id', '=', 'c.record_id')
            ->where('r.organization_id', $organization)->where('r.kind', 'audio-library')->whereNull('r.deleted_at')
            ->where('c.record_id', $record)->first(['c.pcm_wave', 'r.version']);
        $wave = $clip === null ? false : base64_decode((string) $clip->pcm_wave, true);
        abort_if($wave === false || $wave === '', 404, 'This clip has no audio.');

        $size = strlen($wave);
        $headers = [
            'Content-Type' => 'audio/wav',
            'Content-Disposition' => 'inline; filename="clip-'.$record.'.wav"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-cache',
            'ETag' => '"clip-'.$record.'-'.$clip->version.'"',
        ];
        if (in_array($headers['ETag'], array_map('trim', explode(',', (string) $request->header('If-None-Match'))), true)) {
            return response('', 304, $headers);
        }
        $range = (string) $request->header('Range');
        if ($range !== '') {
            // One byte range (bytes=start-end, start- or -suffix), as audio elements ask for; anything else is refused.
            if (preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
                return response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }
            [$start, $end] = $m[1] === '' ? [max(0, $size - (int) $m[2]), $size - 1] : [(int) $m[1], $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1)];
            if ($start > $end || $start >= $size) {
                return response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }

            return response(substr($wave, $start, $end - $start + 1), 206, $headers + [
                'Content-Range' => 'bytes '.$start.'-'.$end.'/'.$size, 'Content-Length' => (string) ($end - $start + 1),
            ]);
        }

        return response($wave, 200, $headers + ['Content-Length' => (string) $size]);
    }
}
