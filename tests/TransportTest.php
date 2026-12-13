<?php

namespace Recurrente\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Recurrente\Laravel\Exceptions\RecurrenteException;
use Recurrente\Laravel\RecurrenteClient;
use UnexpectedValueException;

class TransportTest extends TestCase
{
    public function test_detailed_keeps_status_headers_json_and_account(): void
    {
        Http::fake(['*' => Http::response(['status' => 'pending'], 202, ['Idempotency-Replayed' => 'true'])]);

        $response = (new RecurrenteClient('test'))->forAccount('ac_1')->detailed(
            'POST', '/refunds', ['intent_id' => 'in_1'], ['Idempotency-Key' => 'refund-1']
        );

        $this->assertSame(202, $response->status());
        $this->assertSame('pending', $response->json('status'));
        $this->assertSame('true', $response->header('idempotency-replayed'));
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-ACCOUNT-ID', 'ac_1')
            && $r->hasHeader('Idempotency-Key', 'refund-1') && $r->data() === ['intent_id' => 'in_1']);
    }

    public function test_binary_is_opt_in_and_accept_replaces_json(): void
    {
        $pdf = "%PDF-1.4\x00\xff";
        Http::fake(['*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf'])]);
        $client = new RecurrenteClient('test');

        $response = $client->detailed('get', '/download', ['id' => 'abc'], ['Accept' => 'application/pdf']);
        $this->assertSame($pdf, $response->body());
        $this->assertSame([], $client->get('/download'));
        Http::assertSent(fn (Request $r) => $r->header('Accept') === ['application/pdf']
            && str_ends_with($r->url(), '/download?id=abc'));
    }

    public function test_detailed_exposes_rate_limit_and_legacy_keeps_exception_body_without_retry(): void
    {
        $error = ['code' => 'rate_limited', 'message' => 'slow down', 'errors' => ['amount' => ['invalid']]];
        Http::fake(['*' => Http::response($error, 429, ['Retry-After' => '15'])]);
        $client = new RecurrenteClient('test');
        $r = $client->detailed('GET', '/products');
        $this->assertSame(429, $r->status());
        $this->assertSame('15', $r->header('Retry-After'));
        $this->assertSame($error, $r->json());
        try {
            $client->products()->list();
            $this->fail('Faltó la excepción HTTP.');
        } catch (RecurrenteException $e) {
            $this->assertSame(429, $e->getCode());
            $this->assertSame('slow down', $e->getMessage());
            $this->assertSame($error, $e->response);
        }
        Http::assertSentCount(2);
    }

    public function test_raw_error_and_legacy_non_json_exception(): void
    {
        Http::fake(['*' => Http::response('unavailable', 503)]);
        $client = new RecurrenteClient('test');
        $this->assertSame('unavailable', $client->detailed('DELETE', '/resource')->body());
        $this->expectException(RecurrenteException::class);
        $this->expectExceptionCode(503);
        $client->delete('/resource');
    }

    public function test_timeouts_propagate_once_per_call(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('timeout');
        });
        $client = new RecurrenteClient('test');
        foreach ([fn () => $client->post('/x'), fn () => $client->detailed('post', '/x')] as $call) {
            try {
                $call();
                $this->fail('Faltó el timeout.');
            } catch (ConnectionException $e) {
                $this->assertSame('timeout', $e->getMessage());
            }
        }
        $this->assertSame(2, $calls);
    }

    public function test_legacy_list_shape_and_headers_stay_unchanged(): void
    {
        $body = ['customers' => [['id' => 'cus_1']]];
        Http::fake(['*' => Http::response($body)]);
        $this->assertSame($body, (new RecurrenteClient('test'))->customers()->list(['page' => 2]));
        Http::assertSent(fn (Request $r) => ! $r->hasHeader('X-List-Format') && str_ends_with($r->url(), '/customers?page=2'));
    }

    public function test_cursor_is_lazy_and_preserves_context_and_filters_without_following_links(): void
    {
        Http::fakeSequence()
            ->push(['data' => [['id' => 'a'], ['id' => 'b']], 'has_more' => true], 200, ['Link' => '<https://other.test>; rel="next"'])
            ->push(['data' => [['id' => 'c']], 'has_more' => false]);
        $cursor = (new RecurrenteClient('test'))->forAccount('ac_1')->cursor('/payment_methods', [
            'limit' => 2, 'customer_id' => 'cus_1',
        ]);
        Http::assertNothingSent();
        $this->assertSame(['id' => 'a'], $cursor->current());
        Http::assertSentCount(1);
        $this->assertSame(['a', 'b', 'c'], array_column(iterator_to_array($cursor), 'id'));
        Http::assertSentCount(2);
        foreach (Http::recorded() as $i => [$r]) {
            $this->assertTrue($r->hasHeader('X-ACCOUNT-ID', 'ac_1'));
            $this->assertTrue($r->hasHeader('X-List-Format', 'envelope'));
            $this->assertSame('https://app.recurrente.com/api/payment_methods?limit=2&customer_id=cus_1'
                .($i === 1 ? '&starting_after=b' : ''), $r->url());
        }
    }

    public function test_backward_cursor_uses_first_id_and_stops_at_has_more_false(): void
    {
        Http::fakeSequence()
            ->push(['data' => [['id' => 'b'], ['id' => 'c']], 'has_more' => true])
            ->push(['data' => [['id' => 'a']], 'has_more' => false]);
        $rows = (new RecurrenteClient('test'))->cursor('/products', ['ending_before' => 'd']);
        $this->assertSame(['b', 'c', 'a'], array_column(iterator_to_array($rows), 'id'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/products?ending_before=b'));
    }

    public static function invalidPages(): array
    {
        return [
            'missing envelope' => [[['id' => 'a']]],
            'empty with more' => [['data' => [], 'has_more' => true]],
            'missing id' => [['data' => [['name' => 'x']], 'has_more' => true]],
            'repeated cursor' => [['data' => [['id' => 'a']], 'has_more' => true]],
            'malformed row' => [['data' => ['invalid'], 'has_more' => false]],
        ];
    }

    #[DataProvider('invalidPages')]
    public function test_cursor_stops_on_invalid_pages(array $page): void
    {
        Http::fakeSequence()->push($page);
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array((new RecurrenteClient('test'))->cursor('/customers', ['starting_after' => 'a']));
    }

    public function test_conflicting_pagination_is_rejected_before_request(): void
    {
        Http::fake();
        foreach ([['page' => 1], ['starting_after' => 'a', 'ending_before' => 'b'], ['ending_before' => []]] as $filters) {
            try {
                iterator_to_array((new RecurrenteClient('test'))->cursor('/products', $filters));
                $this->fail('La combinación debe rechazarse.');
            } catch (InvalidArgumentException) {
                Http::assertNothingSent();
            }
        }
    }
}
