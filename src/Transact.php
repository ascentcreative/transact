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


            $intent = $stripe->paymentIntents->create([
                'amount' => (int) round($model->getTransactionAmount() * 100), // nearest penny, as an integer (floor could lose a penny: 19.99 * 100 = 1998.9999...)
                'currency' => 'gbp',
                'description' => $model->getTransactionDescription() ?? null,
                'payment_method'=> $paymentMethod,
                // 'customer'=> $customer->id,
                'metadata' => [
                    'transaction_id' => $t->uuid
                ],
                'capture_method' => 'automatic'
            ]);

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
    // called once the setup intent has been created.
    static function subscribe($setup_intent) {

        try {

            // set up with Stripe:
            // - register the customer
            $secret = config('transact.stripe_secret_key');

            $stripe = new \Stripe\StripeClient(
                $secret
            );

            $si = $stripe->setupIntents->retrieve($setup_intent);


            $t = Transaction::where('uuid', $si->metadata->transaction_id)->first();
            // get the model
            $model = $t->transactable;

            // dd($model);


            $phases = $model->getSubscriptionPhases();

            // stamp transaction id into each phase metadata
            foreach($phases as $idx=>$phase) {
                $phases[$idx]['metadata']['transaction_id'] = $t->uuid;    
            }
            
            $payload = [
                'customer' => $si->customer,
                'start_date' => \Carbon\Carbon::now()->timestamp,
                'end_behavior' => 'release',
                'phases'=> $phases,
            ];

            $sched = $stripe->subscriptionSchedules->create($payload);

            // $t->reference = $sched->id;
        

            // dd($sched);

            $model->onSubscriptionCreated($sched);

            return $sched;

        } catch (\Exception $e) {

            // throw new \Exception($e->getMessage());
            return new JsonResponse([
                'status' => 'Error',
                'message' => $e->getMessage(),
            ], 500);

        }

        // return $setupIntent;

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