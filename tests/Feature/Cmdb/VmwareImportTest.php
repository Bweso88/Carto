<?php

namespace Tests\Feature\Cmdb;

use App\Enums\ServerKind;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Import\ServerSheetImporter;
use App\Support\Spreadsheet\SpreadsheetReader;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\XlsxBuilder;
use Tests\TestCase;

/** Import d'un inventaire VMware exporté par RVTools (onglet vInfo). Données fictives. */
class VmwareImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['VM', 'Powerstate', 'Template', 'DNS Name', 'CPUs', 'Memory', 'NICs', 'Disks', 'Total disk capacity MiB',
        'Primary IP Address', 'Network #1', 'Network #2', 'Network #3', 'Annotation', 'Datacenter', 'Cluster', 'Host',
        'OS according to the configuration file', 'OS according to the VMware Tools'];

    private function sheet(): array
    {
        $dc = 'Datacenter Siège';
        $dr = 'Secours Nord';
        $backup = 'Last backup: [12/08/2026 19:17:53]; Veeam server: [SRV-SAUV]; Job: [Job_Quotidien]; Repository: [depot]';

        return [
            self::HEADERS,
            ['APP-WEB', 'poweredOn', 'False', 'app-web.exemple.lan', '6', '16384', '1', '4', '461824', '10.99.0.10', 'PG_Vlan9', null, null, $backup, $dc, 'PROD-CL', 'hyp1.exemple.lan', 'Red Hat Enterprise Linux 9 (64-bit)', null],
            ['APP-WEB_replica', 'poweredOff', 'False', null, '6', '16384', '1', '4', '461824', null, 'PG_Vlan9', null, null, $backup, $dr, 'PROD-CL DR', 'hyp9.exemple.lan', 'Red Hat Enterprise Linux 9 (64-bit)', null],
            ['LB-01', 'poweredOn', 'False', 'lb-01', '4', '8192', '3', '1', '83968', '10.99.98.2', 'PG_Vlan98_Mgmt', 'Not connected', 'PG_Vlan9', 'Répartiteur de charge', $dc, 'PROD-CL', 'hyp1.exemple.lan', 'Other 3.x or later Linux (64-bit)', 'CentOS 7 (64-bit)'],
            ['Test-Lab', 'poweredOff', 'False', null, '2', '4096', '1', '1', '76800', null, 'PG_Vlan99', null, null, null, $dc, 'PROD-CL', 'hyp2.exemple.lan', null, 'Microsoft Windows Server 2019 (64-bit)'],
            ['Modele W2K19', 'poweredOff', 'True', null, '4', '8192', '1', '1', '92160', null, 'PG_Vlan9', null, null, null, $dc, 'PROD-CL', 'hyp1.exemple.lan', 'Microsoft Windows Server 2019 (64-bit)', null],
            ['vCLS-1234', 'poweredOn', 'False', null, '1', '160', '0', '0', '0', null, null, null, null, null, $dc, 'PROD-CL', 'hyp1.exemple.lan', 'VMware Photon CRX (64-bit)', null],
        ];
    }

    private function analyze(): array
    {
        return app(ServerSheetImporter::class)->analyze(SpreadsheetReader::read(XlsxBuilder::make($this->sheet())));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceSeeder::class);
    }

    public function test_rvtools_inventory_is_recognised_and_system_vms_are_skipped(): void
    {
        $plan = $this->analyze();

        $this->assertSame('vmware', $plan['source']);
        $this->assertSame(['Modele W2K19', 'vCLS-1234'], array_column($plan['skipped'], 'name'));
        $this->assertSame(['create' => 4, 'update' => 0, 'restore' => 0, 'unchanged' => 0, 'error' => 0], $plan['summary']);
        $this->assertArrayHasKey('network', $plan['columns']);
        $this->assertSame(0, Server::count());
    }

    public function test_virtual_machines_are_created_with_hardware_network_host_and_site(): void
    {
        $importer = app(ServerSheetImporter::class);
        $importer->apply($this->analyze());

        $web = Server::where('hostname', 'APP-WEB')->with(['host', 'site', 'os', 'ipAddresses'])->sole();
        $this->assertSame(ServerKind::Virtual, $web->kind);
        $this->assertSame(ServerStatus::Active, $web->status);
        $this->assertSame('app-web.exemple.lan', $web->fqdn);
        $this->assertSame([6, 16, 451, 4, 1], [$web->cpu_cores, $web->ram_gb, $web->storage_gb, $web->disk_count, $web->nic_count]);
        $this->assertSame(['PG_Vlan9'], $web->networks);
        $this->assertSame('PROD-CL', $web->cluster);
        $this->assertSame('hyp1', $web->host->hostname);
        $this->assertSame('Datacenter Siège', $web->site->name);
        $this->assertSame('Red Hat Enterprise Linux 9', $web->os->label());
        $this->assertSame('PG_Vlan9', $web->ipAddresses->sole()->label);
        $this->assertSame('Sauvegarde Veeam : job Job_Quotidien (serveur SRV-SAUV).', $web->description);

        // Réplica Veeam : état « Secours », sur l'hôte et le site de secours
        $replica = Server::where('hostname', 'APP-WEB_replica')->with('host', 'site')->sole();
        $this->assertSame(ServerStatus::Standby, $replica->status);
        $this->assertSame(['hyp9', 'Secours Nord'], [$replica->host->hostname, $replica->site->name]);
        $this->assertStringStartsWith('Réplica Veeam de APP-WEB', $replica->description);

        // Plusieurs réseaux (« Not connected » écarté), OS VMware « Other Linux »
        $lb = Server::where('hostname', 'LB-01')->with('os')->sole();
        $this->assertSame(['PG_Vlan98_Mgmt', 'PG_Vlan9'], $lb->networks);
        $this->assertNull($lb->fqdn);
        $this->assertSame('Linux (autre)', $lb->os->name);

        // VM éteinte, OS lu dans les VMware Tools à défaut de la configuration
        $lab = Server::where('hostname', 'Test-Lab')->with('os', 'environment')->sole();
        $this->assertSame(ServerStatus::Stopped, $lab->status);
        $this->assertSame('Windows Server 2019', $lab->os->label());
        $this->assertSame('RECETTE', $lab->environment->code);

        // Hôtes créés comme serveurs physiques, sur le site de leurs VM
        $hyp = Server::where('hostname', 'hyp9')->with('site')->sole();
        $this->assertSame(ServerKind::Physical, $hyp->kind);
        $this->assertSame('Secours Nord', $hyp->site->name);

        $this->assertSame(0, Server::whereIn('hostname', ['Modele W2K19', 'vCLS-1234'])->count());
        $this->assertSame([], array_filter($this->analyze()['summary'], fn ($n, $k) => $k !== 'unchanged' && $n > 0, ARRAY_FILTER_USE_BOTH));
    }

    public function test_existing_servers_are_updated_and_matched_loosely(): void
    {
        $site = Site::create(['name' => 'Site principal du Siège']);
        Site::create(['name' => 'Annexe Nord']);
        $existing = Server::factory()->create(['hostname' => 'app-web', 'description' => 'Portail clients', 'site_id' => $site->id, 'cpu_cores' => 2]);
        $host = Server::factory()->create(['hostname' => 'Srv-hyp1', 'kind' => ServerKind::Physical]);

        $plan = $this->analyze();
        $row = collect($plan['rows'])->firstWhere('hostname', 'APP-WEB');

        $this->assertSame('update', $row['action']);
        $this->assertContains(['field' => 'CPU', 'before' => '2', 'after' => '6'], $row['changes']);
        $this->assertContains('Hôte « hyp1 » associé à Srv-hyp1 (nom approchant).', $row['warnings']);
        $this->assertContains('Site « Datacenter Siège » associé au site existant « Site principal du Siège » (nom approchant).', $row['warnings']);

        app(ServerSheetImporter::class)->apply($plan);
        $existing->refresh();

        $this->assertSame($host->id, $existing->host_id);
        $this->assertSame($site->id, $existing->site_id);
        $this->assertSame(6, $existing->cpu_cores);
        $this->assertSame('Portail clients', $existing->description); // une description existante n'est jamais remplacée par l'annotation
        $this->assertSame(0, Server::where('hostname', 'hyp1')->count());
    }

    public function test_vlan_is_shown_searchable_and_editable(): void
    {
        app(ServerSheetImporter::class)->apply($this->analyze());
        $editor = User::factory()->editor()->create();
        $lb = Server::where('hostname', 'LB-01')->sole();

        $this->actingAs($editor)->get(route('servers.index', ['search' => 'vlan98']))
            ->assertInertia(fn (Assert $page) => $page->has('servers.data', 1)
                ->where('servers.data.0.hostname', 'LB-01')
                ->where('servers.data.0.vlans', [98, 9]));

        $this->actingAs($editor)->put(route('servers.update', $lb), [
            'hostname' => 'LB-01', 'kind' => 'virtual', 'status' => 'active',
            'networks_text' => "PG_Vlan12\nPG_Vlan9", 'disk_count' => 2, 'nic_count' => 2, 'cluster' => 'PROD-CL',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['PG_Vlan12', 'PG_Vlan9'], $lb->fresh()->networks);
        $this->actingAs($editor)->get(route('servers.edit', $lb))
            ->assertInertia(fn (Assert $page) => $page->where('values.networks_text', "PG_Vlan12\nPG_Vlan9")->where('values.disk_count', 2));
    }

    public function test_the_upload_screen_accepts_the_inventory(): void
    {
        $editor = User::factory()->editor()->create();
        $file = new UploadedFile(XlsxBuilder::make($this->sheet()), 'Inventaire_vmware.xlsx', null, null, true);

        $this->actingAs($editor)->post(route('servers.import.preview'), ['file' => $file, 'environment' => 'PROD'])->assertRedirect();
        $this->actingAs($editor)->get(route('servers.import'))
            ->assertInertia(fn (Assert $page) => $page->where('pending.plan.source', 'vmware')->has('pending.plan.skipped', 2));
    }
}
