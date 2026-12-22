<?php

namespace App\Services\Payment;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Package;
use App\Services\AccessService;
use App\Services\Sms\SmsSenderInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Online purchase of an internet package by a non-resident visitor.
 * Access is granted only after the bank has verified and settled the payment.
 */
class PurchaseService
{
    public function __construct(private PaymentGatewayInterface $gateway, private AccessService $access) {}

    /** Create the order and get a RefId from the bank. */
    public function start(Customer $customer, Package $package, ?string $ip, ?string $mac): Order
    {
        $order = Order::create([
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'amount_minor' => $package->priceWithVat(), // VAT added on top of the package price
            'gateway' => 'payment_gateway',
            'status' => 'pending',
            'client_ip' => $ip,
            'client_mac' => $mac,
        ]);
        $order->gateway_order_id = (int) setting('payment_gateway.order_offset', 1000000) + $order->id;
        $order->save();

        try {
            $order->ref_id = $this->gateway->payRequest(
                $order->gateway_order_id,
                $order->amount_minor,
                setting('payment_gateway.callback_url') ?: route('portal.pay.callback'),
                $customer->mobile
            );
            $order->save();
        } catch (\Throwable $e) {
            $order->update(['status' => 'failed', 'res_code' => (string) $e->getCode(), 'error' => mb_substr($e->getMessage(), 0, 250)]);
            throw $e;
        }

        return $order;
    }

    /**
     * Handle the bank callback. Safe to call twice (only a pending order is processed).
     *
     * @param  array{RefId?:string, ResCode?:string, SaleOrderId?:string, SaleReferenceId?:string, CardHolderPan?:string}  $cb
     */
    public function complete(array $cb): ?Order
    {
        $saleOrderId = (int) ($cb['SaleOrderId'] ?? 0);
        $refId = (string) ($cb['RefId'] ?? '');

        return DB::transaction(function () use ($cb, $saleOrderId, $refId) {
            $order = Order::where('gateway_order_id', $saleOrderId)->lockForUpdate()->first();
            if (! $order || ($order->ref_id && ! hash_equals($order->ref_id, $refId))) {
                Log::warning('payment_gateway.callback.unknown', ['SaleOrderId' => $saleOrderId]);

                return null;
            }
            if ($order->status !== 'pending') {
                return $order; // already handled (refresh / double submit)
            }

            $resCode = (int) ($cb['ResCode'] ?? -1);
            $saleRef = (int) ($cb['SaleReferenceId'] ?? 0);
            $order->res_code = (string) $resCode;
            $order->sale_reference_id = $saleRef ?: null;
            $order->card_pan = isset($cb['CardHolderPan']) ? mb_substr($cb['CardHolderPan'], 0, 32) : null;

            if ($resCode !== 0 || ! $saleRef) {
                $order->status = 'failed';
                $order->error = $this->gateway->describeCode($resCode);
                $order->save();

                return $order;
            }

            $id = $order->gateway_order_id;
            try {
                $v = $this->gateway->verify($id, $saleOrderId, $saleRef);
                if ($v !== 0 && $v !== 43) {
                    $v = $this->gateway->inquiry($id, $saleOrderId, $saleRef);
                }
                if ($v !== 0 && $v !== 43) {
                    $order->status = 'failed';
                    $order->error = 'Payment verification failed: '.$this->gateway->describeCode($v);
                    $order->save();

                    return $order;
                }
                $order->verified_at = now();
                $order->paid_at = now();

                $s = $this->gateway->settle($id, $saleOrderId, $saleRef);
                if ($s === 0 || $s === 45) {
                    $order->settled_at = now();
                } else {
                    // Verified but not yet settled: gateway auto-settles at end of day; log for reconciliation.
                    $order->error = 'Settle: '.$this->gateway->describeCode($s);
                }
            } catch (\Throwable $e) {
                // Could not reach the bank after the customer paid: try to refund.
                Log::error('payment_gateway.verify.exception', ['order' => $order->id, 'error' => $e->getMessage()]);
                try {
                    $this->gateway->reversal($id, $saleOrderId, $saleRef);
                    $order->status = 'reversed';
                } catch (\Throwable) {
                    $order->status = 'failed';
                }
                $order->error = mb_substr($e->getMessage(), 0, 250);
                $order->save();

                return $order;
            }

            $account = $this->access->creditCustomer($order->customer, $order->package);
            $order->net_account_id = $account->id;
            $order->status = 'paid';
            $order->save();

            DB::afterCommit(fn () => $this->sendReceipt($order));

            return $order;
        });
    }

    private function sendReceipt(Order $order): void
    {
        if (! setting('sms.receipt_enabled')) {
            return;
        }
        $sms = app(SmsSenderInterface::class);
        if (! $sms->isConfigured()) {
            return;
        }
        $a = $order->account;
        $sms->send($order->customer->mobile, sprintf(
            "%s\nInternet package: %s\nReference: %s\nValid until: %s",
            setting('hotel.name', 'Sample Hotel'),
            $order->package->name,
            $order->sale_reference_id,
            $a?->expires_at ? $a->expires_at->toDateTimeString() : '—'
        ), 'receipt');
    }
}