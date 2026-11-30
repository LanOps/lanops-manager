<?php

return [

    // Set in AppServiceProvider: the gateways whose keys are configured
    'available_gateways' => [],

    // Smallest card payment Stripe takes (30p for GBP). A basket that costs
    // more than nothing but less than this gets a surcharge up to it.
    'minimum_charge' => 0.30,

    // How each gateway is shown on the checkout page
    'gateways' => [
        'stripe' => [
            'displayName' => 'Debit/Credit Card',
            'note'        => 'You may be redirected offsite for this payment.',
        ],
    ],

];
