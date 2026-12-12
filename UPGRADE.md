# Guía de actualización

## De 1.2.0 a 1.3.0 (en preparación)

La actualización es opcional para quienes usan 1.2.0. Conserva las firmas existentes, argumentos con nombre, alias, configuración y formatos de retorno. No requiere migraciones, cambios de namespace, publicación de configuración ni un nuevo endpoint de webhook.

1. Antes del despliegue, conserva el `composer.lock` anterior. Cuando se publique, prueba `composer require l2ernestoo/recurrente-laravel:^1.3` en una rama de la aplicación. Si extiendes el cliente o los recursos, revisa posibles colisiones con los nuevos nombres del [changelog](CHANGELOG.md).
2. Prueba los flujos existentes en staging. Mantén `list()` si tu código espera una página. Adopta `cursor()` para iterar objetos y `detailed()` solo donde manejes explícitamente estados HTTP, incluidos los errores.
3. Activa los nuevos [flujos de pago](docs/pagos.md) uno por uno después de [validarlos en Sandbox](docs/sandbox.md). El SDK no registra webhooks ni reintenta cobros automáticamente.
4. Para revertir, desactiva el código que usa la nueva API, restaura el código y el lock anteriores y ejecuta `composer install`. Concilia operaciones pendientes antes de reenviarlas. Revertir el SDK no revierte cargos ni modifica el estado en Recurrente.

## De 1.1.2 a 1.2.0

Las llamadas existentes a `create()`, `update()` y `cancel()` conservan sus
firmas. Puedes adoptar `createWithIdempotencyKey()`,
`updateWithIdempotencyKey()` y `cancelWithOptions()` operación por operación.
Guarda la clave con el intento original si la aplicación controla el reintento.

- **Webhooks con envoltorio.** Los accesores ahora leen `data` cuando el valor falta en el nivel superior. Los sobres de tokenización y los eventos que solo traen `data.event_type` pueden empezar a coincidir con un handler existente. Revisa los efectos del handler antes del despliegue. `fromRequest()` lee el JSON original, así que la metadata conserva espacios y cadenas vacías presentes en el cuerpo. `resourceId()` identifica el cuerpo y `activityId()` identifica el sobre cuando existe. Para deduplicar entregas Svix, usa `messageId` en vez del ID del recurso.
- **Entrega de webhooks.** Si usaste el ejemplo anterior que marcaba la entrega en caché antes de encolar el trabajo, migra al [ejemplo transaccional](docs/webhooks.md) o a un mecanismo duradero equivalente. El paquete deja la migración y la cola a cargo de la aplicación.
- **Cambios en checkouts.** Una `metadata` explícitamente vacía en `update()` ahora se envía como `{}`. Omite ese campo para que el PATCH no solicite un cambio de metadata. Para nuevas ediciones usa `CheckoutUpdateData::make()->toArray()`.
- **Sandbox.** Verifica que la llave TEST se creó en un Sandbox y que el secreto del webhook pertenece al endpoint de ese mismo ambiente. `Recurrente::test()` confirma el contexto efectivo.

Antes de actualizar los sitios activos, valida el flujo completo en Sandbox y despliega primero en una instancia de prueba. Conserva el registro de eventos ya procesados durante el cambio de consumidor.

## Cambio de nombre en Packagist

Si tu aplicación tiene `arrendales/recurrente-laravel` como dependencia directa,
cambia al nuevo paquete desde la raíz de tu aplicación.

```bash
composer remove arrendales/recurrente-laravel --no-update
composer require l2ernestoo/recurrente-laravel:^1.1
```

Puedes seguir usando los mismos imports de `Recurrente\Laravel`, las variables
`RECURRENTE_*` y la configuración publicada.

## De `dev-master` a 1.0 con el nombre anterior

Hasta la 1.0, el paquete solo existía en Packagist como `dev-master`. Con `dev-master`, cualquier `composer update` instala lo último que se suba a la rama, sin control de versiones. Cambia la restricción en tu `composer.json`:

```bash
composer require arrendales/recurrente-laravel:^1.0
```

`^1.0` instala cualquier 1.x (compatible) y nunca una 2.0.

## De 1.0 a 1.1

No requiere cambios. Recomendado:

1. **Webhooks de cobros.** Revisa qué formato recibe tu cuenta (ver README, "Formatos de evento"). Si es una cuenta nueva, `isPaymentCompleted()` no detecta `intent.succeeded`: usa `isIntentSucceeded()`.
2. **Suscripciones.** Si usabas `isSubscriptionCreated()` / `isSubscriptionCancelled()`, nunca se ejecutaban con eventos reales. Cámbialos por `isSubscriptionStarted()` / `isSubscriptionEnded()`, y revisa que ese código no duplique lo que ya haces al recibir el pago.
3. **Deduplicación.** Usa `$event->idempotencyKey()` (basado en `svix-id`) para no procesar dos veces el mismo webhook.
4. **Clientes.** Reemplaza `customers()->create()` por `customers()->createCustomer()`. Ojo: devuelve un cliente (`cus_...`) en vez de un usuario (`us_...`). Para checkouts usa `->customerId()` en lugar de `->userId()`.

## Planeado para 2.0 (incompatible)

- `customers()->create()` creará un cliente (`POST /customers`).
- Se eliminan `isSubscriptionCreated()` e `isSubscriptionCancelled()`.
- Los errores de red (`Illuminate\Http\Client\ConnectionException`) se envolverán en `RecurrenteException`.
- `CheckoutData` dejará de enviar los campos legacy de métodos de pago (`custom_payment_method_settings`, `card_payments_enabled`, `bank_transfer_payments_enabled`).
