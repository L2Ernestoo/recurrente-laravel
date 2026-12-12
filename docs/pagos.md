# Pagos y consultas en 1.3.0

Los ejemplos usan la fachada del SDK. Usa el mismo cliente, ambiente y cuenta desde la tokenización hasta la conciliación.

```php
use Recurrente\Laravel\Facades\Recurrente;

$client = Recurrente::forAccount($connectedAccountId); // null para la cuenta de la llave
```

## Leer el estado y los encabezados

`detailed()` devuelve una `Illuminate\Http\Client\Response`. En GET, el tercer argumento contiene los parámetros de consulta. En POST, PUT, PATCH y DELETE contiene el JSON. Usa rutas relativas a la API definidas por tu aplicación. El cliente detallado devuelve los redireccionamientos sin seguirlos.

```php
$response = $client->detailed('GET', '/intents/'.rawurlencode($intentId));

if ($response->status() === 429) {
    $retryAfter = $response->header('Retry-After');
    // Programa otra consulta según la política de tu aplicación.
} elseif ($response->successful()) {
    $intent = $response->json();
} else {
    $errorCode = $response->json('code');
    // Maneja el estado y los campos de error sin registrar el cuerpo completo.
}
```

- Comprueba `status()` o `successful()` en cada llamada detallada. Un `202` puede dejar trabajo pendiente. En un reembolso, conserva el identificador y consulta `refunds()->get($refundId)` hasta conocer el resultado.
- Para una creación idempotente puedes usar `$client->detailed('POST', '/checkouts', $payload, ['Idempotency-Key' => $attemptKey])` y consultar `header('Idempotency-Replayed')`. Elige una sola vía de envío por operación.
- Para descargar bytes usa `$client->detailed('GET', $path, [], ['Accept' => 'application/pdf'])`. Comprueba el estado y el tipo de contenido antes de consumir `body()`, que carga el cuerpo en memoria.
- Los métodos habituales devuelven arrays y siguen lanzando `RecurrenteException` en errores HTTP. Ambas vías propagan `Illuminate\Http\Client\ConnectionException` cuando falla la conexión. Un timeout al escribir deja el resultado incierto. Concilia antes de reintentar. [Errores de la API](https://docs.recurrente.com/guias-espanol/comenzar/errores)

## Recorrer una colección

```php
$filters = ['customer_id' => $customerId, 'limit' => 25];
foreach ($client->cursor('/payment_methods', $filters) as $method) {
    // Procesa cada método del cliente.
}
```

El generador pide páginas al consumirlas, envía `X-List-Format: envelope` y conserva los filtros. Usa `limit` entre 1 y 100. Avanza con el último ID de cada página y termina en `has_more: false`. Para reanudar, pasa `starting_after`. Para ir hacia registros más recientes, pasa `ending_before`. En esa dirección usa el primer ID y conserva el orden descendente dentro de cada página. Guarda el cursor después de procesar la página completa si necesitas reanudar en sentido inverso.

Omite `page` y usa como máximo un cursor. Un sobre mal formado o un cursor que se repite lanza `UnexpectedValueException`. Los métodos `list()` siguen devolviendo una sola respuesta en el formato habitual, incluso donde `limit` ya significaba tamaño de página. [Paginación](https://docs.recurrente.com/guias-espanol/comenzar/paginacion)

## Guardar y cobrar un método

1. Crea un checkout de configuración con un cliente de tu cuenta y una clave guardada para el intento.
2. Redirige al comprador a `checkout_url`. Confirma `setup_intent.succeeded` mediante el [webhook verificado](webhooks.md) y correlaciónalo con tu checkout. También puedes consultar el checkout pagado desde el servidor. Guarda el identificador del método y el consentimiento para cargos posteriores. Mantén los datos de tarjeta fuera de tu aplicación.
3. Antes de cobrar, recupera el cliente desde tu usuario autenticado y calcula los ítems desde tu orden. Comprueba la pertenencia del token y envía también `customer_id` en el cargo.

```php
use Recurrente\Laravel\DataObjects\CheckoutData;

$checkout = $client->checkouts()->createWithIdempotencyKey(
    CheckoutData::make()->setupMode()->customerId($customerId),
    $setupAttemptKey,
);

return redirect($checkout['checkout_url']);
```

En otra petición, después de la confirmación y autorización del cargo, usa el ID del método obtenido con `$event->paymentMethodId()` o con `$checkoutPagado['payment_method']['id']`.

```php
$methods = $client->paymentMethods();
$method = $methods->getForCustomer($customerId, $paymentMethodId);

$charge = $client->oneTimePayments()->charge(
    paymentMethodId: $method['id'],
    items: [['name' => 'Servicio', 'amount_in_cents' => 1500, 'currency' => 'GTQ', 'quantity' => 1]],
    customerId: $customerId,
);
```

También están disponibles `list($customerId, $filters)`, `listForCustomer($customerId, $filters)` y `get($paymentMethodId)`. La consulta global alcanza los métodos de cualquier cliente de la cuenta. La consulta anidada devuelve 404 si el método pertenece a otro cliente. [Métodos guardados](https://docs.recurrente.com/guias-espanol/guias/guardar-y-reutilizar-metodos-de-pago)

**Evita el doble cobro.** Registra un intento único y bloquea envíos concurrentes en tu aplicación. Recurrente no documenta una garantía de idempotencia para esta operación. Si pierdes la respuesta, revisa los eventos y los intents antes de volver a cobrar. El ID de `one_time_payment` identifica el cargo. En Sandbox pudimos correlacionarlo con `payment.paymentable.id` en el intent. Usa el ID del intent para consultar o reembolsar y valida importe, moneda, cuenta y estado.

## Cargo o crédito de una suscripción

```php
$item = $client->oneTimePayments()->forSubscription(
    subscriptionId: $subscriptionId,
    amountInCents: -100,
    description: 'Crédito de Q1 en plan GTQ',
    mode: 'next_cycle',
);
```

`next_cycle` agrega un `invoice_item` pendiente en la moneda del plan y admite créditos. `now` solicita un cargo inmediato con el método de la suscripción. Debes elegir el modo. Puedes indicar `taxCategory` según la clasificación fiscal aplicable.

Para Apple Pay, el cargo independiente requiere autorización del comprador y un token vigente. En suscripciones, `now` está restringido y `next_cycle` depende de la autorización del plan. Un monto superior al autorizado puede requerir intervención del cliente. [Cobro directo y reglas de Apple Pay](https://docs.recurrente.com/referencia-api/api-reference/one-time-payments/create-one-time-payment)

## Terminal

```php
$sessions = $client->terminalSessions();
$command = $sessions->create([
    'terminal_id' => $terminalId,
    'external_id' => $attemptId,
    'currency' => 'GTQ',
    'amount_in_cents' => 2500,
    'delivery_mode' => 'standby',
    'print_receipt' => false,
]);
$state = $sessions->get($command['id']);
```

Guarda `external_id` por intento y cuenta antes de enviar. Reutilízalo al recuperar el mismo intento. En `standby` el dispositivo debe estar disponible. Para NFC en el mismo Android usa `app_link`, envía `return_url` y abre el `app_url` devuelto. Confirma el resultado desde el servidor con el comando, el checkout y los eventos firmados.

Si el operador pide cancelar, llama a `$sessions->cancel($command['id'])`. Un `202` con `cancel_requested` puede acabar incluso en `consumed`. Vuelve a consultar con espera y límite hasta `final: true`. Si se agota el plazo, conserva el intento para conciliación. Revisa el estado final antes de crear otra venta. [Sesiones de Terminal](https://docs.recurrente.com/guias-espanol/guias/terminal-sessions) · [Cancelación](https://docs.recurrente.com/referencia-api/api-reference/terminal-session-commands/cancel-terminal-session-command)

Para una venta pagada en esa terminal, `terminalPrintCommands()->create(['terminal_id' => $terminalId, 'checkout_id' => $checkoutId, 'copy' => 'merchant', 'external_id' => $printAttemptId])` solicita una copia. Usa `duplicate: true` en reimpresiones. `terminalPrintCommands()->get($printId)` confirma la solicitud, sin garantía de salida del papel. [Impresión](https://docs.recurrente.com/referencia-api/api-reference/terminal-print-commands/create-terminal-print-command)

Solo al autorizar el cierre, llama a `$client->terminalBatchCloses()->create($terminalId, $batchAttemptKey)`. Conserva la misma clave para el mismo cierre. En equipos compartidos el cierre afecta el lote físico de los comercios participantes. Los totales corresponden al comercio seleccionado y la liquidación es independiente. [Cierre de lote](https://docs.recurrente.com/referencia-api/api-reference/terminal-batch-closes/close-terminal-batch)

El POS físico requiere LIVE. En esta fase se probaron los contratos HTTP con respuestas simuladas. La operación en hardware queda pendiente de validación con un comercio habilitado.
