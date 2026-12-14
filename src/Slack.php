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
    public static function api(string $method, array $body, bool $form = false): array
    {
        if (self::$fake) {
            return (self::$fake)($method, $body);
        }
        try {
            // read methods (conversations.history) take form fields, not a JSON body
            $r = Http::request('POST', 'https://slack.com/api/' . $method,
                [$form ? 'Content-Type: application/x-www-form-urlencoded' : 'Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . self::token()],
                $form ? http_build_query($body) : (string)json_encode($body, JSON_UNESCAPED_SLASHES), 10);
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
     * Deletes other seller cards for this phone posted in the channel in the last $hours (e.g. the SMS app's older
     * card), keeping $keepTs. Only bot messages that look like a seller card and name the number are touched; Slack
     * lets a bot delete only its own messages, so anything else is reported, not removed.
     *
     * @return array{deleted: string[], failed: string[], error?: string}
     */
    public static function removeOtherCards(string $phone10, string $keepTs, int $hours = 48): array
    {
        $out = ['deleted' => [], 'failed' => []];
        if (!self::canThread() || strlen($phone10) !== 10) {
            return $out + ['error' => 'no Slack bot token / channel'];
        }
        $channel = (string)(Db::setting('slack_channel_id') ?: self::channel());
        $h = self::api('conversations.history', ['channel' => $channel, 'oldest' => (string)(time() - $hours * 3600), 'limit' => 200], true);
        if (empty($h['ok'])) {
            return $out + ['error' => 'conversations.history: ' . ($h['error'] ?? '?')];
        }
        $pat = '/' . substr($phone10, 0, 3) . '\D{0,3}' . substr($phone10, 3, 3) . '\D{0,3}' . substr($phone10, 6) . '/';
        foreach ($h['messages'] ?? [] as $m) {
            $ts = (string)($m['ts'] ?? '');
            $all = (string)json_encode([$m['text'] ?? '', $m['blocks'] ?? []], JSON_UNESCAPED_SLASHES);
            if ($ts === '' || $ts === $keepTs || empty($m['bot_id']) || !str_contains($all, 'LEAD CONVERSATION') || !preg_match($pat, $all)) {
                continue;
            }
            $r = self::api('chat.delete', ['channel' => $channel, 'ts' => $ts]);
            if (!empty($r['ok'])) {
                $out['deleted'][] = $ts;
            } else {
                $out['failed'][] = $ts . ' (' . ($r['error'] ?? '?') . ')';
            }
        }
        return $out;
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
