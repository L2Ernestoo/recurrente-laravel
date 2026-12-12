<?php

namespace Recurrente\Laravel\Resources;

use InvalidArgumentException;
use Recurrente\Laravel\RecurrenteClient;

class OneTimePayments
{
    public function __construct(protected RecurrenteClient $client) {}

    /** Cargo independiente con un token guardado. */
    public function charge(string $paymentMethodId, array $items, ?string $customerId = null): array
    {
        return $this->client->post('/one_time_payments', array_filter([
            'payment_method_id' => $paymentMethodId,
            'items' => $items,
            'customer_id' => $customerId,
        ], static fn ($value) => $value !== null));
    }

    /** El modo es explícito para evitar un cobro inmediato accidental. */
    public function forSubscription(
        string $subscriptionId,
        int $amountInCents,
        string $description,
        string $mode,
        ?string $taxCategory = null,
    ): array {
        if (! in_array($mode, ['now', 'next_cycle'], true) || ($mode === 'now' && $amountInCents < 0)) {
            throw new InvalidArgumentException('Usa now o next_cycle. Los créditos requieren next_cycle.');
        }

        return $this->client->post('/one_time_payments', array_filter([
            'subscription_id' => $subscriptionId,
            'amount_in_cents' => $amountInCents,
            'description' => $description,
            'mode' => $mode,
            'tax_category' => $taxCategory,
        ], static fn ($value) => $value !== null));
    }
}
