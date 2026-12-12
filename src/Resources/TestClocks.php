<?php

namespace Recurrente\Laravel\Resources;

use Recurrente\Laravel\RecurrenteClient;

class TestClocks
{
    public function __construct(protected RecurrenteClient $client) {}

    public function create(string $name, string $frozenAt, ?string $nextChargeOutcome = null): array
    {
        return $this->client->post('/test_clocks', ['name' => $name] + $this->time($frozenAt, $nextChargeOutcome));
    }

    public function list(array $filters = []): array
    {
        return $this->client->get('/test_clocks', $filters);
    }

    public function get(string $id): array
    {
        return $this->client->get('/test_clocks/'.rawurlencode($id));
    }

    /** Avance asíncrono. Consultar get() hasta ready o failed. */
    public function advance(string $id, string $frozenAt, ?string $nextChargeOutcome = null): array
    {
        return $this->client->post('/test_clocks/'.rawurlencode($id).'/advance', $this->time($frozenAt, $nextChargeOutcome));
    }

    public function delete(string $id): array
    {
        return $this->client->delete('/test_clocks/'.rawurlencode($id));
    }

    private function time(string $frozenAt, ?string $nextChargeOutcome): array
    {
        return array_filter([
            'frozen_at' => $frozenAt,
            'next_charge_outcome' => $nextChargeOutcome,
        ], static fn ($value) => $value !== null);
    }
}
