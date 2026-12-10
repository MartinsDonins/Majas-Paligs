<?php

declare(strict_types=1);

namespace App\Livewire\Comms;

use App\Models\Apartment;
use App\Models\Poll;
use App\Models\PollVote;
use App\Models\User;
use App\Policies\PollPolicy;
use App\Services\Comms\CommsAudience;
use App\Services\Comms\PollService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One poll (/b/{slug}/polls/{ulid}): the question, the "not an official vote" label, the options and "Balsot".
 * The chosen option is an ACTION ARGUMENT (not a property). Results (counts per option + how many apartments
 * answered) are shown after the apartment answered, when the poll is closed, and to staff — never who voted.
 */
#[Layout('layouts::app')]
final class PollDetail extends Component
{
    #[Locked]
    public string $pollId = '';

    public ?string $message = null;

    public function mount(string $poll): void
    {
        $model = Poll::query()->findOrFail($poll);
        $this->pollId = $model->id;
        $this->authorizeView($model);
    }

    public function vote(int $optionId, PollService $service): void
    {
        $poll = Poll::query()->findOrFail($this->pollId);
        $this->authorizeView($poll);
        /** @var User $user */
        $user = auth()->user();

        try {
            $service->vote($user, $poll, $optionId);
            $this->message = __('comms.poll.thanks');
        } catch (AuthorizationException) {
            $this->addError('option', __('comms.poll.cannot_vote'));
        } catch (ValidationException $e) {
            $this->addError('option', (string) collect($e->errors())->flatten()->first());
        }
    }

    public function render(PollService $service, PollPolicy $policy): View
    {
        $building = CurrentBuilding::get();
        $poll = Poll::query()->with(['options', 'section:id,number'])->findOrFail($this->pollId);
        $this->authorizeView($poll);
        /** @var User $user */
        $user = auth()->user();
        $locale = app()->getLocale();

        $apartment = $policy->votingApartment($user, $poll);
        $membership = $user->membershipFor($building);
        $myVote = $membership !== null ? PollVote::query()->where('poll_id', $poll->id)->where('apartment_id', $membership->apartment_id)->first() : null;
        $isStaff = Gate::allows('update', $poll);

        return view('livewire.comms.poll-detail', [
            'building' => $building,
            'poll' => $poll,
            'question' => (string) $poll->getTranslation('question', $locale),
            'body' => $poll->body !== null ? (string) $poll->getTranslation('body', $locale) : null,
            'canVote' => $apartment !== null,
            'myVote' => $myVote?->option_id,
            'showResults' => $myVote !== null || $poll->isClosed() || $isStaff,
            'results' => $service->results($poll),
            'apartmentsInScope' => $isStaff ? self::apartmentsInScope($poll) : null,
        ])->title($poll->getTranslation('question', $locale));
    }

    private function authorizeView(Poll $poll): void
    {
        /** @var User $user */
        $user = auth()->user();
        $building = CurrentBuilding::get();
        $sections = CommsAudience::sectionIdsFor($user, $building);
        $inScope = $poll->section_id === null || $sections === null || in_array((int) $poll->section_id, $sections, true);

        abort_unless(Gate::allows('viewAny', Poll::class) && $inScope && ($poll->opens_at->isPast() || Gate::allows('update', $poll)), 404);
    }

    private static function apartmentsInScope(Poll $poll): int
    {
        return Apartment::query()->when($poll->section_id !== null, fn ($q) => $q->where('section_id', $poll->section_id))->count();
    }
}
