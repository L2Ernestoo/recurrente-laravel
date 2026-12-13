<?php

namespace Recurrente\Laravel\Resources;

use InvalidArgumentException;
use Recurrente\Laravel\RecurrenteClient;

class TerminalSessions
{
    public function __construct(protected RecurrenteClient $client) {}

    public function create(array $data): array
    {
        if (! is_string($data['external_id'] ?? null) || trim($data['external_id']) === '') {
            throw new InvalidArgumentException('Envía un external_id estable para este intento de cobro.');
        }

        return $this->client->post('/terminal_session_commands', $data);
    }

    public function get(string $id): array
    {
        return $this->client->get('/terminal_session_commands/'.rawurlencode($id));
    }

    /** cancel_requested todavía puede terminar en consumed. Consultar final. */
    public function cancel(string $id): array
    {
        return $this->client->delete('/terminal_session_commands/'.rawurlencode($id));
    }
}
