<?php

namespace App\Support\Reports;

use App\Models\ProjectPayment;
use App\Models\Purchase;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One comparison per source family. A processor receipt and a bank deposit
 * can corroborate the same payment. Two bank accounts cannot both claim it.
 *
 * @phpstan-type Candidate array{label:string,amount:int,day:string,office:int|null,refs:list<string>,pending:bool}
 */
final class StatementMatches
{
    /** @var array<string,Candidate> */
    public array $records = [];

    /** @var array<int,list<string>> */
    private array $byAmount = [];

    /** @var array<string,int> */
    private array $used;

    public function __construct(string $month, string $kind, bool $lock = false)
    {
        $start = CarbonImmutable::parse($month.'-01');
        $range = [$start->subDays(7), $start->endOfMonth()->addDays(7)];
        $this->used = DB::table('reconciliation_entries')->where('match_key', 'like', $kind.':%')->pluck('id', 'match_key')->all();

        if (in_array($kind, ['bank', 'books', 'processor'], true)) {
            $payments = ProjectPayment::query()->counted()->whereBetween('received_on', $range)
                ->whereNull('posting_missing_at')->where(fn ($q) => $q->whereNull('outcome')->orWhere('outcome', ProjectPayment::REVIEW))
                ->with('project:id,location_id');
            foreach ($payments->when($lock, fn ($q) => $q->lockForUpdate())->get() as $p) {
                $this->add($kind.':payment:'.$p->id, 'Payment #'.$p->id.' · Job #'.$p->project_id, $p->amount_cents, $p->received_on->toDateString(), $p->project->location_id,
                    [$p->reference, $kind === 'books' ? $p->quickbooks_payment_id : null], $p->method === 'ach' && ! $p->settled_at);
            }
        }
        if (in_array($kind, ['bank', 'card', 'books', 'supplier'], true)) {
            $purchases = Purchase::query()->whereBetween('spent_on', $range)->whereIn('state', ['ready', 'posting', 'posted'])
                ->when($kind === 'supplier', fn ($q) => $q->where('method', 'bill'))
                ->when($kind === 'card', fn ($q) => $q->where('method', 'card'))
                ->when($kind === 'bank', fn ($q) => $q->where('method', '!=', 'bill'));
            foreach ($purchases->when($lock, fn ($q) => $q->lockForUpdate())->get() as $p) {
                $this->add($kind.':purchase:'.$p->id, $p->number().' · '.$p->vendor, -$p->amount_cents, (string) $p->spent_on?->toDateString(), $p->corporate ? null : $p->location_id,
                    [$p->reference, $p->number(), $kind === 'books' ? $p->quickbooks_id : null], false);
            }
        }
    }

    /** @param list<string|null> $refs */
    private function add(string $key, string $label, int $amount, string $day, ?int $office, array $refs, bool $pending): void
    {
        $refs = array_values(array_filter($refs, fn (?string $value): bool => $value !== null && $value !== ''));
        $label .= ' · '.$day.' · '.Money::format($amount).($pending ? ' · ACH pending' : '');
        $this->records[$key] = compact('label', 'amount', 'day', 'office', 'refs', 'pending');
        $this->byAmount[$amount][] = $key;
    }

    /** @return array<string,Candidate> */
    public function options(int $amount, string $day, ?int $entry = null): array
    {
        $options = [];
        foreach ($this->byAmount[$amount] ?? [] as $key) {
            if (isset($this->used[$key]) && $this->used[$key] !== $entry) {
                continue;
            }
            $record = $this->records[$key];
            if (abs(strtotime($record['day']) - strtotime($day)) <= 7 * 86400) {
                $options[$key] = $record;
            }
        }

        return $options;
    }

    /**
     * Require a unique match in BOTH directions. Amount alone is never evidence.
     *
     * @param  list<array{amount:int,date:string,reference:string}>  $lines
     * @return array<int,string>
     */
    public function exact(array $lines): array
    {
        $links = [];
        foreach ($lines as $i => $line) {
            if ($line['reference'] === '') {
                continue;
            }
            $options = array_filter($this->options($line['amount'], $line['date']), fn (array $row): bool => $row['day'] === $line['date'] && in_array($line['reference'], $row['refs'], true));
            if (count($options) === 1 && ! reset($options)['pending']) {
                $links[$i] = array_key_first($options);
            }
        }
        $counts = array_count_values($links);

        return array_filter($links, fn (string $key): bool => $counts[$key] === 1);
    }

    /** @return array<string,Candidate> */
    public function outstanding(string $month): array
    {
        return array_filter(array_diff_key($this->records, $this->used), fn (array $row): bool => str_starts_with($row['day'], $month));
    }
}
