$.ascent = $.ascent?$.ascent:{};

var StripeUI = {
        
    self: null,
    stripe: null,
    elements: null,
    card: null,
    intent: null,
    // style: null,
    
    _init: function () {
        
        var self = this;
        this.widget = this;
        var thisID = (this.element)[0].id;
        var obj = this.element;

        this.processing = false;
        this.started = false;
        this.messages = $.extend({}, this.messages, this.options.messages || {});

        this.stripe = Stripe(this.options.key);
        this.elements = this.stripe.elements({
            fonts: [
                { cssSrc: this.options.cssSrc }
            ]
        });

        this.card = this.elements.create("card", { style: this.options.style });
        this.card.mount("#card-element");

        this.card.on('change', ({error}) => {
            const displayError = document.getElementById('card-errors');
            if (error) {
                displayError.textContent = error.message;
            } else {
                displayError.textContent = '';
            }
        });

        let widget = this;
        $(this.element).on('click', '#stripe-submit', function(e) {

            e.preventDefault();

            // Only one payment at a time: ignore further clicks until this one
            // fails (the button is enabled again) or succeeds (the page moves on).
            if (widget.processing) {
                return;
            }
            widget.setProcessing(true);

            // show the spinner - this will trigger the payment process
            $('#paymentspinner')
                .modal({
                    backdrop: 'static',
                    keyboard: false
                })
                .modal('show');

        });


        $('#paymentspinner').on('shown.bs.modal', function (e) {

            // The process starts once per click, even if the modal is shown again
            if (widget.started) {
                return;
            }
            widget.started = true;

            let card = widget.card;
            // create the payment method from the card element
            widget.stripe
                .createPaymentMethod({
                    type: 'card',
                    card: widget.card,
                    billing_details: {
                        name: $('#cardholder').val(),
                    },
                })
                 // Then, with the payment method, send data to create an intent. 
                 // Should return either a PaymentIntent or SetupIntent
                 // - this is where we need a custom function to process the data which makes this decision
                 // - unless we just tell it to use the parent form data.
                 .then(function(result) {

                    if(result.error) {
                        // failed to create paymentMethod
                        widget.failFunction(result.error.message);

                    } else {

                        
                        return new Promise(function(resolve, reject) {

                            $('.validation-error').remove();
                            // get the data from the parent form
                            let form = $(widget.element).parents('form')[0];
                            let url = $(form).attr('action');
                            let formData = new FormData(form);

                            // add the payment method as a parameter
                            formData.append('paymentMethod', result.paymentMethod.id);

                            // send the data
                            $.ajax({       
                                type: 'POST',
                                url: $(form).attr('action'),
                                contentType: false,
                                processData: false,
                                data: formData,
                                headers: {
                                    'Accept' : "application/json"
                                }
                            }).done(function(data, xhr, request) {
                                // if sucessful, the returned data is the Payment/Setup Intent
                                resolve(data);
                            }).fail(function(error) {
                                // handle errors
                                if(error.status == 422 && error.responseJSON) {
                                    // validation error - cancel the process
                                    // need code to process the validation errors
                                    processValidationErrors(error.responseJSON.errors);
                                    reject(widget.messages.validation);
                                } else {
                                    // otherwise, we have a declined card etc.
                                    // The response may not be JSON (a server error page, an
                                    // expired session, a lost connection), so fall back to a
                                    // general message rather than failing here.
                                    reject(widget.responseMessage(error, widget.messages.general));
                                }
                            });

                        });

                    }
                
                })
                .then(function (result) {

                    // Nothing to confirm: the card details were rejected above
                    // (and the failure already handled)
                    if(!result) {
                        return;
                    }

                    /** Result is a payment intent. Attempt to confirm it */
                    if(result.object == 'payment_intent') {
                        widget.intent = result;
                        widget.stripe.confirmCardPayment(
                            result.client_secret, 
                            {
                                payment_method: result.payment_method,
                            }
                        ).then(function (result) {
                            if(result.error) {
                                widget.failFunction(result.error.message);
                            } else if(widget.intent.setup_future_usage) {
                                // v2.1: paid, and the card was kept for later
                                // payments - now start the subscription schedule
                                widget.subscribe({ paymentIntent: widget.intent.id });
                            } else {
                                // success?? or should we poll waiting for the webhook?
                                widget.succeed();
                            }
                        });
                    }

                    /** Result is a Setup Intent - Attempt to confirm it */
                    // NB - the SubscriptionSchedule will have been created in the background
                    // we're just pre-confirming the payment method here
                    if(result.object == 'setup_intent') {
                        console.log('si', result);
                        let setup_intent = result;
                        widget.intent = result;
                        widget.stripe.confirmCardSetup(
                            result.client_secret, 
                            {
                                payment_method: result.payment_method,
                            }
                        ).then(function (result) {
                            if(result.error) {
                                // failed to confirm
                                widget.failFunction(result.error.message);
                            } else {
                                // Card saved - now set up the subscription
                                widget.subscribe({ setupIntent: setup_intent.id });
                            }
                        });
                    }


                }, function(error) {
                    // catch all failure handler
                    widget.failFunction(error);
                });

        });



    },

    // No longer used - or maybe the default start function should be the one in the method above, 
    // and we're able to overrid it.
    startFunction: function(resolve, reject) {
        reject(new Error('Start Promise has not been defined'));
    },
    
    setStartFunction: function(fn) {
        this.startFunction = fn;
    },

    // Messages for failures that don't come with one from Stripe or the server.
    // A site can replace them with the widget's "messages" option.
    messages: {
        general: 'Sorry, something went wrong and your payment was not completed. Please try again.',
        validation: 'Please check the details you have entered, then try again.',
        subscribe: 'Sorry, we could not confirm your subscription. Please contact us before trying again, so we can check whether it was set up.'
    },

    // The message from a failed server request, or the fallback if it has none
    // (for example a server error page, an expired session or a lost connection).
    responseMessage: function(xhr, fallback) {
        if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
            return xhr.responseJSON.message;
        }
        return fallback;
    },

    // While a payment is being taken: the button is disabled, and the browser
    // asks before the page is refreshed or closed.
    setProcessing: function(processing) {
        this.processing = processing;
        $(this.element).find('#stripe-submit')
            .prop('disabled', processing)
            .attr('aria-busy', processing ? 'true' : 'false');

        if (processing) {
            window.addEventListener('beforeunload', this.warnBeforeLeaving);
        } else {
            window.removeEventListener('beforeunload', this.warnBeforeLeaving);
        }
    },

    warnBeforeLeaving: function(e) {
        e.preventDefault();
        e.returnValue = '';   // older browsers need this to show their prompt
    },

    // Start the subscription schedule, after a saved card (setupIntent) or a
    // payment that also saved the card (paymentIntent).
    // The CSRF token: from the page's meta tag, or the surrounding form
    csrfToken: function() {
        return $('meta[name="csrf-token"]').attr('content')
            || $(this.element).parents('form').find('input[name="_token"]').val();
    },

    subscribe: function(data) {
        let widget = this;
        data._token = widget.csrfToken();

        $.ajax({
            type: 'POST',
            url: '/transact/subscribe',
            data: data,
            headers: {
                'Accept' : "application/json"
            }
        }).done(function(data, xhr, request) {

            widget.succeed();

        }).fail(function(data) {
            // The card is saved but the subscription may or may not
            // have been set up, so don't offer another try: trying
            // again could set up a second subscription.
            widget.failFunction(widget.messages.subscribe, false);
        });
    },

    // Payment complete: stop asking before leaving (the host page moves on next),
    // but keep the button disabled.
    succeed: function() {
        window.removeEventListener('beforeunload', this.warnBeforeLeaving);
        $(document).trigger('transact-success');
    },

    failFunction: function(error, allowRetry) {

        // populate an error message on the UI.
        $('#card-errors').html(error || this.messages.general);

        // Let the host page react (e.g. show a way to get help)
        $(document).trigger('transact-fail', [error || this.messages.general]);

        $('#paymentspinner').modal('hide');

        // Allow another try, unless trying again could take a second payment
        this.started = false;
        if (allowRetry === false) {
            window.removeEventListener('beforeunload', this.warnBeforeLeaving);
        } else {
            this.setProcessing(false);
        }

        // post the failure to the transact table.
        if(this.intent) {
            $.ajax({     
                type: 'POST',
                url: '/transact/fail',
                data: {
                    '_token': this.csrfToken(),
                    reference: this.intent ? this.intent.id : '',
                    message: error
                },
                headers: {
                    'Accept' : "application/json"
                }
            }).done(function(data, xhr, request) {      
                $('#paymentspinner').modal('hide');
            }).fail(function(data) {
                $('#paymentspinner').modal('hide');
            });
        } else {
            // $('#paymentspinner').modal('hide');
        }
    
    },

    setFailFunction: function(fn) {
        this.failFunction = fn;
    },

    // This may not be needed in this new version as we pre-confirm the paymentIntent during the server-side code
    pollStatus: function(id) {

        console.log('polling...');

        let widget = this;
        
        $.ajax({     
            type: 'GET',
            url: '/transact/poll-reference/' + id,
            headers: {
                'Accept' : "application/json"
            }
        }).done(function(data, xhr, request) {
            // This could issue an event for the hosting page/package to respond to
            // (i.e. by navigating to a new page)
            // window.location = '/basket/complete';
            // $(document).trigger('transact-success');
            console.log(data);
            if(data == 'paid') {
                // $('#paymentspinner').modal('hide');
                $(document).trigger('transact-success');
            } else {
               widget.pollStatus(id);
            }
        }).fail(function(data) {
            alert(data);
        });

      

    }


}

$.widget('ascent.stripeui', StripeUI);
$.extend($.ascent.stripeui, {
	 
}); 


// these methods should really be part of a form validation error widget somewhere...
function processValidationErrors(data) {
    console.log(data);

    let errors = flattenObject(data);

    console.log('errors', errors);

    for(fldname in errors) { 

        let undotArray = fldname.split('.');
        for(i=1;i<undotArray.length;i++) {
            undotArray[i] = '[' + undotArray[i] + ']';
        }
        aryname = undotArray.join('');

        val = errors[fldname];

        if(typeof val == 'object') {
            val = Object.values(val).join('<BR/>');
        }

        $('.error-display[for="' + aryname + '"]').append('<small class="validation-error alert alert-danger form-text" role="alert">' +
            val + 
            '</small>');

    }
}



function flattenObject(ob) {
    var toReturn = {};

    for (var i in ob) {
        if (!ob.hasOwnProperty(i)) continue;

        if ((typeof ob[i]) == 'object' && ob[i] !== null) {
            var flatObject = this.flattenObject(ob[i]);
            for (var x in flatObject) {
                if (!flatObject.hasOwnProperty(x)) continue;

                toReturn[i + '.' + x] = flatObject[x];
            }
        } else {
            toReturn[i] = ob[i];
        }
    }
    return toReturn;
}