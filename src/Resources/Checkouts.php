<?php

namespace Recurrente\Laravel\Resources;

use InvalidArgumentException;
use Recurrente\Laravel\DataObjects\CheckoutData;
use Recurrente\Laravel\RecurrenteClient;

class Checkouts
{
    public function __construct(protected RecurrenteClient $client) {}

    /**
     * Crea un checkout. Acepta un array crudo o un CheckoutData.
     *
     * @param  array<string,mixed>|CheckoutData  $data
     * @return array<string,mixed>  { id, checkout_url, ... }
     */
    public function create(array|CheckoutData $data): array
    {
        $payload = $data instanceof CheckoutData ? $data->toArray() : $data;

        return $this->client->post('/checkouts', $payload);
    }

    /**
     * Crea un checkout que se puede reintentar con la misma clave y el mismo cuerpo.
     *
     * @param  array<string,mixed>|CheckoutData  $data
     * @return array<string,mixed>
     */
    public function createWithIdempotencyKey(array|CheckoutData $data, string $idempotencyKey): array
    {
        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('La clave de idempotencia no puede estar vacía.');
        }

        $payload = $data instanceof CheckoutData ? $data->toArray() : $data;

        return $this->client->post('/checkouts', $payload, ['Idempotency-Key' => $idempotencyKey]);
    }

    /** @return array<string,mixed> */
    public function get(string $id): array
    {
        return $this->client->get("/checkouts/{$id}");
    }

    /**
     * @param  array<string,mixed>  $filters  page, items, user_id, from_time, until_time
     * @return array<string,mixed>
     */
    public function list(array $filters = []): array
    {
        return $this->client->get('/checkouts', $filters);
    }

    /**
     * Aplica cambios parciales a un checkout abierto. Para mutar filas, usa
     * un array de cambios o CheckoutUpdateData::toArray().
     *
     * @param  array<string,mixed>|CheckoutData  $data
     * @return array<string,mixed>
     */
    public function update(string $id, array|CheckoutData $data, ?string $idempotencyKey = null): array
    {
        $payload = $data instanceof CheckoutData ? $data->toUpdateArray() : $data;

        if (($payload['metadata'] ?? null) === []) {
            $payload['metadata'] = (object) [];
        }

        if (is_array($payload['items'] ?? null)) {
            foreach ($payload['items'] as $index => $item) {
                if (is_array($item) && ($item['metadata'] ?? null) === []) {
                    $payload['items'][$index]['metadata'] = (object) [];
                }
            }
        }

        return $this->client->patch("/checkouts/{$id}", $payload, $idempotencyKey ? ['Idempotency-Key' => $idempotencyKey] : []);
    }
}
