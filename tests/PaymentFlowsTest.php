<?php

namespace Recurrente\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Recurrente\Laravel\Exceptions\RecurrenteException;
use Recurrente\Laravel\Facades\Recurrente;
use Recurrente\Laravel\RecurrenteClient;

class PaymentFlowsTest extends TestCase
{
    public function test_saved_methods_keep_customer_and_account_scopes(): void
    {
        Http::fake(['*' => Http::response([])]);
        config(['recurrente.secret_key' => 'test']);
        $methods = Recurrente::forAccount('ac_child')->paymentMethods();
        $methods->list('cus_1', ['customer_id' => 'cus_wrong', 'limit' => 2]);
        $methods->listForCustomer('cus_1', ['type' => 'card']);
        $methods->get('pm_1');
        $methods->getForCustomer('cus_1', 'pm_1');

        $paths = [
            '/payment_methods?customer_id=cus_1&limit=2',
            '/customers/cus_1/payment_methods?type=card',
            '/payment_methods/pm_1',
            '/customers/cus_1/payment_methods/pm_1',
        ];
        Http::assertSentCount(count($paths));
        foreach (Http::recorded() as $i => [$request]) {
            $this->assertSame('GET', $request->method());
            $this->assertSame('https://app.recurrente.com/api'.$paths[$i], $request->url());
            $this->assertTrue($request->hasHeader('X-ACCOUNT-ID', 'ac_child'));
        }
    }

    public function test_direct_charge_and_subscription_credit_are_distinct_requests(): void
    {
        Http::fakeSequence()->push(['object' => 'one_time_payment'])->push(['object' => 'invoice_item']);
        $payments = (new RecurrenteClient('test'))->forAccount('ac_child')->oneTimePayments();
        $items = [['amount_in_cents' => 500, 'name' => 'Servicio', 'currency' => 'GTQ']];
        $this->assertSame('one_time_payment', $payments->charge('pm_1', $items, 'cus_1')['object']);
        $this->assertSame('invoice_item', $payments->forSubscription('sub_1', -100, 'Crédito', 'next_cycle')['object']);

        $payloads = [
            ['payment_method_id' => 'pm_1', 'items' => $items, 'customer_id' => 'cus_1'],
            ['subscription_id' => 'sub_1', 'amount_in_cents' => -100, 'description' => 'Crédito', 'mode' => 'next_cycle'],
        ];
        foreach (Http::recorded() as $i => [$request]) {
            $this->assertTrue($request->hasHeader('X-ACCOUNT-ID', 'ac_child'));
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://app.recurrente.com/api/one_time_payments', $request->url());
            $this->assertSame($payloads[$i], $request->data());
        }
    }

    public function test_invalid_writes_are_rejected_locally(): void
    {
        Http::fake();
        $client = new RecurrenteClient('test');
        foreach ([
            fn () => $client->oneTimePayments()->forSubscription('sub', -1, 'Crédito', 'now'),
            fn () => $client->oneTimePayments()->forSubscription('sub', 100, 'Servicio', 'typo'),
            fn () => $client->terminalSessions()->create(['external_id' => ' ']),
            fn () => $client->terminalBatchCloses()->create('term_1', ''),
            fn () => $client->webhookEndpoints()->createWithUid('https://example.test/hook', ''),
        ] as $write) {
            try {
                $write();
                $this->fail('Se esperaba un rechazo local.');
            } catch (InvalidArgumentException) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_webhook_endpoint_registration_and_get_by_id_or_uid(): void
    {
        $url = 'https://example.test/hooks';
        $endpoint = ['id' => 'ep_1', 'uid' => 'billing', 'signingSecret' => 'fixture'];
        Http::fakeSequence()->push([])->push($endpoint, 201)->push($endpoint)->push($endpoint)->push([], 403);
        $hooks = (new RecurrenteClient('test'))->webhookEndpoints();
        $hooks->create(url: $url, description: 'Legacy');
        $this->assertSame($endpoint, $hooks->createWithUid($url, 'billing', metadata: ['app' => 'shop']));
        $this->assertSame($endpoint, $hooks->get('billing'));
        $this->assertSame($endpoint, $hooks->get('ep_1'));
        $requests = Http::recorded();
        $this->assertSame(['url' => $url, 'description' => 'Legacy'], $requests[0][0]->data());
        $this->assertSame(['url' => $url, 'uid' => 'billing', 'metadata' => ['app' => 'shop']], $requests[1][0]->data());
        $this->assertStringEndsWith('/webhook_endpoints/billing', $requests[2][0]->url());
        $this->assertStringEndsWith('/webhook_endpoints/ep_1', $requests[3][0]->url());
        $this->expectException(RecurrenteException::class);
        $this->expectExceptionCode(403);
        $hooks->get('read_only');
    }

    public function test_clock_advances_asynchronously_and_preserves_failure(): void
    {
        Http::fakeSequence()->push(['id' => 'clock_1'], 201)->push([['id' => 'clock_1']])
            ->push(['status' => 'advancing'], 202)->push(['status' => 'failed', 'last_error' => 'invalid'])
            ->push(['status' => 'deleted']);
        $clocks = (new RecurrenteClient('test'))->testClocks();
        $from = '2026-01-01T00:00:00Z';
        $to = '2026-02-01T00:00:00Z';
        $id = $clocks->create('QA', $from)['id'];
        $this->assertSame($id, $clocks->list()[0]['id']);
        $this->assertSame('advancing', $clocks->advance($id, $to, 'decline')['status']);
        $this->assertSame('invalid', $clocks->get($id)['last_error']);
        $this->assertSame('deleted', $clocks->delete($id)['status']);
        Http::assertSent(fn (Request $r) => $r->data() === ['name' => 'QA', 'frozen_at' => $from]
            && str_ends_with($r->url(), '/test_clocks'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/test_clocks/clock_1/advance')
            && $r->method() === 'POST' && $r->data() === ['frozen_at' => $to, 'next_charge_outcome' => 'decline']);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/test_clocks/clock_1'));
    }

    public function test_fixture_and_akisi_preserve_json_object_leading_zeroes_and_business_error(): void
    {
        Http::fakeSequence()->push([], 201)->push(['code' => '00'])->push(['status_code' => '09']);
        $helpers = (new RecurrenteClient('test'))->testHelpers();
        $helpers->webhookEvent('dispute.create');
        $this->assertSame('00', $helpers->akisiLookup('001234567890')['code']);
        $payload = ['afi_transaction_code' => '02', 'payment_information' => ['payment' => 5]];
        $this->assertSame('09', $helpers->akisiTransaction($payload)['status_code']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/test_helpers/webhook_events')
            && str_contains($r->body(), '"data":{}'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/test_helpers/akisi/estandarizacion/consulta')
            && $r['keys']['id01'] === '001234567890' && $r['afi_transaction_code'] === '01');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/test_helpers/akisi/estandarizacion/transaccion')
            && $r->data() === $payload);
    }

    public function test_terminal_cancellation_can_still_end_in_a_sale(): void
    {
        Http::fakeSequence()->push(['id' => 'cmd', 'status' => 'pending', 'final' => false], 201)
            ->push(['status' => 'cancel_requested', 'final' => false], 202)
            ->push(['status' => 'consumed', 'final' => true]);
        $sessions = (new RecurrenteClient('test'))->forAccount('ac_1')->terminalSessions();
        $data = ['terminal_id' => 'term', 'external_id' => 'order-1', 'currency' => 'GTQ',
            'amount_in_cents' => 500, 'print_receipt' => false];
        $id = $sessions->create($data)['id'];
        $this->assertSame(['status' => 'cancel_requested', 'final' => false], $sessions->cancel($id));
        $this->assertSame(['status' => 'consumed', 'final' => true], $sessions->get($id));
        Http::assertSentCount(3);
        foreach (Http::recorded() as $i => [$request]) {
            $this->assertSame(['POST', 'DELETE', 'GET'][$i], $request->method());
            $this->assertStringEndsWith('/terminal_session_commands'.($i ? '/cmd' : ''), $request->url());
            $this->assertTrue($request->hasHeader('X-ACCOUNT-ID', 'ac_1'));
        }
        $this->assertSame($data, Http::recorded()[0][0]->data());
    }

    public function test_terminal_print_and_batch_closure_are_independent(): void
    {
        $print = ['terminal_id' => 'term', 'checkout_id' => 'ch', 'duplicate' => true, 'copy' => 'merchant'];
        Http::fakeSequence()->push(['id' => 'print'])->push($print)->push(['status' => 'closed']);
        $client = (new RecurrenteClient('test'))->forAccount('ac_1');
        $commands = $client->terminalPrintCommands();
        $this->assertSame($print, $commands->get($commands->create($print)['id']));
        $this->assertSame('closed', $client->terminalBatchCloses()->create('term', 'batch-1')['status']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/terminal_print_commands')
            && $r->data() === $print);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/terminal_print_commands/print'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/terminal_batch_closes')
            && $r->data() === ['terminal_id' => 'term'] && $r->hasHeader('Idempotency-Key', 'batch-1')
            && $r->hasHeader('X-ACCOUNT-ID', 'ac_1'));
    }
}
