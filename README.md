# Recurrente para Laravel

[![tests](https://github.com/L2Ernestoo/recurrente-laravel/actions/workflows/tests.yml/badge.svg)](https://github.com/L2Ernestoo/recurrente-laravel/actions/workflows/tests.yml)

SDK no oficial de [Recurrente](https://recurrente.com) (pasarela de pagos de Guatemala) para Laravel. Permite crear checkouts, productos con precios recurrentes (suscripciones), gestionar suscripciones, clientes, reembolsos y cupones, y **verificar la firma de los webhooks**.

Desarrollado por [L2Ernestoo](https://github.com/L2Ernestoo).

> Laravel 11 y 12 con PHP 8.2 o superior. Laravel 13 requiere PHP 8.3 o superior.

## Instalación

```bash
composer require l2ernestoo/recurrente-laravel:^1.3
php artisan vendor:publish --tag=recurrente-config
```

Si instalaste el SDK con el nombre anterior, sigue la [guía de migración](UPGRADE.md#cambio-de-nombre-en-packagist).

Para probar, abre un Sandbox desde **Configuración → Desarrolladores → Sandbox** en Recurrente. Usa la llave TEST de ese Sandbox y registra el webhook en el mismo entorno. [Primer pago de prueba](https://docs.recurrente.com/guias-espanol/comenzar/primer-pago-de-prueba)

Configura tus llaves en `.env` o inyéctalas al crear el cliente.

```env
RECURRENTE_SECRET_KEY=sk_...
RECURRENTE_WEBHOOK_SECRET=whsec_...
# Opcional: cuenta conectada por defecto (header X-ACCOUNT-ID)
RECURRENTE_ACCOUNT_ID=
```

La llave secreta elige el ambiente. `sk_test_...` pertenece a un Sandbox y `sk_live_...` opera en producción. `RECURRENTE_MODE` es informativo y `RECURRENTE_PUBLIC_KEY` solo se conserva por compatibilidad. Comprueba el ambiente con la misma instancia y contexto de cuenta con que harás las operaciones. [Autenticación](https://docs.recurrente.com/guias-espanol/comenzar/autenticacion)

```php
use Recurrente\Laravel\Facades\Recurrente;

$credentials = Recurrente::test(); // environment: sandbox o live; sandbox_id cuando aplica
```

## Checkouts

```php
use Recurrente\Laravel\Facades\Recurrente;
use Recurrente\Laravel\DataObjects\CheckoutData;

$checkout = Recurrente::checkouts()->create(
    CheckoutData::make()
        ->withPrice('price_abc')              // o ->withProduct('prod_abc') / ->withInlineItem('Plan Pro', 29900)
        ->customerId($customer['id'])         // opcional: prepopula los datos del comprador
        ->successUrl(route('billing.success'))
        ->cancelUrl(route('billing.cancel'))
        ->metadata(['organization_id' => $org->id])
);

return redirect($checkout['checkout_url']);
```

Otras opciones del builder: `discountCode()`, `expiresAt()`, `setupMode()` (tokenizar tarjeta sin cobrar), `bankTransferMemo()`, `claveEnabled(false)` y `with([...])` para campos que el builder aún no modela.

Para reintentar la creación de la misma sesión, usa una clave que guardaste con el intento de tu orden.

```php
$checkout = Recurrente::checkouts()->createWithIdempotencyKey($data, $checkoutAttemptKey);
```

Reutiliza la misma clave con el mismo cuerpo si se pierde la respuesta. Recurrente recupera la creación original durante 24 horas y responde `409` si la clave se usa con otro cuerpo o el intento sigue en curso. Si el resultado sigue incierto, concilia el intento antes de iniciar otro. [Crear checkout](https://docs.recurrente.com/referencia-api/api-reference/checkouts/create-checkout)

### Editar un checkout abierto

Envía solo los cambios de las filas afectadas. Agrega una fila con `price_id`, y modifica o elimina una fila con el ID `it_…` que devuelve Recurrente. La cantidad indica el total nuevo de la fila. Un array vacío explícito de metadata se envía como `{}` para limpiarla.

```php
use Recurrente\Laravel\DataObjects\CheckoutUpdateData;

$changes = CheckoutUpdateData::make()
    ->addItem('price_abc', quantity: 2)
    ->updateItem('it_keep', quantity: 3, metadata: [])
    ->removeItem('it_remove');

$checkout = Recurrente::checkouts()->update('ch_123', $changes->toArray(), $checkoutEditKey);
```

`update()` también acepta un array de mutaciones. La respuesta trae todas las filas vigentes del checkout. [Actualizar checkout](https://docs.recurrente.com/referencia-api/api-reference/checkouts/update-checkout)

### Métodos de pago (solo items inline)

Recurrente solo permite elegir métodos de pago por item en **items inline**. Con `withPrice()` / `withProduct()` se usa la configuración del producto.

```php
CheckoutData::make()
    ->withInlineItem('Consulta', 15000)
    ->paymentMethods(card: true, bankTransfer: false);

// o con control total:
    ->paymentMethodTypes(['card', 'bank_transfer', 'balance']);
```

## Llaves en runtime (multi-cuenta / desde base de datos)

```php
use Recurrente\Laravel\RecurrenteClient;

$client = new RecurrenteClient(secretKey: $secretFromDb);
$client->subscriptions()->cancel($subscriptionId);

// Operar sobre una cuenta conectada (X-ACCOUNT-ID):
Recurrente::forAccount('ac_123')->checkouts()->create($data);
```

## Productos recurrentes (suscripciones)

```php
$product = Recurrente::products()->createRecurring(
    name: 'Plan Pro Mensual',
    amountInCents: 29900,
    currency: 'GTQ',
    billingInterval: 'month',
    freeTrialDays: 14,
);

Recurrente::products()->list();
Recurrente::products()->update('prod_123', ['name' => 'Plan Pro']);
```

## Suscripciones

```php
Recurrente::subscriptions()->get('su_123');
Recurrente::subscriptions()->list();
Recurrente::subscriptions()->update('su_123', [...]);
Recurrente::subscriptions()->previewProration('su_123', [...]);
Recurrente::subscriptions()->cancel('su_123');
```

Para escrituras que pueden cobrar, guarda una clave distinta por operación y reutilízala en sus reintentos.

```php
$subscriptions = Recurrente::subscriptions();
$subscriptions->updateWithIdempotencyKey('su_123', ['act' => 'unpause'], $resumeAttemptKey);
$subscriptions->cancelWithOptions(
    'su_456',
    ['cancellation_details' => ['feedback' => 'unused']],
    idempotencyKey: $cancelAttemptKey,
);
```

La cancelación del ejemplo es inmediata y puede cobrar los ítems pendientes. Para programarla, usa `updateWithIdempotencyKey()` con `cancel_at` o `cancel_at_period_end`. [Actualizar suscripción](https://docs.recurrente.com/referencia-api/api-reference/subscriptions/update-subscription) · [Cancelar suscripción](https://docs.recurrente.com/referencia-api/api-reference/subscriptions/cancel-subscription)

## Clientes

```php
$customer = Recurrente::customers()->createCustomer([
    'email'     => 'ana@example.com',
    'full_name' => 'Ana López',
]);

Recurrente::customers()->get($customer['id']);
Recurrente::customers()->list();
Recurrente::customers()->update($customer['id'], ['phone' => '+50255555555']);
```

> `customers()->create()` crea un **usuario** (`POST /users`) por compatibilidad con la 1.0 y está deprecado. Usa `createCustomer()` o `users()->create()`.

## Reembolsos, cobros y cupones

```php
// Siempre con una llave de idempotencia para que un reintento no reembolse dos veces
Recurrente::refunds()->create('in_123', idempotencyKey: "refund-{$order->id}");
Recurrente::refunds()->create('in_456', amountInCents: 5000, idempotencyKey: "refund-{$refundAttemptId}");
Recurrente::refunds()->void('rf_123');

Recurrente::intents()->list(['from_time' => '2026-01-01T00:00:00Z']);
Recurrente::intents()->get('in_123');

Recurrente::coupons()->create([...]);
```

## Webhooks

### Registrar el endpoint

```php
$endpoint = Recurrente::webhookEndpoints()->create(url: route('webhooks.recurrente'));
// Guarda $endpoint['signingSecret'] como RECURRENTE_WEBHOOK_SECRET.
```

### Recibir eventos

Usa el middleware `recurrente.webhook` para verificar la firma antes de aceptar el mensaje. Guarda la entrega con `svix-id` y registra el trabajo de forma duradera antes de responder `2xx`. La [guía de recepción y reintentos](docs/webhooks.md) incluye una transacción de Laravel para ambos pasos, el manejo de eventos unificados y legacy, y el ejemplo de tokenización.

### Formatos de evento: `intent.*` vs `payment_intent.*`

Usa una sola familia por acción de negocio cuando la cuenta emita ambos formatos. `isIntentSucceeded()` detecta el formato unificado y `isPaymentCompleted()` conserva sus coincidencias legacy. Usa `paymentId()` para correlacionarlos si Recurrente incluye la referencia. [Migrar a webhooks unificados](https://docs.recurrente.com/guias-espanol/guias/migrar-a-webhooks-unificados)

`EventType` contiene constantes para los eventos más comunes del SDK. Usa `WebhookEvent::is()` con el nombre publicado para otros tipos. Recurrente utiliza Svix y el SDK también conserva el esquema HMAC configurable. [Catálogo de Recurrente](https://docs.recurrente.com/referencia-api/api-reference/webhook-events/llms.txt)

## Novedades de 1.3.0

- [Pagos, Terminal y consultas](docs/pagos.md) explica cómo recorrer resultados por cursor, leer estados y encabezados HTTP, verificar métodos guardados y distinguir entre un cobro inmediato y un crédito para la próxima factura.
- [Pruebas en Sandbox](docs/sandbox.md) muestra cómo registrar y consultar un webhook por ID o UID, recuperar su secreto con permiso de escritura, simular entregas, adelantar renovaciones y probar Akisí.

Si usas 1.2.0, consulta la [guía de actualización](UPGRADE.md#de-120-a-130). Los comandos de Terminal se probaron con respuestas HTTP simuladas. Queda pendiente validar el POS físico.

## Versiones y actualizaciones

Consulta el [changelog](CHANGELOG.md), la [guía de actualización](UPGRADE.md) y el [proceso de publicación](RELEASING.md).

## Tests

```bash
composer install
composer test
```

## Licencia

MIT.
