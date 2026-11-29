<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A message in Maja's Discord channel when something breaks in the app.
 *
 * The same problem is sent at most once per $quietMinutes (keyed by
 * $dedupeKey), so a failing sync or a crashing page cannot flood the channel.
 * Sending never throws: an alert must not be the thing that breaks a request.
 * Without DISCORD_WEBHOOK_URL (local, tests, CI) nothing is sent.
 */
class DiscordAlert
{
    private const COLORS = [
        'error' => 15548997,
        'warning' => 16705372,
        'ok' => 5763719,
        'info' => 3447003,
    ];

    private const EMOJI = [
        'error' => '🔴',
        'warning' => '🟡',
        'ok' => '🟢',
        'info' => '🔵',
    ];

    public static function send(
        string $level,
        string $title,
        string $body,
        ?string $dedupeKey = null,
        int $quietMinutes = 60,
        ?string $url = null,
    ): bool {
        $webhook = config('services.discord.webhook_url');
        if (! $webhook) {
            return false;
        }

        if ($dedupeKey !== null && ! Cache::add('discord-alert:'.sha1($dedupeKey), true, now()->addMinutes($quietMinutes))) {
            return false;
        }

        $embed = [
            'title' => mb_substr((self::EMOJI[$level] ?? '🔵').' '.self::label().' '.$title, 0, 250),
            'description' => mb_substr($body, 0, 3500),
            'color' => self::COLORS[$level] ?? self::COLORS['info'],
        ];
        if ($url) {
            $embed['url'] = $url;
        }

        try {
            return Http::timeout(5)->post($webhook, [
                'username' => 'koznagde',
                'embeds' => [$embed],
            ])->successful();
        } catch (\Throwable $e) {
            Log::warning('Discord alert not sent: '.$e->getMessage());

            return false;
        }
    }

    /** PROD / TEST / LOCAL, so a message from the test site is never mistaken for production. */
    private static function label(): string
    {
        return match (config('app.env')) {
            'production' => '[PROD]',
            'staging' => '[TEST]',
            default => '['.strtoupper((string) config('app.env')).']',
        };
    }
}
