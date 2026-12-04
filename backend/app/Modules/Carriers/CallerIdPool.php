<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use Illuminate\Validation\ValidationException;

final class CallerIdPool
{
    private const COLUMNS = ['number','state','areacode','weight','name','provider','linetype','dno'];

    public static function normalize(string $csv): string
    {
        $lines = preg_split('/\R/u',trim(preg_replace('/^\xEF\xBB\xBF/','',$csv)));
        $header = array_map(fn ($column)=>strtolower(trim((string)$column)), str_getcsv(array_shift($lines) ?? '',escape:''));
        if (!in_array('number',$header,true) || count(array_unique($header)) !== count($header) || array_diff($header,self::COLUMNS)) {
            self::invalid('Use a CSV header with number and optional state, areacode, weight, name, provider, linetype and dno.');
        }
        $numbers = [];
        foreach ($lines as $line => $text) {
            if (trim($text) === '') continue;
            $values = str_getcsv($text,escape:'');
            if (count($values) !== count($header)) self::invalid('Check the columns on row '.($line + 2).'.');
            $entry = array_combine($header,array_map(fn ($value)=>trim((string)$value),$values));
            $number = preg_replace('/[ ()-]/','',$entry['number']);
            if (!preg_match('/^\d{10}$/D',$number) || isset($numbers[$number])) {
                self::invalid('Use a unique ten-digit number on row '.($line + 2).'.');
            }
            $entry['number'] = $number;
            $entry['state'] = strtoupper($entry['state'] ?? '');
            $entry['areacode'] = ($entry['areacode'] ?? '') ?: substr($number,0,3);
            $entry['weight'] = ($entry['weight'] ?? '') ?: '1';
            $entry['linetype'] = strtolower($entry['linetype'] ?? '');
            $entry['dno'] = strtolower($entry['dno'] ?? '');
            if (($entry['state'] !== '' && !preg_match('/^[A-Z]{2}$/D',$entry['state']))
                || !preg_match('/^\d{3}$/D',$entry['areacode']) || !preg_match('/^[1-9]\d{0,3}$/D',$entry['weight'])
                || !in_array($entry['linetype'],['','wireless','landline','voip'],true)
                || !in_array($entry['dno'],['','yes','no'],true)
                || mb_strlen($entry['name'] ?? '') > 64 || mb_strlen($entry['provider'] ?? '') > 64) {
                self::invalid('Check the caller ID attributes on row '.($line + 2).'.');
            }
            $numbers[$number] = '"'.implode('","',array_map(
                fn ($column)=>str_replace('"','""',$entry[$column] ?? ''), self::COLUMNS
            )).'"';
            if (count($numbers) > 250) self::invalid('Import at most 250 numbers per source.');
        }
        if (!$numbers) self::invalid('Include at least one number in the CSV.');
        $result=implode(',',self::COLUMNS)."\n".implode("\n",$numbers);
        if (strlen($result)>32768) self::invalid('The normalized CSV must be under 32 KiB.');
        return $result;
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['fields.numbers_csv'=>[$message]]);
    }
}
