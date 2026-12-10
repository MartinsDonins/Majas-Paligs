<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\Concerns;

use App\Models\Section;
use App\Models\User;
use App\Services\Comms\CommsAudience;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Shared bits of the round-5 communication resources (announcements, calendar, polls): who the actor is, which
 * scopes they may write (building_admin: whole house + every stairwell; section_elder: own stairwells only), the
 * list query for elders (house-wide + own stairwells, read-only for house-wide rows) and turning service refusals
 * into calm notifications.
 */
trait CommsResourceHelpers
{
    protected static function actor(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    /**
     * Select options: 'house' = whole house (building_admin only), section id => "N. kāpņu telpa".
     *
     * @return array<int|string, string>
     */
    protected static function scopeOptions(): array
    {
        $writable = CommsAudience::writableSectionIds(self::actor(), CurrentBuilding::get());
        $sections = Section::query()
            ->when($writable !== null, fn (Builder $q) => $q->whereIn('id', $writable))
            ->orderBy('number')->pluck('number', 'id')
            ->map(fn ($n): string => __('comms.scope.section', ['n' => $n]))
            ->all();

        return $writable === null ? ['house' => __('comms.scope.house')] + $sections : $sections;
    }

    /**
     * The form value of the scope select as a section id (null = whole house).
     */
    protected static function sectionFromForm(mixed $value): ?int
    {
        return $value === null || $value === '' || $value === 'house' ? null : (int) $value;
    }

    protected static function sectionToForm(?int $sectionId): string
    {
        return $sectionId === null ? 'house' : (string) $sectionId;
    }

    protected static function scopeLabel(?int $sectionId): string
    {
        if ($sectionId === null) {
            return __('comms.scope.house');
        }

        return __('comms.scope.section', ['n' => Section::query()->whereKey($sectionId)->value('number')]);
    }

    /**
     * Elders see house-wide rows and their own stairwells' rows.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected static function scopeForActor(Builder $query): Builder
    {
        $writable = CommsAudience::writableSectionIds(self::actor(), CurrentBuilding::get());
        if ($writable === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->whereNull('section_id')->orWhereIn('section_id', $writable));
    }

    /**
     * Run a write; refusals become a notification and keep the modal open.
     */
    protected static function attempt(Action $action, callable $callback, string $success): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            Notification::make()->warning()->title((string) (collect($e->errors())->flatten()->first() ?? __('comms.form.check')))->send();
            $action->halt();

            return;
        } catch (AuthorizationException) {
            Notification::make()->danger()->title(__('comms.form.not_allowed'))->send();
            $action->halt();

            return;
        }

        Notification::make()->success()->title($success)->send();
    }

    /**
     * A stored UTC time as the Riga wall-clock string the pickers use.
     */
    protected static function rigaString(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->setTimezone('Europe/Riga')->format('Y-m-d H:i:s');
    }
}
