<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\MembershipStatus;
use App\Models\Announcement;
use App\Models\ApartmentMembership;
use App\Models\Building;
use App\Models\HouseEvent;
use App\Models\NotificationPreference;
use App\Models\Poll;
use App\Models\User;
use App\Notifications\CommsDigest;
use App\Services\Comms\CommsAudience;
use App\Tenancy\BuildingIterator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * comms:digest — daily e-mail digest for people who asked for it (verified addresses only) (UI-006, optional): new announcements since the
 * last digest (max 24 h back), calendar entries of the next 3 days and the number of open polls, per house.
 * Nothing is sent when there is nothing new. Runs as majas_app via BuildingIterator.
 */
#[AsCommand(name: 'comms:digest')]
final class CommsDigestCommand extends Command
{
    protected $signature = 'comms:digest';

    protected $description = 'Send the optional daily e-mail digest of the house board and calendar.';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $wanting = NotificationPreference::query()->where('email_digest', true)->get()->keyBy('user_id');
        if ($wanting->isEmpty()) {
            return self::SUCCESS;
        }

        /** @var array<int, list<array{house: string, url: string, announcements: list<string>, events: list<string>, polls: int}>> $perUser */
        $perUser = [];

        BuildingIterator::each(function (Building $building) use ($wanting, $now, &$perUser): void {
            if (! $building->settings->commsEnabled()) {
                return;
            }

            $userIds = ApartmentMembership::query()->where('status', MembershipStatus::Approved->value)
                ->whereIn('user_id', $wanting->keys())->distinct()->pluck('user_id');

            foreach (User::query()->whereIn('id', $userIds)->whereNotNull('email')->whereNotNull('email_verified_at')->whereNull('anonymised_at')->get() as $user) {
                $locale = $user->preferredLocale();
                $sections = CommsAudience::sectionIdsFor($user, $building);
                $since = $wanting[$user->id]->digest_sent_at ?? $now->subDay();
                $since = $since->lessThan($now->subDay()) ? $now->subDay() : $since;

                $announcements = $building->settings->moduleEnabled('announcements')
                    ? Announcement::query()->visible($now)->forSections($sections)->where('published_at', '>', $since)->orderBy('published_at')->limit(20)->get()
                        ->map(static fn (Announcement $a): string => (string) $a->getTranslation('title', $locale))->values()->all()
                    : [];
                $events = $building->settings->moduleEnabled('calendar')
                    ? HouseEvent::query()->upcoming($now)->forSections($sections)->where('starts_at', '<=', $now->addDays(3))->orderBy('starts_at')->limit(20)->get()
                        ->map(static fn (HouseEvent $e): string => $e->starts_at->setTimezone('Europe/Riga')->format('d.m. H:i').' — '.$e->getTranslation('title', $locale))->values()->all()
                    : [];
                $polls = $building->settings->moduleEnabled('polls')
                    ? Poll::query()->forSections($sections)->whereNull('closed_at')->where('opens_at', '<=', $now)->where('closes_at', '>', $now)->count()
                    : 0;

                if ($announcements === [] && $events === []) {
                    continue;
                }

                $perUser[(int) $user->id][] = [
                    'house' => (string) $building->name,
                    'url' => url('/b/'.$building->slug.'/info'),
                    'announcements' => $announcements,
                    'events' => $events,
                    'polls' => $polls,
                ];
            }
        });

        foreach ($perUser as $userId => $houses) {
            $user = User::query()->find($userId);
            if ($user === null) {
                continue;
            }
            $user->notify((new CommsDigest($houses))->locale($user->preferredLocale()));
            NotificationPreference::query()->whereKey($userId)->update(['digest_sent_at' => $now]);
        }

        $this->info(count($perUser).' digests.');

        return self::SUCCESS;
    }
}
