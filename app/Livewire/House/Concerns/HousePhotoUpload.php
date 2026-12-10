<?php

declare(strict_types=1);

namespace App\Livewire\House\Concerns;

use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The optional in-app photo of a request / stairwell-log entry: the browser converts it to JPEG (Alpine
 * `photoCapture`, as on the sighting sheet); the server re-encodes it and strips EXIF in HousePhotoStore. The using
 * component declares `$photo` (TemporaryUploadedFile|null) and `#[Locked] ?string $photoError`.
 *
 * @property TemporaryUploadedFile|null $photo
 * @property string|null $photoError
 */
trait HousePhotoUpload
{
    public function updatedPhoto(): void
    {
        $this->photoError = null;

        try {
            $this->validate(['photo' => ['nullable', 'file', 'max:8192']]);
        } catch (\Throwable) {
            $this->removePhoto();
            $this->photoError = 'size';
        }
    }

    public function removePhoto(): void
    {
        if ($this->photo instanceof TemporaryUploadedFile) {
            $this->photo->delete();
        }
        $this->photo = null;
    }

    protected function photoPath(): ?string
    {
        $path = $this->photo instanceof TemporaryUploadedFile ? $this->photo->getRealPath() : null;

        return is_string($path) && $path !== '' ? $path : null;
    }
}
