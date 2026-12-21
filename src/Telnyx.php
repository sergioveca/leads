<?php
declare(strict_types=1);

namespace Leads;

/**
 * Telnyx messaging (API v2): send one SMS and check webhook signatures.
 * Settings in .env: TELNYX_API_KEY, TELNYX_PUBLIC_KEY, TELNYX_MESSAGING_PROFILE_ID, TELNYX_FROM_NUMBER.
 */
final class Telnyx
{
    /** Tests replace the HTTP call: fn(array $payload): array{status:int, body:string}. */
    public static $fake = null;

    public static function configured(): bool
    {
        return (string)Env::get('TELNYX_API_KEY', '') !== '' && self::from() !== '';
    }

    /**
     * What is wrong with TELNYX_API_KEY, judged from its shape only (never shows the key), or null if it looks right.
     * Telnyx v2 API keys start with "KEY" and are one unbroken string.
     */
    public static function keyProblem(): ?string
    {
        $k = (string)Env::get('TELNYX_API_KEY', '');
        if ($k === '') {
            return 'TELNYX_API_KEY is empty in the server .env.';
        }
        if (preg_match('/^bearer\s/i', $k)) {
            return 'TELNYX_API_KEY starts with "Bearer": put only the key itself (KEY…) after the = sign.';
        }
        if (preg_match('/\s/', $k)) {
            return 'TELNYX_API_KEY contains a space or line break: paste the key again on one line.';
        }
        if (preg_match('/[^\x21-\x7E]/', $k)) {
            return 'TELNYX_API_KEY contains an invisible or non-ASCII character: type the line again or paste the key as plain text.';
        }
        if (!str_starts_with($k, 'KEY')) {
            return 'TELNYX_API_KEY does not start with "KEY": it is probably the public key, a profile ID or another value. '
                . 'Create one in the Telnyx portal: Account Settings › Keys & Credentials › API Keys.';
        }
        if (strlen($k) < 40) {
            return 'TELNYX_API_KEY is only ' . strlen($k) . ' characters long: it looks cut off. Copy the whole key again.';
        }
        return null;
    }

    /**
     * Sending numbers, E.164 (v1.25.0): the SMS page's list (setting sms_from_numbers, comma separated) or else
     * TELNYX_FROM_NUMBER (comma separated). The first one is the main number (manual texts to new numbers, tests).
     */
    public static function numbers(): array
    {
        $raw = (string)Db::setting('sms_from_numbers', '');
        if (trim($raw) === '') {
            $raw = (string)Env::get('TELNYX_FROM_NUMBER', '');
        }
        $out = [];
        foreach (explode(',', $raw) as $n) {
            $d = self::phone10(trim($n));
            if (strlen($d) === 10) {
                $out[self::e164($d)] = true;
            }
        }
        return array_keys($out);
    }

    public static function from(): string
    {
        return self::numbers()[0] ?? '';
    }

    /**
     * Sends one SMS. Returns ['id' => Telnyx message id] or throws TelnyxError (with ->status and ->code).
     * $to is 10 US digits or E.164.
     */
    public static function send(string $to, string $text, ?string $from = null): array
    {
        $payload = ['from' => $from ?: self::from(), 'to' => self::e164($to), 'text' => $text];
        $profile = (string)Env::get('TELNYX_MESSAGING_PROFILE_ID', '');
        if ($profile !== '') {
            $payload['messaging_profile_id'] = $profile;
        }
        if (self::$fake !== null) {
            $r = (self::$fake)($payload);
        } else {
            if (!self::configured()) {
                throw new TelnyxError('Telnyx is not configured: add TELNYX_API_KEY and TELNYX_FROM_NUMBER to .env.', 0, 'config');
            }
            if (($problem = self::keyProblem()) !== null) {
                throw new TelnyxError($problem, 0, 'config');
            }
            $r = Http::request('POST', 'https://api.telnyx.com/v2/messages', [
                'Authorization: Bearer ' . Env::get('TELNYX_API_KEY'),
                'Content-Type: application/json', 'Accept: application/json',
            ], (string)json_encode($payload), 20);
        }
        $data = json_decode((string)$r['body'], true);
        if ($r['status'] >= 200 && $r['status'] < 300 && !empty($data['data']['id'])) {
            return ['id' => (string)$data['data']['id']];
        }
        $err = $data['errors'][0] ?? [];
        $msg = trim(($err['title'] ?? 'Telnyx error') . ': ' . ($err['detail'] ?? substr((string)$r['body'], 0, 200)));
        throw new TelnyxError($msg, (int)$r['status'], (string)($err['code'] ?? ''));
    }

    public static function e164(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone) ?? '';
        return strlen($d) === 10 ? '+1' . $d : '+' . $d;
    }

    public static function phone10(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone) ?? '';
        return strlen($d) === 11 && $d[0] === '1' ? substr($d, 1) : $d;
    }

    /**
     * Telnyx signs "<timestamp>|<raw body>" with ed25519; the public key (base64) is in the Telnyx portal.
     * Rejects timestamps more than 5 minutes off.
     */
    public static function verify(string $raw, string $signatureB64, string $timestamp, string $publicKeyB64, ?int $now = null): bool
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || $signatureB64 === '' || $timestamp === '' || $publicKeyB64 === '') {
            return false;
        }
        if (!ctype_digit($timestamp) || abs(($now ?? time()) - (int)$timestamp) > 300) {
            return false;
        }
        $sig = base64_decode($signatureB64, true);
        $key = base64_decode($publicKeyB64, true);
        if ($sig === false || $key === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($sig, $timestamp . '|' . $raw, $key);
        } catch (\Throwable) {
            return false;
        }
    }
}
