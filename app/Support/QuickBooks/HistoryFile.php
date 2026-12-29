<?php

namespace App\Support\QuickBooks;

use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * Normalized export. Integer cents only, one stable source code per original
 * company. A document number is display data and never identifies a row.
 *
 * @phpstan-type Row array{identity:string,source:string,kind:string,posted_on:string,original:array<string,mixed>}
 * @phpstan-type Package array{rows:list<Row>,summary:array<string,mixed>}
 */
final class HistoryFile
{
    /** @return Package */
    public static function upload(UploadedFile $file): array
    {
        if (! $file->isValid() || strtolower($file->getClientOriginalExtension()) !== 'json' || $file->getSize() > 2097152) {
            self::reject('Choose a QuickBooks history JSON file up to 2 MB.');
        }

        return self::read((string) $file->get());
    }

    /** @return Package */
    public static function read(string $json): array
    {
        try {
            $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::reject('The history file must contain valid UTF-8 JSON.');
        }
        if (! is_array($data) || strlen($json) > 2097152 || ($data['format'] ?? null) !== 'quickbooks-history-v1' || ($data['currency'] ?? null) !== 'USD') {
            self::reject('Use the USD QuickBooks history template.');
        }
        validator(['history' => $data], [
            'history' => 'array:format,currency,from,through,files',
            'history.from' => 'required|date_format:Y-m-d|after_or_equal:2026-10-01',
            'history.through' => ['required', 'date_format:Y-m-d', 'after_or_equal:history.from', 'before_or_equal:'.now(config('app.display_timezone'))->toDateString()],
            'history.files' => 'required|array|list|max:20',
            'history.files.*' => 'required|array:source,expenses,invoices,expense_count,invoice_count,expense_cents,invoice_cents',
            'history.files.*.source' => ['required', 'string', 'distinct:strict', 'regex:/^[a-z][a-z0-9_-]{0,47}$/D'],
        ])->validate();

        $rows = $totals = [];
        foreach ($data['files'] as $file) {
            $source = $file['source'];
            foreach (['expense', 'invoice'] as $kind) {
                $list = $file[$kind.'s'] ?? null;
                if (! is_array($list) || ! array_is_list($list) || count($list) !== ($file[$kind.'_count'] ?? null) || count($rows) + count($list) > 5000) {
                    self::reject('Check row counts. A file may contain up to 5,000 transactions.');
                }
                $cents = 0;
                foreach ($list as $index => $line) {
                    $field = $source.' '.$kind.' row '.($index + 1);
                    if (! is_array($line)) {
                        self::reject("Check {$field}.");
                    }
                    $entry = self::entry($line, $kind, $field);
                    $date = $entry['date'];
                    if ($date < $data['from'] || $date > $data['through']) {
                        self::reject("Check the date for {$field}.");
                    }
                    $identity = hash('sha256', $source.':'.$kind.':'.$entry['id']);
                    if (isset($rows[$identity])) {
                        self::reject("Duplicate QuickBooks ID in {$field}.");
                    }
                    $cents += $entry['amount_cents'];
                    $rows[$identity] = ['identity' => $identity, 'source' => $source, 'kind' => $kind, 'posted_on' => $date, 'original' => $entry];
                }
                if ($cents !== ($file[$kind.'_cents'] ?? null)) {
                    self::reject("Check the {$source} {$kind} total against the export.");
                }
                $totals[$source][$kind] = ['count' => count($list), 'cents' => $cents];
            }
        }
        if (! $rows) {
            self::reject('There are no transactions to import.');
        }
        ksort($rows);

        return ['rows' => array_values($rows), 'summary' => ['digest' => hash('sha256', $json), 'from' => $data['from'], 'through' => $data['through'], 'totals' => $totals, 'count' => count($rows)]];
    }

    /**
     * @param  array<string,mixed>  $line
     * @return array<string,mixed>
     */
    private static function entry(array $line, string $kind, string $field): array
    {
        $extra = $kind === 'expense' ? ['vendor' => 'present|nullable|string|max:180', 'payment_account' => 'required|string|max:100'] : ['number' => 'present|nullable|string|max:100', 'due' => 'present|nullable|date_format:Y-m-d', 'open_cents' => 'required|integer|min:0'];
        $rules = ['id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_:-]{1,150}$/D'], 'date' => 'required|date_format:Y-m-d', 'amount_cents' => 'required|integer|min:1|max:'.Money::MAX_CENTS] + $extra;
        if (array_diff_key($line, $rules) || validator($line, $rules)->fails() || ! is_int($line['amount_cents']) || ($kind === 'invoice' && (! is_int($line['open_cents']) || $line['open_cents'] > $line['amount_cents']))) {
            self::reject("Check {$field}. Use original IDs, valid dates and whole cents.");
        }
        ksort($line);

        return $line;
    }

    public static function reject(string $message): never
    {
        throw ValidationException::withMessages(['history' => __($message)]);
    }
}
