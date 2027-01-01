<?php

namespace App\Livewire\Admin;

use App\Services\DowntimeCompensationService;
use App\Support\DisplayTime;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Component;

class DowntimeCompensation extends Component
{
    public ?int $shopId = null;

    public string $downtimeStart = '';

    public string $downtimeEnd = '';

    public ?Collection $previewRows = null;

    public bool $hasPreviewed = false;

    public bool $showConfirmModal = false;

    public ?array $result = null;

    public function rules(): array
    {
        return [
            'downtimeStart' => ['required', 'date'],
            'downtimeEnd' => ['required', 'date', 'after:downtimeStart'],
            'shopId' => ['nullable', 'integer'],
        ];
    }

    public function shops(): Collection
    {
        return app(DowntimeCompensationService::class)->selectableShops(auth()->user());
    }

    public function runPreview(): void
    {
        $this->validate();
        $this->result = null;

        $this->previewRows = app(DowntimeCompensationService::class)->preview(
            auth()->user(),
            DisplayTime::fromInput($this->downtimeStart),
            DisplayTime::fromInput($this->downtimeEnd),
            $this->shopId,
        );

        $this->hasPreviewed = true;
    }

    public function confirmApply(): void
    {
        $this->showConfirmModal = true;
    }

    public function apply(): void
    {
        $this->validate();
        $this->showConfirmModal = false;

        $this->result = app(DowntimeCompensationService::class)->compensate(
            auth()->user(),
            DisplayTime::fromInput($this->downtimeStart),
            DisplayTime::fromInput($this->downtimeEnd),
            $this->shopId,
        );

        $this->previewRows = null;
        $this->hasPreviewed = false;

        Flux::toast(
            heading: 'Downtime compensation applied',
            text: $this->result['count'].' subscription(s) extended by exactly the time each one lost.',
            variant: 'success',
        );
    }

    public function totalLostSeconds(): int
    {
        return $this->previewRows?->sum('lost_seconds') ?? 0;
    }

    public function render()
    {
        return view('livewire.admin.downtime-compensation');
    }
}
