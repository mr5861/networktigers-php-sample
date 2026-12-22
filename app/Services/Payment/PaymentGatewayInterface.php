<?php

namespace App\Services\Payment;

/**
 * Contract for a two-phase redirect payment gateway (request -> verify -> settle / reversal).
 */
interface PaymentGatewayInterface
{
    /** Initiate a payment session and return the gateway reference token. */
    public function payRequest(int $orderId, int $amountMinor, string $callbackUrl, ?string $payerPhone = null): string;

    /** Verify a completed callback with the gateway. Returns 0 (or 43 if already verified) on success. */
    public function verify(int $orderId, int $saleOrderId, int $saleReferenceId): int;

    /** Query transaction status when verify() returns an ambiguous or transient response. */
    public function inquiry(int $orderId, int $saleOrderId, int $saleReferenceId): int;

    /** Finalize settlement of a verified transaction. Returns 0 (or 45 if already settled) on success. */
    public function settle(int $orderId, int $saleOrderId, int $saleReferenceId): int;

    /** Attempt to reverse/refund a transaction when post-callback processing fails. */
    public function reversal(int $orderId, int $saleOrderId, int $saleReferenceId): int;

    /** Human-readable description for a gateway response code. */
    public function describeCode(int $code): string;
}
