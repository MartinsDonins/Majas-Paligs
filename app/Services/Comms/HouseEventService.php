<?php

declare(strict_types=1);

namespace App\Services\Comms;

use App\Audit\AuditLogger;
use App\Enums\HouseEventKind;
use App\Models\HouseEvent;
use App\Models\Section;
use App\Models\User;
use App\Services\Comms\Push\HousePush;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Writes house calendar entries (INFO-006). Times are Riga wall-clock in, UTC stored. Reminder choices:
 * none / 1 hour / 1 day / 2 days / 7 days before the start (`remind_at`), sent once by comms:maintain as a Web Push
 * under the kind's category. Audit `house_event.save` / `house_event.cancel` (ids, kind, scope; never the text).
 */
final class HouseEventService
{
    /** Allowed reminder offsets in minutes. */
    public const REMINDERS = [0, 60, 1440, 2880, 10080];

    /**
     * @param  array{kind: string, section_id: int|string|null, title_lv: string, title_ru: string, body_lv?: string|null, body_ru?: string|null, starts_at: string, ends_at?: string|null, link_url?: string|null, remind_minutes?: int|string|null}  $data
     *
     * @throws AuthorizationException|ValidationException
     */
    public function save(User $actor, array $data, ?HouseEvent $event = null): HouseEvent
    {
        $sectionId = ($data['section_id'] ?? null) !== null && $data['section_id'] !== '' ? (int) $data['section_id'] : null;
        if ($sectionId !== null && ! Section::query()->whereKey($sectionId)->exists()) {
            throw ValidationException::withMessages(['section_id' => __('comms.form.bad_section')]);
        }
        if ($event !== null) {
            Gate::forUser($actor)->authorize('update', $event);
        }
        if (! Gate::forUser($actor)->allows('createFor', [HouseEvent::class, $sectionId])) {
            throw new AuthorizationException;
        }

        $kind = HouseEventKind::from((string) $data['kind']);
        $title = ['lv' => trim((string) $data['title_lv']), 'ru' => trim((string) $data['title_ru'])];
        $bodyLv = trim((string) ($data['body_lv'] ?? ''));
        $bodyRu = trim((string) ($data['body_ru'] ?? ''));
        if (($bodyLv === '') !== ($bodyRu === '')) {
            throw ValidationException::withMessages([($bodyLv === '' ? 'body_lv' : 'body_ru') => __('comms.form.both_languages')]);
        }
        foreach (['lv', 'ru'] as $l) {
            if ($title[$l] === '' || mb_strlen($title[$l]) > 160) {
                throw ValidationException::withMessages(['title_'.$l => __('comms.form.title_required', ['max' => 160])]);
            }
        }
        if (mb_strlen($bodyLv) > 2000 || mb_strlen($bodyRu) > 2000) {
            throw ValidationException::withMessages(['body_lv' => __('comms.form.body_required', ['max' => 2000])]);
        }
        $link = trim((string) ($data['link_url'] ?? ''));
        if ($link !== '' && (! str_starts_with($link, 'https://') || filter_var($link, FILTER_VALIDATE_URL) === false || strlen($link) > 500)) {
            throw ValidationException::withMessages(['link_url' => __('comms.lint.https_only')]);
        }
        TextLinter::assertClean(['title_lv' => $title['lv'], 'title_ru' => $title['ru'], 'body_lv' => $bodyLv, 'body_ru' => $bodyRu]);

        $startsAt = AnnouncementService::riga((string) $data['starts_at']);
        $endsRaw = AnnouncementService::filled($data, 'ends_at');
        $endsAt = $endsRaw !== null ? AnnouncementService::riga($endsRaw) : null;
        if ($endsAt !== null && $endsAt->lessThan($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => __('comms.form.end_after_start')]);
        }

        $remind = (int) ($data['remind_minutes'] ?? 0);
        if (! in_array($remind, self::REMINDERS, true)) {
            throw ValidationException::withMessages(['remind_minutes' => __('comms.form.bad_reminder')]);
        }
        $remindAt = $remind > 0 ? $startsAt->subMinutes($remind) : null;

        $isNew = $event === null;

        return DB::transaction(static function () use ($actor, $event, $sectionId, $kind, $title, $bodyLv, $bodyRu, $startsAt, $endsAt, $link, $remindAt, $isNew): HouseEvent {
            $event ??= new HouseEvent(['created_by' => $actor->id]);
            $reminderChanged = ! $event->exists || ! self::same($event->remind_at, $remindAt);
            $event->fill([
                'section_id' => $sectionId,
                'kind' => $kind,
                'title' => $title,
                'body' => $bodyLv === '' ? null : ['lv' => $bodyLv, 'ru' => $bodyRu],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'link_url' => $link === '' ? null : $link,
                'remind_at' => $remindAt,
            ]);
            if ($reminderChanged) {
                // A new reminder time (or a reminder already in the past) — never a burst of late reminders.
                $event->reminded_at = $remindAt !== null && $remindAt->lessThan(CarbonImmutable::now()) ? CarbonImmutable::now() : null;
            }
            $event->save();

            AuditLogger::record('house_event.save', $event, data: ['created' => $isNew, 'kind' => $kind->value, 'section_id' => $sectionId, 'reminder' => $remindAt !== null]);

            return $event->refresh();
        });
    }

    /**
     * @throws AuthorizationException
     */
    public function cancel(User $actor, HouseEvent $event): void
    {
        Gate::forUser($actor)->authorize('update', $event);

        DB::transaction(static function () use ($event): void {
            $event->forceFill(['cancelled_at' => now()])->save();
            AuditLogger::record('house_event.cancel', $event, data: ['kind' => $event->kind->value, 'section_id' => $event->section_id]);
        });
    }

    /**
     * Send the reminder of a due entry (comms:maintain) — once.
     */
    public function remind(HouseEvent $event): void
    {
        $building = CurrentBuilding::get();
        $event->forceFill(['reminded_at' => now()])->save();

        HousePush::dispatch($building, $event->kind->pushCategory(), $event->section_id, '/b/'.$building->slug.'/calendar#e-'.$event->id, 'event-'.$event->id);
    }

    private static function same(?CarbonImmutable $a, ?CarbonImmutable $b): bool
    {
        return $a === null ? $b === null : ($b !== null && $a->equalTo($b));
    }
}
