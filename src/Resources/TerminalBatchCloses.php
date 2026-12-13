<?php

namespace Recurrente\Laravel\Resources;

use InvalidArgumentException;
use Recurrente\Laravel\RecurrenteClient;

class TerminalBatchCloses
{
    public function __construct(protected RecurrenteClient $client) {}

    public function create(string $terminalId, string $idempotencyKey): array
    {
        if (trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('El cierre de lote requiere una clave de idempotencia.');
        }

        return $this->client->post('/terminal_batch_closes', [
            'terminal_id' => $terminalId,
        ], ['Idempotency-Key' => $idempotencyKey]);
    }
}
