<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Champs issus des inventaires VMware (RVTools) : nombre de disques et de cartes réseau,
 * réseaux / VLAN (groupes de ports) et cluster de virtualisation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedSmallInteger('disk_count')->nullable()->after('storage_gb');
            $table->unsignedSmallInteger('nic_count')->nullable()->after('disk_count');
            $table->json('networks')->nullable()->after('nic_count')->comment('Réseaux / VLAN, ex. ["PG_Vlan9"]');
            $table->string('cluster', 100)->nullable()->after('networks')->comment('Cluster de virtualisation');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['disk_count', 'nic_count', 'networks', 'cluster']);
        });
    }
};
