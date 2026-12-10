<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\MembershipStatus;
use App\Enums\PushCategory;
use App\Models\Apartment;
use App\Models\ApartmentMembership;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Comms\Push\HousePush;
use App\Services\Comms\Push\PushMessage;
use App\Tenancy\CurrentBuilding;
use App\Tenancy\Jobs\RestoreBuildingContext;
use App\Tenancy\Jobs\TenantAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Fan-out of one house message (UI-006), inside the building's context: approved members of the house (or of the
 * stairwell) who opted in to the category and have at least one browser subscription. Each person gets ONE
 * SendUserPush with a payload in their own language, delayed to the end of their quiet hours. The payload is built
 * here from fixed strings only: house name + category sentence + path (PushMessage — no personal data, no staff text).
 */
final class SendHousePush implements ShouldQueue, TenantAware
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly int $buildingId,
        public readonly string $category,
        public readonly ?int $sectionId,
        public readonly string $path,
        public readonly string $tag,
    ) {}

    public function tenantBuildingId(): int
    {
        return $this->buildingId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RestoreBuildingContext];
    }

    public function handle(): void
    {
        $building = CurrentBuilding::get();
        if (! HousePush::available($building)) {
            return;
        }

        $category = PushCategory::from($this->category);
        $apartments = Apartment::query()->when($this->sectionId !== null, fn ($q) => $q->where('section_id', $this->sectionId))->select('id');
        $userIds = ApartmentMembership::query()
            ->where('status', MembershipStatus::Approved->value)
            ->whereIn('apartment_id', $apartments)
            ->distinct()
            ->pluck('user_id');

        $subscribed = PushSubscription::query()->whereIn('user_id', $userIds)->distinct()->pluck('user_id');
        $now = CarbonImmutable::now();

        User::query()->whereIn('id', $subscribed)->whereNull('anonymised_at')->orderBy('id')
            ->each(function (User $user) use ($category, $building, $now): void {
                $prefs = NotificationPreference::for($user);
                if (! $prefs->wants($category)) {
                    return;
                }

                $locale = $user->preferredLocale();
                $message = new PushMessage(
                    title: (string) $building->name,
                    body: __('comms.push.body.'.$category->value, [], $locale),
                    path: $this->path,
                    tag: $this->tag,
                );

                $at = $prefs->deliverAt($now);
                $job = SendUserPush::dispatch((int) $user->id, $message->toArray());
                if ($at->greaterThan($now)) {
                    $job->delay($at);
                }
            });
    }
}
