<?php

namespace AscentCreative\Transact;

use AscentCreative\Transact\Models\Transaction;
use AscentCreative\Transact\Contracts\iTransactable;
use AscentCreative\Transact\Contracts\iSubscribable;

use Illuminate\Http\JsonResponse;

use Carbon\Carbon;

class Transact {

    static function pay(iTransactable $model, $paymentMethod=null) {

        try { 

            // does a transaction already exist?
            
        $t = Transaction::create([
                'transactable_type' => get_class($model),
                'transactable_id' => $model->id
        ]);
        $t->transactable()->associate($model);
        $t->save();

        // create a stripe payment intent

        $secret = config('transact.stripe_secret_key');

        $stripe = new \Stripe\StripeClient(
            $secret
            );

            // create a customer
            // $cust_payload = [
            //     'email' => $model->getCustomerEmail(),
            //     'name' => $model->getCustomerName(),
            // ];

            // $customer = $stripe->customers->create(
                // $cust_payload
            // );

            if(!$paymentMethod) {
                $paymentMethod = request()->paymentMethod;
            }

            // $stripe->paymentMethods->attach(
                // $paymentMethod,
                // [
                    // 'customer'=>$customer->id
                // ]
            // );

            // $stripe->customers->update(
                // $customer->id,
                // [
                    // 'invoice_settings' => [
                        // 'default_payment_method'=> $paymentMethod
                    // ]
                // ]
            // );


            $payload = [
                'amount' => (int) round($model->getTransactionAmount() * 100), // nearest penny, as an integer (floor could lose a penny: 19.99 * 100 = 1998.9999...)
                'currency' => 'gbp',
                'description' => $model->getTransactionDescription() ?? null,
                'payment_method'=> $paymentMethod,
                // 'customer'=> $customer->id,
                'metadata' => [
                    'transaction_id' => $t->uuid
                ],
                'capture_method' => 'automatic'
            ];

            // Optional (v2.1): take the payment and keep the card for later
            // payments in the same confirmation. The model opts in with
            // shouldSaveCard(), and provides getCustomerName() and
            // getCustomerEmail() for the Stripe customer the card is kept on.
            // After the payment, Transact::subscribeFromPayment() can start a
            // subscription schedule on that card.
            if (method_exists($model, 'shouldSaveCard') && $model->shouldSaveCard()) {
                $payload['customer'] = static::createCustomer($stripe, $model)->id;
                $payload['setup_future_usage'] = 'off_session';
            }

            $intent = $stripe->paymentIntents->create($payload);

            $t->reference = $intent->id;
            $t->save();

            return $intent;

        } catch (\Exception $e) {

            // throw new \Exception($e->getMessage());
            return new JsonResponse([
                'status' => 'Error',
                'message' => $e->getMessage(),
            ], 500);

        }

    }


    // setup - creates a setup intent
    static function setup(iSubscribable $model, $paymentMethod=null) {

        try {

            // find or create Transaction
            $t = Transaction::firstOrCreate([
                'transactable_type' => get_class($model),
                'transactable_id' => $model->id
            ], [
                'is_recurring' => 1, 
            ]);
            $t->transactable()->associate($model);
            $t->save();

            // set up with Stripe:
            // - register the customer
            $secret = config('transact.stripe_secret_key');

            $stripe = new \Stripe\StripeClient(
                $secret
            );

            // create a customer with optional test clock
            $customer = static::createCustomer($stripe, $model);

            if(!$paymentMethod) {
                $paymentMethod = request()->paymentMethod;
            }

           

            $stripe->paymentMethods->attach(
                $paymentMethod,
                [
                    'customer'=>$customer->id
                ]
            );

            

            $stripe->customers->update(
                $customer->id,
                [
                    'invoice_settings' => [
                        'default_payment_method'=> $paymentMethod
                    ]
                ]
            );

            $setupIntent = $stripe->setupIntents->create([
                'customer'=>$customer->id,
                'payment_method'=>$paymentMethod,
                'description' => $model->getSubscriptionDescription() ?? null,
                'metadata' => [
                    'transaction_id' => $t->uuid
                ]
            ]);

            $t->reference = $setupIntent->id;
            $t->save();


            return $setupIntent;

        } catch (\Exception $e) {

            // throw new \Exception($e->getMessage());
            return new JsonResponse([
                'status' => 'Error',
                'message' => $e->getMessage(),
            ], 500);

        }

    }


    // subscribe - starts a subscription schedule, allowing free periods etc.
    // called once the setup intent has been confirmed.
    static function subscribe($setup_intent) {

        try {

            $stripe = new \Stripe\StripeClient(config('transact.stripe_secret_key'));

            $si = $stripe->setupIntents->retrieve($setup_intent);

            $t = Transaction::where('uuid', $si->metadata->transaction_id)->first();
            // get the model
            $model = $t->transactable;

            if ($refused = static::refuseSchedule($model)) {
                return $refused;
            }

            return static::createSchedule($stripe, $model, $t, $si->customer);

        } catch (\Exception $e) {

            return new JsonResponse([
                'status' => 'Error',
                'message' => $e->getMessage(),
            ], 500);

        }

    }


    /**
     * v2.1: starts a subscription schedule after a payment that also saved the
     * card (see shouldSaveCard() in pay()). The card becomes the customer's
     * default for the schedule's invoices.
     *
     * The paid-for model is the iSubscribable itself, or provides one with
     * getSubscribable() (e.g. an order that pays for the first month and
     * extras, and holds the subscription for later months).
     */
    static function subscribeFromPayment($payment_intent) {

        try {

            $stripe = new \Stripe\StripeClient(config('transact.stripe_secret_key'));

            $pi = $stripe->paymentIntents->retrieve($payment_intent);

            if ($pi->status !== 'succeeded' || !$pi->customer || !$pi->payment_method) {
                return new JsonResponse(['status' => 'Error', 'message' => 'The payment has not completed.'], 422);
            }

            $payer = Transaction::where('uuid', $pi->metadata->transaction_id)->firstOrFail()->transactable;
            $model = $payer instanceof iSubscribable ? $payer : $payer->getSubscribable();

            if ($refused = static::refuseSchedule($model)) {
                return $refused;
            }

            $stripe->customers->update($pi->customer, [
                'invoice_settings' => ['default_payment_method' => $pi->payment_method],
            ]);

            // The schedule's payments are recorded against the subscription
            $t = Transaction::firstOrCreate([
                'transactable_type' => get_class($model),
                'transactable_id' => $model->id,
            ], [
                'is_recurring' => 1,
            ]);

            return static::createSchedule($stripe, $model, $t, $pi->customer);

        } catch (\Exception $e) {

            return new JsonResponse([
                'status' => 'Error',
                'message' => $e->getMessage(),
            ], 500);

        }

    }


    /**
     * v2.1: checks before a schedule is created, if the model supports them.
     * - canBeSubscribedBy($user): only that user (e.g. the subscription's
     *   owner) may start it. Refused with 403.
     * - hasSubscriptionSchedule(): a schedule already exists. Answered as a
     *   success without creating another, so a repeated request can never set
     *   up (and charge for) a second schedule.
     */
    protected static function refuseSchedule($model) {

        if (method_exists($model, 'canBeSubscribedBy') && !$model->canBeSubscribedBy(auth()->user())) {
            return new JsonResponse(['status' => 'Error', 'message' => 'Not allowed.'], 403);
        }

        if (method_exists($model, 'hasSubscriptionSchedule') && $model->hasSubscriptionSchedule()) {
            return new JsonResponse(['status' => 'exists']);
        }

        return null;

    }


    protected static function createSchedule($stripe, $model, Transaction $t, $customer) {

        $phases = $model->getSubscriptionPhases();

        // stamp transaction id into each phase metadata
        foreach($phases as $idx=>$phase) {
            $phases[$idx]['metadata']['transaction_id'] = $t->uuid;
        }

        $sched = $stripe->subscriptionSchedules->create([
            'customer' => $customer,
            'start_date' => \Carbon\Carbon::now()->timestamp,
            'end_behavior' => 'release',
            'phases'=> $phases,
        ]);

        $model->onSubscriptionCreated($sched);

        return $sched;

    }


    // creates a Stripe customer for the model, with an optional test clock
    protected static function createCustomer($stripe, $model) {

        $payload = [
            'email' => $model->getCustomerEmail(),
            'name' => $model->getCustomerName(),
        ];

        if(config('transact.stripe_test_clocks')) {
            $clock = $stripe->testHelpers->testClocks->create(
                ['frozen_time' => Carbon::now()->timestamp, 'name' => 'Transact Test Clock']
            );
            $payload['test_clock'] = $clock->id;
        }

        return $stripe->customers->create($payload);

    }


    // old method, used a basic Stripe Subscription
    static function subscribeOld(iSubscribable $model, $paymentMethod) {

        // find or create Transaction
        $t = Transaction::firstOrCreate([
            'transactable_type' => get_class($model),
            'transactable_id' => $model->id
       ], [
           'is_recurring' => 1, 
       ]);
       $t->transactable()->associate($model);
       $t->save();

        // set up with Stripe:
        // - register the customer
        $secret = config('transact.stripe_secret_key');

        $stripe = new \Stripe\StripeClient(
            $secret
        );

        // create a customer with optional test clock
        $cust_payload = [
            'email' => $model->getCustomerEmail(),
            'name' => $model->getCustomerName(),
        ];

        if(config('transact.stripe_test_clocks')) {
            $clock = $stripe->testHelpers->testClocks->create(
                ['frozen_time' => Carbon::now()->timestamp, 'name' => 'Transact Test Clock']
            );
            $cust_payload['test_clock'] = $clock->id;
        }

        $customer = $stripe->customers->create(
            $cust_payload
        );

        $stripe->paymentMethods->attach(
            $paymentMethod,
            [
                'customer'=>$customer->id
            ]
        );

        $stripe->customers->update(
            $customer->id,
            [
                'invoice_settings' => [
                    'default_payment_method'=> $paymentMethod
                ]
            ]
        );


        // - register the subscription

        // The iSubscribable should return subscription items array
        // - could be a price identifier
        // - coud be a price_data array for flexible items like user-specified donations.
        $payload = [
            'customer' => $customer->id,
            'items' => [
                $model->getSubscriptionItems(),
            ],
            'metadata' => [
                'transaction_id' => $t->uuid
            ],
            'payment_behavior' => 'default_incomplete',
            'payment_settings' => ['save_default_payment_method' => 'on_subscription'],
            'expand' => ['latest_invoice.payment_intent'],
            'proration_behavior' => 'none',
            'trial_end'=>\Carbon\Carbon::createFromFormat('d/m/Y H:i:s',  '01/01/2024 00:00:00')->timestamp
        ];

        // subscription schedules are problematic (must be set after payment)
        // so we'll just use a cancelation date to mimic the iterations
        // NB - this only works for simple subscriptions. 
        // - We're going to need to be cleverer for free trials etc.
        if($model->getIterations() > 0){
            $payload['cancel_at'] = Transact::calculateEndDate($model);
        }

        $subscription = $stripe->subscriptions->create($payload);

        $intent = $subscription->latest_invoice->payment_intent;
        if($intent) {
            $t->reference = $intent->id;
        }
        $t->save();

        // return the intent
        return $intent;

    }

    static function calculateEndDate($model) {

        if($model->getIterations() > 0) {

            $date = Carbon::now();
            $date->add($model->getInterval(), $model->getIntervalCount() * $model->getIterations());
            return $date->timestamp;

        } else {
            return null;
        }

    }


}