@props(['photo' => null, 'photoError' => null, 'rules'])
{{-- Optional in-app photo: converted to JPEG in the browser (photoCapture), re-encoded + EXIF stripped on the server. --}}
<div x-data="photoCapture" class="stack">
    <p class="field-label">{{ __('house.photo.label') }}</p>
    <input type="file" accept="image/*" capture="environment" class="sr-only" x-ref="camera" x-on:change="onChange" tabindex="-1" aria-label="{{ __('house.photo.take') }}">
    <input type="file" accept="image/jpeg,image/png,image/webp,image/heic,image/heif" class="sr-only" x-ref="file" x-on:change="onChange" tabindex="-1" aria-label="{{ __('house.photo.pick') }}" data-testid="photo-file">
    @if ($photo)
        <div class="banner" role="status">
            <x-lucide-image class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
            <p class="flex-1">{{ __('house.photo.ready') }}</p>
            <button type="button" wire:click="removePhoto" class="btn">{{ __('house.photo.remove') }}</button>
        </div>
    @else
        <div class="grid gap-2 sm:grid-cols-2">
            <button type="button" x-on:click="pickCamera" class="btn btn-block"><x-lucide-camera class="size-5" aria-hidden="true" /> {{ __('house.photo.take') }}</button>
            <button type="button" x-on:click="pickFile" class="btn btn-block"><x-lucide-image-plus class="size-5" aria-hidden="true" /> {{ __('house.photo.pick') }}</button>
        </div>
    @endif
    <p x-show="isWorking" x-cloak class="text-sm muted" role="status">{{ __('house.photo.working') }}</p>
    <p x-show="isError" x-cloak class="field-error" role="alert">{{ __('house.photo.error.format') }}</p>
    @if ($photoError)
        <p class="field-error" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('house.photo.error.'.$photoError) }}</p>
    @endif
    <p class="text-sm muted">{{ $rules }}</p>
</div>
