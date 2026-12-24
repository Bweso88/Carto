<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nouvelle règle d'alerte : à partir de 3 mois avant l'échéance, un rappel par semaine
 * jusqu'à la mise à jour de la date d'échéance. Les seuils par licence disparaissent.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL : l'index unique sert aussi à la clé étrangère license_id,
        // on crée donc le nouvel index AVANT de supprimer l'ancien.
        Schema::table('license_alerts', function (Blueprint $table) {
            $table->index(['license_id', 'expires_at']);
        });
        Schema::table('license_alerts', function (Blueprint $table) {
            $table->dropUnique(['license_id', 'expires_at', 'threshold']);
        });
        Schema::table('license_alerts', function (Blueprint $table) {
            $table->dropColumn('threshold');
        });
        Schema::table('licenses', function (Blueprint $table) {
            $table->dropColumn('alert_days');
        });
    }

    public function down(): void
    {
        Schema::table('licenses', function (Blueprint $table) {
            $table->json('alert_days')->nullable();
        });
        Schema::table('license_alerts', function (Blueprint $table) {
            $table->dropIndex(['license_id', 'expires_at']);
            $table->integer('threshold')->default(0);
        });
    }
};
