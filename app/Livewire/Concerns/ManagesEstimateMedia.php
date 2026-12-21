<?php

namespace App\Livewire\Concerns;

use App\Actions\Attachments\AttachFile;
use App\Actions\Attachments\RemoveAttachment;
use App\Actions\Estimates\SaveEstimateMedia;
use App\Models\Attachment;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Support\Attachments\EstimateMedia;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

/**
 * @property-read Estimate $estimate
 * @property-read EstimateOption $option
 *
 * @phpstan-import-type Draft from SaveEstimateMedia
 */
trait ManagesEstimateMedia
{
    use WithFileUploads;

    /** @var array{option: int, room: bool, area: int|null, version: string}|null */
    #[Locked]
    public ?array $mediaContext = null;

    /** @var Draft|null */
    #[Locked]
    public ?array $roomMedia = null;

    /** @var array<int, UploadedFile> */
    public array $mediaUploads = [];

    /** @var array<string, string> */
    public array $mediaAudiences = [];

    /** @var array<int, string> */
    #[Locked]
    public array $mediaRemovals = [];

    #[Locked]
    public ?int $removingMedia = null;

    public string $mediaReason = '';

    public function openEstimateMedia(bool $room = false): void
    {
        $this->authorize('update', $this->estimate);
        if ($room) {
            $this->authorizeRoom();
        } else {
            abort_if($this->roomVersion !== null && $this->roomDetails !== [], 403);
        }
        $this->resetValidation();
        $this->resetMediaEditor();
        $this->mediaContext = [
            'option' => $this->option->id, 'room' => $room, 'area' => $room ? $this->roomId : null,
            'version' => $room ? (string) $this->roomVersion : $this->option->scopeVersion(),
        ];
        $this->mediaAudiences = $this->mediaFiles()->mapWithKeys(fn (Attachment $file): array => [
            'file-'.$file->id => EstimateMedia::audience($file),
        ])->all();

        if ($room && $this->roomMedia !== null) {
            $this->mediaUploads = $this->roomMedia['uploads'];
            $this->mediaAudiences = $this->roomMedia['audiences'];
            $this->mediaRemovals = $this->roomMedia['removals'];
        }
        Flux::modal('estimate-media')->show();
    }

    private function resetMediaEditor(): void
    {
        $this->reset('mediaContext', 'mediaUploads', 'mediaAudiences', 'mediaRemovals', 'removingMedia', 'mediaReason');
    }

    public function cancelEstimateMedia(): void
    {
        $this->resetMediaEditor();
        $this->resetValidation();
        Flux::modal('estimate-media')->close();
    }

    private function checkMediaEditor(): void
    {
        $this->authorize('update', $this->estimate);
        abort_if($this->mediaContext === null || $this->mediaContext['option'] !== $this->option->id, 403);

        if ($this->mediaContext['room']) {
            $this->authorizeRoom();
            abort_if($this->mediaContext['area'] !== $this->roomId, 403);
        }

        if ($this->mediaContext['version'] !== $this->option->scopeVersion()) {
            throw ValidationException::withMessages(['attachment' => __('This estimate changed. Close the file window and review the latest work.')]);
        }
    }

    /** @return Collection<int, Attachment> */
    #[Computed]
    public function mediaFiles(): Collection
    {
        if ($this->mediaContext === null || ($this->mediaContext['room'] && $this->mediaContext['area'] === null)) {
            return new Collection;
        }
        $area = $this->mediaContext['area'] === null ? null : $this->area($this->mediaContext['area']);

        return EstimateMedia::editor($this->option, $area)->get();
    }

    public function updatedMediaUploads(): void
    {
        $this->checkMediaEditor();
        $this->validate(['mediaUploads.*' => ['required', 'file']]);
        foreach ($this->mediaUploads as $upload) {
            $this->mediaAudiences[EstimateMedia::uploadKey($upload)] ??= 'private';
        }
    }

    public function discardMediaUpload(int $index): void
    {
        $this->checkMediaEditor();
        $upload = $this->mediaUploads[$index] ?? abort(404);
        unset($this->mediaUploads[$index], $this->mediaAudiences[EstimateMedia::uploadKey($upload)]);
        $this->mediaUploads = array_values($this->mediaUploads);
    }

    public function confirmMediaRemoval(int $id): void
    {
        $this->checkMediaEditor();
        $this->mediaFiles()->find($id) ?? abort(403);
        $this->removingMedia = $id;
        $this->mediaReason = '';
        Flux::modal('remove-estimate-media')->show();
    }

    public function removeEstimateMedia(): void
    {
        $this->checkMediaEditor();
        $file = $this->mediaFiles()->find($this->removingMedia ?? abort(403)) ?? abort(403);
        $this->mediaReason = trim($this->mediaReason);
        $this->validate(['mediaReason' => ['required', 'string', 'max:'.RemoveAttachment::REASON_LENGTH]]);
        $this->mediaRemovals[$file->id] = $this->mediaReason;
        $this->reset('removingMedia', 'mediaReason');
        Flux::modal('remove-estimate-media')->close();
    }

    public function saveEstimateMedia(SaveEstimateMedia $save): void
    {
        $this->checkMediaEditor();
        $validator = Validator::make(['uploads' => $this->mediaUploads, 'audiences' => $this->mediaAudiences], [
            'uploads.*' => ['required', 'file'],
            'audiences.*' => ['required', 'string', Rule::in(array_keys(EstimateMedia::AUDIENCES))],
        ]);
        if ($validator->fails()) {
            throw ValidationException::withMessages(['attachment' => __('Check the files and choose who can see them.')]);
        }

        foreach ($this->mediaUploads as $upload) {
            AttachFile::ensureAccepted($upload);
        }
        $draft = ['uploads' => $this->mediaUploads, 'audiences' => $this->mediaAudiences, 'removals' => $this->mediaRemovals];
        if ($this->mediaContext['room']) {
            $this->roomMedia = $draft;
        } else {
            $save->handle($this->estimate, $this->option->id, $this->mediaContext['version'], $draft, $this->user());
            $this->changed(false);
        }
        $this->cancelEstimateMedia();
    }
}
