<?php

use AscentCreative\Transact\Models\Transaction;

/** outside web middleware to avoid CSRF clashes */

Route::get('/transact/return', function() {
    return view("transact::return");
});


Route::post('/transact/stripe', [AscentCreative\Transact\Controllers\WebhookController::class, 'stripe']);


Route::middleware(['web'])->group(function() {

    // Starts the subscription schedule after a confirmed setup intent, or
    // (v2.1) after a payment that also saved the card. In the web group so
    // the logged-in user is known (see Transact::refuseSchedule); the widget
    // sends the CSRF token.
    Route::post('/transact/subscribe', function() {
        if (request()->paymentIntent) {
            return \AscentCreative\Transact\Transact::subscribeFromPayment(request()->paymentIntent);
        }
        return \AscentCreative\Transact\Transact::subscribe(request()->setupIntent);
    });
    Route::get('/transact/poll-reference/{transaction:reference}', function(AscentCreative\Transact\Models\Transaction $transaction) {
        return $transaction->status;
    });

    Route::post('/transact/fail', function() {

        $data = request()->all();

        $trans = \AscentCreative\Transact\Models\Transaction::where('reference', $data['reference'])->first();
        $trans->failed = 1;
        $trans->failure_reason = $data['message'];
        $trans->save();

        // return $transaction->setFailed();
    });
});




/** legacy route - this is the URL format from the original checkout module */
Route::post('/stripe/webhook', [AscentCreative\Transact\Controllers\WebhookController::class, 'stripe']);

