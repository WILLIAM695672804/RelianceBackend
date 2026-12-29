<?php

namespace App\Modules\Profile\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\Profile\Models\Agency;
use App\Modules\Profile\Models\AgencyInvitation;
use App\Modules\Profile\Models\AgencyMembership;
use App\Notifications\InvitationAgence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Rattachement des techniciens aux agences. Les règles non satisfaites lèvent une
 * \DomainException dont le message est destiné à l'utilisateur.
 */
class AgencyInvitationService
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /** Invite un technicien choisi dans l'annuaire (`$technician`) ou désigné par son contact. */
    public function invite(Agency $agency, User $by, ?User $technician, ?string $contact, string $role): AgencyInvitation
    {
        if ($technician && (!$technician->hasRole('technicien') || !$technician->is_active)) {
            throw new \DomainException('Seul un technicien au compte actif peut rejoindre une agence.');
        }
        $contact = $contact === null ? null : mb_strtolower(trim($contact));
        $technician ??= $this->technicianByContact($contact);

        $invitation = DB::transaction(function () use ($agency, $by, $technician, $contact, $role) {
            // Sérialise les envois d'une même agence : un double clic ne crée pas deux invitations.
            Agency::whereKey($agency->id)->lockForUpdate()->first();
            if ($technician && $agency->hasMember($technician->id)) {
                throw new \DomainException('Ce technicien fait déjà partie de votre équipe.');
            }
            $pending = AgencyInvitation::open()->where('agency_id', $agency->id)
                ->where(fn ($q) => $technician ? $q->where('technician_id', $technician->id) : $q->where('contact', $contact))->exists();
            if ($pending) {
                throw new \DomainException('Une invitation est déjà en attente pour ce technicien.');
            }

            return AgencyInvitation::create([
                'agency_id' => $agency->id,
                'technician_id' => $technician?->id,
                'invited_by' => $by->id,
                'contact' => $contact,
                'role' => $role,
                'status' => 'pending',
                'expires_at' => now()->addDays(AgencyInvitation::VALIDITY_DAYS),
            ]);
        });

        if ($technician) {
            $this->notify($technician->id, 'Invitation à rejoindre une agence',
                "L'agence {$agency->name} vous invite à rejoindre son équipe. Vous avez " . AgencyInvitation::VALIDITY_DAYS . ' jours pour accepter ou refuser.',
                'agency_invitation', $agency, ['invitation_id' => $invitation->id]);
        } elseif (str_contains($contact, '@')) {
            try {
                Notification::route('mail', $contact)->notify(new InvitationAgence($agency->name));
            } catch (\Throwable $e) {
                \Log::warning("Courriel d'invitation {$invitation->id} non envoyé : " . $e->getMessage());
            }
        }

        return $invitation;
    }

    public function accept(AgencyInvitation $invitation, User $technician): void
    {
        DB::transaction(function () use ($invitation, $technician) {
            // Le verrou sur le compte garantit une seule agence, même si deux invitations sont acceptées ensemble.
            User::whereKey($technician->id)->lockForUpdate()->first();
            $this->respond($invitation, $technician, 'accepted');
            if (AgencyMembership::where('user_id', $technician->id)->exists()) {
                throw new \DomainException('Vous faites déjà partie d\'une agence : quittez-la avant d\'en rejoindre une autre.');
            }
            AgencyMembership::create(['agency_id' => $invitation->agency_id, 'user_id' => $technician->id, 'role' => $invitation->role]);
        });
        $this->notifyAdmins($invitation->agency, 'Invitation acceptée', "{$technician->name} a rejoint votre équipe.", 'agency_invitation_accepted');
    }

    public function decline(AgencyInvitation $invitation, User $technician): void
    {
        DB::transaction(fn () => $this->respond($invitation, $technician, 'declined'));
        $name = $invitation->contact ?? $technician->name;
        $this->notifyAdmins($invitation->agency, 'Invitation refusée', "{$name} a refusé de rejoindre votre équipe.", 'agency_invitation_declined');
    }

    public function cancel(AgencyInvitation $invitation): void
    {
        $changed = AgencyInvitation::open()->whereKey($invitation->id)->update(['status' => 'cancelled', 'responded_at' => now()]);
        if (!$changed) {
            throw new \DomainException('Cette invitation n\'est plus en attente.');
        }
    }

    /** Départ à l'initiative du technicien ; le compte titulaire de l'agence ne peut pas la quitter. */
    public function leave(User $user): void
    {
        $membership = AgencyMembership::with('agency')->where('user_id', $user->id)->first();
        if (!$membership) {
            throw new \DomainException('Vous ne faites partie d\'aucune agence.');
        }
        if ($user->hasRole('agence')) {
            throw new \DomainException('Le titulaire d\'une agence ne peut pas la quitter.');
        }
        AgencyMembership::where('id', $membership->id)->delete();
        $this->notifyAdmins($membership->agency, 'Départ d\'un technicien', "{$user->name} a quitté votre équipe.", 'agency_member_left');
    }

    public function notifyRemoval(Agency $agency, string $userId): void
    {
        $this->notify($userId, 'Fin de votre rattachement', "L'agence {$agency->name} vous a retiré de son équipe. Vous exercez désormais en indépendant.", 'agency_member_removed', $agency);
    }

    /** Clôt l'invitation, relue sous verrou : elle a pu être annulée ou traitée entre-temps. */
    private function respond(AgencyInvitation $invitation, User $technician, string $status): void
    {
        $current = AgencyInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
        if ($current->currentStatus() !== 'pending') {
            throw new \DomainException('Cette invitation n\'est plus en attente.');
        }
        $current->update(['status' => $status, 'technician_id' => $technician->id, 'responded_at' => now()]);
    }

    /** Compte de technicien désigné par un contact ; un numéro partagé par plusieurs comptes n'en désigne aucun. */
    private function technicianByContact(string $contact): ?User
    {
        $query = User::role('technicien')->where('is_active', true);
        $found = str_contains($contact, '@')
            ? $query->whereNotNull('email_verified_at')->whereRaw('LOWER(email) = ?', [$contact])->limit(2)->get()
            : $query->whereRaw(AgencyInvitation::phoneSql('phone') . ' = ?', [AgencyInvitation::phoneDigits($contact)])->limit(2)->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    private function notifyAdmins(Agency $agency, string $title, string $body, string $type): void
    {
        foreach ($agency->memberships()->where('role', 'admin')->pluck('user_id') as $userId) {
            $this->notify($userId, $title, $body, $type, $agency);
        }
    }

    private function notify(string $userId, string $title, string $body, string $type, Agency $agency, array $extra = []): void
    {
        $this->notifications->send($userId, $title, $body, ['type' => $type, 'agency_id' => $agency->id] + $extra, ['in_app', 'push', 'email']);
    }
}
