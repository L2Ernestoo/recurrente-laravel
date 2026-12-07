<?php

namespace Recurrente\Laravel\Tests;

use Illuminate\Http\Request;
use Recurrente\Laravel\Webhooks\EventType;
use Recurrente\Laravel\Webhooks\WebhookEvent;
use Symfony\Component\HttpFoundation\InputBag;

class WebhookEventTest extends TestCase
{
    /** Payload real (abreviado) del formato unificado, según docs de Recurrente. */
    protected function unifiedPayload(): array
    {
        return [
            'type'            => 'payment',
            'event_type'      => 'intent.succeeded',
            'api_version'     => '2026-06-01',
            'id'              => 'in_id123',
            'legacy_id'       => 'pa_id123',
            'status'          => 'succeeded',
            'customer_id'     => 'cus_id123',
            'amount_in_cents' => 25000,
            'currency'        => 'GTQ',
            'product'         => ['id' => 'prod_id123'],
            'checkout'        => ['id' => 'ch_id123', 'status' => 'paid', 'metadata' => ['organization_id' => 5]],
            'payment'         => ['id' => 'pa_id123'],
            'subscription'    => ['id' => 'su_id123'],
        ];
    }

    public function test_parses_unified_intent_event(): void
    {
        $event = WebhookEvent::fromArray($this->unifiedPayload());

        $this->assertTrue($event->isIntentSucceeded());
        $this->assertTrue($event->is(EventType::INTENT_SUCCEEDED, EventType::INTENT_PAID));
        $this->assertSame('in_id123', $event->id);
        $this->assertSame('pa_id123', $event->paymentId());
        $this->assertSame('ch_id123', $event->checkoutId());
        $this->assertSame('cus_id123', $event->customerId());
        $this->assertSame('su_id123', $event->subscriptionId());
        $this->assertSame(25000, $event->amountInCents());
        $this->assertSame('GTQ', $event->currency());
        $this->assertSame('succeeded', $event->status());
        $this->assertSame(5, $event->metaValue('organization_id'));
    }

    public function test_payment_id_is_the_same_in_both_formats(): void
    {
        $unified = WebhookEvent::fromArray($this->unifiedPayload());
        $legacy  = WebhookEvent::fromArray(['event_type' => 'payment_intent.succeeded', 'id' => 'pa_id123']);

        $this->assertSame($unified->paymentId(), $legacy->paymentId());
    }

    public function test_wrapped_terminal_payload_exposes_the_order_and_payment_fields(): void
    {
        $payload = [
            'event' => 'payment_intent.succeeded',
            'data' => [
                'id' => 'pa_terminal',
                'status' => 'succeeded',
                'amount_in_cents' => 5000,
                'currency' => 'GTQ',
                'customer' => ['id' => 'cus_terminal'],
                'checkout' => ['id' => 'ch_terminal', 'metadata' => [
                    'external_id' => 'orden-8',
                    'terminal_id' => 'trm_terminal',
                ]],
            ],
        ];

        $event = WebhookEvent::fromArray($payload, 'msg_terminal');

        $this->assertTrue($event->isPaymentCompleted());
        $this->assertFalse($event->isIntentSucceeded());
        $this->assertSame('ch_terminal', $event->checkoutId());
        $this->assertSame('cus_terminal', $event->customerId());
        $this->assertSame('trm_terminal', $event->terminalId());
        $this->assertSame('orden-8', $event->externalId());
        $this->assertSame('orden-8', $event->metaValue('external_id'));
        $this->assertSame('pa_terminal', $event->paymentId());
        $this->assertSame(5000, $event->amountInCents());
        $this->assertSame('GTQ', $event->currency());
        $this->assertSame('succeeded', $event->status());
        $this->assertSame($payload, $event->raw);
    }

    public function test_tokenization_envelope_keeps_activity_resource_and_delivery_ids_separate(): void
    {
        $payload = [
            'eventType' => 'setup_intent.succeeded',
            'eventId' => 'act_setup',
            'account_id' => 'ac_connected',
            'data' => [
                'event_type' => 'setup_intent.succeeded',
                'id' => 'set_setup',
                'sandbox_id' => 'sbx_example',
                'checkout' => ['id' => 'ch_setup', 'payment_method' => ['id' => 'pay_m_setup']],
            ],
        ];

        $request = Request::create('/hook', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SVIX_ID' => 'msg_setup',
        ], content: json_encode($payload, JSON_THROW_ON_ERROR));

        $event = WebhookEvent::fromRequest($request);
        $this->assertTrue($event->is(EventType::SETUP_INTENT_SUCCEEDED));
        $this->assertSame('set_setup', $event->resourceId());
        $this->assertSame('act_setup', $event->activityId());
        $this->assertSame('msg_setup', $event->idempotencyKey());
        $this->assertSame('ch_setup', $event->checkoutId());
        $this->assertSame('pay_m_setup', $event->paymentMethodId());
        $this->assertSame('ac_connected', $event->accountId());
        $this->assertSame('sbx_example', $event->sandboxId());
        $this->assertNull($event->intentId());

        unset($payload['eventType']);
        $this->assertSame(EventType::SETUP_INTENT_SUCCEEDED, WebhookEvent::fromArray($payload)->type);
        unset($payload['data']['event_type']);
        $payload['eventType'] = 'setup_intent.succeeded';
        $this->assertSame(EventType::SETUP_INTENT_SUCCEEDED, WebhookEvent::fromArray($payload)->type);
    }

    public function test_two_formats_correlate_the_payment_without_merging_delivery_ids(): void
    {
        $unified = WebhookEvent::fromArray([
            ...$this->unifiedPayload(),
            'type' => 'bank_transfer',
            'legacy_id' => 'bti_previous',
            'bulk_charge' => ['id' => 'bc_batch'],
        ], 'msg_unified');
        $legacy = WebhookEvent::fromArray([
            'event_type' => 'bank_transfer_intent.succeeded',
            'id' => 'bti_previous',
        ], 'msg_legacy');

        $this->assertSame('in_id123', $unified->intentId());
        $this->assertNull($legacy->intentId());
        $this->assertSame('bc_batch', $unified->bulkChargeId());
        $this->assertSame($unified->paymentId(), $legacy->paymentId());
        $this->assertNotSame($unified->idempotencyKey(), $legacy->idempotencyKey());
    }

    public function test_subscription_events(): void
    {
        $created = WebhookEvent::fromArray(['event_type' => 'subscription.create', 'id' => 'su_1']);
        $ended   = WebhookEvent::fromArray(['event_type' => 'subscription.cancel', 'id' => 'su_1']);

        $this->assertTrue($created->isSubscriptionStarted());
        $this->assertTrue($ended->isSubscriptionEnded());
        $this->assertSame('su_1', $ended->subscriptionId());
        $this->assertTrue(WebhookEvent::fromArray(['event_type' => 'subscription.past_due'])->isSubscriptionPastDue());
        $this->assertTrue(WebhookEvent::fromArray(['event_type' => 'refund.create'])->isRefundCreated());
    }

    public function test_from_request_captures_svix_id_as_idempotency_key(): void
    {
        $request = Request::create('/hook', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SVIX_ID' => 'msg_abc',
        ], content: json_encode($this->unifiedPayload()));

        $event = WebhookEvent::fromRequest($request);

        $this->assertSame('msg_abc', $event->messageId);
        $this->assertSame('msg_abc', $event->idempotencyKey());
        $this->assertTrue($event->isIntentSucceeded());
    }

    public function test_from_request_reads_original_json_before_input_normalization(): void
    {
        $payload = ['event_type' => 'intent.succeeded', 'metadata' => ['reference' => ' initial ']];
        $request = Request::create('/hook', 'POST', content: json_encode($payload, JSON_THROW_ON_ERROR));
        $request->setJson(new InputBag(['event_type' => 'intent.succeeded', 'metadata' => ['reference' => 'initial']]));

        $event = WebhookEvent::fromRequest($request);

        $this->assertSame($payload, $event->raw);
        $this->assertSame(' initial ', $event->metaValue('reference'));
    }

    public function test_idempotency_key_fallback_and_non_array_metadata(): void
    {
        $event = WebhookEvent::fromArray(['event_type' => 'intent.failed', 'id' => 'in_9', 'metadata' => 'oops']);

        $this->assertSame('intent.failed:in_9', $event->idempotencyKey());
        $this->assertSame([], $event->metadata());
        $this->assertNull($event->checkoutId());
        $this->assertNull($event->amountInCents());
    }
}
