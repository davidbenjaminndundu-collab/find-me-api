<?php

namespace App\Services\Paiements;

use App\Enums\RoleUtilisateur;
use App\Enums\StatutCommande;
use App\Enums\StatutCompte;
use App\Enums\StatutPaiement;
use App\Models\Commande;
use App\Models\Paiement;
use App\Models\Utilisateur;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class InitierPaiementService
{
    public function initier(Utilisateur $client, int $idCommande, array $donnees): array
    {
        $this->verifierClientActif($client);

        $paiement = DB::transaction(function () use ($client, $idCommande, $donnees): Paiement {
            $commande = $this->exigerCommandeDuClient($client, $idCommande, verrouiller: true);

            $existant = Paiement::query()
                ->where('id_client', $client->id_utilisateur)
                ->where('idempotency_key', $donnees['cle_idempotence'])
                ->lockForUpdate()
                ->first();

            if ($existant !== null) {
                if ((int) $existant->id_commande !== $idCommande) {
                    throw new HttpException(
                        409,
                        'Cette clé d’idempotence a déjà été utilisée pour un autre paiement.'
                    );
                }

                $this->exigerMemeTentative($existant, $donnees);

                if ($existant->statut === StatutPaiement::Echoue) {
                    throw new HttpException(
                        409,
                        'Cette tentative de paiement a échoué. Utilisez une nouvelle clé.'
                    );
                }

                return $existant;
            }

            if ($commande->statut === StatutCommande::PaiementEnCours) {
                throw new HttpException(
                    409,
                    'Un paiement est déjà en cours pour cette commande.'
                );
            }

            if ($commande->statut !== StatutCommande::EnAttentePaiement) {
                throw new HttpException(
                    409,
                    'Cette commande ne peut pas être payée dans son état actuel.'
                );
            }

            $paiement = Paiement::query()->create([
                'id_commande' => $commande->id_commande,
                'id_client' => $client->id_utilisateur,
                'reference_interne' => $this->referenceInterne(),
                'montant' => $commande->montant_total,
                'devise' => 'USD',
                'operateur' => $donnees['operateur'],
                'numero_payeur_masque' => $this->masquerNumero($donnees['numero_payeur']),
                'reference_operateur' => null,
                'statut' => StatutPaiement::Cree,
                'idempotency_key' => $donnees['cle_idempotence'],
                'initiated_at' => now(),
            ]);

            $commande->update([
                'statut' => StatutCommande::PaiementEnCours,
            ]);

            return $paiement;
        });

        if ($paiement->statut !== StatutPaiement::Cree) {
            return $this->presenter($paiement);
        }

        DB::select('SELECT pg_advisory_lock(?::bigint)', [$paiement->id_paiement]);

        try {
            $paiement->refresh();

            if ($paiement->statut !== StatutPaiement::Cree) {
                return $this->presenter($paiement);
            }

            $commande = $paiement->commande()->first();
            try {
                $session = $this->creerSessionNyole($client, $commande, [
                    'cle_idempotence' => $paiement->idempotency_key,
                    'operateur' => $paiement->operateur,
                    'numero_payeur' => $donnees['numero_payeur'],
                ]);
            } catch (RefusDefinitifNyoleException) {
                $this->enregistrerRefus($paiement);

                throw new HttpException(502, 'Le service de paiement a refusé l\'ouverture.');
            }

            $misAJour = DB::transaction(function () use ($paiement, $session): bool {
                $verrouille = Paiement::query()
                    ->where('id_paiement', $paiement->id_paiement)
                    ->lockForUpdate()
                    ->first();

                if ($verrouille === null || $verrouille->statut !== StatutPaiement::Cree) {
                    return false;
                }

                $verrouille->update([
                    'reference_operateur' => $session['id'],
                    'statut' => StatutPaiement::EnAttente,
                ]);

                return true;
            });

            if (! $misAJour) {
                return $this->presenter($paiement->fresh());
            }

            return $this->presenter($paiement->fresh(), $session['url']);
        } finally {
            DB::select('SELECT pg_advisory_unlock(?::bigint)', [$paiement->id_paiement]);
        }
    }

    private function creerSessionNyole(Utilisateur $client, Commande $commande, array $donnees): array
    {
        $secret = config('services.nyole.secret');

        if (! is_string($secret) || $secret === '') {
            throw new HttpException(502, 'Le service de paiement est indisponible.');
        }

        $montantCents = (int) bcmul((string) $commande->montant_total, '100', 0);

        try {
            $reponse = Http::baseUrl(config('services.nyole.base_url'))
                ->withToken($secret)
                ->acceptJson()
                ->timeout(15)
                ->withHeaders([
                    'Idempotency-Key' => $donnees['cle_idempotence'],
                ])
                ->post('/v1/checkout/sessions', [
                    'amount' => $montantCents,
                    'currency' => 'USD',
                    'customer_name' => trim($client->prenom.' '.$client->nom),
                    'customer_phone' => $donnees['numero_payeur'],
                    'description' => 'Commande '.$commande->reference_commande,
                    'success_url' => config('services.nyole.success_url'),
                    'cancel_url' => config('services.nyole.cancel_url'),
                    'metadata' => [
                        'id_commande' => (string) $commande->id_commande,
                        'reference_commande' => $commande->reference_commande,
                        'operateur' => $donnees['operateur'],
                    ],
                ]);
        } catch (ConnectionException) {
            throw new HttpException(502, 'Le service de paiement est indisponible.');
        }

        if ($this->estRefusDefinitif($reponse)) {
            throw new RefusDefinitifNyoleException();
        }

        $session = $reponse->json();

        if (
            ! $reponse->successful()
            || ! is_array($session)
            || empty($session['id'])
            || empty($session['url'])
        ) {
            throw new HttpException(502, 'Le service de paiement est indisponible.');
        }

        return [
            'id' => (string) $session['id'],
            'url' => (string) $session['url'],
        ];
    }

    private function estRefusDefinitif(Response $reponse): bool
    {
        $statut = $reponse->status();

        return $statut >= 400 && $statut < 500 && ! in_array($statut, [408, 429], true);
    }

    private function enregistrerRefus(Paiement $paiement): void
    {
        DB::transaction(function () use ($paiement): void {
            $commande = Commande::query()
                ->where('id_commande', $paiement->id_commande)
                ->lockForUpdate()
                ->first();

            $verrouille = Paiement::query()
                ->where('id_paiement', $paiement->id_paiement)
                ->lockForUpdate()
                ->first();

            if ($verrouille === null || $verrouille->statut !== StatutPaiement::Cree) {
                return;
            }

            $verrouille->update([
                'statut' => StatutPaiement::Echoue,
                'failed_at' => now(),
            ]);

            if ($commande !== null && $commande->statut === StatutCommande::PaiementEnCours) {
                $commande->update([
                    'statut' => StatutCommande::EnAttentePaiement,
                ]);
            }
        });
    }

    private function exigerMemeTentative(Paiement $paiement, array $donnees): void
    {
        $masque = $this->masquerNumero($donnees['numero_payeur']);

        if (
            $paiement->operateur !== $donnees['operateur']
            || $paiement->numero_payeur_masque !== $masque
        ) {
            throw new HttpException(
                409,
                'Un rejeu doit conserver le même opérateur et le même numéro.'
            );
        }
    }

    private function presenter(Paiement $paiement, ?string $url = null): array
    {
        return [
            'paiement' => $paiement,
            'url_paiement' => $url ?? 'https://app.nyole.com/checkout/'.$paiement->reference_operateur,
        ];
    }

    private function referenceInterne(): string
    {
        return 'PAY-'.strtoupper((string) Str::ulid());
    }

    private function masquerNumero(string $numero): string
    {
        return substr($numero, 0, 4).'*****'.substr($numero, -4);
    }


    private function exigerCommandeDuClient(
        Utilisateur $client,
        int $idCommande,
        bool $verrouiller = false
    ): Commande {
        $query = Commande::query()->where('id_commande', $idCommande);

        if ($verrouiller) {
            $query->lockForUpdate();
        }

        $commande = $query->first();

        if (
            $commande === null
            || (int) $commande->id_client !== (int) $client->id_utilisateur
        ) {
            throw new HttpException(404, 'Commande introuvable.');
        }

        return $commande;
    }

    private function verifierClientActif(Utilisateur $client): void
    {
        if (
            $client->role !== RoleUtilisateur::Client
            || $client->statut_compte !== StatutCompte::Actif
        ) {
            throw new HttpException(
                403,
                'Action réservée aux clients actifs.'
            );
        }
    }
}