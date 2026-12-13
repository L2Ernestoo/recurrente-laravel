<?php

namespace Recurrente\Laravel\Resources;

use Recurrente\Laravel\RecurrenteClient;

class PaymentMethods
{
    public function __construct(protected RecurrenteClient $client) {}

    public function list(string $customerId, array $filters = []): array
    {
        return $this->client->get('/payment_methods', ['customer_id' => $customerId] + $filters);
    }

    public function get(string $id): array
    {
        return $this->client->get('/payment_methods/'.rawurlencode($id));
    }

    public function listForCustomer(string $customerId, array $filters = []): array
    {
        return $this->client->get($this->customerPath($customerId), $filters);
    }

    /** Verifica la pertenencia del método al cliente antes de cobrar. */
    public function getForCustomer(string $customerId, string $id): array
    {
        return $this->client->get($this->customerPath($customerId).'/'.rawurlencode($id));
    }

    private function customerPath(string $customerId): string
    {
        return '/customers/'.rawurlencode($customerId).'/payment_methods';
    }
}
