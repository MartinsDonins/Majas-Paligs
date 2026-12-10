<?php

declare(strict_types=1);

use App\Models\PushSubscription;
use App\Services\Comms\Push\PushMessage;
use App\Services\Comms\Push\PushResult;
use App\Services\Comms\Push\PushSubscriptionService;
use App\Services\Comms\Push\WebPushSender;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\RequestInterface;

/*
 * The REAL sender (minishlink/web-push v11): RFC 8291 encryption with a real P-256 browser key, VAPID signing, the
 * injected HTTP client — no network: Guzzle MockHandler records the request the push service would receive.
 */

/**
 * @param  list<Response>  $responses
 * @param  array<int, array{request: RequestInterface}>  $history
 */
function mockedSender(array $responses, array &$history): WebPushSender
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new WebPushSender(new Client(['handler' => $stack, 'http_errors' => false, 'allow_redirects' => false]));
}

function realSubscription(): PushSubscription
{
    $user = makeUser();
    $b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

    return app(PushSubscriptionService::class)->subscribe($user, [
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/'.bin2hex(random_bytes(12)),
        // A real uncompressed P-256 public key (the browser's p256dh) so the payload is really encrypted.
        'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => $b64(random_bytes(16))],
    ], 'Android Chrome');
}

beforeEach(fn () => useVapid());

it('encrypts, signs and posts to the endpoint; 201 = delivered', function (): void {
    $history = [];
    $sender = mockedSender([new Response(201)], $history);
    $message = new PushMessage('Testa iela 1', 'Jauns mājas paziņojums', '/b/x/info', 'info-1');

    expect($sender->send(realSubscription(), $message))->toBe(PushResult::Delivered)
        ->and($history)->toHaveCount(1);

    $request = $history[0]['request'];
    expect($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getHost())->toBe('fcm.googleapis.com')
        ->and($request->getHeaderLine('Authorization'))->toStartWith('vapid t=')
        ->and($request->getHeaderLine('Content-Encoding'))->toBe('aes128gcm')
        ->and($request->getHeaderLine('TTL'))->toBe('86400')
        ->and((string) $request->getBody())->not->toContain('Jauns mājas paziņojums')->not->toContain('/b/x/info');
});

it('reports a gone subscription (410) and a temporary failure (500)', function (): void {
    $history = [];
    $message = new PushMessage('Testa iela 1', 'Jauns mājas paziņojums', '/b/x/info', 'info-1');

    expect(mockedSender([new Response(410)], $history)->send(realSubscription(), $message))->toBe(PushResult::Gone)
        ->and(mockedSender([new Response(500)], $history)->send(realSubscription(), $message))->toBe(PushResult::Failed);
});

it('never posts without VAPID keys or to a host outside the allow-list', function (): void {
    $history = [];
    $subscription = realSubscription();
    $message = new PushMessage('Testa iela 1', 'Jauns mājas paziņojums', '/b/x/info', 'info-1');

    config(['webpush.vapid.private_key' => '']);
    expect(mockedSender([new Response(201)], $history)->send($subscription, $message))->toBe(PushResult::Gone);

    useVapid();
    $subscription->forceFill(['endpoint' => 'https://internal.example/collect'])->save();
    expect(mockedSender([new Response(201)], $history)->send($subscription->refresh(), $message))->toBe(PushResult::Gone)
        ->and($history)->toBe([]);
});
