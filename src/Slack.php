<?php
declare(strict_types=1);

namespace Leads;

/**
 * Slack posting. With a bot token (Admin, stored encrypted, or SLACK_BOT_TOKEN in .env) messages go through
 * chat.postMessage, which returns the message id (ts) so later notes ("In Podio") land in the same thread.
 * Without one, the incoming webhook (SLACK_ALERT_WEBHOOK_URL) is used and threads are not possible.
 */
final class Slack
{
    /** Tests replace the API call: fn(string $method, array $body): array (Slack's JSON answer). */
    public static $fake = null;

    public static function token(): string
    {
        $env = trim((string)Env::get('SLACK_BOT_TOKEN', ''));
        return $env !== '' ? $env : (string)(Crypto::decrypt(Db::setting('slack_bot_token_enc') ?: null) ?? '');
    }

    public static function channel(): string
    {
        $env = trim((string)Env::get('SLACK_CHANNEL', ''));
        return $env !== '' ? $env : trim((string)Db::setting('slack_channel', ''));
    }

    public static function canThread(): bool
    {
        return self::token() !== '' && self::channel() !== '';
    }

    /** Calls a Slack Web API method with the bot token; returns Slack's JSON (ok=false on any failure). */
    public static function api(string $method, array $body): array
    {
        if (self::$fake) {
            return (self::$fake)($method, $body);
        }
        try {
            $r = Http::request('POST', 'https://slack.com/api/' . $method,
                ['Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . self::token()], (string)json_encode($body, JSON_UNESCAPED_SLASHES), 10);
            return json_decode($r['body'], true) ?: ['ok' => false, 'error' => 'HTTP ' . $r['status']];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** Edits a message the bot posted (e.g. a seller's card, to list every reply). False when it can't. */
    public static function update(string $ts, array $payload): bool
    {
        if (!self::canThread() || $ts === '') {
            return false;
        }
        $channel = (string)(Db::setting('slack_channel_id') ?: self::channel());
        $r = self::api('chat.update', ['channel' => $channel, 'ts' => $ts, 'text' => $payload['text'] ?? '', 'blocks' => $payload['blocks'] ?? []]);
        if (empty($r['ok'])) {
            Log::error('slack chat.update: ' . ($r['error'] ?? '?'));
        }
        return !empty($r['ok']);
    }

    /**
     * Posts a message (text + optional blocks). Returns the message ts when posted with the bot token, '' when sent
     * through the webhook, null on failure.
     */
    public static function post(array $payload, ?string $threadTs = null): ?string
    {
        if (self::canThread()) {
            $body = $payload + ['channel' => self::channel(), 'unfurl_links' => false, 'unfurl_media' => false];
            if ($threadTs) {
                $body['thread_ts'] = $threadTs;
            }
            $r = self::api('chat.postMessage', $body);
            if (!empty($r['ok'])) {
                if (!empty($r['channel']) && Db::setting('slack_channel_id') !== $r['channel']) {
                    Db::setSetting('slack_channel_id', (string)$r['channel']); // chat.update needs the id, not the #name
                }
                return (string)($r['ts'] ?? '');
            }
            Log::error('slack chat.postMessage: ' . ($r['error'] ?? '?'));
            if ($threadTs) {
                return null; // a thread note never falls back to a loose channel message
            }
        } elseif ($threadTs) {
            return null;
        }
        $url = trim((string)Env::get('SLACK_ALERT_WEBHOOK_URL', ''));
        if ($url === '') {
            return null;
        }
        try {
            Http::request('POST', $url, ['Content-Type: application/json'], (string)json_encode($payload, JSON_UNESCAPED_SLASHES), 8);
            return '';
        } catch (\Throwable $e) {
            Log::error('slack webhook: ' . $e->getMessage());
            return null;
        }
    }
}
