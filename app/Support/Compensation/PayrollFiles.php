<?php

namespace App\Support\Compensation;

use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type Earnings array{employee:string,month:string,gross:int,taxes:int,benefits:int,variable:int,period:?string,basis:string,weights:array<int,int>}
 */
final class PayrollFiles
{
    public const array HEADERS = [
        'earnings' => ['payroll_id', 'earned_month', 'gross', 'employer_taxes', 'employer_benefits', 'variable_pay', 'variable_period'],
        'allocation' => ['payroll_id', 'earned_month', 'basis', 'target_id', 'hours_or_percent'],
    ];

    /** @return list<Earnings> */
    public static function read(UploadedFile $earnings, UploadedFile $allocation, string $start, string $end): array
    {
        $people = [];
        foreach (self::rows($earnings, 'earnings') as $i => $row) {
            $employee = $row['payroll_id'];
            $month = $row['earned_month'];
            $key = $employee.'|'.$month;
            if (! PayPeriods::isPeriod($month) || $month < substr($start, 0, 7) || $month > substr($end, 0, 7) || isset($people[$key])) {
                self::fail("Earnings line {$i} needs a unique employee and month within the run.");
            }
            $gross = self::amount($row['gross'], $i);
            $taxes = self::amount($row['employer_taxes'], $i);
            $benefits = self::amount($row['employer_benefits'], $i);
            $variable = self::amount($row['variable_pay'], $i, true);
            $period = $row['variable_period'] !== '' ? $row['variable_period'] : null;
            if ($gross + $taxes + $benefits === 0 || $variable > $gross || ($period !== null && ! PayPeriods::isPeriod($period)) || ($variable !== 0 && ! $period)) {
                self::fail("Check gross pay, variable pay and its Backoffice period on earnings line {$i}.");
            }
            $people[$key] = compact('employee', 'month', 'gross', 'taxes', 'benefits', 'variable', 'period') + ['basis' => '', 'weights' => []];
        }
        foreach (self::rows($allocation, 'allocation') as $i => $row) {
            $key = $row['payroll_id'].'|'.$row['earned_month'];
            $basis = $row['basis'];
            if (! isset($people[$key]) || ! in_array($basis, ['job', 'office', 'corporate'], true) || ! in_array($people[$key]['basis'], ['', $basis], true)) {
                self::fail("Allocation line {$i} must match an employee and month and use one allocation method.");
            }
            $target = $row['target_id'];
            if ($basis === 'corporate' ? $target !== '' : ! preg_match('/^[1-9]\d{0,14}$/D', $target)) {
                self::fail("Check the target ID on allocation line {$i}.");
            }
            $id = (int) $target;
            $weight = $row['hours_or_percent'];
            if (! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $weight) || ! ($units = Money::toCents($weight)) || isset($people[$key]['weights'][$id])) {
                self::fail("Use a positive weight and a unique target on allocation line {$i}.");
            }
            $people[$key]['basis'] = $basis;
            $people[$key]['weights'][$id] = $units;
        }
        foreach ($people as $key => $row) {
            if (! $row['weights'] || ($row['basis'] !== 'job' && array_sum($row['weights']) !== 10000)) {
                self::fail("Check {$key}. Enter actual job hours or percentages totaling exactly 100.");
            }
            if ($row['basis'] === 'job' && ($row['period'] || array_sum($row['weights']) > 74400)) {
                self::fail("Check {$key}. Direct labor needs actual hours and cannot include sales or management compensation.");
            }
            ksort($people[$key]['weights']);
        }
        ksort($people);

        return array_values($people);
    }

    private static function amount(string $raw, int $line, bool $signed = false): int
    {
        $negative = $signed && str_starts_with($raw, '-');
        $cents = Money::toCents($negative ? substr($raw, 1) : $raw, true) ?? self::fail("Check earnings line {$line}. Use dollar amounts with up to two decimal places, including zeros.");

        return $negative ? -$cents : $cents;
    }

    /** @return array<int,array<string,string>> */
    private static function rows(UploadedFile $file, string $type): array
    {
        if (! $file->isValid() || $file->getSize() > 2097152 || strtolower($file->getClientOriginalExtension()) !== 'csv') {
            self::fail('Choose a CSV file up to 2 MB for each sheet.');
        }
        $text = $file->get();
        if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x09\x0B\x0C\x0E-\x1F]/', $text)) {
            self::fail('Use UTF-8 text files.');
        }
        $lines = preg_split('/\r\n|\r|\n/', str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text) ?: [];
        $headers = array_map(fn ($cell): string => strtolower(trim((string) $cell)), str_getcsv((string) array_shift($lines), escape: ''));
        if (count($headers) !== count(self::HEADERS[$type]) || array_diff(self::HEADERS[$type], $headers)) {
            self::fail("Use the {$type} template with exactly the supplied headers.");
        }
        $results = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $number = $index + 2;
            $values = str_getcsv($line, escape: '');
            if (count($values) !== count($headers) || ! preg_match('/^(?:"(?:[^"]|"")*"|[^",]*)(?:,(?:"(?:[^"]|"")*"|[^",]*))*$/D', $line)) {
                self::fail("Check the columns and quotes on {$type} line {$number}.");
            }
            $row = array_combine($headers, array_map(fn ($cell): string => trim((string) $cell), $values));
            if ($row['payroll_id'] === '' || mb_strlen($row['payroll_id']) > 50 || str_contains($row['payroll_id'], '|')) {
                self::fail("Check the payroll ID on {$type} line {$number}.");
            }
            $results[$number] = $row;
        }
        if (! $results || count($results) > 5000) {
            self::fail("Include 1 to 5,000 rows in the {$type} file.");
        }

        return $results;
    }

    public static function fail(string $message): never
    {
        throw ValidationException::withMessages(['payrollImport' => __($message)]);
    }
}
