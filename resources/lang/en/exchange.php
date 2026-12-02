<?php

// Smart exchanges: errors, confirmations and the seller's notifications.
return [
    'errors' => [
        'item_not_found' => 'This item is not part of your order.',
        'reason' => 'Choose a reason for the exchange.',
        'disabled' => 'Exchanges are not available at the moment.',
        'not_delivered' => 'Only a delivered item can be exchanged.',
        'window_closed' => 'The time to request an exchange for this item is over.',
        'legacy_pack' => 'This pack item cannot be exchanged online: contact our team.',
        'active_request' => 'A request is already in progress for this item.',
        'nothing_left' => 'Every unit of this item has already been returned or exchanged.',
        'quantity' => 'You can exchange between 1 and :max unit(s).',
        'unavailable' => 'This item is no longer available for exchange. Choose another one.',
        'out_of_stock' => 'There is no longer enough stock of this item. Choose another one.',
        'price_changed' => 'The price changed in the meantime. Please check your choice again.',
        'same_item' => 'The same item can only be sent again when it was wrong or defective.',
        'choose_variant' => 'Choose a size or colour for the new item.',
        'unused_required' => 'Please confirm the item is unused, in its original condition and packaging.',
        'wrong_step' => 'This step is not possible now (status: :status).',
        'awaiting_admin' => 'Wait for the Choose’Tounsi confirmation before preparing this exchange.',
        'admin_decides' => 'Choose’Tounsi decides on this exchange. You can report a problem instead.',
        'stock_at_approval' => ':item is no longer available (:left left). Contact the client and change the replacement.',
        'unavailable_at_approval' => ':item can no longer be sold. Contact the client and change the replacement.',
        'use_exchange_flow' => 'To exchange an item, use the Exchange option of that item.',
    ],
    'messages' => [
        'submitted' => 'Your exchange request has been sent.',
        'cancelled' => 'Your exchange request is cancelled.',
        'prepared' => 'Exchange parcel marked as prepared.',
        'problem_sent' => 'Choose’Tounsi has been told.',
        'returned' => 'Old item marked as received.',
        'no_slip' => 'No slip is available yet.',
    ],
    'seller' => [
        'requested' => [
            'title' => 'Exchange requested',
            'body' => 'Exchange :ref (order :order): waiting for Choose’Tounsi confirmation. Nothing to prepare yet.',
        ],
        'approved' => [
            'title' => 'Prepare the exchange parcel',
            'body' => 'Exchange :ref (order :order) is confirmed: prepare :item × :qty, then mark it as prepared.',
        ],
        'rejected' => [
            'title' => 'Exchange refused',
            'body' => 'Exchange :ref (order :order) was refused. Nothing to prepare.',
        ],
        'cancelled' => [
            'title' => 'Exchange cancelled',
            'body' => 'Exchange :ref (order :order) is cancelled. Do not send the new item.',
        ],
        'shipped' => [
            'title' => 'Exchange parcel on its way',
            'body' => 'Exchange :ref (order :order): the parcel is registered with the delivery agent.',
        ],
        'exchanged' => [
            'title' => 'The old item is on its way back',
            'body' => 'Exchange :ref (order :order) delivered. :old comes back to you: confirm when you receive it. Your credit for the price difference: :credit DT.',
        ],
        'failed' => [
            'title' => 'Exchange not delivered',
            'body' => 'Exchange :ref (order :order) could not be delivered. The new item comes back to you.',
        ],
        'returned' => [
            'title' => 'Old item received',
            'body' => 'Exchange :ref (order :order): the returned item is recorded as back in your shop.',
        ],
    ],
    'mail' => [
        'greeting' => 'Hello :name,',
        'button' => 'Open my exchanges',
    ],
];
