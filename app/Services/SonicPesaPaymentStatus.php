<?php

namespace App\Services;

use App\Models\PaymentOrder;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SonicPesaPaymentStatus
{
    public const RESERVATION_MINUTES = 3;

    public function __construct(
        private readonly SonicPesaGateway $sonicPesa,
        private readonly NextbyteSmsGateway $nextbyteSms,
    ) {}

    public function refresh(PaymentOrder $payment): ?string
    {
        if (
            ! in_array($payment->status, ['pending', 'expired', 'released', 'failed', 'unknown', 'needs_review'], true)
            || ! $payment->provider_order_id
        ) {
            return null;
        }

        $order = $this->sonicPesa->orderStatus($payment->provider_order_id);
        if (($order['success'] ?? true) === false) {
            Log::warning('SonicPesa order status could not be checked.', [
                'payment_id' => $payment->public_id,
            ]);

            return 'Payment status is temporarily unavailable. Checking again shortly.';
        }

        $order = is_array($order['data'] ?? null) ? $order['data'] : $order;

        if (! is_array($order) || ($order['success'] ?? true) === false) {
            Log::warning('SonicPesa returned a mismatched order status response.', [
                'payment_id' => $payment->public_id,
            ]);

            return 'Payment status is temporarily unavailable. Checking again shortly.';
        }

        $providerOrderId = $this->findResponseValue($order, ['order_id', 'orderId', 'id']);
        if ($providerOrderId !== $payment->provider_order_id) {
            Log::warning('SonicPesa returned a mismatched order status response.', [
                'payment_id' => $payment->public_id,
            ]);

            return 'Payment status is temporarily unavailable. Checking again shortly.';
        }

        $providerAmount = $this->findResponseValue($order, ['amount', 'total_amount', 'totalAmount']);
        if (! is_numeric($providerAmount) || (int) $providerAmount !== $payment->amount) {
            Log::warning('SonicPesa order amount did not match the local order.', [
                'payment_id' => $payment->public_id,
            ]);

            return 'Payment status could not be verified. Please contact support.';
        }

        $providerCurrency = $this->findResponseValue($order, ['currency']);
        if (! is_string($providerCurrency) || strtoupper($providerCurrency) !== $payment->currency) {
            Log::warning('SonicPesa order currency did not match the local order.', [
                'payment_id' => $payment->public_id,
            ]);

            return 'Payment status could not be verified. Please contact support.';
        }

        $providerStatus = strtolower((string) $this->findResponseValue(
            $order,
            ['payment_status', 'paymentStatus', 'order_status', 'orderStatus', 'status', 'transaction_status'],
        ));

        if (in_array($providerStatus, ['paid', 'complete', 'completed', 'successful', 'success'], true)) {
            $this->markPaid($payment);
        } elseif (in_array($providerStatus, ['failed', 'cancelled', 'canceled', 'expired', 'rejected'], true)) {
            $this->releaseVoucher($payment, 'failed');
        } elseif (
            $providerStatus === 'pending'
            && $payment->created_at->lte(now()->subMinutes(self::RESERVATION_MINUTES))
        ) {
            $this->releaseVoucher($payment, 'expired');
        }

        return null;
    }

    private function markPaid(PaymentOrder $payment): void
    {
        $smsDetails = DB::transaction(function () use ($payment) {
            $lockedPayment = PaymentOrder::query()->lockForUpdate()->findOrFail($payment->id);

            if ($lockedPayment->status === 'paid') {
                return null;
            }

            if ($lockedPayment->status === 'cancelled') {
                Log::warning('Paid SonicPesa order arrived after checkout cancellation.', [
                    'payment_id' => $lockedPayment->public_id,
                ]);
                $lockedPayment->update(['status' => 'needs_review']);

                return null;
            }

            $voucher = Voucher::query()->lockForUpdate()->findOrFail($lockedPayment->voucher_id);

            if ($lockedPayment->status === 'pending') {
                $voucherCanBeIssued = $voucher->status === 'reserved'
                    && $voucher->assigned_to_phone === $lockedPayment->phone;
            } elseif (in_array($lockedPayment->status, ['expired', 'released', 'failed', 'unknown', 'needs_review'], true)) {
                $voucherCanBeIssued = $voucher->status === 'available'
                    || (
                        $voucher->status === 'assigned'
                        && $voucher->assigned_to_phone === $lockedPayment->phone
                    );
            } else {
                $voucherCanBeIssued = false;
            }

            if (! $voucherCanBeIssued) {
                Log::error('Paid SonicPesa order did not have its reserved voucher.', [
                    'payment_id' => $lockedPayment->public_id,
                    'payment_status' => $lockedPayment->status,
                    'voucher_status' => $voucher->status,
                    'voucher_assigned_to_phone' => $voucher->assigned_to_phone,
                    'payment_phone' => $lockedPayment->phone,
                ]);

                $lockedPayment->update(['status' => 'needs_review']);

                return null;
            }

            if ($voucher->status !== 'assigned') {
                $voucher->assignTo($lockedPayment->phone);
            }
            $lockedPayment->update(['status' => 'paid']);

            return [
                'phone' => $lockedPayment->phone,
                'package_name' => $lockedPayment->package_name,
                'voucher_code' => $voucher->code,
                'payment_reference' => $lockedPayment->public_id,
            ];
        });

        if ($smsDetails !== null) {
            $this->nextbyteSms->sendVoucherCode(
                $smsDetails['phone'],
                $smsDetails['package_name'],
                $smsDetails['voucher_code'],
                $smsDetails['payment_reference'],
            );
        }
    }

    private function findResponseValue(array $response, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $response)) {
                return $response[$key];
            }
        }

        foreach ($response as $value) {
            if (is_array($value)) {
                $nestedValue = $this->findResponseValue($value, $keys);
                if ($nestedValue !== null) {
                    return $nestedValue;
                }
            }
        }

        return null;
    }

    private function releaseVoucher(PaymentOrder $payment, string $paymentStatus): void
    {
        DB::transaction(function () use ($payment, $paymentStatus) {
            $lockedPayment = PaymentOrder::query()->lockForUpdate()->findOrFail($payment->id);

            if ($lockedPayment->status !== 'pending') {
                return;
            }

            $voucher = Voucher::query()->lockForUpdate()->findOrFail($lockedPayment->voucher_id);

            if (
                $voucher->status === 'reserved'
                && $voucher->assigned_to_phone === $lockedPayment->phone
            ) {
                $voucher->update([
                    'status' => 'available',
                    'assigned_to_phone' => null,
                ]);
            }

            $lockedPayment->update(['status' => $paymentStatus]);
        });
    }
}
