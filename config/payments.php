<?php

use App\Payments\Providers\FakePaymentProvider;

/*
 * Payment providers (PSP). Only the sandbox "fake" adapter exists until a PSP
 * is chosen and contracted; never put live credentials here without approval.
 */
return [
    'providers' => [
        'fake' => [
            'class' => FakePaymentProvider::class,
            // Fail closed: with no secret, every webhook is rejected.
            'webhook_secret' => env('PAYMENTS_FAKE_WEBHOOK_SECRET'),
        ],
    ],

    'default' => env('PAYMENTS_PROVIDER', 'fake'),
];
