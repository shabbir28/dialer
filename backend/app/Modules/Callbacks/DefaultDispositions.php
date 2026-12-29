<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use App\Modules\Workspace\ConfigurationRecord;

/**
 * The standard outcomes every workspace should offer. Adding them never edits what is already there: an outcome counts as
 * present when a disposition with the same code or the same label (ignoring case, spaces and punctuation) exists, or one of
 * its other usual names ("Transferred" is the existing "Transfer", "Callback" the existing "Call Back").
 * New ones are shared by every campaign and user group until someone narrows them on the Dispositions screen.
 */
final class DefaultDispositions
{
    private const YES = 'Yes';
    private const NO = 'No';

    /** @return list<array{code: string, label: string, category: string, flags: array<string, string>, same_as: list<string>}> */
    public static function all(): array
    {
        return [
            ['code' => 'Not_Interested', 'label' => 'Not Interested', 'category' => 'No contact', 'flags' => ['answered' => self::YES, 'declined' => self::YES], 'same_as' => []],
            ['code' => 'Transferred', 'label' => 'Transferred', 'category' => 'Contact', 'flags' => ['answered' => self::YES, 'contact' => self::YES], 'same_as' => ['Transfer']],
            ['code' => 'Callback', 'label' => 'Callback', 'category' => 'Callback', 'flags' => ['answered' => self::YES, 'contact' => self::YES, 'callback' => self::YES], 'same_as' => ['Call Back']],
            ['code' => 'Customer_Hangup', 'label' => 'Customer Hangup', 'category' => 'No contact', 'flags' => ['answered' => self::YES], 'same_as' => []],
            ['code' => 'Answering_Machine', 'label' => 'Answering Machine', 'category' => 'No contact', 'flags' => ['machine' => self::YES], 'same_as' => ['Voice Mail']],
        ];
    }

    private static function plain(string $text): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($text)) ?? '';
    }

    /**
     * Adds the ones that are missing and returns their labels. Existing dispositions are left exactly as they are.
     *
     * @return list<string>
     */
    public static function ensure(int $organization): array
    {
        $existing = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'disposition-codes')->get(['name', 'fields']);
        $known = [];
        $position = 0;
        foreach ($existing as $record) {
            $known[self::plain((string) $record->name)] = true;
            $known[self::plain((string) ($record->fields['code'] ?? ''))] = true;
            $position = max($position, (int) ($record->fields['position'] ?? 0));
        }
        $added = [];
        foreach (self::all() as $item) {
            $names = array_map(self::plain(...), [$item['label'], $item['code'], ...$item['same_as']]);
            if (array_filter($names, fn (string $name): bool => isset($known[$name])) !== []) {
                continue;
            }
            $position++;
            $fields = ['code' => $item['code'], 'category' => $item['category'], 'position' => $position]
                + $item['flags'] + array_fill_keys(['finished', 'sale', 'answered', 'contact', 'machine', 'declined', 'unworkable', 'callback'], self::NO);
            (new ConfigurationRecord())->forceFill(['organization_id' => $organization, 'kind' => 'disposition-codes', 'name' => $item['label'], 'version' => 1, 'fields' => $fields])->save();
            foreach ($names as $name) {
                $known[$name] = true;
            }
            $added[] = $item['label'];
        }

        return $added;
    }
}
