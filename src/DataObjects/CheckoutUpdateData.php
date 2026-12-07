<?php

namespace Recurrente\Laravel\DataObjects;

use InvalidArgumentException;

/** Cambios parciales a un checkout abierto. Las filas omitidas se conservan. */
final class CheckoutUpdateData
{
    /** @var array<string,mixed> */
    private array $payload = [];

    public static function make(): self
    {
        return new self();
    }

    public function successUrl(string $url): self
    {
        $this->payload['success_url'] = $url;

        return $this;
    }

    public function cancelUrl(string $url): self
    {
        $this->payload['cancel_url'] = $url;

        return $this;
    }

    public function expiresAt(string $iso8601): self
    {
        $this->payload['expires_at'] = $iso8601;

        return $this;
    }

    public function discountCode(string $code): self
    {
        $this->payload['discount_code'] = $code;

        return $this;
    }

    /** @param  array<string,string>  $metadata */
    public function metadata(array $metadata): self
    {
        $this->payload['metadata'] = (object) $metadata;

        return $this;
    }

    /** @param  array<string,string>|null  $metadata */
    public function addItem(string $priceId, int $quantity = 1, ?array $metadata = null): self
    {
        $item = ['price_id' => $priceId, 'quantity' => $quantity];
        if ($metadata !== null) {
            $item['metadata'] = (object) $metadata;
        }

        $this->payload['items'][] = $item;

        return $this;
    }

    /**
     * La cantidad reemplaza la anterior. Un array vacío limpia la metadata.
     *
     * @param  array<string,string>|null  $metadata
     */
    public function updateItem(string $itemId, ?int $quantity = null, ?array $metadata = null): self
    {
        if ($quantity === null && $metadata === null) {
            throw new InvalidArgumentException('Indica una cantidad o metadata para modificar el ítem.');
        }

        $item = ['id' => $itemId];
        if ($quantity !== null) {
            $item['quantity'] = $quantity;
        }
        if ($metadata !== null) {
            $item['metadata'] = (object) $metadata;
        }

        $this->payload['items'][] = $item;

        return $this;
    }

    public function removeItem(string $itemId): self
    {
        $this->payload['items'][] = ['id' => $itemId, 'deleted' => true];

        return $this;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->payload;
    }
}
