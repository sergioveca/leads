<?php
declare(strict_types=1);

namespace Leads;

/** DealMachine REST API client (see docs/dealmachine.md). */
final class DealMachine
{
    public const WAYNE_FIPS = '26163';

    /** Tests only: fn(string $method, string $path, ?array $body): array replaces the HTTP call. */
    public static $fake = null;

    public function __construct(private string $apiKey)
    {
    }

    public static function base(): string
    {
        return rtrim((string)Env::get('DEALMACHINE_BASE_URL', 'https://api.v2.dealmachine.com/v1'), '/');
    }

    private function call(string $method, string $path, ?array $body = null, int $timeout = 120): array
    {
        if (self::$fake !== null) {
            return (self::$fake)($method, $path, $body);
        }
        $headers = ['Authorization: Bearer ' . $this->apiKey, 'Accept: application/json', 'X-DealMachine-Source: leads'];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        $r = Http::request($method, self::base() . $path, $headers, $payload, $timeout);
        $data = json_decode($r['body'], true);
        if ($r['status'] === 429) {
            throw new DealMachineException('DealMachine rate limit reached; will retry next run', 429);
        }
        if ($r['status'] === 402) {
            throw new DealMachineException('DealMachine credits exhausted (or prospect limit reached): ' . ($data['error']['message'] ?? ''), 402);
        }
        if ($r['status'] >= 400 || !is_array($data)) {
            $msg = is_array($data) ? ($data['error']['message'] ?? substr($r['body'], 0, 200)) : substr($r['body'], 0, 200);
            throw new DealMachineException("DealMachine HTTP {$r['status']} on $path: $msg", $r['status']);
        }
        return $data;
    }

    /** Field catalog (GET /fields): ids to request in enrichment. */
    public function fields(): array
    {
        return $this->call('GET', '/fields');
    }

    public function usage(): array
    {
        return $this->call('GET', '/usage');
    }

    /** DealMachine's own request log for a period, newest first (free, any API key of the account). $types = only these activity types. */
    public function activity(string $sinceIso, ?string $untilIso = null, array $types = [], int $page = 1): array
    {
        return $this->call('POST', '/activity/search', [
            'date_range' => ['start' => $sinceIso] + ($untilIso ? ['end' => $untilIso] : []),
            'per_page' => 100,
            'page' => $page,
        ] + ($types ? ['filters' => ['type' => array_values($types)]] : []), 30);
    }

    /** County FIPS codes DealMachine expects for APN lookups. */
    public const FIPS = ['WAYNE' => self::WAYNE_FIPS, 'MACOMB' => '26099', 'OAKLAND' => '26125'] + Workspace::TX_FIPS;

    /** @param string[] $apns max 250, all in one county */
    public function enrichByApn(array $apns, string $audience = 'owners', string $fips = self::WAYNE_FIPS): array
    {
        return $this->call('POST', '/enrichment/apn', self::apnPayload($apns, $audience, $fips));
    }

    /**
     * Request body for an APN lookup. APNs are always sent as strings: all-digit APNs (Tarrant's TAD accounts)
     * become integers when PHP uses them as array keys, and DealMachine rejects numbers.
     */
    public static function apnPayload(array $apns, string $audience, string $fips): array
    {
        return [
            'data' => array_map(static fn($a) => ['apn' => (string)$a], array_values($apns)),
            'location' => ['type' => 'county', 'code' => $fips],
            'contact_audience' => $audience,
            'fields' => self::EXTRA_FIELDS,
        ];
    }

    /** Asked on top of the default fields (no extra credits): listed for sale or not, and the property type. */
    public const EXTRA_FIELDS = ['market_status', 'property_type', 'num_units', 'mls_current_listing_price', 'mls_days_on_market'];

    /** Listed for sale per DealMachine: true / false, or null when the answer carries no market data. */
    public static function isListed(array $r): ?bool
    {
        if (!array_key_exists('market_status', $r) && !array_key_exists('mls_current_listing_price', $r)) {
            return null;
        }
        return (float)($r['mls_current_listing_price'] ?? 0) > 0
            || preg_match('/active|pending|contingent|coming soon|for sale|under contract|listed/i', (string)($r['market_status'] ?? '')) === 1;
    }

    /** @param string[] $addresses full addresses, max 250 */
    public function enrichByAddress(array $addresses, string $audience = 'owners'): array
    {
        return $this->call('POST', '/enrichment/address', [
            'data' => array_map(static fn($a) => ['full_address' => $a], array_values($addresses)),
            'contact_audience' => $audience,
            'fields' => self::EXTRA_FIELDS,
        ]);
    }

    /**
     * Address lookup that pays for owners only (DmRetry): anchor "people" + require_phone, so a miss or an owner with no
     * phone costs nothing and a property found adds no property credit. Results stay one per input, in order.
     *
     * @param array[] $addresses structured {street, unit?, city, state, zip?}, max 250
     */
    public function enrichByAddressPeople(array $addresses): array
    {
        return $this->call('POST', '/enrichment/address', [
            'data' => array_values($addresses),
            'anchor' => 'people',
            'contact_audience' => 'owners',
            'require_phone' => true,
        ]);
    }

    /** Person search by name in one ZIP (1 people credit per person returned, repeats in the cycle free). */
    public function enrichByName(string $first, string $last, string $zip, int $perPage = 5): array
    {
        return $this->call('POST', '/enrichment/name', [
            'data' => [['first_name' => $first, 'last_name' => $last]],
            'location' => ['type' => 'zip_code', 'code' => $zip],
            'per_page' => max(1, min(100, $perPage)),
            'page' => 1,
        ]);
    }

    /** @param string[] $numbers max 1000 */
    public function checkDnc(array $numbers): array
    {
        return $this->call('POST', '/phones/dnc', ['phones' => array_map(static fn($n) => ['number' => (string)$n], array_values($numbers))]);
    }

    /** @param string[] $propertyIds dm_property_id values, max 1000 */
    public function addProspects(array $propertyIds): array
    {
        return $this->call('POST', '/prospects', ['record_type' => 'property', 'record_ids' => array_values($propertyIds)]);
    }
}
