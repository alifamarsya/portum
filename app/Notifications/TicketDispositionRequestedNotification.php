<?php

namespace App\Notifications;

use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class TicketDispositionRequestedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Ticket $ticket
    ) {}

    public function via($notifiable): array
    {
        return $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    public function toDatabase($notifiable): array
    {
        return [
            'type'          => 'ticket_disposition_requested',
            'ticket_id'     => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'title'         => "Tiket {$this->ticket->ticket_number} Menunggu Disposisi Kadiv",
            'judul'         => "Tiket {$this->ticket->ticket_number} Menunggu Disposisi Kadiv",
            'message'       => "Tiket {$this->ticket->ticket_number} sudah diverifikasi Operator dan menunggu disposisi Anda.",
            'pesan'         => "Tiket {$this->ticket->ticket_number} sudah diverifikasi Operator dan menunggu disposisi Anda.",
            'action_url'    => route('tickets.show', $this->ticket),
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Tiket {$this->ticket->ticket_number} Menunggu Disposisi Kadiv")
            ->greeting("Halo, {$notifiable->nama_lengkap}")
            ->line("Tiket **{$this->ticket->ticket_number}** sudah diverifikasi Operator dan menunggu disposisi Anda (Setuju / Tolak / Pending).")
            ->action('Beri Disposisi', route('tickets.show', $this->ticket))
            ->line('Terima kasih.');
    }
}
