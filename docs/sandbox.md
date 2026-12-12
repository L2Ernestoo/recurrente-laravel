# Reproducir las pruebas en Sandbox

Usa una cuenta de prueba aislada, datos ficticios y una llave TEST con los permisos necesarios. Los eventos llegan a los endpoints configurados en ese Sandbox. Aísla también los consumidores y las colas de tu aplicación. Los ejemplos requieren la versión 1.3.0 en preparación.

```php
use Recurrente\Laravel\Facades\Recurrente;

$client = Recurrente::forAccount(null);
$context = $client->test();
if (($context['environment'] ?? null) !== 'sandbox' || empty($context['sandbox_id'])) {
    throw new RuntimeException('Se requiere un Sandbox identificado.');
}
```

Comprueba que `sandbox_id` corresponde al ambiente esperado. El SDK deja la selección del ambiente a la llave. Nunca registres las llaves ni las respuestas que contienen secretos. [Guía oficial de Sandboxes y Test Clocks](https://docs.recurrente.com/guias-espanol/guias/sandboxes-y-test-clocks)

## Firma y reintento de entrega

Genera un UID único para tu endpoint temporal y guárdalo antes del alta. Usa una URL HTTPS pública bajo tu control.

```php
$endpoints = $client->webhookEndpoints();
$endpoint = $endpoints->createWithUid($url, $uid, 'QA del SDK');
$byUid = $endpoints->get($uid);
$byId = $endpoints->get($endpoint['id']);
```

El GET por ID o UID devuelve `signingSecret` con permiso de escritura. Si se pierde la respuesta del alta, consulta el UID y verifica la URL antes de adoptar el secreto. Un UID duplicado puede rechazarse. Mantén el secreto en el servidor y selecciona el de la cuenta, ambiente y ruta que configuraste. Evita devolverlo al navegador, registrarlo o elegirlo según datos sin verificar del evento. [Consulta de endpoint](https://docs.recurrente.com/referencia-api/api-reference/webhook-endpoints/get-webhook-endpoint)

Configura la [verificación de firma y aceptación duradera](webhooks.md) antes de emitir el evento.

```php
$fixture = $client->testHelpers()->webhookEvent('dispute.create', [
    'status' => 'needs_response',
    'integration_case' => $uid,
]);
```

El evento de prueba crea una actividad y genera entregas sin crear una disputa. En el receptor temporal, simula una vez un fallo con HTTP 503 antes de aceptar la entrega. Verifica que el reintento esté firmado, conserve `svix-id` y genere una sola acción. Al final elimina solo el endpoint de esta prueba con `$endpoints->delete($endpoint['id'])`.

## Suscripción, renovación y recuperación

```php
$clocks = $client->testClocks();
$clock = $clocks->create('QA mensual', now()->utc()->toIso8601String());
$customer = $client->customers()->createCustomer([
    'email' => $uniqueTestEmail,
    'full_name' => 'Cliente Sandbox',
    'test_clock_id' => $clock['id'],
]);
$product = $client->products()->createRecurring('Plan QA', 2500, 'GTQ');
$checkout = $client->checkouts()->createWithIdempotencyKey([
    'customer_id' => $customer['id'],
    'items' => [['price_id' => $product['prices'][0]['id'], 'quantity' => 1]],
    'metadata' => ['scenario' => $uniqueScenario],
], $checkoutAttemptKey);
```

Abre `checkout_url` en TEST y usa la [tarjeta de prueba oficial](https://docs.recurrente.com/guias-espanol/comenzar/primer-pago-de-prueba). Confirma el checkout `paid`, el intent `succeeded` y el evento `subscription.create`. Recupera el ID de suscripción de ese evento o de la consulta del intent. Verifica el escenario, cliente y reloj antes de avanzar.

```php
$subscription = $client->subscriptions()->get($subscriptionId);
if ($subscription['test_clock_id'] !== $clock['id'] || $subscription['status'] !== 'active') {
    throw new RuntimeException('La suscripción no corresponde al escenario activo.');
}

$advance = $clocks->advance($clock['id'], $subscription['current_period_end']);
```

1. El avance se acepta con HTTP 202. Consulta `$clocks->get($clock['id'])` con espera y plazo máximo. Al pasar de `advancing` a `ready`, vuelve a consultar la suscripción y confirma un nuevo intent y el período actualizado. Si queda en `failed`, revisa `last_error` y concilia lo ya procesado.
2. Para probar un rechazo, avanza al **nuevo** fin del período con `nextChargeOutcome: 'decline'`. Espera `ready` y comprueba `past_due`, `payment_retries` y `next_payment_attempt_at`.
3. Avanza a `next_payment_attempt_at` sin especificar resultado. Comprueba la recuperación a `active`, el contador y el evento de pago.
4. Puedes listar relojes con `$clocks->list()` y eliminar uno vacío con `$clocks->delete($id)`. Elimina los recursos temporales que lo permitan y cancela únicamente tus suscripciones de prueba. Recurrente rechaza con 422 eliminar un reloj con suscripciones, incluso canceladas. El historial queda en Sandbox.

## Akisí

Crea un checkout con un ítem de Q5 y `payment_method_types: ["akisi"]`. Genera la referencia desde el checkout de prueba y recupérala en `latest_intent.data.reference`.

```php
$helpers = $client->testHelpers();
$lookup = $helpers->akisiLookup($reference);
if (($lookup['code'] ?? null) !== '00') {
    throw new RuntimeException('Referencia no disponible.');
}

$payment = $helpers->akisiTransaction([
    'keys' => ['id01' => $reference],
    'afi_code' => 'test',
    'afi_transaction_code' => '02',
    'payment_information' => [
        'transaction_id' => $reference,
        'other_information' => $providerPaymentId,
        'payment' => 5.00,
        'fee' => 5.00,
    ],
]);
```

Usa quetzales en `payment`. Verifica `status_code` en la transacción. Un HTTP 200 con `09` indica error de negocio. Para reversar, envía `03` con la misma referencia y monto, y el identificador original de `other_information` como `transaction_id`. Concilia `akisi_intent.canceled` y el reembolso. El checkout de prueba seguía en `paid` inmediatamente después de una reversa aceptada.

## Verificación previa a 1.3.0

| Recorrido | Resultado observado |
|---|---|
| Sandbox del 12 de diciembre de 2026 | Checkout idempotente con encabezado de repetición, tres páginas filtradas y consultas por cursor de métodos y endpoints |
| Webhook temporal | Secreto coincidente por ID y UID, firma válida, mismo ID de entrega ante 503 y posterior 204 |
| Tokenización y cargo directo | Q0, pertenencia al cliente, cargo de Q15, intent conciliado y reembolso completo exitoso |
| Reloj de suscripción | Q25 iniciales, Q24 al renovar con crédito de Q1, rechazo simulado y recuperación |
| Akisí | Consulta, pago de Q5, reversa y eventos de cancelación y reembolso |
| Pruebas HTTP locales | Terminal, impresión, lote, descargas binarias, límites de tasa, errores y timeouts |

Las pruebas de Terminal cubren el contrato con respuestas simuladas. No se operó un POS físico ni se usaron fondos reales.
