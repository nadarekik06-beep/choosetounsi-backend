<?php

namespace Tests\Feature\Intigo;

use App\Services\Intigo\IntigoClient;
use App\Services\Intigo\IntigoException;

/**
 * Test double: answers come from scripts, every call is counted. No network.
 *
 *   $client->onCreate[] = fn (array $payload) => [...answer] | throw IntigoException
 *   $client->atIntigo['CT-SO-12'] = [['nid' => 'X1', 'cid' => 'CT-SO-12', 'status' => 1000, 'status_label' => null]]
 *     (what GET /parcels/?cid= finds)
 */
class ScriptedIntigoClient implements IntigoClient
{
    /** @var array<int, \Closure> consumed in order; when empty, create succeeds with nid "SCR-{n}" */
    public array $onCreate = [];
    public array $atIntigo = [];
    public array $statuses = [];
    public ?\Closure $onCancel = null;
    /** @var \Closure[] scripts for the next createExchange calls */
    public array $onExchange = [];
    public array $calls = ['create' => [], 'findByCid' => [], 'cancel' => [], 'statuses' => [], 'getParcel' => []];

    public function mode(): string { return 'fake'; }

    public function createParcel(array $payload, ?int $sellerOrderId = null): array
    {
        $this->calls['create'][] = $payload;
        $script = array_shift($this->onCreate);
        $answer = $script ? $script($payload, $this) : ['nid' => 'SCR-' . count($this->calls['create'])];
        // A created parcel can be found again by its cid
        $this->atIntigo[$payload['cid']][] = ['nid' => $answer['nid'], 'cid' => $payload['cid'], 'status' => 1000, 'status_label' => null];
        // Logged like the real client (the admin shows the body Intigo accepted)
        app(\App\Services\Intigo\IntigoLogger::class)->log('fake', 'POST', '/parcels/by-name', $payload, 201, $answer, 0, $sellerOrderId);
        return $answer + ['district_name' => $payload['district_name'], 'district_fallback' => false, 'raw' => $answer];
    }

    public function createExchange(array $payload, ?int $sellerOrderId = null): array
    {
        $this->calls['exchange'][] = $payload;
        if ($script = array_shift($this->onExchange)) {
            return $script($payload, $this);
        }
        return ['nid' => 'SCR-EX-' . count($this->calls['exchange']), 'raw' => []];
    }

    public function findByCid(string $cid, ?int $sellerOrderId = null): array
    {
        $this->calls['findByCid'][] = $cid;
        return $this->atIntigo[$cid] ?? [];
    }

    /** Live shape: {success, parcel: {nid, status, status_label, updated_at…}}; status from $statuses when scripted. */
    public function getParcel(string $nid, ?int $sellerOrderId = null): array
    {
        $this->calls['getParcel'][] = $nid;
        return ['success' => true, 'parcel' => ['nid' => $nid] + ($this->statuses[$nid] ?? [])];
    }

    public function history(string $nid, ?int $sellerOrderId = null): array { return []; }

    public function statuses(array $nids): array
    {
        $this->calls['statuses'][] = $nids;
        return array_intersect_key($this->statuses, array_flip($nids));
    }

    public function cancel(string $nid, ?int $sellerOrderId = null): array
    {
        $this->calls['cancel'][] = $nid;
        return $this->onCancel ? ($this->onCancel)($nid) : ['success' => true];
    }

    /** What GET /pickup-addresses/ lists: index => governorate (city_name) */
    public array $pickups = [0 => 'Ben Arous', 3 => 'Sfax'];

    public function pickupAddresses(): array
    {
        $this->calls['pickupAddresses'][] = true;
        $out = [];
        foreach ($this->pickups as $index => $city) {
            $out[] = ['index' => $index, 'label' => "Shop {$index}", 'raw' => ['index' => $index, 'street_address' => "Shop {$index}", 'city_name' => $city, 'district_name' => null, 'has_gps' => true]];
        }
        return $out;
    }

    public function createPickupAddress(array $body): array
    {
        $this->calls['createPickupAddress'][] = $body;
        return ['index' => 40 + count($this->calls['createPickupAddress']), 'label' => $body['street_address'], 'raw' => $body];
    }

    public function updatePickupAddress(int $index, array $body): array
    {
        $this->calls['updatePickupAddress'][] = [$index, $body];
        return ['index' => $index, 'label' => $body['street_address'] ?? '', 'raw' => $body];
    }

    /** "Created at Intigo, but the answer was lost" */
    public static function timeoutAfterCreating(string $nid = 'LOST-1'): \Closure
    {
        return function (array $payload, self $client) use ($nid) {
            $client->atIntigo[$payload['cid']][] = ['nid' => $nid, 'cid' => $payload['cid'], 'status' => 1000, 'status_label' => null];
            throw IntigoException::connection('cURL error 28: Operation timed out');
        };
    }

    /** No answer, and nothing was created */
    public static function timeoutWithoutCreating(): \Closure
    {
        return fn () => throw IntigoException::connection('cURL error 7: Failed to connect');
    }

    public static function fails(int $status, array $body): \Closure
    {
        return fn () => throw IntigoException::fromResponse($status, $body);
    }
}
