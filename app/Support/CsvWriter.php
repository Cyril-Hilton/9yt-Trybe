<?php
namespace App\Support;
final class CsvWriter
{
    public static function cell($value)
    {
        if (is_int($value) || is_float($value)) return $value;
        $text = (string) ($value ?? '');
        return preg_match('/^[\x00-\x20\x7F]*[=+@-]/', $text) || preg_match('/^[\t\r\n]/', $text)
            ? "'" . $text : $text;
    }
    public static function writeRow($stream, array $cells)
    {
        return fputcsv($stream, array_map([self::class, 'cell'], $cells), ',', '"', '');
    }
}
