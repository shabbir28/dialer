<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use Illuminate\Validation\ValidationException;

final class PcmClip
{
    public static function normalize(string $encoded): string
    {
        $bytes = base64_decode($encoded, true);
        $invalid = fn () => ValidationException::withMessages(['audio'=>['Choose a PCM WAV clip of up to 256 KiB, mono or stereo, 8 or 16 bit.']]);
        if (!$bytes || strlen($bytes) < 44 || strlen($bytes) > 262144 || substr($bytes,0,4) !== 'RIFF' ||
            substr($bytes,8,4) !== 'WAVE' || unpack('V',substr($bytes,4,4))[1] !== strlen($bytes)-8) {
            throw $invalid();
        }
        $format = $samples = null;
        for ($pos = 12; $pos < strlen($bytes); $pos += 8 + $size + ($size % 2)) {
            if ($pos + 8 > strlen($bytes)) throw $invalid();
            $size = unpack('V',substr($bytes,$pos+4,4))[1];
            if ($size > strlen($bytes)-$pos-8 || $pos+8+$size+($size%2)>strlen($bytes)) throw $invalid();
            $tag = substr($bytes,$pos,4);
            if ($tag === 'fmt ') {
                if ($format !== null || $size < 16) throw $invalid();
                $format = substr($bytes,$pos+8,16);
            } elseif ($tag === 'data') {
                if ($samples !== null || $size === 0) throw $invalid();
                $samples = substr($bytes,$pos+8,$size);
            }
        }
        if ($format === null || $samples === null) throw $invalid();
        $f=unpack('vencoding/vchannels/Vrate/Vbytes/valign/vbits',$format);
        if ($f['encoding'] !== 1 || !in_array($f['channels'],[1,2],true) || !in_array($f['bits'],[8,16],true)
            || $f['rate']<8000 || $f['rate']>48000 || $f['align'] !== intdiv($f['channels']*$f['bits'],8)
            || $f['bytes'] !== $f['rate']*$f['align'] || strlen($samples)%$f['align']) throw $invalid();
        // Rebuild the container with audio only. Discard filenames and metadata chunks.
        $pcm = 'WAVEfmt '.pack('V',16).$format.'data'.pack('V',strlen($samples)).$samples;
        if (strlen($samples)%2) $pcm .= "\0";
        return base64_encode('RIFF'.pack('V',strlen($pcm)).$pcm);
    }
}
