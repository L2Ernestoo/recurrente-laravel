<?php

namespace Recurrente\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Recurrente\Laravel\DataObjects\CheckoutData;
use Recurrente\Laravel\DataObjects\CheckoutUpdateData;
use Recurrente\Laravel\RecurrenteClient;

class ResourcesTest extends TestCase
{
    protected RecurrenteClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response(['id' => 'x'])]);
        $this->client = new RecurrenteClient('sk_test_abc');
    }

    protected function assertRequest(string $method, string $path, ?array $body = null): void
    {
        Http::assertSent(function (Request $r) use ($method, $path, $body) {
            return $r->method() === $method
                && $r->url() === 'https://app.recurrente.com/api'.$path
                && ($body === null || $r->data() === $body);
        });
    }

    public function test_customers(): void
    {
        $this->client->customers()->createCustomer(['email' => 'a@b.c']);
        $this->assertRequest('POST', '/customers', ['email' => 'a@b.c']);

        $this->client->customers()->get('cus_1');
        $this->assertRequest('GET', '/customers/cus_1');

        // IDs de usuario devueltos por el create() de la 1.0 siguen yendo a /users.
        $this->client->customers()->get('us_1');
        $this->assertRequest('GET', '/users/us_1');

        $this->client->customers()->update('cus_1', ['phone' => '1']);
        $this->assertRequest('PUT', '/customers/cus_1', ['phone' => '1']);

        $this->client->customers()->create(['email' => 'a@b.c']);
        $this->assertRequest('POST', '/users', ['email' => 'a@b.c']);

        $this->client->users()->create(['email' => 'u@b.c']);
        $this->assertRequest('POST', '/users', ['email' => 'u@b.c']);
    }

    public function test_products(): void
    {
        $this->client->products()->list(['page' => 2]);
        $this->assertRequest('GET', '/products?page=2');

        $this->client->products()->update('prod_1', ['name' => 'Pro']);
        $this->assertRequest('PUT', '/products/prod_1', ['product' => ['name' => 'Pro']]);

        $this->client->products()->update('prod_2', ['product' => ['name' => 'Pro']]);
        $this->assertRequest('PUT', '/products/prod_2', ['product' => ['name' => 'Pro']]);
    }

    public function test_subscriptions(): void
    {
        $this->client->subscriptions()->update('su_1', ['price_id' => 'p']);
        $this->assertRequest('PUT', '/subscriptions/su_1', ['price_id' => 'p']);

        $this->client->subscriptions()->previewProration('su_1', ['price_id' => 'p']);
        $this->assertRequest('POST', '/subscriptions/su_1/proration_preview');

        $this->client->subscriptions()->cancel('su_1');
        $this->assertRequest('DELETE', '/subscriptions/su_1');

        $this->client->subscriptions()->invoiceItems('su_1');
        $this->assertRequest('GET', '/subscriptions/su_1/invoice_items');

        $this->client->subscriptions()->cancelInvoiceItem('su_1', 'ii_1', 'key-1');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
            && str_ends_with($r->url(), '/subscriptions/su_1/invoice_items/ii_1')
            && $r->hasHeader('Idempotency-Key', 'key-1'));
    }

    public function test_subscription_writes_accept_idempotency_and_keep_a_body_optional_for_cancel(): void
    {
        $subscriptions = $this->client->forAccount('ac_connected')->subscriptions();
        $update = ['act' => 'unpause'];
        $cancellation = ['cancellation_details' => ['feedback' => 'unused']];

        $subscriptions->updateWithIdempotencyKey('su_1', $update, 'unpause-9');
        $subscriptions->cancelWithOptions('su_1', $cancellation, 'cancel-9');
        $subscriptions->cancelWithOptions('su_1', idempotencyKey: 'cancel-without-body-9');
        $subscriptions->cancel('su_1');

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/subscriptions/su_1')
            && $request->data() === $update
            && $request->hasHeader('X-ACCOUNT-ID', 'ac_connected')
            && $request->hasHeader('Idempotency-Key', 'unpause-9'));
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/subscriptions/su_1')
            && $request->data() === $cancellation
            && $request->hasHeader('X-ACCOUNT-ID', 'ac_connected')
            && $request->hasHeader('Idempotency-Key', 'cancel-9'));
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->body() === ''
            && $request->hasHeader('Idempotency-Key', 'cancel-without-body-9'));
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->body() === ''
            && ! $request->hasHeader('Idempotency-Key'));
    }

    public function test_checkout_retry_sends_the_same_key_and_body_without_changing_legacy_create(): void
    {
        $checkout = $this->client->forAccount('ac_connected')->checkouts();
        $data = CheckoutData::make()->withPrice('price_1', 2);

        $checkout->createWithIdempotencyKey($data, 'checkout-ord-7');
        $checkout->createWithIdempotencyKey($data->toArray(), 'checkout-ord-7');
        $checkout->create($data);

        $requests = Http::recorded()->pluck(0);
        $this->assertCount(3, $requests);
        $this->assertSame($requests[0]->body(), $requests[1]->body());
        $this->assertSame($requests[0]->body(), $requests[2]->body());
        foreach ([$requests[0], $requests[1]] as $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://app.recurrente.com/api/checkouts', $request->url());
            $this->assertTrue($request->hasHeader('Idempotency-Key', 'checkout-ord-7'));
            $this->assertTrue($request->hasHeader('X-ACCOUNT-ID', 'ac_connected'));
        }
        $this->assertFalse($requests[2]->hasHeader('Idempotency-Key'));
    }

    public function test_checkout_patch_serializes_sparse_changes_and_empty_maps_as_json_objects(): void
    {
        $data = CheckoutUpdateData::make()
            ->addItem('price_1', 2)
            ->addItem('price_1', 3, ['slot' => 'segunda-fila'])
            ->updateItem('it_1', metadata: [])
            ->removeItem('it_2')
            ->updateItem('it_3', quantity: 4)
            ->metadata([]);

        $this->client->checkouts()->update('ch_1', $data->toArray(), 'patch-9');

        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/checkouts/ch_1')
            && $request->hasHeader('Idempotency-Key', 'patch-9'));

        [$request] = Http::recorded()->first();
        $this->assertSame(['items' => [
            ['price_id' => 'price_1', 'quantity' => 2],
            ['price_id' => 'price_1', 'quantity' => 3, 'metadata' => ['slot' => 'segunda-fila']],
            ['id' => 'it_1', 'metadata' => []],
            ['id' => 'it_2', 'deleted' => true],
            ['id' => 'it_3', 'quantity' => 4],
        ], 'metadata' => []], json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR));

        $json = json_decode($request->body(), flags: JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $json->metadata);
        $this->assertInstanceOf(\stdClass::class, $json->items[2]->metadata);
    }

    public function test_checkout_patch_preserves_explicit_empty_metadata_for_existing_callers(): void
    {
        $legacy = CheckoutData::make()->metadata([]);
        $this->assertSame([], $legacy->toArray());

        $this->client->checkouts()->update('ch_legacy', $legacy);
        $this->client->checkouts()->update('ch_raw', ['items' => [['id' => 'it_1', 'metadata' => []]]]);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/checkouts/ch_legacy')
            && $request->body() === '{"metadata":{}}');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/checkouts/ch_raw')
            && $request->body() === '{"items":[{"id":"it_1","metadata":{}}]}');
    }

    public function test_refunds(): void
    {
        $this->client->refunds()->create('in_1', idempotencyKey: 'refund-9');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/refunds')
            && $r->data() === ['intent_id' => 'in_1']
            && $r->hasHeader('Idempotency-Key', 'refund-9'));

        $this->client->refunds()->create('pa_1', amountInCents: 500, refundApplicationFee: true);
        $this->assertRequest('POST', '/refunds', [
            'payment_intent_id'      => 'pa_1',
            'amount_in_cents'        => 500,
            'refund_application_fee' => true,
        ]);

        $this->client->refunds()->void('rf_1');
        $this->assertRequest('POST', '/refunds/rf_1/void');

        $this->client->refunds()->get('rf_1');
        $this->assertRequest('GET', '/refunds/rf_1');
    }

    public function test_intents_coupons_webhook_endpoints_and_checkout_update(): void
    {
        $this->client->intents()->get('in_1');
        $this->assertRequest('GET', '/intents/in_1');

        $this->client->coupons()->create(['code' => 'X']);
        $this->assertRequest('POST', '/coupons', ['coupon' => ['code' => 'X']]);

        $this->client->coupons()->delete('co_1');
        $this->assertRequest('DELETE', '/coupons/co_1');

        $this->client->webhookEndpoints()->create('https://app.test/hook');
        $this->assertRequest('POST', '/webhook_endpoints', ['url' => 'https://app.test/hook']);

        $this->client->checkouts()->update('ch_1', ['metadata' => ['a' => 1]]);
        $this->assertRequest('PATCH', '/checkouts/ch_1', ['metadata' => ['a' => 1]]);
    }
}
