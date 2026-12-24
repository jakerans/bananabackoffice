<?php

namespace App\Support\Reports;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type Line array{date:string,id:string,description:string,amount:int,reference:string}
 * @phpstan-type Statement array{lines:list<Line>,digest:string,in:int,out:int,opening:int,closing:int}
 */
final class StatementCsv
{
    public const array HEADER = ['date', 'id', 'description', 'amount', 'reference'];

    public static function cents(string $value): int
    {
        $value = trim($value);
        if (! preg_match('/^([+-]?)\$?(\d{1,10}|\d{1,3}(?:,\d{3}){1,3})(?:\.(\d{1,2}))?$/D', $value, $parts)) {
            self::reject('Use signed dollar amounts with up to two decimal places.');
        }

        return ($parts[1] === '-' ? -1 : 1) * ((int) str_replace(',', '', $parts[2]) * 100 + (int) str_pad($parts[3] ?? '', 2, '0'));
    }

    /** @return Statement */
    public static function read(UploadedFile $file, string $month, string $start, string $end): array
    {
        $opening = self::cents($start);
        $closing = self::cents($end);
        if (! $file->isValid() || $file->getSize() > 2 * 1024 * 1024 || strtolower($file->getClientOriginalExtension()) !== 'csv') {
            self::reject('Choose a CSV file up to 2 MB.');
        }
        $stream = $file->get();
        if (! is_string($stream) || ! mb_check_encoding($stream, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $stream)) {
            self::reject('Use a UTF-8 text file.');
        }
        $records = preg_split('/\r\n|\r|\n/', str_starts_with($stream, "\xEF\xBB\xBF") ? substr($stream, 3) : $stream) ?: [];
        $headers = array_map(fn ($key) => strtolower(trim((string) $key)), str_getcsv((string) array_shift($records), escape: ''));
        if (count($headers) !== count(self::HEADER) || array_diff(self::HEADER, $headers)) {
            self::reject('Use all five template headers, with no extra columns.');
        }
        $lines = $ids = [];
        $in = $out = 0;
        foreach ($records as $index => $raw) {
            if (trim($raw) === '') {
                continue;
            }
            if (count($lines) >= 5000) {
                self::reject('A statement can contain up to 5,000 transactions.');
            }
            $number = $index + 2;
            if (! preg_match('/^(?:"(?:[^"]|"")*"|[^",]*)(?:,(?:"(?:[^"]|"")*"|[^",]*))*$/D', $raw)) {
                self::reject("Check the quotes on line {$number}.");
            }
            $cells = str_getcsv($raw, escape: '');
            if (count($cells) !== count($headers)) {
                self::reject("Check the columns on line {$number}.");
            }
            $data = array_combine($headers, array_map(fn ($cell) => trim((string) $cell), $cells));
            $id = $data['id'];
            $date = $data['date'];
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || substr($date, 0, 7) !== $month) {
                self::reject("Use a real date in {$month} on line {$number}.");
            }
            if ($id === '' || strlen($id) > 128 || isset($ids[$id])) {
                self::reject("A unique transaction ID is required on line {$number}.");
            }
            if ($data['description'] === '' || mb_strlen($data['description']) > 250 || strlen($data['reference']) > 128) {
                self::reject("Check the description and reference on line {$number}.");
            }
            $amount = self::cents($data['amount']);
            if ($amount === 0) {
                self::reject("Remove the zero amount on line {$number}.");
            }
            $ids[$id] = true;
            $lines[] = ['date' => $date, 'id' => $id, 'description' => $data['description'], 'amount' => $amount, 'reference' => $data['reference']];
            $in += max(0, $amount);
            $out += max(0, -$amount);
        }
        if ($opening + $in - $out !== $closing) {
            self::reject('Opening balance plus signed activity must equal the ending balance. Check for missing rows and reversed signs.');
        }
        usort($lines, fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        $digest = hash('sha256', json_encode([$month, $opening, $closing, $lines], JSON_THROW_ON_ERROR));

        return compact('lines', 'digest', 'in', 'out', 'opening', 'closing');
    }

    public static function reject(string $message): never
    {
        throw ValidationException::withMessages(['statement' => __($message)]);
    }
}
