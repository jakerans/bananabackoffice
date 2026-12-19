<?php

namespace App\Support\Attachments;

use App\Models\Attachment;
use App\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Something on a job that photos of the work are added to
 * (docs/slice-16-document-storage-plan.md, step 16c): a Work Package, the
 * walkthrough, a punch item. Its photos belong in the job's history.
 *
 * @phpstan-require-extends Model
 */
interface HasPhotos extends Attachable
{
    /** @return MorphMany<Attachment, $this&Model> */
    public function photos(): MorphMany;

    /**
     * The kinds of photo it takes, with how each is said, in English:
     * ['before' => 'Before', ...].
     *
     * @return array<string, string>
     */
    public function photoKinds(): array;

    /**
     * The job it is part of.
     */
    public function photoProject(): Project;
}
