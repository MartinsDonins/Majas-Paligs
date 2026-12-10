<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Livewire\Comms\PollDetail;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Models\User;
use App\Services\Comms\PollService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * INFO-010 — non-binding polls: one vote per apartment, counts only, close date, "nav oficiāls balsojums".
 */

beforeEach(function (): void {
    $this->b = commsHouse('poll-house');
    $this->admin = commsAdmin($this->b);
    $this->poll = makePoll($this->b, $this->admin);
    $this->optionIds = inBuilding($this->b, fn () => PollOption::query()->where('poll_id', $this->poll->id)->orderBy('position')->pluck('id')->all());
});

function commsVote(object $test, User $user, int $optionIndex, ?Poll $poll = null): PollVote
{
    $poll ??= $test->poll;

    return inBuilding($test->b, fn () => app(PollService::class)->vote($user, Poll::query()->findOrFail($poll->id), $test->optionIds[$optionIndex]));
}

it('keeps ONE answer per apartment — a second member of the same apartment changes it', function (): void {
    $owner = makeUser();
    member($owner, $this->b, 3);
    $family = makeUser();
    member($family, $this->b, 3, role: MembershipRole::Family);

    commsVote($this, $owner, 0);
    commsVote($this, $family, 1);

    $votes = inBuilding($this->b, fn () => PollVote::query()->where('poll_id', $this->poll->id)->get());
    expect($votes)->toHaveCount(1)
        ->and($votes->first()->option_id)->toBe($this->optionIds[1]);
    expect(inBuilding($this->b, fn () => app(PollService::class)->results($this->poll))['total'])->toBe(1);
});

it('refuses contacts, pending members, other stairwells and closed polls', function (): void {
    $contact = makeUser();
    member($contact, $this->b, 4, role: MembershipRole::Contact);
    $pending = makeUser();
    member($pending, $this->b, 5, MembershipStatus::Pending);
    expect(fn () => commsVote($this, $contact, 0))->toThrow(AuthorizationException::class)
        ->and(fn () => commsVote($this, $pending, 0))->toThrow(AuthorizationException::class);

    $stairwellPoll = makePoll($this->b, $this->admin, section($this->b, 2)->id);
    $this->optionIds = inBuilding($this->b, fn () => PollOption::query()->where('poll_id', $stairwellPoll->id)->orderBy('position')->pluck('id')->all());
    $inOne = makeUser();
    member($inOne, $this->b, 1);
    expect(fn () => commsVote($this, $inOne, 0, $stairwellPoll))->toThrow(AuthorizationException::class);

    inBuilding($this->b, fn () => app(PollService::class)->close($this->admin, Poll::query()->findOrFail($stairwellPoll->id)));
    $inTwo = makeUser();
    member($inTwo, $this->b, 14);
    expect(fn () => commsVote($this, $inTwo, 0, $stairwellPoll))->toThrow(AuthorizationException::class);
});

it('refuses an option of another poll (forged action argument)', function (): void {
    $other = makePoll($this->b, $this->admin);
    $foreignOption = inBuilding($this->b, fn () => PollOption::query()->where('poll_id', $other->id)->value('id'));
    $owner = makeUser();
    member($owner, $this->b, 6);

    expect(fn () => inBuilding($this->b, fn () => app(PollService::class)->vote($owner, $this->poll, (int) $foreignOption)))->toThrow(ValidationException::class);
});

it('freezes the options after the first answer and needs 2–8 options in LV and RU', function (): void {
    $owner = makeUser();
    member($owner, $this->b, 7);
    commsVote($this, $owner, 0);

    expect(fn () => inBuilding($this->b, fn () => app(PollService::class)->save($this->admin, [
        'section_id' => null, 'question_lv' => 'Jautājums', 'question_ru' => 'Вопрос',
        'closes_at' => now('Europe/Riga')->addDays(3)->format('Y-m-d H:i:s'),
        'options' => [['lv' => 'Cits', 'ru' => 'Другое'], ['lv' => 'Nē', 'ru' => 'Нет']],
    ], $this->poll)))->toThrow(ValidationException::class);

    expect(fn () => makePoll($this->b, $this->admin, null, [['lv' => 'Viens', 'ru' => 'Один']]))->toThrow(ValidationException::class)
        ->and(fn () => makePoll($this->b, $this->admin, null, [['lv' => 'Jā', 'ru' => ''], ['lv' => 'Nē', 'ru' => 'Нет']]))->toThrow(ValidationException::class);
});

it('labels every poll as not an official vote and shows counts only after the apartment answered', function (): void {
    $owner = makeUser('poll-owner@example.test');
    member($owner, $this->b, 8);

    $this->actingAs($owner)->get('/b/poll-house/polls')->assertOk()->assertSee(__('comms.poll.not_official'));
    $page = $this->actingAs($owner)->get('/b/poll-house/polls/'.$this->poll->id)->assertOk()->assertSee(__('comms.poll.not_official'));
    $page->assertDontSee('data-testid="poll-results"', false);

    inBuilding($this->b, fn () => Livewire::actingAs($owner)->test(PollDetail::class, ['poll' => $this->poll->id])
        ->call('vote', $this->optionIds[0])
        ->assertSee(__('comms.poll.thanks'))
        ->assertSee(__('comms.poll.results'))
        ->assertDontSee('poll-owner@example.test'));

    expect(inBuilding($this->b, fn () => PollVote::query()->where('poll_id', $this->poll->id)->value('apartment_id')))->toBe(apartment($this->b, 8)->id);
});

it('does not take answers while the house is closed (gate L-core)', function (): void {
    $owner = makeUser();
    member($owner, $this->b, 9);
    $this->b->forceFill(['settings' => $this->b->settings->with(['dpa_signed_at' => null])])->save();

    expect(fn () => commsVote($this, $owner, 0))->toThrow(AuthorizationException::class);
});

it('forgets who answered 30 days after the poll ended (comms:maintain)', function (): void {
    $owner = makeUser();
    member($owner, $this->b, 10);
    commsVote($this, $owner, 0);
    inBuilding($this->b, fn () => Poll::query()->whereKey($this->poll->id)->update(['opens_at' => now()->subDays(45), 'closes_at' => now()->subDays(31)]));

    $this->artisan('comms:maintain')->assertSuccessful();

    $vote = inBuilding($this->b, fn () => PollVote::query()->where('poll_id', $this->poll->id)->first());
    expect($vote->voted_by_user_id)->toBeNull()->and($vote->apartment_id)->toBe(apartment($this->b, 10)->id);
});

it('lets an elder run polls for their own stairwell only', function (): void {
    $elder = makeUser();
    grantRole($elder, $this->b, BuildingRoleType::SectionElder, 1);

    expect(makePoll($this->b, $elder, section($this->b, 1)->id)->exists)->toBeTrue()
        ->and(fn () => makePoll($this->b, $elder))->toThrow(AuthorizationException::class);
});

it('shows the admin results as counts in the house panel', function (): void {
    steppedUp($this->admin);
    $this->actingAs($this->admin)->get('/admin/b/poll-house/polls')->assertOk()->assertSee('Vai uzstādīt velosipēdu statīvu?');
});
