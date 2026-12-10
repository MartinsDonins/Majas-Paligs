{{-- Poll results in the admin panel: counts per option only — never who voted (INFO-010). --}}
<div class="space-y-3">
    <ul class="space-y-2">
        @foreach ($results['options'] as $r)
            <li class="flex items-baseline justify-between gap-4">
                <span>{{ $r['label'] }}</span>
                <span class="font-semibold tabular-nums">{{ $r['count'] }}</span>
            </li>
        @endforeach
    </ul>
    <p class="text-sm text-gray-500">{{ trans_choice('comms.polls.answers', $results['total'], ['count' => $results['total']]) }} · {{ __('comms.poll.counts_only') }}</p>
</div>
