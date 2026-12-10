<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

use App\Models\PushSubscription;
use GuzzleHttp\Client;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * Production sender on minishlink/web-push ^11 (RFC 8291 aes128gcm + VAPID, RFC 8292). TTL 24 h, urgency "normal".
 * The endpoint host is re-checked against the push-service allow-list before every request (SSRF backstop), and no
 * endpoint, key or response body is ever logged — only the result enum leaves this class.
 */
final class WebPushSender implements PushSender
{
    private ?WebPush $client = null;

    /**
     * @param  ClientInterface|null  $http  PSR-18 client (tests inject a Guzzle MockHandler); default: Guzzle with
     *                                      redirects off and a 10 s timeout.
     */
    public function __construct(private readonly ?ClientInterface $http = null) {}

    public function send(PushSubscription $subscription, PushMessage $message): PushResult
    {
        if (! VapidConfig::enabled() || ! PushEndpointPolicy::allowed($subscription->endpoint)) {
            return PushResult::Gone;
        }

        try {
            $report = $this->client()->sendOneNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'publicKey' => $subscription->public_key,
                    'authToken' => $subscription->auth_token,
                    'contentEncoding' => $subscription->content_encoding,
                ]),
                $message->toJson(),
                ['TTL' => 86400, 'urgency' => 'normal', 'topic' => substr(preg_replace('/[^A-Za-z0-9_-]/', '', $message->tag) ?? 'mp', 0, 32)],
            );
        } catch (Throwable) {
            return PushResult::Failed;
        }

        if ($report->isSuccess()) {
            return PushResult::Delivered;
        }

        return $report->isSubscriptionExpired() ? PushResult::Gone : PushResult::Failed;
    }

    private function client(): WebPush
    {
        // No redirects (a push service never redirects; a redirect would leave the allow-listed host), 10 s timeout.
        return $this->client ??= new WebPush(VapidConfig::auth(), ['TTL' => 86400], $this->http ?? new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false, 'http_errors' => false]));
    }
}
