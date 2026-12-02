<?php

namespace App\Notifications\Exchanges;

use App\Models\Complaint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The exchange parcel's bordereau is ready to print: the normal-order
 * "bordereau ready / updated" notice (same bell row, same e-mail, same queue),
 * pointing at the exchange. Sent when the admin attaches a slip and shares it.
 * Links to the dashboard only, never to the file.
 */
class SellerExchangeSlipNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 5;

    public function __construct(public Complaint $complaint, public string $path, public bool $updated = false)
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

    /** Not if the slip was replaced, withdrawn from the seller, or the exchange stopped meanwhile. */
    public function shouldSend($notifiable, string $channel): bool
    {
        $c = $this->complaint->fresh(['exchange']);
        return $c && !in_array($c->status, [Complaint::STATUS_REJECTED, Complaint::STATUS_CANCELLED], true)
            && $c->exchange?->slip_shared && $c->exchange->slip_path === $this->path;
    }

    public function event(): string
    {
        return $this->updated ? 'exchange_bordereau_updated' : 'exchange_bordereau_ready';
    }

    private function path(): string
    {
        return '/seller/exchanges?id=' . $this->complaint->id;
    }

    public function toDatabase($notifiable): array
    {
        $ref = (string) $this->complaint->reference;
        return [
            'type'         => 'seller_order',
            'category'     => 'orders',
            'audience'     => 'seller',
            'event'        => $this->event(),
            'action'       => 'order',
            'icon'         => 'printer',
            'title'        => __("order_notifications.{$this->event()}.title", ['ref' => $ref]),
            'body'         => __("order_notifications.{$this->event()}.body"),
            'link'         => $this->path(),
            'complaint_id' => $this->complaint->id,
            'order_id'     => $this->complaint->order_id,
            'reference'    => $ref,
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        $ref = (string) $this->complaint->reference;
        $event = $this->event();
        $subject = __("order_notifications.{$event}.subject", ['ref' => $ref]);
        $name = trim((string) ($notifiable->sellerApplication?->full_name ?: $notifiable->name));

        return (new MailMessage)
            ->subject($subject)
            ->view(['emails.seller-orders.bordereau-ready', 'emails.seller-orders.bordereau-ready-text'], [
                'event'      => $event,
                'subject'    => $subject,
                'sellerName' => $name === '' ? '' : preg_split('/\s+/u', $name)[0],
                's'          => ['reference' => $ref, 'dashboard_url' => rtrim((string) frontend_url(), '/') . $this->path()],
                'pickup'     => null,
                'logoUrl'    => config('seller_notifications.logo_url'),
                'rtl'        => app()->getLocale() === 'ar',
            ]);
    }
}
