<?php

namespace App\Notifications\Offers;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Seller bell + e-mail: an admin created or changed an offer or a pack on their products. */
class AdminChangedSellerOffer extends Notification implements ShouldQueue
{
    use Queueable;
    use \App\Support\Queue\RetriesDelivery;

    /** @param string $kind offer | pack   @param bool $created new, else changed (paused, deleted…) */
    public function __construct(private string $kind, private bool $created, private string $name)
    {
        $this->onQueue(config('seller_notifications.queue'));
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return filled($notifiable->email) ? ['database', 'mail'] : ['database'];
    }

    private function title(): string
    {
        return __('messages.offers.notify_title_' . ($this->kind === 'pack' ? 'pack_' : '') . ($this->created ? 'created' : 'updated'));
    }

    public function toDatabase($notifiable): array
    {
        return [
            'type'  => 'offer_changed_by_admin',
            'title' => $this->title(),
            'body'  => $this->name,
            'icon'  => 'package',
            'link'  => '/seller/packs',
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->title())->line($this->title() . ' : ' . $this->name)
            ->action('Choose\'Tounsi', rtrim((string) config('app.frontend_url'), '/') . '/seller/packs');
    }
}
