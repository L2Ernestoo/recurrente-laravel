# Recibir webhooks de Recurrente en Laravel

Comprueba la firma sobre el cuerpo original y usa el ID de entrega de Svix para identificar reintentos. Confirma la recepción con `2xx` después de guardar el evento y el trabajo que lo procesará. [Guía de Recurrente](https://docs.recurrente.com/guias-espanol/comenzar/webhooks)

## Configurar el endpoint y la cola

- Registra la URL pública del endpoint y configura su `signingSecret` en `RECURRENTE_WEBHOOK_SECRET`. Usa un secreto distinto por endpoint y ambiente. Si necesitas recuperarlo, la API permite `GET /webhook_endpoints/{id}` con una llave que tenga permiso de escritura. [Consultar endpoint](https://docs.recurrente.com/referencia-api/api-reference/webhook-endpoints/get-webhook-endpoint)
- En este ejemplo, el recibo y el trabajo se guardan mediante la conexión de base de datos de Laravel llamada `mysql`. Si tu aplicación usa otra conexión, usa ese mismo nombre en el modelo, la transacción y la clave `connection` de la cola. Aplica la migración de recibos y la migración de la tabla `jobs` antes de registrar la ruta.
- Añade una conexión de cola `recurrente` a `config/queue.php`. El valor `after_commit: false` hace que la inserción del trabajo ocurra dentro de la transacción de base de datos. Deja el procesamiento al worker `php artisan queue:work recurrente --queue=recurrente`. [Colas de Laravel](https://laravel.com/docs/12.x/queues)

```php
'recurrente' => [
    'driver' => 'database',
    'connection' => 'mysql',
    'table' => 'jobs',
    'queue' => 'recurrente',
    'retry_after' => 90,
    'after_commit' => false,
],
```

## Guardar la entrega y el trabajo en una transacción

En la migración de la aplicación, una restricción única por endpoint e ID de mensaje evita que dos peticiones concurrentes encolen el mismo evento.

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::connection('mysql')->create('recurrente_webhook_receipts', function (Blueprint $table) {
    $table->id();
    $table->string('endpoint', 64);
    $table->string('message_id', 191);
    $table->json('payload');
    $table->timestamps();
    $table->unique(['endpoint', 'message_id']);
});
```

En `app/Models/RecurrenteWebhookReceipt.php`.

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecurrenteWebhookReceipt extends Model
{
    protected $connection = 'mysql';

    protected $fillable = ['endpoint', 'message_id', 'payload'];

    protected $casts = ['payload' => 'array'];
}
```

Registra la siguiente ruta en el grupo API, con el middleware del SDK. Usa un identificador de endpoint fijo en el servidor y ajusta el prefijo de la URL al registrar el webhook en Recurrente.

```php
use App\Jobs\ProcessRecurrenteWebhook;
use App\Models\RecurrenteWebhookReceipt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Recurrente\Laravel\Webhooks\WebhookEvent;

Route::post('/webhooks/recurrente', function (Request $request) {
    $event = WebhookEvent::fromRequest($request);
    $messageId = $event->messageId;

    abort_if($messageId === null || $messageId === '', 400);

    DB::connection('mysql')->transaction(function () use ($event, $messageId) {
        $receipt = RecurrenteWebhookReceipt::query()->createOrFirst(
            ['endpoint' => 'recurrente-billing', 'message_id' => $messageId],
            ['payload' => $event->raw],
        );

        if ($receipt->wasRecentlyCreated) {
            Queue::connection('recurrente')->push(new ProcessRecurrenteWebhook($receipt->getKey()));
        }
    });

    return response()->noContent();
})->middleware('recurrente.webhook')->name('webhooks.recurrente');
```

Un fallo al guardar el trabajo revierte también el recibo. La petición falla y Recurrente puede reintentarla. Si la entrega ya fue aceptada, el endpoint responde `204` sin volver a encolarla. El worker solo ve los registros después de confirmar la transacción. Mantén acceso restringido al payload y aplica la política de retención de tu aplicación después del período de reintento y reconciliación.

En `app/Jobs/ProcessRecurrenteWebhook.php`, delega la lógica de negocio al servicio de tu aplicación. Implementa `App\Billing\ApplyRecurrenteEvent` con las acciones que correspondan a tu proyecto.

```php
<?php

namespace App\Jobs;

use App\Billing\ApplyRecurrenteEvent;
use App\Models\RecurrenteWebhookReceipt;
use Illuminate\Contracts\Queue\ShouldQueue;
use Recurrente\Laravel\Webhooks\WebhookEvent;

class ProcessRecurrenteWebhook implements ShouldQueue
{
    public function __construct(public int $receiptId) {}

    public function handle(ApplyRecurrenteEvent $billing): void
    {
        $receipt = RecurrenteWebhookReceipt::query()->findOrFail($this->receiptId);
        $event = WebhookEvent::fromArray($receipt->payload, $receipt->message_id);

        $billing->handle($event, $receipt->endpoint);
    }
}
```

La cola puede volver a ejecutar un trabajo. Tu lógica de negocio debe aplicar cada acción una vez, usando un identificador estable por orden o factura, cuenta y ambiente, y verificando el estado, el monto y la moneda antes de entregar. Si el trabajo escribe en tu base de datos, guarda el identificador y el efecto en la misma transacción.

## Identificadores y formatos

- **Entrega.** `messageId` contiene el ID de Svix si se recibió en el request. `idempotencyKey()` tiene un fallback para eventos sin ese encabezado. En una ruta Svix como la anterior, usa el ID de entrega obligatorio. Un mismo intent puede cambiar de estado y generar distintos mensajes.
- **Recurso y actividad.** `resourceId()` lee el ID del cuerpo y `activityId()` lee `eventId` o `event_id` del sobre. `intentId()` devuelve un ID unificado `in_…` cuando está disponible. `accountId()` y `sandboxId()` ayudan a verificar el contexto de cuenta.
- **Terminal.** `checkoutId()`, `terminalId()`, `externalId()`, `amountInCents()` y `currency()` leen el payload plano o los campos anidados que documenta la guía de Terminal. `bulkChargeId()` permite correlacionar una fila de cobro masivo cuando el evento la incluye. [Terminal Sessions](https://docs.recurrente.com/guias-espanol/guias/terminal-sessions)
- **Tokenización.** Usa `$event->is(EventType::SETUP_INTENT_SUCCEEDED)` y `$event->paymentMethodId()` para leer el token de un checkout de configuración. Al asociarlo a un cliente, valida en tu aplicación el contexto con que se inició el checkout. [Guardar un método de pago](https://docs.recurrente.com/guias-espanol/guias/guardar-y-reutilizar-metodos-de-pago)
- **Formato unificado y legacy.** Los Sandboxes nuevos usan `intent.*` para cobros con equivalente unificado. Cuentas históricas, incluidas plataformas que reciben eventos de hijas, pueden recibir ambos formatos. Elige una familia por acción de negocio. Si necesitas aceptar ambas, usa `paymentId()` para correlacionar el pago cuando el evento aporta la referencia y deduplica la acción por separado de la entrega. Eventos como `setup_intent.*`, suscripciones y reembolsos conservan sus propias familias. [Migrar a webhooks unificados](https://docs.recurrente.com/guias-espanol/guias/migrar-a-webhooks-unificados)
