<?php

namespace App\Livewire\Concerns;

use App\Actions\Attachments\AttachFile;
use App\Actions\Attachments\RemoveAttachment;
use App\Actions\Estimates\SaveEstimateMedia;
use App\Models\Attachment;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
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
 * @phpstan-import-type Label from SaveEstimateMedia
 */
trait ManagesEstimateMedia
{
    use WithFileUploads;

    /** @var array{option: int, target: 'option'|'room'|'line', id: int|null, version: string}|null */
    #[Locked]
    public ?array $mediaContext = null;

    /** @var Draft|null */
    #[Locked]
    public ?array $roomMedia = null;

    /** @var array{option: int, item: int|null, version: string}|null */
    #[Locked]
    public ?array $lineContext = null;

    /** @var Draft|null */
    #[Locked]
    public ?array $lineMedia = null;

    /** @var array<int, UploadedFile> */
    public array $mediaUploads = [];

    /** @var array<string, string> */
    public array $mediaAudiences = [];

    /** @var array<string, Label> */
    public array $mediaLabels = [];

    /** @var array<int, string> */
    #[Locked]
    public array $mediaRemovals = [];

    #[Locked]
    public ?int $removingMedia = null;

    public string $mediaReason = '';

    private function beginLineItem(?EstimateLineItem $item = null): void
    {
        $this->authorize('update', $this->estimate);
        abort_if($item && ($item->estimate_option_id !== $this->option->id || $item->scope_status === 'archived'), 403);
        $this->reset('lineMedia');
        $this->lineContext = ['option' => $this->option->id, 'item' => $item?->id, 'version' => $this->option->scopeVersion()];
    }

    private function authorizeLineItem(): void
    {
        $this->authorize('update', $this->estimate);
        abort_if($this->lineContext === null || $this->lineContext['option'] !== $this->option->id
            || ! array_key_exists('id', $this->lineItemForm) || $this->lineContext['item'] !== $this->lineItemForm['id'], 403);
    }

    public function openLineMedia(): void
    {
        $this->authorizeLineItem();
        $this->startMediaEditor('line', $this->lineContext['item'], $this->lineContext['version'], $this->lineMedia);
    }

    public function openEstimateMedia(bool $room = false): void
    {
        $this->authorize('update', $this->estimate);
        if ($room) {
            $this->authorizeRoom();
            $this->startMediaEditor('room', $this->roomId, (string) $this->roomVersion, $this->roomMedia);
        } else {
            abort_if($this->roomVersion !== null && $this->roomDetails !== [], 403);
            $this->startMediaEditor('option', null, $this->option->scopeVersion(), null);
        }
    }

    /**
     * @param  'option'|'room'|'line'  $target
     * @param  Draft|null  $draft
     */
    private function startMediaEditor(string $target, ?int $id, string $version, ?array $draft): void
    {
        $this->resetValidation();
        $this->resetMediaEditor();
        $this->mediaContext = ['option' => $this->option->id, 'target' => $target, 'id' => $id, 'version' => $version];
        if ($draft === null) {
            foreach ($this->mediaFiles() as $file) {
                $key = 'file-'.$file->id;
                $this->mediaAudiences[$key] = EstimateMedia::audience($file);
                $this->mediaLabels[$key] = ['title' => $file->estimate_title ?? '', 'description' => $file->estimate_description ?? ''];
            }
        } else {
            $this->mediaUploads = $draft['uploads'];
            $this->mediaAudiences = $draft['audiences'];
            $this->mediaLabels = $draft['labels'] ?? [];
            $this->mediaRemovals = $draft['removals'];
        }
        Flux::modal('estimate-media')->show();
    }

    private function resetMediaEditor(): void
    {
        $this->reset('mediaContext', 'mediaUploads', 'mediaAudiences', 'mediaLabels', 'mediaRemovals', 'removingMedia', 'mediaReason');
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

        if ($this->mediaContext['target'] === 'room') {
            $this->authorizeRoom();
            abort_if($this->mediaContext['id'] !== $this->roomId, 403);
        } elseif ($this->mediaContext['target'] === 'line') {
            $this->authorizeLineItem();
            abort_if($this->mediaContext['id'] !== $this->lineContext['item'], 403);
        }

        if ($this->mediaContext['version'] !== $this->option->scopeVersion()) {
            throw ValidationException::withMessages(['attachment' => __('This estimate changed. Close the file window and review the latest work.')]);
        }
    }

    /** @return Collection<int, Attachment> */
    #[Computed]
    public function mediaFiles(): Collection
    {
        if ($this->mediaContext === null || ($this->mediaContext['target'] !== 'option' && $this->mediaContext['id'] === null)) {
            return new Collection;
        }
        $id = $this->mediaContext['id'];
        $part = match ($this->mediaContext['target']) {
            'room' => $this->option->areas->find($id),
            'line' => $this->option->lineItems->find($id),
            default => null,
        };
        if ($id !== null && (! $part || $part->scope_status === 'archived')) {
            return new Collection;
        }

        return EstimateMedia::editor($this->option, $part)->get();
    }

    public function updatedMediaUploads(): void
    {
        $this->checkMediaEditor();
        $this->validate(['mediaUploads.*' => ['required', 'file']]);
        foreach ($this->mediaUploads as $upload) {
            $key = EstimateMedia::uploadKey($upload);
            $this->mediaAudiences[$key] ??= 'private';
            $this->mediaLabels[$key] ??= ['title' => '', 'description' => ''];
        }
    }

    public function discardMediaUpload(int $index): void
    {
        $this->checkMediaEditor();
        $upload = $this->mediaUploads[$index] ?? abort(404);
        $key = EstimateMedia::uploadKey($upload);
        unset($this->mediaUploads[$index], $this->mediaAudiences[$key], $this->mediaLabels[$key]);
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
        unset($this->mediaLabels['file-'.$file->id]);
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
        $draft = ['uploads' => $this->mediaUploads, 'audiences' => $this->mediaAudiences,
            'labels' => SaveEstimateMedia::labels($this->mediaLabels), 'removals' => $this->mediaRemovals];
        if ($this->mediaContext['target'] === 'room') {
            $this->roomMedia = $draft;
        } elseif ($this->mediaContext['target'] === 'line') {
            $this->lineMedia = $draft;
        } else {
            $save->handle($this->estimate, $this->option->id, $this->mediaContext['version'], $draft, $this->user());
            $this->changed(false);
        }
        $this->cancelEstimateMedia();
    }
}
