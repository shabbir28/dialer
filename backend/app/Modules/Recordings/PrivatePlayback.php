<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use App\Modules\Compliance\Consent;
use App\Modules\Identity\AuditTrail;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PrivatePlayback
{
    private function authorizedRecording(Request $request, int $org, int $id): object
    {
        DirectoryAccess::scope($request->user(), $org, 'view', true);
        $record = DB::table('recording_metadata')
            ->where('organization_id', $org)
            ->where('id', $id)
            ->firstOrFail();
        $now = CarbonImmutable::now();
        abort_unless(
            $record->storage_ref === 'fixture:calibration-tone' &&
                $now->lt(CarbonImmutable::parse($record->retain_until)),
            403,
        );
        $consent = Consent::where('organization_id', $org)
            ->where('subject_ref', $record->subject_ref)
            ->where('scope', 'recording')
            ->where('granted_at', '<=', $now)
            ->orderByDesc('granted_at')
            ->orderByDesc('id')
            ->first();
        abort_unless(
            $consent &&
                $consent->evidence_ref !== '' &&
                !$consent->revoked_at &&
                $now->lt($consent->expires_at),
            403,
        );
        return $record;
    }

    public function grant(Request $request, int $org, int $record): array
    {
        return DB::transaction(function () use ($request, $org, $record) {
            $row = $this->authorizedRecording($request, $org, $record);
            $id = (string) Str::uuid();
            $expires = CarbonImmutable::now()
                ->addSeconds(60)
                ->min(CarbonImmutable::parse($row->retain_until));
            DB::table('recording_access_grants')->insert([
                'id' => $id,
                'recording_id' => $record,
                'user_id' => $request->user()->id,
                'expires_at' => $expires,
            ]);
            AuditTrail::record($request, 'recordings.grant.issued', 'organization:' . $org, $record);
            return ['grant' => $id, 'expires_at' => $expires->toISOString()];
        });
    }

    public function redeem(Request $request, int $org, int $record, string $id): array
    {
        return DB::transaction(function () use ($request, $org, $record, $id) {
            $this->authorizedRecording($request, $org, $record);
            $accepted = DB::table('recording_access_grants')
                ->where('id', $id)
                ->where('recording_id', $record)
                ->where('user_id', $request->user()->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->update(['used_at' => now()]);
            abort_unless($accepted === 1, 403);
            AuditTrail::record($request, 'recordings.playback', 'organization:' . $org, $record);
            $audio = file_get_contents(resource_path('fixtures/calibration.wav'));
            if ($audio === false) {
                throw new \RuntimeException('Calibration sample unavailable.');
            }
            return ['media_type' => 'audio/wav', 'audio_base64' => base64_encode($audio)];
        });
    }
}
