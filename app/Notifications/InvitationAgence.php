<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Invitation d'une agence adressée à une personne qui n'a pas encore de compte de technicien. */
class InvitationAgence extends Notification
{
    use CourrielReliance;

    public function __construct(private readonly string $agence)
    {
        $this->locale('fr');
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return $this->courriel($notifiable, 'Invitation', 'Rejoignez une agence sur Reliance')
            ->subject('Une agence vous invite sur Reliance')
            ->line("L'agence {$this->agence} vous invite à rejoindre son équipe sur Reliance, la plateforme de dépannage et de maintenance.")
            ->line('Créez un compte de technicien avec cette adresse e-mail et confirmez-la : l\'invitation apparaîtra dans votre espace, où vous pourrez l\'accepter ou la refuser.')
            ->action('Créer mon compte', rtrim((string) config('app.frontend_url'), '/') . '/inscription/technicien')
            ->line('Si vous ne connaissez pas cette agence, ignorez ce message : aucune action n\'est nécessaire.');
    }
}
