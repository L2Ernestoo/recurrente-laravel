<?php

namespace Recurrente\Laravel;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Recurrente\Laravel\Exceptions\RecurrenteException;
use Recurrente\Laravel\Resources\Checkouts;
use Recurrente\Laravel\Resources\Coupons;
use Recurrente\Laravel\Resources\Customers;
use Recurrente\Laravel\Resources\Intents;
use Recurrente\Laravel\Resources\OneTimePayments;
use Recurrente\Laravel\Resources\PaymentMethods;
use Recurrente\Laravel\Resources\Products;
use Recurrente\Laravel\Resources\Refunds;
use Recurrente\Laravel\Resources\Subscriptions;
use Recurrente\Laravel\Resources\TerminalBatchCloses;
use Recurrente\Laravel\Resources\TerminalPrintCommands;
use Recurrente\Laravel\Resources\TerminalSessions;
use Recurrente\Laravel\Resources\TestClocks;
use Recurrente\Laravel\Resources\TestHelpers;
use Recurrente\Laravel\Resources\Users;
use Recurrente\Laravel\Resources\WebhookEndpoints;
use UnexpectedValueException;

class RecurrenteClient
{
    public function __construct(
        protected ?string $secretKey,
        protected ?string $publicKey = null,
        protected string $baseUrl = 'https://app.recurrente.com/api',
        protected int $timeout = 30,
        protected ?string $accountId = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * Devuelve una copia del cliente que opera sobre una cuenta conectada
     * (header X-ACCOUNT-ID). El cliente original no se modifica.
     */
    public function forAccount(?string $accountId): static
    {
        $clone = clone $this;
        $clone->accountId = $accountId;

        return $clone;
    }

    // ── Recursos ────────────────────────────────────────────────────────────

    public function checkouts(): Checkouts
    {
        return new Checkouts($this);
    }

    public function products(): Products
    {
        return new Products($this);
    }

    public function subscriptions(): Subscriptions
    {
        return new Subscriptions($this);
    }

    public function customers(): Customers
    {
        return new Customers($this);
    }

    public function users(): Users
    {
        return new Users($this);
    }

    public function refunds(): Refunds
    {
        return new Refunds($this);
    }

    public function intents(): Intents
    {
        return new Intents($this);
    }

    public function coupons(): Coupons
    {
        return new Coupons($this);
    }

    public function paymentMethods(): PaymentMethods
    {
        return new PaymentMethods($this);
    }

    public function oneTimePayments(): OneTimePayments
    {
        return new OneTimePayments($this);
    }

    public function terminalSessions(): TerminalSessions
    {
        return new TerminalSessions($this);
    }

    public function terminalPrintCommands(): TerminalPrintCommands
    {
        return new TerminalPrintCommands($this);
    }

    public function terminalBatchCloses(): TerminalBatchCloses
    {
        return new TerminalBatchCloses($this);
    }

    public function testClocks(): TestClocks
    {
        return new TestClocks($this);
    }

    public function testHelpers(): TestHelpers
    {
        return new TestHelpers($this);
    }

    public function webhookEndpoints(): WebhookEndpoints
    {
        return new WebhookEndpoints($this);
    }

    /**
     * Verifica las credenciales. Devuelve, entre otros, el ambiente
     * (sandbox | live) que corresponde a la llave secreta.
     *
     * @return array<string,mixed>
     */
    public function test(): array
    {
        return $this->get('/test');
    }

    // ── Verbos HTTP ─────────────────────────────────────────────────────────

    /**
     * @param  array<string,mixed>  $query
     * @param  array<string,string>  $headers
     */
    public function get(string $path, array $query = [], array $headers = []): array
    {
        return $this->send('get', $path, ['query' => $query, 'headers' => $headers]);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,string>  $headers
     */
    public function post(string $path, array $payload = [], array $headers = []): array
    {
        return $this->send('post', $path, ['json' => $payload, 'headers' => $headers]);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,string>  $headers
     */
    public function put(string $path, array $payload = [], array $headers = []): array
    {
        return $this->send('put', $path, ['json' => $payload, 'headers' => $headers]);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,string>  $headers
     */
    public function patch(string $path, array $payload = [], array $headers = []): array
    {
        return $this->send('patch', $path, ['json' => $payload, 'headers' => $headers]);
    }

    /** @param  array<string,string>  $headers */
    public function delete(string $path, array $headers = []): array
    {
        return $this->send('delete', $path, ['headers' => $headers]);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,string>  $headers
     */
    public function deleteWithBody(string $path, array $payload, array $headers = []): array
    {
        return $this->send('delete', $path, ['json' => $payload, 'headers' => $headers]);
    }

    /**
     * Respuesta de Laravel sin conversión ni excepciones por estado HTTP.
     * $data es la query de GET o el cuerpo JSON de una escritura.
     *
     * @param  array<string,mixed>  $data
     * @param  array<string,string>  $headers
     */
    public function detailed(string $method, string $path, array $data = [], array $headers = []): Response
    {
        $method = strtolower($method);

        return $this->dispatchRequest($method, $path, [
            $method === 'get' ? 'query' : 'json' => $data,
            'headers' => $headers,
        ], detailed: true);
    }

    /**
     * Recorre una lista por cursor, conservando cuenta, filtros y orden de cada página.
     *
     * @param  array<string,mixed>  $filters
     * @return Generator<int,array<string,mixed>>
     */
    public function cursor(string $path, array $filters = []): Generator
    {
        if (isset($filters['page']) || isset($filters['starting_after'], $filters['ending_before'])) {
            throw new InvalidArgumentException('Usa un solo cursor y omite page.');
        }

        $backward = isset($filters['ending_before']);
        $direction = $backward ? 'ending_before' : 'starting_after';
        $seen = [];
        if (isset($filters[$direction])) {
            if (! is_string($filters[$direction]) || trim($filters[$direction]) === '') {
                throw new InvalidArgumentException('El cursor debe ser un ID no vacío.');
            }
            $seen[$filters[$direction]] = true;
        }

        do {
            $page = $this->get($path, $filters, ['X-List-Format' => 'envelope']);
            $rows = $page['data'] ?? null;
            if (! is_array($rows) || ! array_is_list($rows) || ! is_bool($page['has_more'] ?? null)) {
                throw new UnexpectedValueException('Se esperaba una lista con data y has_more.');
            }

            if ($page['has_more']) {
                $next = $rows[$backward ? 0 : array_key_last($rows)]['id'] ?? null;
                if (! is_string($next) || $next === '' || isset($seen[$next])) {
                    throw new UnexpectedValueException('El cursor no puede avanzar.');
                }
                $filters[$direction] = $next;
                $seen[$next] = true;
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw new UnexpectedValueException('Se esperaba un objeto en la lista.');
                }
                yield $row;
            }
        } while ($page['has_more']);
    }

    // ── Núcleo ──────────────────────────────────────────────────────────────

    /**
     * @param  array{query?: array<string,mixed>, json?: array<string,mixed>, headers?: array<string,string>}  $options
     * @return array<string,mixed>
     */
    protected function send(string $method, string $path, array $options): array
    {
        $response = $this->dispatchRequest($method, $path, $options);
        $body = $response->json() ?? [];

        if ($response->failed()) {
            throw RecurrenteException::fromResponse($response->status(), is_array($body) ? $body : []);
        }

        return is_array($body) ? $body : [];
    }

    private function dispatchRequest(string $method, string $path, array $options, bool $detailed = false): Response
    {
        if (empty($this->secretKey)) {
            throw RecurrenteException::missingCredentials();
        }

        $url = $this->baseUrl.'/'.ltrim($path, '/');

        $request = $this->request();

        if ($detailed) {
            $request->withoutRedirecting()->replaceHeaders($options['headers'] ?? []);
        } elseif (! empty($options['headers'])) {
            $request->withHeaders($options['headers']);
        }

        return match ($method) {
            'get'    => $request->get($url, $options['query'] ?? []),
            'post'   => $request->post($url, $options['json'] ?? []),
            'put'    => $request->put($url, $options['json'] ?? []),
            'patch'  => $request->patch($url, $options['json'] ?? []),
            'delete' => $request->delete($url, $options['json'] ?? []),
            default  => throw new RecurrenteException("Método HTTP no soportado: {$method}"),
        };
    }

    protected function request(): PendingRequest
    {
        return Http::withHeaders(array_filter([
            'X-SECRET-KEY' => $this->secretKey,
            'X-ACCOUNT-ID' => $this->accountId,
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
        ], static fn ($v) => $v !== null && $v !== ''))->timeout($this->timeout);
    }

    public function publicKey(): ?string
    {
        return $this->publicKey;
    }

    public function accountId(): ?string
    {
        return $this->accountId;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }
}
