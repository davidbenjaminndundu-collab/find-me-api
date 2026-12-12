<?php

namespace Tests\Feature\Paiements;

use App\Enums\RoleUtilisateur;
use App\Enums\StatutAnnonce;
use App\Enums\StatutCommande;
use App\Enums\StatutCompte;
use App\Enums\StatutDisponibilite;
use App\Enums\StatutPaiement;
use App\Models\Annonce;
use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Paiement;
use App\Models\ProfilPrestataire;
use App\Models\Utilisateur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;

class InitierPaiementTest extends TestCase
{
    use RefreshDatabase;

    private Utilisateur $client;

    private Utilisateur $autreClient;

    private Utilisateur $prestataire;

    private Commande $commande;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.nyole.secret' => 'af_test_sec_fake',
            'services.nyole.base_url' => 'https://app.nyole.com/api',
            'services.nyole.success_url' => 'http://localhost:5173/paiement/succes',
            'services.nyole.cancel_url' => 'http://localhost:5173/paiement/annule',
        ]);

        Http::swap(new \Illuminate\Http\Client\Factory);

        Http::fake([
            'https://app.nyole.com/api/v1/checkout/sessions' => Http::response([
                'id' => 'sess_test_e01',
                'url' => 'https://app.nyole.com/checkout/sess_test_e01',
                'status' => 'pending',
            ], 201),
        ]);

        $this->withHeader('Origin', 'http://localhost:5173');

        $this->client = Utilisateur::query()->create([
            'telephone' => '+243810005001',
            'mot_de_passe_hash' => Hash::make('password'),
            'nom' => 'Client',
            'prenom' => 'Test',
            'role' => RoleUtilisateur::Client,
            'statut_compte' => StatutCompte::Actif,
            'telephone_verifie_at' => now(),
        ]);

        $this->autreClient = Utilisateur::query()->create([
            'telephone' => '+243810005003',
            'mot_de_passe_hash' => Hash::make('password'),
            'nom' => 'Autre',
            'prenom' => 'Client',
            'role' => RoleUtilisateur::Client,
            'statut_compte' => StatutCompte::Actif,
            'telephone_verifie_at' => now(),
        ]);

        $this->prestataire = Utilisateur::query()->create([
            'telephone' => '+243810005002',
            'mot_de_passe_hash' => Hash::make('password'),
            'nom' => 'Prestataire',
            'prenom' => 'Test',
            'role' => RoleUtilisateur::Prestataire,
            'statut_compte' => StatutCompte::Actif,
            'telephone_verifie_at' => now(),
        ]);

        $profil = ProfilPrestataire::query()->create([
            'id_utilisateur' => $this->prestataire->id_utilisateur,
            'nom_professionnel' => 'Studio FindMe',
            'bio' => 'Studio de création numérique',
            'competences' => 'Design graphique',
            'statut_disponibilite' => StatutDisponibilite::Disponible,
        ]);

        $categorie = Categorie::query()->create([
            'nom' => 'Graphisme',
            'description' => 'Services graphiques',
            'est_active' => true,
        ]);

        $annonce = Annonce::query()->create([
            'id_categorie' => $categorie->id_categorie,
            'id_prestataire' => $profil->id_prestataire,
            'titre' => 'Création de logo',
            'description' => 'Création de logo professionnel',
            'prix_base' => '100.00',
            'delai_livraison_jours' => 5,
            'nombre_revisions' => 2,
            'livrables_inclus' => 'PNG, SVG et PDF',
            'elements_requis_client' => 'Nom de la société et préférences',
            'statut' => StatutAnnonce::Publiee,
            'published_at' => now(),
        ]);

        $this->commande = Commande::query()->create([
            'id_prestataire' => $profil->id_prestataire,
            'id_client' => $this->client->id_utilisateur,
            'id_annonce' => $annonce->id_annonce,
            'reference_commande' => 'CMD-TEST-E01-001',
            'description_commande' => 'Je souhaite un logo professionnel.',
            'titre_service' => 'Création de logo',
            'est_offre_personnalisee' => false,
            'montant_total' => '100.00',
            'taux_commission' => '10.00',
            'montant_commission' => '10.00',
            'montant_prestataire' => '90.00',
            'delai_livraison_jours' => 5,
            'nombre_revisions_incluses' => 2,
            'nombre_revisions_utilisees' => 0,
            'livrables_convenus' => 'PNG, SVG et PDF',
            'statut' => StatutCommande::EnAttentePaiement,
        ]);
    }

    public function test_un_client_peut_initier_le_paiement_apres_acceptation(): void
    {
        $response = $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => '11111111-1111-4111-8111-111111111111']
        );

        $response->assertStatus(202)
            ->assertJsonPath('url_paiement', 'https://app.nyole.com/checkout/sess_test_e01')
            ->assertJsonPath('montant', '100.00')
            ->assertJsonPath('devise', 'USD')
            ->assertJsonPath('operateur', 'mpesa')
            ->assertJsonPath('numero_payeur_masque', '+243*****0050')
            ->assertJsonPath('statut', 'en_attente')
            ->assertJsonMissingPath('message')
            ->assertJsonMissingPath('paiement');

        $this->assertDatabaseHas('paiements', [
            'id_commande' => $this->commande->id_commande,
            'reference_operateur' => 'sess_test_e01',
            'statut' => StatutPaiement::EnAttente->value,
            'devise' => 'USD',
        ]);

        $this->assertSame(
            StatutCommande::PaiementEnCours,
            $this->commande->fresh()->statut
        );

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://app.nyole.com/api/v1/checkout/sessions'
                && $request['amount'] === 10000
                && $request['currency'] === 'USD'
                && $request['customer_phone'] === '+243810000050';
        });
    }

    public function test_la_meme_cle_idempotence_renvoie_le_meme_paiement(): void
    {
        $headers = ['Idempotency-Key' => '22222222-2222-4222-8222-222222222222'];

        $premiere = $this->actingAs($this->client)
            ->postJson($this->url(), $this->payload(), $headers)
            ->assertStatus(202);

        $this->actingAs($this->client)
            ->postJson($this->url(), $this->payload(), $headers)
            ->assertStatus(202)
            ->assertJsonPath(
                'id_paiement',
                $premiere->json('id_paiement')
            )
            ->assertJsonPath(
                'reference_interne',
                $premiere->json('reference_interne')
            )
            ->assertJsonPath(
                'url_paiement',
                $premiere->json('url_paiement')
            );

        $this->assertDatabaseCount('paiements', 1);
        Http::assertSentCount(1);
    }

    public function test_une_autre_cle_ne_ouvre_pas_une_deuxieme_session_active(): void
    {
        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc']
        )->assertStatus(202);

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']
        )->assertStatus(409);

        $this->assertDatabaseCount('paiements', 1);
        Http::assertSentCount(1);
    }

    public function test_une_tentative_creee_est_reprise_apres_une_coupure(): void
    {
        $paiement = Paiement::query()->create([
            'id_commande' => $this->commande->id_commande,
            'id_client' => $this->client->id_utilisateur,
            'reference_interne' => 'PAY-TEST-RESUME-001',
            'montant' => '100.00',
            'devise' => 'USD',
            'operateur' => 'mpesa',
            'numero_payeur_masque' => '+243*****0050',
            'reference_operateur' => null,
            'statut' => StatutPaiement::Cree,
            'idempotency_key' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee',
            'initiated_at' => now(),
        ]);

        $this->commande->update([
            'statut' => StatutCommande::PaiementEnCours,
        ]);

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee']
        )->assertStatus(202)
            ->assertJsonPath('id_paiement', $paiement->id_paiement)
            ->assertJsonPath('reference_interne', 'PAY-TEST-RESUME-001')
            ->assertJsonPath('statut', 'en_attente')
            ->assertJsonPath('url_paiement', 'https://app.nyole.com/checkout/sess_test_e01');

        $this->assertDatabaseCount('paiements', 1);
        $this->assertDatabaseHas('paiements', [
            'id_paiement' => $paiement->id_paiement,
            'reference_operateur' => 'sess_test_e01',
            'statut' => StatutPaiement::EnAttente->value,
        ]);
        Http::assertSentCount(1);
    }

    public function test_un_visiteur_ne_peut_pas_payer(): void
    {
        $this->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => '33333333-3333-4333-8333-333333333333']
        )->assertUnauthorized();
    }

    public function test_un_autre_client_ne_peut_pas_payer_cette_commande(): void
    {
        $this->actingAs($this->autreClient)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => '44444444-4444-4444-8444-444444444444']
        )->assertNotFound();
    }

    public function test_une_commande_non_acceptee_ne_peut_pas_etre_payee(): void
    {
        $this->commande->update([
            'statut' => StatutCommande::EnAttenteReponse,
        ]);

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => '55555555-5555-4555-8555-555555555555']
        )->assertStatus(409);

        $this->assertDatabaseCount('paiements', 0);
    }

    public function test_un_operateur_invalide_est_refuse(): void
    {
        $this->actingAs($this->client)->postJson(
            $this->url(),
            [
                'operateur' => 'wave',
                'numero_payeur' => '+243810000050',
            ],
            ['Idempotency-Key' => '66666666-6666-4666-8666-666666666666']
        )->assertUnprocessable()
         ->assertJsonPath('error', 'validation_error')
         ->assertJsonPath('message', 'Les données fournies sont invalides.')
         ->assertJsonValidationErrors(['operateur'], 'details')
         ->assertJsonValidationErrors(['operateur']);
    }

    public function test_la_cle_idempotence_est_obligatoire(): void
    {
        $this->actingAs($this->client)
            ->postJson($this->url(), $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cle_idempotence']);
    }

    public function test_une_commande_inconnue_renvoie_404(): void
    {
        $this->actingAs($this->client)->postJson(
            '/api/v1/commandes/999999/paiements',
            $this->payload(),
            ['Idempotency-Key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']
        )->assertNotFound();
    }

    public function test_un_autre_client_ne_peut_pas_rejouer_une_cle_existante(): void
    {
        Paiement::query()->create([
            'id_commande' => $this->commande->id_commande,
            'id_client'=> $this->client->id_utilisateur,
            'reference_interne' => 'PAY-TEST-FIX-OWNER',
            'montant' => '100.00',
            'devise' => 'USD',
            'operateur' => 'mpesa',
            'numero_payeur_masque' => '+243*****0050',
            'reference_operateur' => 'sess_fix_owner',
            'statut' => StatutPaiement::EnAttente,
            'idempotency_key' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            'initiated_at' => now(),
        ]);

        $this->commande->update([
            'statut' => StatutCommande::PaiementEnCours,
        ]);

        $this->actingAs($this->autreClient)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb']
        )->assertNotFound();
    }

    public function test_la_meme_cle_peut_etre_reutilisee_par_un_autre_client(): void
    {
        $cle = '12121212-1212-4121-8121-121212121212';

        Paiement::query()->create([
            'id_commande' => $this->commande->id_commande,
            'id_client' => $this->client->id_utilisateur,
            'reference_interne' => 'PAY-TEST-CLE-CLIENT-A',
            'montant' => '100.00',
            'devise' => 'USD',
            'operateur' => 'mpesa',
            'numero_payeur_masque' => '+243*****0050',
            'reference_operateur' => 'sess_client_a',
            'statut' => StatutPaiement::EnAttente,
            'idempotency_key' => $cle,
            'initiated_at' => now(),
        ]);

        $this->commande->update([
            'statut' => StatutCommande::PaiementEnCours,
        ]);

        $commandeAutre = Commande::query()->create([
            'id_prestataire' => $this->commande->id_prestataire,
            'id_client' => $this->autreClient->id_utilisateur,
            'id_annonce' => $this->commande->id_annonce,
            'reference_commande' => 'CMD-TEST-E01-002',
            'description_commande' => 'Je souhaite un logo professionnel.',
            'titre_service' => 'Création de logo',
            'est_offre_personnalisee' => false,
            'montant_total' => '100.00',
            'taux_commission' => '10.00',
            'montant_commission' => '10.00',
            'montant_prestataire' => '90.00',
            'delai_livraison_jours' => 5,
            'nombre_revisions_incluses' => 2,
            'nombre_revisions_utilisees' => 0,
            'livrables_convenus' => 'PNG, SVG et PDF',
            'statut' => StatutCommande::EnAttentePaiement,
        ]);

        $this->actingAs($this->autreClient)->postJson(
            '/api/v1/commandes/'.$commandeAutre->id_commande.'/paiements',
            $this->payload(),
            ['Idempotency-Key' => $cle]
        )->assertStatus(202);

        $this->assertDatabaseCount('paiements', 2);
        $this->assertDatabaseHas('paiements', [
            'id_client' => $this->client->id_utilisateur,
            'idempotency_key' => $cle,
        ]);
        $this->assertDatabaseHas('paiements', [
            'id_client' => $this->autreClient->id_utilisateur,
            'idempotency_key' => $cle,
        ]);
    }

    public function test_un_refus_definitif_permet_un_nouvel_essai(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://app.nyole.com/api/v1/checkout/sessions' => Http::sequence()
                ->push(['message' => 'refused'], 400)
                ->push([
                    'id' => 'sess_nouvel_essai',
                    'url' => 'https://app.nyole.com/checkout/sess_nouvel_essai',
                    'status' => 'pending',
                ], 201),
        ]);

        $cleRefusee = '19191919-1919-4191-8191-191919191919';

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => $cleRefusee]
        )->assertStatus(502)
            ->assertJsonPath('message', 'Le service de paiement a refusé l\'ouverture.');

        $this->assertDatabaseHas('paiements', [
            'idempotency_key' => $cleRefusee,
            'statut' => StatutPaiement::Echoue->value,
        ]);
        $this->assertNotNull(
            Paiement::query()->where('idempotency_key', $cleRefusee)->first()->failed_at
        );
        $this->assertSame(StatutCommande::EnAttentePaiement, $this->commande->fresh()->statut);

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => $cleRefusee]
        )->assertStatus(409);

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => '29292929-2929-4292-8292-292929292929']
        )->assertStatus(202)
            ->assertJsonPath('statut', 'en_attente')
            ->assertJsonPath('url_paiement', 'https://app.nyole.com/checkout/sess_nouvel_essai');

        $this->assertDatabaseCount('paiements', 2);
        $this->assertSame(StatutCommande::PaiementEnCours, $this->commande->fresh()->statut);
        Http::assertSentCount(2);
    }

    public function test_un_timeout_reprend_la_meme_tentative(): void
    {
        $appel = 0;

        Http::swap(new \Illuminate\Http\Client\Factory);

        Http::fake(function () use (&$appel) {
            $appel++;

            if ($appel === 1) {
                throw new ConnectionException('timeout');
            }

            return Http::response([
                'id' => 'sess_reprise',
                'url' => 'https://app.nyole.com/checkout/sess_reprise',
                'status' => 'pending',
            ], 201);
        });

        $cle = '39393939-3939-4393-8393-393939393939';

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => $cle]
        )->assertStatus(502)
            ->assertJsonPath('message', 'Le service de paiement est indisponible.');

        $this->assertDatabaseHas('paiements', [
            'idempotency_key' => $cle,
            'statut' => StatutPaiement::Cree->value,
            'failed_at' => null,
        ]);
        $this->assertSame(StatutCommande::PaiementEnCours, $this->commande->fresh()->statut);

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => $cle]
        )->assertStatus(202)
            ->assertJsonPath('id_paiement', Paiement::query()->where('idempotency_key', $cle)->value('id_paiement'))
            ->assertJsonPath('statut', 'en_attente')
            ->assertJsonPath('url_paiement', 'https://app.nyole.com/checkout/sess_reprise');

        $this->assertDatabaseCount('paiements', 1);
        $this->assertSame(2, $appel);
    }

    public function test_une_cle_non_uuid_est_acceptee(): void
    {
        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => 'cle-client-001']
        )->assertStatus(202)
            ->assertJsonPath('url_paiement', 'https://app.nyole.com/checkout/sess_test_e01');

        $this->assertDatabaseHas('paiements', [
            'idempotency_key' => 'cle-client-001',
            'url_paiement' => 'https://app.nyole.com/checkout/sess_test_e01',
        ]);
    }

    public function test_un_rejeu_renvoie_le_lien_nyole_enregistre(): void
    {
        Paiement::query()->create([
            'id_commande' => $this->commande->id_commande,
            'id_client' => $this->client->id_utilisateur,
            'reference_interne' => 'PAY-LIEN-EXACT',
            'montant' => '100.00',
            'devise' => 'USD',
            'operateur' => 'mpesa',
            'numero_payeur_masque' => '+243*****0050',
            'reference_operateur' => 'sess_replay',
            'url_paiement' => 'https://pay.nyole.example/c/lien-exact',
            'statut' => StatutPaiement::EnAttente,
            'idempotency_key' => 'cle-rejeu-lien',
            'initiated_at' => now(),
        ]);

        $this->commande->update([
            'statut' => StatutCommande::PaiementEnCours,
        ]);

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => 'cle-rejeu-lien']
        )->assertStatus(202)
            ->assertJsonPath('url_paiement', 'https://pay.nyole.example/c/lien-exact');

        Http::assertNothingSent();
    }

    private function url(): string
    {
        return '/api/v1/commandes/'.$this->commande->id_commande.'/paiements';
    }

    private function payload(): array
    {
        return [
            'operateur' => 'mpesa',
            'numero_payeur' => '+243810000050',
        ];
    }

    public function test_un_rejeu_avec_un_autre_operateur_est_refuse(): void
    {
        $this->preparerTentative('ffffffff-ffff-4fff-8fff-ffffffffffff');

        $this->actingAs($this->client)->postJson(
            $this->url(),
            [
                'operateur' => 'airtel_money',
                'numero_payeur' => '+243810000050',
            ],
            ['Idempotency-Key' => 'ffffffff-ffff-4fff-8fff-ffffffffffff']
        )->assertStatus(409);

        Http::assertNothingSent();
    }

    public function test_un_rejeu_avec_un_autre_numero_est_refuse(): void
    {
        $this->preparerTentative('abababab-abab-4aba-8aba-abababababab');

        $this->actingAs($this->client)->postJson(
            $this->url(),
            [
                'operateur' => 'mpesa',
                'numero_payeur' => '+243810000051',
            ],
            ['Idempotency-Key' => 'abababab-abab-4aba-8aba-abababababab']
        )->assertStatus(409);

        Http::assertNothingSent();
    }

    public function test_une_seule_requete_appelle_nyole(): void
    {
        $cle = 'cdcdcdcd-cdcd-4cdc-8cdc-cdcdcdcdcdcd';

        config([
            'database.connections.pgsql_verrou' => config('database.connections.pgsql'),
        ]);
        DB::purge('pgsql_verrou');
        Http::swap(new \Illuminate\Http\Client\Factory);

        Http::fake(function () use ($cle) {
            $paiement = Paiement::query()->where('idempotency_key', $cle)->first();
            $ligne = DB::connection('pgsql_verrou')->selectOne(
                'SELECT CASE WHEN pg_try_advisory_lock(?::bigint) THEN 1 ELSE 0 END AS pris',
                [$paiement->id_paiement]
            );

            if ((int) $ligne->pris === 1) {
                DB::connection('pgsql_verrou')->select(
                    'SELECT pg_advisory_unlock(?::bigint)',
                    [$paiement->id_paiement]
                );
            }

            $this->assertSame(0, (int) $ligne->pris);

            $paiement->update([
                'statut' => StatutPaiement::EnAttente,
                'reference_operateur' => 'sess_deja_pris',
            ]);

            return Http::response([
                'id' => 'sess_trop_tard',
                'url' => 'https://app.nyole.com/checkout/sess_trop_tard',
                'status' => 'pending',
            ], 201);
        });

        $this->actingAs($this->client)->postJson(
            $this->url(),
            $this->payload(),
            ['Idempotency-Key' => $cle]
        )->assertStatus(202);

        $this->assertDatabaseHas('paiements', [
            'idempotency_key' => $cle,
            'reference_operateur' => 'sess_deja_pris',
            'statut' => StatutPaiement::EnAttente->value,
        ]);
    }

    private function preparerTentative(string $cle): void
    {
        Paiement::query()->create([
            'id_commande' => $this->commande->id_commande,
            'id_client' => $this->client->id_utilisateur,
            'reference_interne' => 'PAY-'.substr($cle, 0, 8),
            'montant' => '100.00',
            'devise' => 'USD',
            'operateur' => 'mpesa',
            'numero_payeur_masque' => '+243*****0050',
            'reference_operateur' => null,
            'statut' => StatutPaiement::Cree,
            'idempotency_key' => $cle,
            'initiated_at' => now(),
        ]);

        $this->commande->update([
            'statut' => StatutCommande::PaiementEnCours,
        ]);
    }
}