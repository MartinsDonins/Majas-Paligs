<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\Building;
use App\Models\HouseEvent;
use App\Models\Poll;
use App\Models\PollVote;
use App\Services\Comms\AnnouncementService;
use App\Services\Comms\HouseEventService;
use App\Services\Comms\PollService;
use App\Tenancy\BuildingIterator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * comms:maintain — every 5 minutes, as majas_app, per building (BuildingIterator):
 * 1. announcements published with a FUTURE time and "send to phones" → push once their time came (max 24 h late);
 * 2. calendar reminders that are due → one push each (`reminded_at`);
 * 3. polls that opened with "send to phones" → push once;
 * 4. privacy: 30 days after a poll ended its votes keep only the apartment (voted_by_user_id → NULL);
 *    90 days after an announcement expired its read receipts become a single number (reads_archived).
 */
#[AsCommand(name: 'comms:maintain')]
final class CommsMaintenance extends Command
{
    protected $signature = 'comms:maintain';

    protected $description = 'Send due announcement / poll pushes and calendar reminders; minimise read receipts and voters.';

    public function handle(AnnouncementService $announcements, HouseEventService $events, PollService $polls): int
    {
        BuildingIterator::each(function (Building $building) use ($announcements, $events, $polls): void {
            $now = CarbonImmutable::now();
            $s = $building->settings;

            if ($s->moduleEnabled('announcements')) {
                Announcement::query()->visible($now)->where('push_requested', true)->whereNull('pushed_at')
                    ->where('published_at', '>=', $now->subDay())->orderBy('published_at')->limit(50)->get()
                    ->each(fn (Announcement $a) => $announcements->push($a));
            }

            if ($s->moduleEnabled('calendar')) {
                HouseEvent::query()->whereNull('cancelled_at')->whereNull('reminded_at')->whereNotNull('remind_at')
                    ->where('remind_at', '<=', $now)->where('starts_at', '>', $now)->orderBy('remind_at')->limit(50)->get()
                    ->each(fn (HouseEvent $e) => $events->remind($e));
            }

            if ($s->moduleEnabled('polls')) {
                Poll::query()->where('push_requested', true)->whereNull('pushed_at')->whereNull('closed_at')
                    ->where('opens_at', '<=', $now)->where('opens_at', '>=', $now->subDay())->where('closes_at', '>', $now)
                    ->limit(50)->get()->each(fn (Poll $p) => $polls->push($p));
            }

            // Data minimisation (also with the modules switched off).
            Poll::query()->whereNull('voters_released_at')
                ->where(fn ($q) => $q->where('closes_at', '<=', $now->subDays(30))->orWhere('closed_at', '<=', $now->subDays(30)))
                ->get()->each(function (Poll $poll) use ($now): void {
                    DB::transaction(static function () use ($poll, $now): void {
                        PollVote::query()->where('poll_id', $poll->id)->whereNotNull('voted_by_user_id')->update(['voted_by_user_id' => null]);
                        $poll->forceFill(['voters_released_at' => $now])->save();
                    });
                });

            Announcement::query()->whereNull('reads_archived')->whereNotNull('expires_at')->where('expires_at', '<=', $now->subDays(90))
                ->withCount('reads')->get()->each(function (Announcement $a): void {
                    DB::transaction(static function () use ($a): void {
                        $a->forceFill(['reads_archived' => (int) $a->reads_count])->save();
                        AnnouncementRead::query()->where('announcement_id', $a->id)->delete();
                    });
                });
        });

        return self::SUCCESS;
    }
}
