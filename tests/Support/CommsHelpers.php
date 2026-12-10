<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Models\Announcement;
use App\Models\Building;
use App\Models\Poll;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Comms\AnnouncementService;
use App\Services\Comms\PollService;
use App\Services\Comms\Push\PushMessage;
use App\Services\Comms\Push\PushResult;
use App\Services\Comms\Push\PushSender;
use Minishlink\WebPush\VAPID;

/*
 * ---- Round 5 helpers (house communication: board, calendar, polls, Web Push). Synthetic data only. ----
 */

/**
 * A gate-open house (2 stairwells × 3 floors × 4 = apartments 1..24) with the communication modules switched on.
 *
 * @param  array<string, bool>  $modules
 */
function commsHouse(string $slug = 'comms-house', array $modules = []): Building
{
    $b = makeBuilding($slug, 2, 3, open: true);
    $b->forceFill(['settings' => $b->settings->with(['modules' => $modules + [
        'announcements' => true, 'calendar' => true, 'polls' => true, 'push' => true,
    ]])])->save();

    return $b->refresh();
}

function commsAdmin(Building $b, ?string $email = null): User
{
    $admin = makeUser($email);
    grantRole($admin, $b, BuildingRoleType::BuildingAdmin);

    return $admin;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function postAnnouncement(Building $b, User $author, array $overrides = []): Announcement
{
    return inBuilding($b, fn () => app(AnnouncementService::class)->save($author, $overrides + [
        'category' => 'outage',
        'section_id' => null,
        'title_lv' => 'Ūdens atslēgums otrdien',
        'title_ru' => 'Отключение воды во вторник',
        'body_lv' => 'Otrdien no 9 līdz 13 nebūs aukstā ūdens.',
        'body_ru' => 'Во вторник с 9 до 13 не будет холодной воды.',
    ]));
}

/**
 * @param  list<array{lv: string, ru: string}>|null  $options
 */
function makePoll(Building $b, User $author, ?int $sectionId = null, ?array $options = null): Poll
{
    return inBuilding($b, fn () => app(PollService::class)->save($author, [
        'section_id' => $sectionId,
        'question_lv' => 'Vai uzstādīt velosipēdu statīvu?',
        'question_ru' => 'Установить велостойку?',
        'closes_at' => now('Europe/Riga')->addDays(7)->format('Y-m-d H:i:s'),
        'options' => $options ?? [['lv' => 'Jā', 'ru' => 'Да'], ['lv' => 'Nē', 'ru' => 'Нет']],
    ]));
}

/**
 * Valid-looking VAPID keys (a real generated pair) for this test.
 */
function useVapid(): void
{
    static $pair = null;
    $pair ??= VAPID::createVapidKeys();
    config([
        'webpush.vapid.public_key' => $pair['publicKey'],
        'webpush.vapid.private_key' => $pair['privateKey'],
        'webpush.vapid.subject' => 'mailto:platform@example.test',
    ]);
}

/**
 * A browser subscription as PushSubscription.toJSON() gives it (synthetic endpoint on an allow-listed host).
 *
 * @return array{endpoint: string, keys: array{p256dh: string, auth: string}}
 */
function fakeBrowserSubscription(string $host = 'fcm.googleapis.com'): array
{
    $b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

    return [
        'endpoint' => 'https://'.$host.'/fcm/send/'.bin2hex(random_bytes(16)),
        'keys' => ['p256dh' => $b64("\x04".random_bytes(64)), 'auth' => $b64(random_bytes(16))],
    ];
}

/**
 * Bind a recording fake sender; returns the object whose $sent collects [subscription id, payload array].
 */
function fakePushSender(PushResult $result = PushResult::Delivered): object
{
    $fake = new class($result) implements PushSender
    {
        /** @var list<array{0: int, 1: array<string, string>}> */
        public array $sent = [];

        public function __construct(public PushResult $result) {}

        public function send(PushSubscription $subscription, PushMessage $message): PushResult
        {
            $this->sent[] = [(int) $subscription->id, $message->toArray()];

            return $this->result;
        }
    };
    app()->instance(PushSender::class, $fake);

    return $fake;
}
