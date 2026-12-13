<?php

namespace Recurrente\Laravel\Resources;

use Recurrente\Laravel\RecurrenteClient;

class TestHelpers
{
    public function __construct(protected RecurrenteClient $client) {}

    /** Emite una entrega de prueba sin crear el recurso del evento. */
    public function webhookEvent(string $eventType, array $data = []): array
    {
        return $this->client->post('/test_helpers/webhook_events', [
            'event_type' => $eventType,
            'data' => (object) $data,
        ]);
    }

    public function akisiLookup(string $reference): array
    {
        return $this->client->post('/test_helpers/akisi/estandarizacion/consulta', [
            'keys' => ['id01' => $reference],
            'afi_code' => 'test',
            'afi_transaction_code' => '01',
        ]);
    }

    /** Operación 02 (pago) o 03 (reversa). El campo payment va en quetzales. */
    public function akisiTransaction(array $data): array
    {
        return $this->client->post('/test_helpers/akisi/estandarizacion/transaccion', $data);
    }
}
