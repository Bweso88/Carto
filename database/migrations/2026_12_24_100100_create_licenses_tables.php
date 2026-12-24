<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gestion des licences : contrats logiciels, abonnements, maintenances et certificats,
 * avec leurs échéances et les personnes à prévenir avant expiration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licenses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('reference')->nullable()->comment('N° de contrat, de commande ou de licence');
            $table->string('type', 20)->default('subscription');
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('quantity')->nullable();
            $table->string('metric', 60)->nullable()->comment('Unité : utilisateurs, cœurs, postes…');
            $table->decimal('cost', 14, 2)->nullable();
            $table->string('currency', 3)->default('XAF');
            $table->string('billing_period', 12)->nullable()->comment('annual, monthly, once');
            $table->date('starts_at')->nullable();
            $table->date('expires_at')->nullable()->index();
            $table->boolean('auto_renew')->default(false);
            $table->json('alert_days')->nullable()->comment('Jours avant échéance déclenchant une alerte');
            $table->json('extra_recipients')->nullable()->comment('Adresses e-mail sans compte MeriMap');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('license_user', function (Blueprint $table) {
            $table->foreignId('license_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['license_id', 'user_id']);
        });

        // Historique : une alerte par licence, échéance et seuil — jamais deux fois
        Schema::create('license_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->constrained()->cascadeOnDelete();
            $table->date('expires_at');
            $table->integer('threshold');
            $table->integer('days_left');
            $table->json('recipients');
            $table->timestamp('sent_at');
            $table->unique(['license_id', 'expires_at', 'threshold']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_alerts');
        Schema::dropIfExists('license_user');
        Schema::dropIfExists('licenses');
    }
};
