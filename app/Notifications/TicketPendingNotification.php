<?php

namespace App\Notifications;

use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class TicketPendingNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Ticket $ticket,
        public string $reason
    ) {}

    public function via($notifiable): array
    {
        return $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    public function toDatabase($notifiable): array
    {
        return [
            'type'          => 'ticket_pending',
            'ticket_id'     => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'title'         => "Tiket {$this->ticket->ticket_number} Dipending",
            'judul'         => "Tiket {$this->ticket->ticket_number} Dipending",
            'message'       => "Permohonan tiket Anda dipending oleh Kadiv. Alasan: {$this->reason}",
            'pesan'         => "Permohonan tiket Anda dipending oleh Kadiv. Alasan: {$this->reason}",
            'reason'        => $this->reason,
            'action_url'    => route('tickets.show', $this->ticket),
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Tiket {$this->ticket->ticket_number} Dipending")
            ->greeting("Halo, {$notifiable->nama_lengkap}")
            ->line("Permohonan tiket Anda dengan nomor **{$this->ticket->ticket_number}** dipending oleh Kadiv dan menunggu keputusan lanjutan.")
            ->line("**Alasan Pending:** {$this->reason}")
            ->action('Lihat Detail Tiket', route('tickets.show', $this->ticket))
            ->line('Terima kasih.');
    }
}
