<?php

namespace App\Notifications\Exchanges;

use App\Models\Complaint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Admin bell + e-mail when a smart exchange needs the platform. */
class AdminExchangeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 5;

    private const TEXT = [
        'requested'           => ['New exchange request', 'Exchange :ref (order :order, :shop): :old → :new. Approve or reject it.', 'alert-circle', 'pending'],
        'cancelled_by_client' => ['Exchange cancelled by the client', 'The client cancelled exchange :ref (order :order).', 'x-circle', 'rejected'],
        'seller_problem'      => ['Seller reports a problem on an exchange', ':shop on exchange :ref (order :order): :problem', 'alert-circle', 'pending'],
        'send_failed'         => ['Exchange parcel not created', 'Exchange :ref (order :order): the parcel could not be created (:error). Retry, or book it by hand and paste its tracking number.', 'x-circle', 'pending'],
        'needs_check'         => ['Exchange parcel: check in Intigo', 'Exchange :ref (order :order): Intigo did not answer clearly. The parcel may exist: check the Intigo dashboard and paste its tracking number (never re-sent automatically).', 'alert-circle', 'pending'],
        'book_by_hand'        => ['Exchange parcel to book by hand', 'Exchange :ref (order :order) was prepared by :shop but cannot go through the API (:error). Book it in Intigo and paste its tracking number.', 'alert-circle', 'pending'],
        'failed'              => ['Exchange not delivered', 'Exchange :ref (order :order) was not delivered. The reserved stock was released: retry or cancel.', 'x-circle', 'pending'],
        'old_item_returned'   => ['Old item back at the seller', ':shop confirmed the old item of exchange :ref (order :order). You can complete it.', 'package-check', 'pending'],
    ];

    public function __construct(public Complaint $complaint, public string $event)
    {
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

    private function body(): string
    {
        $c = $this->complaint->loadMissing(['order:id,order_number', 'seller:id,name', 'exchange']);
        return strtr(self::TEXT[$this->event][1], [
            ':ref'     => (string) $c->reference,
            ':order'   => (string) ($c->order?->order_number ?? '#' . $c->order_id),
            ':shop'    => (string) ($c->seller?->name ?? "Choose'Tounsi"),
            ':old'     => (string) $c->exchange?->old_label,
            ':new'     => (string) $c->exchange?->new_label,
            ':problem' => (string) $c->exchange?->seller_problem_note,
            ':error'   => (string) ($c->exchange_sync_error ?: 'unknown reason'),
        ]);
    }

    public function toDatabase($notifiable): array
    {
        [$title, , $icon, $action] = self::TEXT[$this->event];
        $c = $this->complaint;
        return [
            'type'     => "exchange_{$this->event}",
            'category' => 'complaints',
            'audience' => 'admin',
            'title'    => $title,
            'body'     => $this->body(),
            'link'     => '/exchanges?id=' . $c->id,
            'icon'     => $icon,
            'action'   => $action,
            'data'     => ['complaint_id' => $c->id, 'reference' => $c->reference, 'order_id' => $c->order_id, 'status' => $c->status],
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        $title = self::TEXT[$this->event][0];
        return (new MailMessage)
            ->subject("{$title} — {$this->complaint->reference}")
            ->greeting("Hello {$notifiable->name},")
            ->line($this->body())
            ->action('Open the exchange', admin_url() . '/exchanges?id=' . $this->complaint->id);
    }
}
