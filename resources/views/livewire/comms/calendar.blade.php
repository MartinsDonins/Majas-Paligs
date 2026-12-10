<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('comms.calendar.title') }}</h1>
        <x-comms.tabs :building="$building" active="calendar" />
    </section>

    @if ($days->isEmpty())
        <x-ui.empty-state :title="__('comms.calendar.empty')" />
    @else
        <div class="stack" data-testid="calendar-days">
            @foreach ($days as $day => $events)
                @php($date = \Carbon\CarbonImmutable::parse($day, 'Europe/Riga'))
                <section class="stack" aria-labelledby="day-{{ $day }}">
                    <h2 id="day-{{ $day }}" class="text-base font-bold tnum">
                        {{ $date->locale(app()->getLocale())->translatedFormat('l, j. F') }}
                        @if ($date->isToday())<span class="chip chip-accent ml-1">{{ __('comms.calendar.today') }}</span>@endif
                    </h2>
                    @foreach ($events as $e)
                        @include('livewire.comms.partials.event-card', ['e' => $e])
                    @endforeach
                </section>
            @endforeach
        </div>
    @endif

    @if ($past->isNotEmpty())
        <div x-data="disclosure" class="card">
            <button type="button" class="flex min-h-12 w-full items-center justify-between gap-2 font-semibold" x-on:click="toggle" x-bind:aria-expanded="expanded">
                <span>{{ __('comms.calendar.past') }}</span>
                <x-lucide-chevron-down class="size-5 shrink-0" aria-hidden="true" />
            </button>
            <div x-show="expanded" x-cloak class="stack pt-2">
                @foreach ($past as $e)
                    @include('livewire.comms.partials.event-card', ['e' => $e])
                @endforeach
            </div>
        </div>
    @endif

    <p class="text-sm muted">{{ __('comms.calendar.note') }}</p>
    @if ($canManage)
        <a href="{{ url('/admin/b/'.$building->slug.'/house-events') }}" class="btn btn-block">
            <x-lucide-pencil class="size-5" aria-hidden="true" /> {{ __('comms.calendar.manage') }}
        </a>
    @endif
</div>
