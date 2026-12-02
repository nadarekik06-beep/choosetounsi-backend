<?php

/*
| Smart exchanges (client → admin → seller → Intigo). The amounts and the on/off
| switch are edited in the admin panel (platform_settings "exchanges.settings");
| these are only the values used before anything was saved.
*/
return [
    'defaults' => [
        'enabled'                  => true,
        'client_fee'               => '13.000',
        'intigo_cost'              => '8.560',
        'waive_fee_seller_fault'   => true,
        'window_hours'             => 48,
    ],

    // "Waiting too long" badge in the admin panel
    'overdue_hours' => [
        'requested'          => 24,   // waiting for the admin
        'admin_approved'     => 48,   // waiting for the seller to prepare
        'exchange_preparing' => 24,   // prepared, no parcel at the delivery company yet
        'exchanged'          => 168,  // old item not back at the seller
    ],

    'per_page' => 12,

    // "Notify the seller" on WhatsApp: reminder due this long after the approval, then every repeat
    'whatsapp' => ['first_after_hours' => 4, 'repeat_hours' => 24],

    /*
    | The old exchange intake (POST /complaints with resolution_type=exchange:
    | same product, same price, seller decides first). Closed: new exchanges go
    | through /exchanges. Exchanges already filed that way finish as before.
    */
    'legacy_intake' => env('EXCHANGES_LEGACY_INTAKE', false),
];
