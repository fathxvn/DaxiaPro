<?php

namespace App\Http\Controllers\User\Payments;

use App\Http\Controllers\Controller;

class NowpaymentController extends Controller
{
    public function onHold()
    {
        return response()->json([
            'status' => 'error',
            'message' => __('Automatic deposits are pending reconciliation.'),
        ], 503);
    }
}
