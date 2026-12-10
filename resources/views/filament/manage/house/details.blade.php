{{-- The reporter's private note and photo (staff only; the photo URL is signed for 5 minutes and every view by staff is
     audit-logged and visible to the reporter in "Kas skatīja manus datus"). --}}
<div class="grid gap-3 text-sm" data-testid="house-details">
    @if ($note)
        <p><span class="font-semibold">{{ __('house.admin.note') }}:</span> {{ $note }}</p>
    @endif
    @if ($details)
        <p class="whitespace-pre-line [overflow-wrap:anywhere]">{{ $details }}</p>
    @else
        <p class="text-gray-500 dark:text-gray-400">{{ __('house.admin.no_details') }}</p>
    @endif
    @if ($photoUrl)
        <a href="{{ $photoUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-12 items-center font-semibold text-primary-600 underline dark:text-primary-400">{{ __('house.admin.open_photo') }}</a>
    @endif
</div>
