<?php

declare(strict_types=1);

namespace App\Services\Comms;

use App\Audit\AuditLogger;
use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementKind;
use App\Enums\PushCategory;
use App\Gdpr\CoreGate;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\Section;
use App\Models\User;
use App\Services\Comms\Push\HousePush;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Writes announcements (INFO-004) and the welcome page (INFO-002) of the CURRENT building: policy per scope,
 * TextLinter (door codes, https links), audit (`announcement.save` / `announcement.delete` / `announcement.welcome`
 * — ids, category, scope; never the text) and the optional Web Push after commit. Read receipts: markRead() keeps
 * one row per person and announcement, ONLY ever counted.
 */
final class AnnouncementService
{
    /**
     * @param  array{category: string, section_id: int|string|null, title_lv: string, title_ru: string, body_lv: string, body_ru: string, pinned?: bool, publish?: bool, published_at?: string|null, expires_at?: string|null, push?: bool}  $data
     *
     * @throws AuthorizationException|ValidationException
     */
    public function save(User $actor, array $data, ?Announcement $announcement = null): Announcement
    {
        $sectionId = ($data['section_id'] ?? null) !== null && $data['section_id'] !== '' ? (int) $data['section_id'] : null;
        if ($sectionId !== null && ! Section::query()->whereKey($sectionId)->exists()) {
            throw ValidationException::withMessages(['section_id' => __('comms.form.bad_section')]);
        }

        if ($announcement !== null) {
            Gate::forUser($actor)->authorize('update', $announcement);
        }
        if (! Gate::forUser($actor)->allows('createFor', [Announcement::class, $sectionId])) {
            throw new AuthorizationException;
        }

        $category = AnnouncementCategory::from((string) $data['category']);
        $title = ['lv' => trim((string) $data['title_lv']), 'ru' => trim((string) $data['title_ru'])];
        $body = ['lv' => trim((string) $data['body_lv']), 'ru' => trim((string) $data['body_ru'])];
        self::assertTexts($title, $body, 160, 4000);

        $publishedAt = self::publishedAt($data, $announcement);
        $expiresAt = self::filled($data, 'expires_at') !== null ? self::riga((string) self::filled($data, 'expires_at')) : null;
        if ($expiresAt !== null && $publishedAt !== null && $expiresAt->lessThanOrEqualTo($publishedAt)) {
            throw ValidationException::withMessages(['expires_at' => __('comms.form.expiry_after_publish')]);
        }

        $isNew = $announcement === null;

        return DB::transaction(function () use ($actor, $announcement, $sectionId, $category, $title, $body, $publishedAt, $expiresAt, $data, $isNew): Announcement {
            $announcement ??= new Announcement(['kind' => AnnouncementKind::Notice, 'created_by' => $actor->id]);
            $wasPublished = $announcement->exists && $announcement->isPublished();
            $announcement->fill([
                'section_id' => $sectionId,
                'category' => $category,
                'title' => $title,
                'body' => $body,
                'pinned' => (bool) ($data['pinned'] ?? false),
                'published_at' => $publishedAt,
                'expires_at' => $expiresAt,
                'push_requested' => (bool) ($data['push'] ?? false),
                'updated_by' => $actor->id,
            ])->save();

            AuditLogger::record('announcement.save', $announcement, data: [
                'created' => $isNew,
                'category' => $category->value,
                'section_id' => $sectionId,
                'published' => $publishedAt !== null,
                'pinned' => (bool) $announcement->pinned,
            ]);

            // Push only once, at the moment of first publication (a later edit never re-notifies). A future
            // publication time is pushed by comms:maintain when it arrives.
            if (! $wasPublished && $announcement->push_requested && $announcement->pushed_at === null && $announcement->isPublished()) {
                $this->push($announcement);
            }

            return $announcement->refresh();
        });
    }

    /**
     * @throws AuthorizationException
     */
    public function delete(User $actor, Announcement $announcement): void
    {
        Gate::forUser($actor)->authorize('delete', $announcement);

        DB::transaction(static function () use ($announcement): void {
            AuditLogger::record('announcement.delete', $announcement, data: ['category' => $announcement->category->value, 'section_id' => $announcement->section_id]);
            $announcement->delete();
        });
    }

    /**
     * Create or replace the house's "Jaunajiem kaimiņiem" page (building_admin). Always published, pinned, house-wide.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function saveWelcome(User $actor, string $titleLv, string $titleRu, string $bodyLv, string $bodyRu): Announcement
    {
        Gate::forUser($actor)->authorize('editWelcome', Announcement::class);

        $title = ['lv' => trim($titleLv), 'ru' => trim($titleRu)];
        $body = ['lv' => trim($bodyLv), 'ru' => trim($bodyRu)];
        self::assertTexts($title, $body, 160, 8000);

        return DB::transaction(static function () use ($actor, $title, $body): Announcement {
            $page = self::welcome() ?? new Announcement(['kind' => AnnouncementKind::Welcome, 'created_by' => $actor->id, 'published_at' => now()]);
            $page->fill([
                'category' => AnnouncementCategory::General,
                'section_id' => null,
                'title' => $title,
                'body' => $body,
                'pinned' => true,
                'expires_at' => null,
                'updated_by' => $actor->id,
            ])->save();

            AuditLogger::record('announcement.welcome', $page);

            return $page->refresh();
        });
    }

    public static function welcome(): ?Announcement
    {
        return Announcement::query()->where('kind', AnnouncementKind::Welcome->value)->first();
    }

    /**
     * Remember that $user opened the notice (count only). Only residents (a membership in this house) are counted —
     * staff previews never inflate the number. Silently skipped below gate L-core or for a tombstone.
     */
    public function markRead(User $user, Announcement $announcement): void
    {
        $building = CurrentBuilding::get();
        if ($user->isTombstone() || ! CoreGate::status($building)->open || $user->membershipFor($building) === null) {
            return;
        }

        if (AnnouncementRead::query()->where('announcement_id', $announcement->id)->where('user_id', $user->id)->exists()) {
            return;
        }

        try {
            DB::transaction(static fn () => AnnouncementRead::query()->create(['announcement_id' => $announcement->id, 'user_id' => $user->id, 'read_at' => now()]));
        } catch (UniqueConstraintViolationException) {
            // A second tab opened it at the same moment: already counted.
        }
    }

    /**
     * Queue the house push (if the house uses push) and remember that it went out.
     */
    public function push(Announcement $announcement): void
    {
        $building = CurrentBuilding::get();
        HousePush::dispatch(
            $building,
            PushCategory::fromAnnouncement($announcement->category),
            $announcement->section_id,
            '/b/'.$building->slug.'/info/'.$announcement->id,
            'info-'.$announcement->id,
        );

        // pushed_at also when the house has push off: the moment passed, a later switch-on never re-sends old news.
        $announcement->forceFill(['pushed_at' => now()])->save();
    }

    /**
     * @param  array{lv: string, ru: string}  $title
     * @param  array{lv: string, ru: string}  $body
     *
     * @throws ValidationException
     */
    public static function assertTexts(array $title, array $body, int $titleMax, int $bodyMax): void
    {
        $errors = [];
        foreach (['lv', 'ru'] as $locale) {
            if ($title[$locale] === '' || mb_strlen($title[$locale]) > $titleMax) {
                $errors['title_'.$locale] = __('comms.form.title_required', ['max' => $titleMax]);
            }
            if ($body[$locale] === '' || mb_strlen($body[$locale]) > $bodyMax) {
                $errors['body_'.$locale] = __('comms.form.body_required', ['max' => $bodyMax]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        TextLinter::assertClean([
            'title_lv' => $title['lv'], 'title_ru' => $title['ru'], 'body_lv' => $body['lv'], 'body_ru' => $body['ru'],
        ]);
    }

    /**
     * The trimmed string value of $data[$key], or null when missing / empty.
     *
     * @param  array<string, mixed>  $data
     */
    public static function filled(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * A Riga wall-clock string ("2026-12-20 18:00") as UTC.
     */
    public static function riga(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'Europe/Riga')->setTimezone('UTC');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function publishedAt(array $data, ?Announcement $announcement): ?CarbonImmutable
    {
        if (! (bool) ($data['publish'] ?? true)) {
            return null; // draft
        }

        $at = self::filled($data, 'published_at');
        if ($at !== null) {
            return self::riga($at);
        }

        return $announcement->published_at ?? CarbonImmutable::now();
    }
}
