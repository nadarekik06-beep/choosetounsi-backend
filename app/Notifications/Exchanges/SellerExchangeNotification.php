<?php

namespace App\Notifications\Exchanges;

use App\Models\Complaint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Seller bell + e-mail at each step of a smart exchange, in their language:
 * requested (information only), approved (prepare the parcel), rejected,
 * cancelled, shipped, exchanged (old item on its way back, credit), failed,
 * returned. Same channels and queue as the new-order notifications.
 */
class SellerExchangeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 5;

    private const ICONS = [
        'requested' => ['alert-circle', 'pending'],
        'approved'  => ['package-check', 'approved'],
        'rejected'  => ['x-circle', 'rejected'],
        'cancelled' => ['x-circle', 'rejected'],
        'shipped'   => ['truck', 'updated'],
        'exchanged' => ['package-check', 'pending'],
        'failed'    => ['x-circle', 'pending'],
        'returned'  => ['check-circle', 'approved'],
    ];

    public function __construct(public Complaint $complaint, public string $event)
    {
        $this->onQueue(config('seller_notifications.queue'));
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function via($notifiable): array
    {
        return filled($notifiable->email) ? ['database', 'mail'] : ['database'];
    }

    private function params(): array
    {
        $c = $this->complaint->loadMissing(['order:id,order_number', 'exchange']);
        $x = $c->exchange;
        return [
            'ref'    => (string) $c->reference,
            'order'  => (string) ($c->order?->order_number ?? '#' . $c->order_id),
            'item'   => (string) $x?->new_label,
            'old'    => (string) $x?->old_label,
            'qty'    => (string) $x?->quantity,
            'credit' => number_format((float) $x?->seller_credit, 3, '.', ' '),
        ];
    }

    public function toDatabase($notifiable): array
    {
        [$icon, $action] = self::ICONS[$this->event];
        $c = $this->complaint;
        return [
            'type'     => "exchange_{$this->event}",
            'category' => 'complaints',
            'audience' => 'seller',
            'title'    => __("exchange.seller.{$this->event}.title", $this->params()),
            'body'     => __("exchange.seller.{$this->event}.body", $this->params()),
            'link'     => '/seller/exchanges?id=' . $c->id,
            'icon'     => $icon,
            'action'   => $action,
            'data'     => ['complaint_id' => $c->id, 'reference' => $c->reference, 'order_id' => $c->order_id, 'status' => $c->status],
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        $p = $this->params();
        return (new MailMessage)
            ->subject(__("exchange.seller.{$this->event}.title", $p) . ' — ' . $p['ref'])
            ->greeting(__('exchange.mail.greeting', ['name' => $notifiable->name]))
            ->line(__("exchange.seller.{$this->event}.body", $p))
            ->action(__('exchange.mail.button'), rtrim((string) config('app.frontend_url'), '/') . '/seller/exchanges?id=' . $this->complaint->id);
    }
}
