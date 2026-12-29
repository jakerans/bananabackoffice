<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Livewire\ProfitReportPage;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Support\Reports\CloseMonth;
use Livewire\Attributes\Locked;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

return new #[Title('Location profitability')] class extends ProfitReportPage {
    public string $evidence = '';

    /** @var array<string,mixed> */
    #[Locked]
    public array $request = [];

    /** @return array<string,array<string,mixed>> */
    private function requests(): array
    {
        $allowed = $this->locations->filter(fn(Location $office): bool => $this->user->holdsRoleAt(Role::LocationManager,$office))->keyBy('id');
        $requests = [];
        if ($allowed->isEmpty()) {
            return [];
        }
        foreach (MonthlyClose::query()->whereNull('locked_at')->whereNotNull('reviews')->get() as $record) {
            foreach (CloseMonth::pending($record) as $index=>$item) {
                if ($allowed->has($item['office']) && $item['actor']!==$this->user->id) {
                    $requests[$record->id.'-'.$index] = ['month'=>$record->month,'index'=>$index,'revision'=>$record->revision,
                        'location'=>$allowed[$item['office']]->name,'note'=>$item['note'],'due'=>$item['due']];
                }
            }
        }

        return $requests;
    }

    public function consider(string $key): void
    {
        $this->resetValidation();
        $this->reset('evidence');
        $this->request=$this->requests()[$key] ?? abort(404);
        Flux::modal('approve-exception')->show();
    }

    public function approveException(CloseMonth $action): void
    {
        abort_if(!$this->request,403);
        $action->approveException($this->user,$this->request['month'],$this->request['index'],$this->request['revision'],$this->evidence);
        $this->reset('request','evidence');
        Flux::modal('approve-exception')->close();
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        return ['requests'=>$this->requests()];
    }

    protected function centerPermission(): Permission
    {
        return Permission::ViewReports;
    }

    /** @return Collection<int, Location> */
    #[Computed]
    public function locations(): Collection
    {
        $offices = parent::locations()->filter(fn (Location $location): bool =>
            $this->user->holdsRoleAt(Role::LocationManager, $location) || $this->user->hasPermissionAt(Permission::FinanceAccess,$location)
        )->values();
        abort_if($offices->isEmpty(), 403);

        return $offices;
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-6">
    <flux:heading size="xl" level="1">{{ __('Location profitability') }}</flux:heading>
    @foreach ($requests as $key=>$item)
        <div class="flex flex-col gap-2 rounded-xl border border-zinc-200 bg-card p-4" wire:key="request-{{ $key }}">
            <flux:heading>{{ __('Monthly close exception') }} · {{ $item['month'] }} · {{ $item['location'] }}</flux:heading>
            <flux:text>{{ $item['note'] }} · {{ __('Due') }} {{ $item['due'] }}</flux:text>
            <div><flux:button wire:click="consider('{{ $key }}')">{{ __('Review exception') }}</flux:button></div>
        </div>
    @endforeach
    <x-confirmation-modal name="approve-exception" :title="__('Approve this exception?')" :description="($request['month'] ?? '').' · '.($request['location'] ?? '')" action="approveException" :confirm-label="__('Approve exception')" confirm-variant="primary" :error="['close','note']">
        <flux:text>{{ $request['note'] ?? '' }}</flux:text>
        <flux:textarea wire:model="evidence" :label="__('Evidence for approval')" maxlength="500" required />
    </x-confirmation-modal>
    @include('partials.reports.filters')
    @include('partials.reports.profit')
</section>
