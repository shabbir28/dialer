<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class ConferenceAccess
{
    private const KIND = 'conference-access';

    public function records(int $organization, LengthAwarePaginator $rooms): LengthAwarePaginator
    {
        $access = $this->query($organization)->whereIn('name', $rooms->pluck('id')->map(strval(...)))
            ->get()->keyBy('name');

        return $rooms->through(fn (ConfigurationRecord $room): array =>
            $this->view($room, $access->get($room->id)?->fields ?? []));
    }

    /** Update PINs under the same version check and transaction as the room. */
    public function save(ConfigurationRecord $room, array $input): array
    {
        $access = $this->query($room->organization_id)->where('name', (string) $room->id)->first();
        $hashes = $access?->fields ?? [];
        $keys = ['guest_pin', 'host_pin'];
        foreach ($keys as $key) {
            if ($input['clear_'.$key] ?? false) {
                if (isset($input[$key])) {
                    throw ValidationException::withMessages(['access.'.$key => ['Set or remove this PIN in one change.']]);
                }
                unset($hashes[$key]);
            } elseif (isset($input[$key])) {
                $hashes[$key] = Hash::make($input[$key]);
            }
        }

        foreach ($keys as $index => $key) {
            $other = $keys[1 - $index];
            if (isset($input[$key], $hashes[$other]) && Hash::check($input[$key], $hashes[$other])) {
                throw ValidationException::withMessages(['access.'.$key => ['Guest and host PINs must be different.']]);
            }
        }

        if ($hashes !== ($access?->fields ?? [])) {
            $access ??= new ConfigurationRecord();
            $access->organization_id = $room->organization_id;
            $access->kind = self::KIND;
            $access->name = (string) $room->id;
            $access->fields = $hashes;
            $access->save();
        }

        return $this->view($room, $hashes);
    }

    public function archive(ConfigurationRecord $room): array
    {
        $this->query($room->organization_id)->where('name', (string) $room->id)->delete();

        return $this->view($room, []);
    }

    private function query(int $organization): Builder
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', self::KIND);
    }

    private function view(ConfigurationRecord $room, array $hashes): array
    {
        return [...$room->toArray(), 'fields' => (object) $room->fields, 'access' => [
            'guest_pin_set' => isset($hashes['guest_pin']),
            'host_pin_set' => isset($hashes['host_pin']),
        ]];
    }
}
