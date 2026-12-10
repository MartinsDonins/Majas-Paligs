@props(['section' => null])
{{-- Whole house or "N. kāpņu telpa" — always icon + word. --}}
<span {{ $attributes->merge(['class' => 'chip shrink-0']) }}>
    <x-dynamic-component :component="$section ? 'lucide-door-open' : 'lucide-building-2'" class="size-4" aria-hidden="true" />
    {{ $section ? __('comms.scope.section', ['n' => $section->number]) : __('comms.scope.house') }}
</span>
