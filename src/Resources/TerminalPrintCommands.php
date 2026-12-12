<?php

namespace Recurrente\Laravel\Resources;

use Recurrente\Laravel\RecurrenteClient;

class TerminalPrintCommands
{
    public function __construct(protected RecurrenteClient $client) {}

    public function create(array $data): array
    {
        return $this->client->post('/terminal_print_commands', $data);
    }

    public function get(string $id): array
    {
        return $this->client->get('/terminal_print_commands/'.rawurlencode($id));
    }
}
