<?php

namespace App\Http\Controllers\User\Payments;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Models\PaymentMethod;
use App\Services\NowpaymentService;
use App\Support\DepositCheckout;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Log;

class NowpaymentController extends Controller
{
    public function index(Request $request)
    {
        $id = $request->session()->get(DepositCheckout::SESSION.'.payment_method_id');
        $payment_method = DepositCheckout::method($id, 'nowpayments');
        $enabledCurrencies = $payment_method ? DepositCheckout::enabledGatewayCurrencies($payment_method) : [];
        if ($enabledCurrencies === []) {
            return redirect()->route('user.deposits.index')->with('error', __('Payment method is not available.'));
        }

        $user_payment_details = DepositCheckout::selection($request, $payment_method);
        $template = config('site.template');
        $page_title = __("Pay With :method", ['method' => $payment_method->name]);

        return view("templates.$template.blades.user.deposits.payments.nowpayments", compact(
            'page_title', 'user_payment_details', 'payment_method', 'enabledCurrencies'
        ));
    }

    public function nowpaymentsValidate(Request $request, NowpaymentService $nowpayment)
    {
        $validated = $request->validate(['payment_currency' => ['required', 'string']]);
        $payment_currency = $validated['payment_currency'];
        $id = $request->session()->get(DepositCheckout::SESSION.'.payment_method_id');
        $payment_method = DepositCheckout::method($id, 'nowpayments');
        abort_unless($payment_method && in_array($payment_currency, array_column(DepositCheckout::enabledGatewayCurrencies($payment_method), 'code'), true),
            422, __('Payment method or currency is not available.'));

        $selection = DepositCheckout::selection($request, $payment_method);
        $amount = $selection['amount'];
        $terms = DepositCheckout::terms($selection);
        $fee_percent = $terms['fee_percent'];
        $fee_amount = $terms['fee_amount'];
        $total_amount = $terms['total_amount'];
        $conversion = DepositCheckout::conversion($total_amount, $terms['base_currency'], 'USD');
        $nowpayment_supported_fiat_amount = $conversion['converted_amount'];

        $estimate = $nowpayment->FiatToNowpayment($nowpayment_supported_fiat_amount, 'USD', $payment_currency);
        $estimated_amount = $estimate['data']['estimated_amount'] ?? null;
        abort_unless(($estimate['status'] ?? false) === true && DepositCheckout::number($estimated_amount)
            && strcasecmp(is_string($estimate['data']['currency_from'] ?? null) ? $estimate['data']['currency_from'] : '', 'USD') === 0
            && strcasecmp(is_string($estimate['data']['currency_to'] ?? null) ? $estimate['data']['currency_to'] : '', $payment_currency) === 0,
            503, __('A deposit quote is temporarily unavailable.'));
        abort_unless($selection['expires_at'] > now()->timestamp, 422, __('Deposit quote has expired.'));

        $transaction_reference = Str::orderedUuid();

        // create payment
        $payment = $nowpayment->createPayment(
            $estimated_amount,
            $payment_currency,
            $estimated_amount,
            $payment_currency,
            route('api.v1.webhooks.nowpayments.deposit', ['transaction_reference' => $transaction_reference]),
            $transaction_reference
        );

        $payment_info = $payment['data'] ?? [];
        $payCurrency = $payment_info['pay_currency'] ?? null;
        $expiration = $payment_info['expiration_estimate_date'] ?? null;
        $expiresAt = is_string($expiration) ? strtotime($expiration) : false;
        abort_unless(($payment['status'] ?? false) === true
            && ($payment_info['order_id'] ?? null) === (string) $transaction_reference
            && is_string($payCurrency) && strcasecmp($payCurrency, $payment_currency) === 0
            && DepositCheckout::sameAmount($payment_info['pay_amount'] ?? null, $estimated_amount)
            && (!isset($payment_info['network']) || is_string($payment_info['network']))
            && is_string($payment_info['pay_address'] ?? null) && trim($payment_info['pay_address']) !== ''
            && $expiresAt !== false && $expiresAt > now()->timestamp && $selection['expires_at'] > now()->timestamp,
            503, __('The gateway payment could not be verified.'));

        // compose structured data
        $structured_data = [
            'transaction_hash' => null,
            'wallet_address' => $payment_info['pay_address'],
            'currency' => $payment_currency,
            'network' => $payment_info['network'] ?? null
        ];

        $user = auth()->user();

        // store deposit
        $deposit = new Deposit();
        $deposit->user_id = $user->id;
        $deposit->payment_method_id = $payment_method->id;
        $deposit->amount = $amount;
        $deposit->converted_amount = $estimated_amount;
        $deposit->fee_percent = $fee_percent;
        $deposit->fee_amount = $fee_amount;
        $deposit->total_amount = $total_amount;
        $deposit->exchange_rate = $estimated_amount / $nowpayment_supported_fiat_amount;
        $deposit->transaction_reference = $transaction_reference;
        $deposit->expires_at = $expiresAt;
        $deposit->currency = $payment_currency;
        $deposit->structured_data = json_encode($structured_data);
        $deposit->auto_res_dump = json_encode($payment_info);
        $deposit->status = 'pending';
        $deposit->save();

        // refresh the deposit
        $deposit->refresh();

        // send new deposit email
        $custom_subject = "Deposit Initiated";
        $custom_message = "You have initiated a new deposit via " . $payment_method->name . " payment gateway. Your deposit will be processed automatically";
        sendDepositEmail($custom_subject, $custom_message, $deposit);

        //record notification message
        $title = "Deposit Initiated";
        $body = "You have initiated a new deposit via " . $payment_method->name . " payment gateway. Your deposit will be processed automatically";
        recordNotificationMessage($user, $title, $body);

        // clear session
        session()->forget('user_payment_details');

        // redirect to deposit page
        return response()->json([
            'status' => 'success',
            'message' => __('Deposit initiated successfully'),
            'redirect' => route('user.deposits.pay', ['transaction_reference' => $transaction_reference, 'pay' => $payment_method->pay])
        ], 200);
    }





    /**
     * Handle NOWPayments IPN.
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function nowpaymentIpnHandler(Request $request)
    {
        $transaction_reference = $request->route('transaction_reference');
        $deposit = Deposit::where('transaction_reference', $transaction_reference)->first();

        if (!$deposit) {
            Log::error('Nowpayment IPN: Deposit not found', ['transaction_reference' => $transaction_reference]);
            return response()->json(['status' => 'error', 'message' => __('Deposit not found')], 404);
        }

        // Only process pending or partial payments deposits
        if ($deposit->status !== 'pending' && $deposit->status !== 'partial_payment') {
            return response()->json(['status' => 'success', 'message' => __('Deposit already processed')], 200);
        }

        $nowpayment_service = new NowpaymentService();
        $received_hmac = $request->header('x-nowpayments-sig');
        $json_data = $request->getContent();

        // Verify Signature
        $verification = $nowpayment_service->verifyIpnSignature($json_data, $received_hmac);

        if ($verification !== true) {
            Log::error('Nowpayment IPN: Signature verification failed', [
                'error' => $verification,
                'transaction_reference' => $transaction_reference
            ]);
            return response()->json(['status' => 'error', 'message' => $verification], 400);
        }

        $ipn_data = json_decode($json_data, true);
        $payment_status = $ipn_data['payment_status'] ?? null;

        $transaction_hash = null;
        if (in_array($payment_status, ['finished', 'partially_paid'])) {
            $nowpayment_service = new NowpaymentService();
            $payment_info = $nowpayment_service->getPaymentStatus($ipn_data['payment_id']);

            if ($payment_info['status']) {
                $transaction_hash = $payment_info['data']['payin_hash'] ?? null;
            }
        }

        if ($payment_status === 'finished') {
            $user = $deposit->user;

            // Record deposit update
            $deposit->status = 'completed';
            $deposit->auto_res_dump = json_encode($ipn_data);
            $deposit->transaction_hash = $transaction_hash;
            $deposit->save();

            // Credit user balance
            $user->refresh();
            $new_balance = $user->balance + $deposit->amount;
            $user->balance = $new_balance;
            $user->save();

            // Record transaction
            $reference = \Str::random(12);
            $description = "Deposit via " . $deposit->paymentMethod->name;
            recordTransaction($user, $deposit->amount, getSetting('currency'), $deposit->converted_amount, $deposit->currency, $deposit->exchange_rate, 'credit', $deposit->status, $reference, $description, $new_balance);

            // send deposit email
            $custom_subject = "Deposit Completed";
            $custom_message = "Deposit has been completed find the details below.";
            sendDepositEmail($custom_subject, $custom_message, $deposit);

            // Record notification
            $title = "Deposit Completed";
            $body = "Deposit via " . $deposit->paymentMethod->name . " has been completed";
            recordNotificationMessage($user, $title, $body);

            return response()->json(['status' => 'success', 'message' => __('Payment processed successfully')], 200);
        }

        if ($payment_status === 'partially_paid') {
            $deposit->status = 'partial_payment';
            $deposit->auto_res_dump = json_encode($ipn_data);
            $deposit->transaction_hash = $transaction_hash;
            $deposit->save();

            // send deposit email
            $custom_subject = "Deposit Partially Paid";
            $custom_message = "Your deposit was not coompleted because the amount you sent is less than the required amount. Please contact an admin";
            sendDepositEmail($custom_subject, $custom_message, $deposit);
            recordNotificationMessage($deposit->user, $custom_subject, $custom_message);

            return response()->json(['status' => 'success', 'message' => __('Payment processed successfully')], 200);
        }

        if (in_array($payment_status, ['failed', 'expired', 'refunded'])) {
            $deposit->status = 'failed';
            $deposit->auto_res_dump = json_encode($ipn_data);
            $deposit->transaction_hash = $transaction_hash;
            $deposit->save();

            // send deposit email
            $custom_subject = "Deposit Failed";
            $custom_message = "Your deposit request failed. Please contact an admin if this was an error.";
            sendDepositEmail($custom_subject, $custom_message, $deposit);
            recordNotificationMessage($deposit->user, $custom_subject, $custom_message);

            return response()->json(['status' => 'success', 'message' => __('Payment failed or expired')], 200);
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Payment status updated to: :status', ['status' => $payment_status])
        ], 200);
    }

}
