<?php

namespace Recurrente\Laravel\Webhooks;

use Illuminate\Http\Request;

/**
 * Representa un evento de webhook de Recurrente ya parseado.
 */
class WebhookEvent
{
    /**
     * @param  array<string,mixed>  $data       Cuerpo del recurso (checkout / subscription / payment)
     * @param  array<string,mixed>  $raw        Payload completo decodificado
     * @param  string|null          $messageId  Header svix-id: único por entrega y estable entre reintentos
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $id,
        public readonly array $data,
        public readonly array $raw = [],
        public readonly ?string $messageId = null,
    ) {}

    /**
     * @param  array<string,mixed>  $payload
     */
    public static function fromArray(array $payload, ?string $messageId = null): self
    {
        $data = $payload['data'] ?? $payload;
        $data = is_array($data) ? $data : [];

        $type = self::scalarString($payload['event_type'] ?? null)
            ?? self::scalarString($payload['eventType'] ?? null)
            ?? self::scalarString($data['event_type'] ?? null)
            ?? self::scalarString($payload['type'] ?? null)
            ?? self::scalarString($payload['event'] ?? null)
            ?? 'unknown';

        $id = self::scalarString($payload['id'] ?? null)
            ?? self::scalarString($payload['event_id'] ?? null)
            ?? self::scalarString($data['id'] ?? null);

        return new self(
            $type,
            $id,
            $data,
            $payload,
            $messageId,
        );
    }

    public static function fromRequest(Request $request): self
    {
        $messageId = $request->header('svix-id') ?? $request->header('webhook-id');
        $content = $request->getContent();
        $payload = $content === '' ? $request->json()->all() : (array) json_decode($content, true);

        return self::fromArray($payload, $messageId);
    }

    // ── Tipo de evento ──────────────────────────────────────────────────────

    public function is(string ...$types): bool
    {
        return in_array($this->type, $types, true);
    }

    /** Cobro exitoso, formato unificado (intent.succeeded). */
    public function isIntentSucceeded(): bool
    {
        return $this->is(EventType::INTENT_SUCCEEDED);
    }

    /** Cobro fallido, formato unificado (intent.failed). */
    public function isIntentFailed(): bool
    {
        return $this->is(EventType::INTENT_FAILED);
    }

    /** Suscripción nueva (subscription.create). */
    public function isSubscriptionStarted(): bool
    {
        return $this->is(EventType::SUBSCRIPTION_CREATE);
    }

    /** Suscripción cancelada (subscription.cancel). */
    public function isSubscriptionEnded(): bool
    {
        return $this->is(EventType::SUBSCRIPTION_CANCEL);
    }

    public function isSubscriptionPastDue(): bool
    {
        return $this->is(EventType::SUBSCRIPTION_PAST_DUE);
    }

    public function isRefundCreated(): bool
    {
        return $this->is(EventType::REFUND_CREATE);
    }

    /**
     * Detecta payment_intent.succeeded (legacy). Las cuentas creadas después
     * del formato unificado solo reciben intent.succeeded: usa
     * isIntentSucceeded() o is(...) según lo que reciba tu cuenta.
     *
     * Se conserva sin cambios para no duplicar el procesamiento en cuentas que
     * reciben ambos formatos.
     */
    public function isPaymentCompleted(): bool
    {
        return in_array($this->type, ['payment.completed', 'payment_intent.succeeded', 'checkout.completed'], true);
    }

    /** Ver nota en isPaymentCompleted(); el equivalente unificado es isIntentFailed(). */
    public function isPaymentFailed(): bool
    {
        return in_array($this->type, ['payment.failed', 'payment_intent.failed'], true);
    }

    /**
     * @deprecated 1.1.0 Recurrente envía "subscription.create", que este método no
     *             detecta. Usa isSubscriptionStarted().
     */
    public function isSubscriptionCreated(): bool
    {
        return in_array($this->type, ['subscription.created', 'subscription.activated'], true);
    }

    /**
     * @deprecated 1.1.0 Recurrente envía "subscription.cancel", que este método no
     *             detecta. Usa isSubscriptionEnded().
     */
    public function isSubscriptionCancelled(): bool
    {
        return in_array($this->type, ['subscription.cancelled', 'subscription.canceled'], true);
    }

    // ── Datos del evento ────────────────────────────────────────────────────

    /**
     * Metadata del evento. En cobros con formato unificado la metadata del
     * checkout viene en checkout.metadata.
     *
     * @return array<string,mixed>
     */
    public function metadata(): array
    {
        $metadata = $this->data['metadata'] ?? $this->payloadValue('metadata', 'checkout.metadata');

        return is_array($metadata) ? $metadata : [];
    }

    public function metaValue(string $key, mixed $default = null): mixed
    {
        return $this->metadata()[$key] ?? $default;
    }

    /**
     * ID del pago para correlacionar los formatos unificado y legacy cuando
     * Recurrente publica la referencia. Usa intentId() para el ID canónico.
     */
    public function paymentId(): ?string
    {
        $value = $this->stringOrNull($this->payloadValue('legacy_id', 'payment.id'));
        if ($value !== null) {
            return $value;
        }

        $resourceId = $this->resourceId();
        $legacyPayment = in_array(strstr($this->type, '.', true), [
            'payment_intent', 'bank_transfer_intent', 'automated_bank_transfer_intent',
            'crypto_intent', 'balance_intent', 'cash_intent', 'akisi_intent',
        ], true);

        return ($legacyPayment || str_starts_with((string) $resourceId, 'pa_')) ? $resourceId : null;
    }

    /** Clave de idempotencia por entrega: svix-id si existe; si no, tipo + id. */
    public function idempotencyKey(): string
    {
        return $this->messageId ?? $this->type.':'.($this->id ?? md5(json_encode($this->raw) ?: ''));
    }

    /** ID de la actividad del sobre, cuando Recurrente lo incluye. */
    public function activityId(): ?string
    {
        return $this->stringOrNull($this->raw['eventId'] ?? $this->raw['event_id'] ?? null);
    }

    /** ID del recurso en el cuerpo del evento. */
    public function resourceId(): ?string
    {
        return $this->stringOrNull($this->data['id'] ?? $this->raw['id'] ?? null)
            ?? ($this->id !== $this->activityId() ? $this->id : null);
    }

    /** ID unificado del intento de pago, cuando está disponible. */
    public function intentId(): ?string
    {
        $id = $this->stringOrNull($this->payloadValue('intent_id')) ?? $this->resourceId();

        return str_starts_with((string) $id, 'in_') ? $id : null;
    }

    public function accountId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('account_id'));
    }

    public function sandboxId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('sandbox_id'));
    }

    public function checkoutId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('checkout.id', 'checkout_id'));
    }

    public function customerId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('customer_id', 'customer.id'));
    }

    public function paymentMethodId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('payment_method_id', 'checkout.payment_method.id'));
    }

    public function bulkChargeId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('bulk_charge.id'));
    }

    public function terminalId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('checkout.metadata.terminal_id') ?? $this->metaValue('terminal_id'));
    }

    public function externalId(): ?string
    {
        return $this->stringOrNull($this->payloadValue('checkout.metadata.external_id') ?? $this->metaValue('external_id'));
    }

    public function subscriptionId(): ?string
    {
        if (str_starts_with($this->type, 'subscription.')) {
            return $this->resourceId();
        }

        return $this->stringOrNull($this->payloadValue('subscription.id'));
    }

    public function amountInCents(): ?int
    {
        $amount = $this->payloadValue('amount_in_cents');

        return is_numeric($amount) ? (int) $amount : null;
    }

    public function currency(): ?string
    {
        return $this->stringOrNull($this->payloadValue('currency'));
    }

    public function status(): ?string
    {
        return $this->stringOrNull($this->payloadValue('status'));
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return self::scalarString($value);
    }

    private static function scalarString(mixed $value): ?string
    {
        return (is_scalar($value) || $value instanceof \Stringable) ? (string) $value : null;
    }

    private function payloadValue(string ...$paths): mixed
    {
        foreach ([$this->raw, $this->data] as $payload) {
            foreach ($paths as $path) {
                $value = data_get($payload, $path);
                if ($value !== null) {
                    return $value;
                }
            }
        }

        return null;
    }
}
