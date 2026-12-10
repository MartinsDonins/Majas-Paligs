<?php

declare(strict_types=1);

namespace App\Services\Comms;

use App\Audit\AuditLogger;
use App\Enums\PushCategory;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Models\Section;
use App\Models\User;
use App\Policies\PollPolicy;
use App\Services\Comms\Push\HousePush;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Non-binding polls (INFO-010, "Aptaujas"). Staff create a question with 2–8 LV + RU options and a close date;
 * options can be changed only until the first vote. Voting: one vote per apartment (UNIQUE poll + apartment), a
 * member of the same apartment may change it while the poll is open. Results = counts per option, never who voted.
 * Audit `poll.save` / `poll.close` (ids, scope, option count); a vote is not audited (it is the resident's own
 * act, kept in the poll itself).
 */
final class PollService
{
    /**
     * @param  array{section_id: int|string|null, question_lv: string, question_ru: string, body_lv?: string|null, body_ru?: string|null, opens_at?: string|null, closes_at: string, options: list<array{lv: string, ru: string}>, push?: bool}  $data
     *
     * @throws AuthorizationException|ValidationException
     */
    public function save(User $actor, array $data, ?Poll $poll = null): Poll
    {
        $sectionId = ($data['section_id'] ?? null) !== null && $data['section_id'] !== '' ? (int) $data['section_id'] : null;
        if ($sectionId !== null && ! Section::query()->whereKey($sectionId)->exists()) {
            throw ValidationException::withMessages(['section_id' => __('comms.form.bad_section')]);
        }
        if ($poll !== null) {
            Gate::forUser($actor)->authorize('update', $poll);
        }
        if (! Gate::forUser($actor)->allows('createFor', [Poll::class, $sectionId])) {
            throw new AuthorizationException;
        }

        $question = ['lv' => trim((string) $data['question_lv']), 'ru' => trim((string) $data['question_ru'])];
        $bodyLv = trim((string) ($data['body_lv'] ?? ''));
        $bodyRu = trim((string) ($data['body_ru'] ?? ''));
        foreach (['lv', 'ru'] as $l) {
            if ($question[$l] === '' || mb_strlen($question[$l]) > 200) {
                throw ValidationException::withMessages(['question_'.$l => __('comms.form.title_required', ['max' => 200])]);
            }
        }
        if (($bodyLv === '') !== ($bodyRu === '') || mb_strlen($bodyLv) > 2000 || mb_strlen($bodyRu) > 2000) {
            throw ValidationException::withMessages(['body_lv' => __('comms.form.both_languages')]);
        }

        $options = [];
        foreach (array_values((array) ($data['options'] ?? [])) as $i => $option) {
            $lv = trim((string) ($option['lv'] ?? ''));
            $ru = trim((string) ($option['ru'] ?? ''));
            if ($lv === '' && $ru === '') {
                continue;
            }
            if ($lv === '' || $ru === '' || mb_strlen($lv) > 120 || mb_strlen($ru) > 120) {
                throw ValidationException::withMessages(['options' => __('comms.poll.option_both')]);
            }
            $options[] = ['lv' => $lv, 'ru' => $ru];
        }
        if (count($options) < 2 || count($options) > 8) {
            throw ValidationException::withMessages(['options' => __('comms.poll.option_count')]);
        }

        $lint = ['question_lv' => $question['lv'], 'question_ru' => $question['ru'], 'body_lv' => $bodyLv, 'body_ru' => $bodyRu];
        foreach ($options as $i => $o) {
            $lint['option_'.$i.'_lv'] = $o['lv'];
            $lint['option_'.$i.'_ru'] = $o['ru'];
        }
        TextLinter::assertClean($lint);

        $opensRaw = AnnouncementService::filled($data, 'opens_at');
        $opensAt = $opensRaw !== null ? AnnouncementService::riga($opensRaw) : ($poll->opens_at ?? CarbonImmutable::now());
        $closesAt = AnnouncementService::riga((string) $data['closes_at']);
        if ($closesAt->lessThanOrEqualTo($opensAt)) {
            throw ValidationException::withMessages(['closes_at' => __('comms.form.end_after_start')]);
        }

        if ($poll !== null && $poll->votes()->exists() && ! self::sameOptions($poll, $options)) {
            throw ValidationException::withMessages(['options' => __('comms.poll.options_locked')]);
        }

        $isNew = $poll === null;

        return DB::transaction(function () use ($actor, $poll, $sectionId, $question, $bodyLv, $bodyRu, $opensAt, $closesAt, $options, $data, $isNew): Poll {
            $poll ??= new Poll(['created_by' => $actor->id]);
            $poll->fill([
                'section_id' => $sectionId,
                'question' => $question,
                'body' => $bodyLv === '' ? null : ['lv' => $bodyLv, 'ru' => $bodyRu],
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
                'push_requested' => (bool) ($data['push'] ?? false),
            ])->save();

            if (! $poll->votes()->exists()) {
                PollOption::query()->where('poll_id', $poll->id)->delete();
                foreach ($options as $i => $o) {
                    PollOption::query()->create(['poll_id' => $poll->id, 'position' => $i + 1, 'label' => $o]);
                }
            }

            AuditLogger::record('poll.save', $poll, data: ['created' => $isNew, 'section_id' => $sectionId, 'options' => count($options)]);

            if ($isNew && $poll->push_requested && $poll->isOpen()) {
                $this->push($poll);
            }

            return $poll->refresh();
        });
    }

    /**
     * @throws AuthorizationException
     */
    public function close(User $actor, Poll $poll): void
    {
        Gate::forUser($actor)->authorize('close', $poll);

        DB::transaction(static function () use ($poll): void {
            $poll->forceFill(['closed_at' => now()])->save();
            AuditLogger::record('poll.close', $poll, data: ['section_id' => $poll->section_id, 'votes' => $poll->votes()->count()]);
        });
    }

    /**
     * Cast or change the vote of the voter's apartment.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function vote(User $user, Poll $poll, int $optionId): PollVote
    {
        $apartment = app(PollPolicy::class)->votingApartment($user, $poll);
        if ($apartment === null) {
            throw new AuthorizationException;
        }
        if (! PollOption::query()->where('poll_id', $poll->id)->whereKey($optionId)->exists()) {
            throw ValidationException::withMessages(['option' => __('comms.poll.choose')]);
        }

        return DB::transaction(static function () use ($user, $poll, $apartment, $optionId): PollVote {
            // Serialise the apartment's members (two phones of one family voting at once).
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [7305, crc32($poll->id.':'.$apartment->id) & 0x7FFFFFFF]);

            $vote = PollVote::query()->firstOrNew(['poll_id' => $poll->id, 'apartment_id' => $apartment->id]);
            $vote->fill(['option_id' => $optionId, 'voted_by_user_id' => $user->id])->save();

            return $vote;
        });
    }

    /**
     * Counts per option (position order) + total apartments that voted.
     *
     * @return array{options: list<array{id: int, label: string, count: int}>, total: int}
     */
    public function results(Poll $poll): array
    {
        $counts = PollVote::query()->where('poll_id', $poll->id)->groupBy('option_id')->selectRaw('option_id, count(*) AS c')->pluck('c', 'option_id');
        $options = $poll->options()->get()->map(static fn (PollOption $o): array => [
            'id' => (int) $o->id,
            'label' => (string) $o->getTranslation('label', app()->getLocale()),
            'count' => (int) ($counts[$o->id] ?? 0),
        ])->values()->all();

        return ['options' => $options, 'total' => (int) $counts->sum()];
    }

    public function push(Poll $poll): void
    {
        $building = CurrentBuilding::get();
        HousePush::dispatch($building, PushCategory::Polls, $poll->section_id, '/b/'.$building->slug.'/polls/'.$poll->id, 'poll-'.$poll->id);
        $poll->forceFill(['pushed_at' => now()])->save();
    }

    /**
     * @param  list<array{lv: string, ru: string}>  $options
     */
    private static function sameOptions(Poll $poll, array $options): bool
    {
        $current = $poll->options()->get()->map(static fn (PollOption $o): array => ['lv' => (string) $o->getTranslation('label', 'lv'), 'ru' => (string) $o->getTranslation('label', 'ru')])->all();

        return $current === $options;
    }
}
