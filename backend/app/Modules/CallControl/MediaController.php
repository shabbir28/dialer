<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Recordings, voicemails, DID voice settings and inbound events for API keys. */
final class MediaController
{
    private const DID = ['id', 'organization_id', 'code', 'name', 'kind', 'status'];

    public function __construct(private readonly DirectoryAccess $access, private readonly CallEventBroadcaster $stream) {}

    public function recordings(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('recording_metadata')->where('organization_id', $organization)->orderByDesc('id')
            ->paginate($request->integer('per_page', 25), ['id', 'call_id', 'label', 'subject_ref', 'retain_until']);

        return ApiResponse::page($request, $page, fn (object $row): array => [...(array) $row, 'retain_until' => $this->time($row->retain_until)]);
    }

    public function downloadRecording(CallControlRequest $request, int $organization, int $recording): BaseResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $row = DB::table('recording_metadata')->where('organization_id', $organization)->where('id', $recording)->firstOrFail(['id', 'storage_ref']);

        return $this->recording($row);
    }

    public function downloadRecordingByCall(CallControlRequest $request, int $organization, string $call): BaseResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $record = CallActionController::findCall($organization, $call);
        $row = DB::table('recording_metadata')->where('organization_id', $organization)->where('call_id', $record->id)->orderByDesc('id')->firstOrFail(['id', 'storage_ref']);

        return $this->recording($row);
    }

    public function voicemails(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'voicemail')->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, fn (ConfigurationRecord $row): array => $row->toArray());
    }

    public function downloadVoicemail(CallControlRequest $request, int $organization, int $record): Response
    {
        DirectoryAccess::scope($request->user(), $organization);
        $row = $this->voicemail($organization, $record);

        return $this->audio('voicemail-'.$row->id.'.wav');
    }

    public function updateVoicemail(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        $state = $request->validated('state');
        $result = $this->access->change($request, $organization, 'manage', 'call_control.voicemail.updated', function () use ($organization, $record, $state): array {
            $row = $this->voicemail($organization, $record);
            $row->fields = [...$row->fields, 'state' => $state];
            $row->version++;
            $row->save();

            return $row->toArray();
        });

        return ApiResponse::success($request, $result);
    }

    public function destroyVoicemail(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'manage', 'call_control.voicemail.deleted', function () use ($organization, $record): array {
            $row = $this->voicemail($organization, $record);
            $row->delete();

            return ['id' => $row->id, 'deleted' => true];
        });

        return ApiResponse::success($request, $result);
    }

    public function dids(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->orderBy('name')->orderBy('id')
            ->paginate($request->integer('per_page', 25), self::DID);
        $voice = $this->voiceSettings($organization, $page->getCollection()->pluck('id')->all());

        return ApiResponse::page($request, $page, fn (object $row): array => [...(array) $row, 'voice' => $voice[$row->id] ?? $this->defaultVoice()]);
    }

    public function did(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->didView($organization, $record));
    }

    public function updateDid(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        $input = $request->validated();
        $result = $this->access->change($request, $organization, 'manage', 'call_control.did.updated', function () use ($organization, $record, $input): array {
            $this->didRow($organization, $record);
            $row = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-voice')->where('name', (string) $record)->first()
                ?? new ConfigurationRecord(['name' => (string) $record, 'fields' => []]);
            $row->organization_id = $organization;
            $row->kind = 'did-voice';
            $row->version = ($row->version ?? 0) + 1;
            $row->fields = [...($row->fields ?? []), ...$input];
            $row->save();

            return $this->didView($organization, $record);
        });

        return ApiResponse::success($request, $result);
    }

    public function eventConfig(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->eventConfigView($this->eventRecord($organization)));
    }

    public function saveEventConfig(CallControlRequest $request, int $organization): JsonResponse
    {
        $input = $request->validated();
        $result = $this->access->change($request, $organization, 'manage', 'call_control.events.configured', function () use ($organization, $input): array {
            $row = $this->eventRecord($organization) ?? new ConfigurationRecord(['name' => 'default', 'fields' => []]);
            $fields = $row->fields ?? [];
            // The signing secret is stored encrypted and never returned. Nothing is delivered to this address while only mock mode exists.
            if (isset($input['secret'])) {
                $fields['secret'] = Crypt::encryptString($input['secret']);
            }
            unset($input['secret']);
            $row->organization_id = $organization;
            $row->kind = 'inbound-event-push';
            $row->version = ($row->version ?? 0) + 1;
            $row->fields = [...$fields, ...$input, 'enabled' => $input['enabled'] ?? ($fields['enabled'] ?? true)];
            $row->save();

            return $this->eventConfigView($row);
        });

        return ApiResponse::success($request, $result);
    }

    public function pollEvents(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $limit = $request->integer('limit', 50);
        $query = DB::table('call_events')->where('organization_id', $organization)->orderBy('observed_at')->orderBy('event_id')->limit($limit);
        if ($request->filled('cursor')) {
            [$at, $id] = explode('|', $request->string('cursor')->toString(), 2);
            $query->where(fn ($q) => $q->where('observed_at', '>', $at)->orWhere(fn ($same) => $same->where('observed_at', $at)->where('event_id', '>', $id)));
        }
        $events = $query->get(['event_id', 'call_id', 'leg_ref', 'kind', 'observed_at'])->map(fn (object $row): array => [
            'event_id' => $row->event_id, 'call_id' => $row->call_id, 'leg_ref' => $row->leg_ref, 'kind' => $row->kind,
            'observed_at' => $this->time($row->observed_at), 'source' => 'synthetic',
        ])->all();
        $last = $events === [] ? null : $events[array_key_last($events)];

        return ApiResponse::success($request, [
            'events' => $events,
            'next_cursor' => $last === null ? $request->input('cursor') : $last['observed_at'].'|'.$last['event_id'],
        ]);
    }

    public function eventStream(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $connection = $this->stream->connection($organization);

        return ApiResponse::success($request, [
            'transport' => 'websocket',
            'channel' => CallEventBroadcaster::channel($organization),
            'auth_endpoint' => '/api/v1/call-control/inbound-events-ws/auth',
            'event' => 'call.changed',
            'available' => $connection !== null,
            'app_key' => $connection['app_key'] ?? null,
            'host' => $connection['host'] ?? null,
            'port' => $connection['port'] ?? null,
            'note' => 'Connect with Laravel Echo to the Reverb host and sign the private channel with the auth endpoint. This HTTP route describes the stream; it does not upgrade the connection.',
        ]);
    }

    public function eventAuth(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->stream->sign($organization, $request->validated('channel_name'), $request->validated('socket_id')));
    }

    private function voicemail(int $organization, int $id): ConfigurationRecord
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'voicemail')->findOrFail($id);
    }

    private function didRow(int $organization, int $id): object
    {
        return DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('id', $id)->firstOrFail(self::DID);
    }

    private function didView(int $organization, int $id): array
    {
        $row = $this->didRow($organization, $id);

        return [...(array) $row, 'voice' => $this->voiceSettings($organization, [$id])[$id] ?? $this->defaultVoice()];
    }

    /** @param list<int> $ids */
    private function voiceSettings(int $organization, array $ids): array
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-voice')->whereIn('name', array_map('strval', $ids))->get()
            ->mapWithKeys(fn (ConfigurationRecord $row): array => [(int) $row->name => [...$this->defaultVoice(), ...$row->fields]])->all();
    }

    private function defaultVoice(): array
    {
        return ['voice_url' => null, 'voice_method' => 'POST', 'status_callback_url' => null];
    }

    private function eventRecord(int $organization): ?ConfigurationRecord
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'inbound-event-push')->where('name', 'default')->first();
    }

    private function eventConfigView(?ConfigurationRecord $row): array
    {
        $fields = $row?->fields ?? [];

        return ['configured' => $row !== null, 'url' => $fields['url'] ?? null, 'events' => $fields['events'] ?? [],
            'enabled' => (bool) ($fields['enabled'] ?? false), 'secret_set' => isset($fields['secret']), 'delivery' => 'mock'];
    }

    /** The real call recording when the call server wrote one; otherwise the silent synthetic clip. */
    private function recording(object $row): BaseResponse
    {
        $directory = (string) config('dialer.recordings.directory');
        $reference = (string) $row->storage_ref;
        if ($directory !== '' && preg_match('/^file:(rec-[0-9]+\.[0-9]+\.wav)$/D', $reference, $match) === 1) {
            $path = rtrim($directory, '/').'/'.$match[1];
            abort_unless(is_file($path) && is_readable($path), 404, 'The recording file is not available.');

            return response()->file($path, [
                'Content-Type' => 'audio/wav', 'Content-Disposition' => 'attachment; filename="recording-'.$row->id.'.wav"', 'Cache-Control' => 'no-store',
            ]);
        }

        return $this->audio('recording-'.$row->id.'.wav');
    }

    private function audio(string $name): Response
    {
        // One second of silent 8 kHz mono PCM. No call audio is stored in the lab; this keeps the download flow testable.
        $data = str_repeat("\0\0", 8000);
        $header = 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', strlen($data));

        return new Response($header.$data, 200, [
            'Content-Type' => 'audio/wav', 'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Synthetic-Audio' => 'true', 'Cache-Control' => 'no-store',
        ]);
    }

    private function time(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toISOString();
    }
}
