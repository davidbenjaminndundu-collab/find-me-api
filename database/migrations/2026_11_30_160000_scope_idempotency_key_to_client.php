<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paiements', function (Blueprint $table) {
            $table->foreignId('id_client')
                ->nullable()
                ->constrained('utilisateurs', 'id_utilisateur');
        });

        DB::statement('
            UPDATE paiements
            SET id_client = commandes.id_client
            FROM commandes
            WHERE paiements.id_commande = commandes.id_commande
        ');

        DB::statement('ALTER TABLE paiements ALTER COLUMN id_client SET NOT NULL');

        Schema::table('paiements', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->unique(['id_client', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('paiements', function (Blueprint $table) {
            $table->dropUnique(['id_client', 'idempotency_key']);
            $table->unique('idempotency_key');
            $table->dropConstrainedForeignId('id_client');
        });
    }
};