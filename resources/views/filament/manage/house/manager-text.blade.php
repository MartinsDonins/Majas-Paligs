{{-- Ready-to-send LV text for the manager (MGR-002): categories, places and apartment COUNTS only — no names, apartment
     numbers, residents' notes or photos. A read-only field the admin selects and copies (plain markup, CSP build). --}}
@if ($text === null)
    <p class="text-sm">{{ __('house.admin.request.text_none') }}</p>
@else
    <label for="manager-text" class="sr-only">{{ __('house.admin.request.text_heading') }}</label>
    <textarea id="manager-text" readonly rows="14" data-testid="manager-text"
              class="block w-full rounded-lg border border-gray-300 bg-white p-3 font-mono text-sm dark:border-white/10 dark:bg-white/5">{{ $text }}</textarea>
    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('house.admin.request.text_copy') }}</p>
@endif
