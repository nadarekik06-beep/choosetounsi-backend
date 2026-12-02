<?php

// Smart exchanges: errors, confirmations and the seller's notifications.
return [
    'errors' => [
        'item_not_found' => 'Cet article ne fait pas partie de votre commande.',
        'reason' => 'Choisissez un motif d’échange.',
        'disabled' => 'Les échanges ne sont pas disponibles pour le moment.',
        'not_delivered' => 'Seul un article livré peut être échangé.',
        'window_closed' => 'Le délai pour demander l’échange de cet article est dépassé.',
        'legacy_pack' => 'Cet article de pack ne peut pas être échangé en ligne : contactez notre équipe.',
        'active_request' => 'Une demande est déjà en cours pour cet article.',
        'nothing_left' => 'Toutes les unités de cet article ont déjà été retournées ou échangées.',
        'quantity' => 'Vous pouvez échanger entre 1 et :max unité(s).',
        'unavailable' => 'Cet article n’est plus disponible à l’échange. Choisissez-en un autre.',
        'out_of_stock' => 'Le stock de cet article n’est plus suffisant. Choisissez-en un autre.',
        'price_changed' => 'Le prix a changé entre-temps. Vérifiez à nouveau votre choix.',
        'same_item' => 'Le même article n’est renvoyé que s’il était erroné ou défectueux.',
        'choose_variant' => 'Choisissez une taille ou une couleur pour le nouvel article.',
        'unused_required' => 'Confirmez que l’article n’a pas été utilisé et qu’il est dans son état et son emballage d’origine.',
        'wrong_step' => 'Cette étape n’est pas possible maintenant (statut : :status).',
        'awaiting_admin' => 'Attendez la confirmation de Choose’Tounsi avant de préparer cet échange.',
        'admin_decides' => 'Choose’Tounsi décide de cet échange. Vous pouvez signaler un problème.',
        'stock_at_approval' => ':item n’est plus disponible (:left restant). Contactez le client et changez l’article de remplacement.',
        'unavailable_at_approval' => ':item n’est plus en vente. Contactez le client et changez l’article de remplacement.',
        'use_exchange_flow' => 'Pour échanger un article, utilisez l’option « Échange » de cet article.',
    ],
    'messages' => [
        'submitted' => 'Votre demande d’échange a été envoyée.',
        'cancelled' => 'Votre demande d’échange est annulée.',
        'prepared' => 'Colis d’échange marqué comme préparé.',
        'problem_sent' => 'Choose’Tounsi a été prévenu.',
        'returned' => 'Ancien article marqué comme reçu.',
        'no_slip' => 'Aucun bordereau n’est encore disponible.',
    ],
    'seller' => [
        'requested' => [
            'title' => 'Échange demandé',
            'body' => 'Échange :ref (commande :order) : en attente de la confirmation de Choose’Tounsi. Rien à préparer pour le moment.',
        ],
        'approved' => [
            'title' => 'Préparez le colis d’échange',
            'body' => 'L’échange :ref (commande :order) est confirmé : préparez :item × :qty, puis marquez-le comme préparé.',
        ],
        'rejected' => [
            'title' => 'Échange refusé',
            'body' => 'L’échange :ref (commande :order) a été refusé. Rien à préparer.',
        ],
        'cancelled' => [
            'title' => 'Échange annulé',
            'body' => 'L’échange :ref (commande :order) est annulé. N’envoyez pas le nouvel article.',
        ],
        'shipped' => [
            'title' => 'Colis d’échange pris en charge',
            'body' => 'Échange :ref (commande :order) : le colis est enregistré auprès du livreur.',
        ],
        'exchanged' => [
            'title' => 'L’ancien article revient vers vous',
            'body' => 'Échange :ref (commande :order) livré. :old revient vers vous : confirmez à la réception. Votre crédit sur la différence de prix : :credit DT.',
        ],
        'failed' => [
            'title' => 'Échange non livré',
            'body' => 'L’échange :ref (commande :order) n’a pas pu être livré. Le nouvel article revient vers vous.',
        ],
        'returned' => [
            'title' => 'Ancien article reçu',
            'body' => 'Échange :ref (commande :order) : l’article repris est enregistré comme revenu dans votre boutique.',
        ],
    ],
    'mail' => [
        'greeting' => 'Bonjour :name,',
        'button' => 'Voir mes échanges',
    ],
];
