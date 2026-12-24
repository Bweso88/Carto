<?php

namespace App\Services\Import;

use App\Enums\ServerKind;
use App\Enums\ServerStatus;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Support\Normalize;
use App\Support\TechnologyResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Import de serveurs depuis un tableau (Excel ou CSV), en deux temps :
 *   1. analyze() : lit, interprète et compare avec la base — n'écrit RIEN, produit un plan (aperçu) ;
 *   2. apply()   : exécute le plan dans une transaction.
 *
 * Un serveur déjà présent (même nom d'hôte, sans tenir compte des majuscules) est complété :
 * les cellules vides du fichier n'effacent jamais une valeur existante.
 */
final class ServerSheetImporter
{
    /** En-têtes reconnus (comparés sans accents ni majuscules). */
    private const COLUMNS = [
        'hostname' => ['serveur', 'serveurs', 'nom', 'nom du serveur', 'hostname', 'host name', 'server', 'machine', 'nom d hote'],
        'ip' => ['ip', 'adresse ip', 'adresses ip', 'ip address', 'adresse', '@ip'],
        'os' => ['os', 'systeme', 'systeme d exploitation', 'operating system', 'version os'],
        'kind' => ['type', 'type de serveur', 'nature'],
        'site' => ['localisation', 'site', 'emplacement', 'salle', 'datacenter', 'lieu'],
        'criticality' => ['criticite', 'criticality', 'tier', 'niveau de criticite'],
        'environment' => ['environnement', 'env', 'environment'],
        'description' => ['description', 'commentaire', 'commentaires', 'notes', 'remarque', 'remarques', 'role'],
        'host' => ['hote', 'hyperviseur', 'host', 'serveur hote', 'hote physique'],
        'fqdn' => ['fqdn', 'nom dns', 'dns', 'dns name', 'nom complet'],
        'status' => ['statut', 'etat', 'status', 'etat du serveur'],
        'network' => ['reseau', 'reseaux', 'vlan', 'vlans', 'network', 'networks', 'reseau vlan', 'port group'],
        'cpu' => ['cpu', 'cpus', 'vcpu', 'coeurs', 'coeurs cpu', 'nb cpu', 'processeurs'],
        'ram' => ['ram', 'ram go', 'memoire', 'memoire go', 'memoire ram'],
        'storage' => ['stockage', 'stockage go', 'capacite disque', 'capacite disque go', 'disque go', 'espace disque'],
        'disks' => ['disques', 'nb disques', 'nombre de disques'],
        'nics' => ['cartes reseau', 'nb cartes reseau', 'interfaces reseau', 'nics'],
        'cluster' => ['cluster', 'cluster vmware', 'cluster de virtualisation'],
        'annotation' => ['annotation', 'annotations'],
    ];

    /** Mots trop génériques pour rapprocher deux noms de site. */
    private const SITE_STOP_WORDS = ['datacenter', 'data', 'center', 'centre', 'site', 'salle', 'serveurs', 'serveur', 'informatique', 'des', 'les'];

    /**
     * @param  list<list<string|null>>  $rows  première ligne = en-têtes
     * @return array{columns: array<string, string>, unknown_columns: list<string>, rows: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function analyze(array $rows, string $defaultEnvironment = 'PROD'): array
    {
        if (count($rows) < 2) {
            throw new RuntimeException('Le fichier ne contient aucune ligne de données.');
        }

        // Inventaire VMware (RVTools) : converti en tableau standard, modèles et VM système écartés
        $source = null;
        $skipped = [];
        if (VmwareInventory::detect($rows[0])) {
            ['rows' => $rows, 'skipped' => $skipped] = VmwareInventory::convert($rows);
            $source = 'vmware';
        }

        [$map, $unknown] = $this->mapHeaders(array_shift($rows));
        if (! isset($map['hostname'])) {
            throw new RuntimeException('Colonne du nom de serveur introuvable : la première ligne doit contenir un en-tête « Serveur » (ou « Nom », « Hostname »).');
        }

        $environments = Environment::all();
        $defaultEnv = $environments->first(fn ($e) => strcasecmp($e->code, $defaultEnvironment) === 0);
        $existing = Server::withTrashed()->with(['ipAddresses', 'os', 'site', 'environment', 'host'])->get()
            ->keyBy(fn (Server $s) => mb_strtolower($s->hostname));
        $sites = Site::all();
        $siteNotices = [];
        $inFile = [];
        $plan = [];

        foreach ($rows as $i => $cells) {
            $line = $i + 2; // numéro de ligne tel qu'affiché dans Excel
            $get = fn (string $field) => isset($map[$field]) ? ($cells[$map[$field]] ?? null) : null;
            $warnings = [];

            $hostname = trim((string) $get('hostname'));
            if ($hostname === '') {
                $plan[] = ['line' => $line, 'hostname' => null, 'action' => 'error', 'errors' => ['Nom de serveur vide.'], 'warnings' => [], 'changes' => []];

                continue;
            }
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-_]*$/', $hostname)) {
                $plan[] = ['line' => $line, 'hostname' => $hostname, 'action' => 'error', 'errors' => ['Nom de serveur invalide (lettres, chiffres, points, tirets et soulignés uniquement).'], 'warnings' => [], 'changes' => []];

                continue;
            }
            $key = mb_strtolower($hostname);
            if (isset($inFile[$key])) {
                $plan[] = ['line' => $line, 'hostname' => $hostname, 'action' => 'error', 'errors' => ["Doublon : déjà présent ligne {$inFile[$key]}."], 'warnings' => [], 'changes' => []];

                continue;
            }
            $inFile[$key] = $line;

            // Interprétation des cellules
            $ips = [];
            foreach (preg_split('/[\s,;\/|]+/', (string) $get('ip'), -1, PREG_SPLIT_NO_EMPTY) as $candidate) {
                filter_var($candidate, FILTER_VALIDATE_IP) ? $ips[] = $candidate : $warnings[] = "Adresse IP ignorée : « {$candidate} ».";
            }

            $osLabel = $get('os');
            $os = Normalize::operatingSystem($osLabel);
            $osText = $os ? trim(implode(' ', $os)) : null;

            $kind = Normalize::serverKind($get('kind'));
            if ($get('kind') !== null && $kind === null) {
                $warnings[] = "Type « {$get('kind')} » non reconnu : « Virtuel » par défaut.";
            }

            $criticality = Normalize::criticality($get('criticality'));

            $status = Normalize::serverStatus($get('status'));
            if ($get('status') !== null && $status === null) {
                $warnings[] = "Statut « {$get('status')} » non reconnu : ignoré.";
            }

            $networks = array_values(array_unique(preg_split('/\s*[,;\n]+\s*/', trim((string) $get('network')), -1, PREG_SPLIT_NO_EMPTY)));

            $site = $get('site');
            if ($site !== null && ($match = $this->matchSite($site, $sites)) && $match !== $site) {
                if (! isset($siteNotices[$site])) {
                    $warnings[] = "Site « {$site} » associé au site existant « {$match} » (nom approchant).";
                    $siteNotices[$site] = true;
                }
                $site = $match;
            } elseif ($site !== null && ! $sites->contains(fn (Site $s) => Normalize::key($s->name) === Normalize::key($site)) && ! isset($siteNotices[$site])) {
                $warnings[] = "Site « {$site} » inconnu : il sera créé.";
                $siteNotices[$site] = true;
            }

            $fqdn = $get('fqdn');
            if ($fqdn !== null && ! preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-_]*$/', $fqdn)) {
                $warnings[] = "FQDN « {$fqdn} » ignoré.";
                $fqdn = null;
            }

            $envCode = null;
            if ($label = $get('environment')) {
                $env = $environments->first(fn ($e) => Normalize::key($e->code) === Normalize::key($label) || Normalize::key($e->name) === Normalize::key($label));
                $env ? $envCode = $env->code : $warnings[] = "Environnement « {$label} » inconnu : environnement par défaut.";
            } elseif (preg_match('/test|recette|preprod|(^|[-_.])dev([-_.]|\d|$)/i', $hostname, $m)) {
                // Nom évocateur d'un serveur hors production (ex. « paie-test »)
                $guess = match (true) {
                    stripos($m[0], 'preprod') !== false => 'PREPROD',
                    stripos($m[0], 'dev') !== false => 'DEV',
                    default => 'RECETTE',
                };
                if ($environments->contains('code', $guess)) {
                    $envCode = $guess;
                    $warnings[] = "Environnement déduit du nom : {$guess}.";
                }
            }

            $current = $existing->get($key);
            $new = [
                'hostname' => $hostname,
                'ips' => $ips,
                'os' => $osText,
                'os_label' => $osLabel,
                'kind' => ($kind ?? ($current ? null : ServerKind::Virtual))?->value,
                'site' => $site,
                'criticality' => $criticality?->value,
                'status' => $status?->value,
                'fqdn' => $fqdn !== null ? mb_strtolower($fqdn) : null,
                'networks' => $networks,
                'cpu' => self::number($get('cpu')),
                'ram' => self::number($get('ram')),
                'storage' => self::number($get('storage')),
                'disks' => self::number($get('disks')),
                'nics' => self::number($get('nics')),
                'cluster' => $get('cluster'),
                // Annotation : ne complète que les fiches sans description
                'annotation' => ! $get('description') && ! $current?->description ? $get('annotation') : null,
                'environment' => $envCode ?? ($current ? null : $defaultEnv?->code),
                'description' => $get('description'),
                'host' => $get('host'),
            ];

            if ($os && ($catalog = TechnologyResolver::operatingSystem($osLabel, create: false)) && $catalog->isObsolete()) {
                $warnings[] = "{$catalog->label()} est en fin de vie.";
            }

            // Comparaison avec l'existant : seules les valeurs renseignées dans le fichier comptent
            $changes = [];
            $compare = function (string $field, ?string $before, ?string $after, string $label) use (&$changes) {
                if ($after !== null && $after !== '' && mb_strtolower((string) $before) !== mb_strtolower($after)) {
                    $changes[] = ['field' => $label, 'before' => $before, 'after' => $after];
                }
            };
            $compare('kind', $current?->kind?->label(), $new['kind'] ? ServerKind::from($new['kind'])->label() : null, 'Type');
            $compare('os', $current?->os?->label(), $osText, 'Système');
            $compare('site', $current?->site?->name, $new['site'], 'Site');
            $compare('criticality', $current?->criticality?->label(), $criticality?->label(), 'Criticité');
            $compare('environment', $current?->environment?->code, $new['environment'], 'Environnement');
            $compare('description', $current?->description, $new['description'], 'Description');
            $compare('host', $current?->host?->hostname, $new['host'], 'Hôte');
            $compare('status', $current?->status?->label(), $status?->label(), 'Statut');
            $compare('fqdn', $current?->fqdn, $new['fqdn'], 'FQDN');
            $compare('cpu', self::str($current?->cpu_cores), self::str($new['cpu']), 'CPU');
            $compare('ram', self::str($current?->ram_gb), self::str($new['ram']), 'RAM (Go)');
            $compare('storage', self::str($current?->storage_gb), self::str($new['storage']), 'Stockage (Go)');
            $compare('disks', self::str($current?->disk_count), self::str($new['disks']), 'Disques');
            $compare('nics', self::str($current?->nic_count), self::str($new['nics']), 'Cartes réseau');
            $compare('networks', implode(', ', $current?->networks ?? []) ?: null, implode(', ', $networks) ?: null, 'Réseau / VLAN');
            $compare('cluster', $current?->cluster, $new['cluster'], 'Cluster');
            $compare('description', $current?->description, $new['annotation'], 'Description');
            $missingIps = array_values(array_diff($ips, $current?->ipAddresses->pluck('address')->all() ?? []));
            if ($missingIps) {
                $changes[] = ['field' => 'Adresse IP', 'before' => $current?->ipAddresses->pluck('address')->implode(', ') ?: null, 'after' => implode(', ', $missingIps)];
            }

            $action = match (true) {
                $current === null => 'create',
                $current->trashed() => 'restore',
                $changes !== [] => 'update',
                default => 'unchanged',
            };

            $plan[] = [
                'line' => $line,
                'hostname' => $hostname,
                'action' => $action,
                'data' => $new,
                'changes' => $current === null ? [] : $changes,
                'warnings' => $warnings,
                'errors' => [],
            ];
        }

        // Hôtes : doivent exister en base ou dans le fichier (nom exact ou approchant : « hyp01 » ↔ « Srv-hyp01 »)
        $knownHosts = $existing->keys()->merge(array_keys($inFile))->unique();
        $created = [];
        foreach ($plan as &$row) {
            $host = $row['data']['host'] ?? null;
            if (! $host) {
                continue;
            }
            $match = $this->matchHostname($host, $knownHosts);
            if ($match === null) {
                if (! isset($created[mb_strtolower($host)])) {
                    $row['warnings'][] = "Hôte « {$host} » introuvable : il sera créé comme serveur physique.";
                    $created[mb_strtolower($host)] = true;
                }

                continue;
            }
            $real = $existing->get($match)?->hostname ?? $match;
            if (strcasecmp($real, $host) !== 0) {
                $row['warnings'][] = "Hôte « {$host} » associé à {$real} (nom approchant).";
                // le changement affiché doit refléter le vrai nom
                foreach ($row['changes'] as $i => $c) {
                    if ($c['field'] === 'Hôte') {
                        strcasecmp((string) $c['before'], $real) === 0 ? array_splice($row['changes'], $i, 1) : $row['changes'][$i]['after'] = $real;
                    }
                }
                if ($row['action'] === 'update' && $row['changes'] === []) {
                    $row['action'] = 'unchanged';
                }
            }
            $row['data']['host'] = $real;
        }
        unset($row);

        $summary = ['create' => 0, 'update' => 0, 'restore' => 0, 'unchanged' => 0, 'error' => 0];
        foreach ($plan as $row) {
            $summary[$row['action']]++;
        }

        return [
            'source' => $source,
            'skipped' => $skipped,
            'columns' => $this->columnLabels($map),
            'unknown_columns' => $unknown,
            'rows' => $plan,
            'summary' => $summary,
        ];
    }

    /**
     * Exécute un plan produit par analyze().
     *
     * @param  array{rows: list<array<string, mixed>>}  $plan
     * @return array<string, int> nombre de serveurs créés, mis à jour, restaurés
     */
    public function apply(array $plan): array
    {
        $done = ['create' => 0, 'update' => 0, 'restore' => 0];

        DB::transaction(function () use ($plan, &$done) {
            $environments = Environment::all()->keyBy('code');
            $hostLinks = [];

            foreach ($plan['rows'] as $row) {
                if (! in_array($row['action'], ['create', 'update', 'restore'], true)) {
                    continue;
                }
                $d = $row['data'];
                $server = Server::withTrashed()->whereRaw('LOWER(hostname) = ?', [mb_strtolower($d['hostname'])])->first()
                    ?? new Server(['hostname' => $d['hostname']]);

                if ($server->trashed()) {
                    $server->restore();
                }
                $fill = array_filter([
                    'kind' => $d['kind'],
                    'status' => $d['status'] ?? null,
                    'fqdn' => $d['fqdn'] ?? null,
                    'cpu_cores' => $d['cpu'] ?? null,
                    'ram_gb' => $d['ram'] ?? null,
                    'storage_gb' => $d['storage'] ?? null,
                    'disk_count' => $d['disks'] ?? null,
                    'nic_count' => $d['nics'] ?? null,
                    'networks' => ($d['networks'] ?? []) ?: null,
                    'cluster' => $d['cluster'] ?? null,
                    'criticality' => $d['criticality'],
                    'description' => $d['description'] ?: ($server->description ? null : ($d['annotation'] ?? null)),
                    'environment_id' => $d['environment'] ? $environments->get($d['environment'])?->id : null,
                    'site_id' => $d['site'] ? Site::firstOrCreate(['name' => $d['site']])->id : null,
                    'os_id' => $d['os_label'] ? TechnologyResolver::operatingSystem($d['os_label'])?->id : null,
                ], fn ($v) => $v !== null && $v !== '');
                $server->fill($fill)->save();

                $hasPrimary = $server->ipAddresses()->where('is_primary', true)->exists();
                foreach ($d['ips'] as $i => $ip) {
                    $server->ipAddresses()->firstOrCreate(['address' => $ip], [
                        'is_primary' => ! $hasPrimary && $i === 0,
                        'label' => $i === 0 && ! empty($d['networks']) ? mb_substr($d['networks'][0], 0, 50) : null,
                    ]);
                }

                if ($d['host']) {
                    $hostLinks[$server->id] = [$d['host'], $server->site_id, $d['cluster'] ?? null];
                }
                $done[$row['action']]++;
            }

            // Liens VM -> hôte, une fois tous les serveurs créés
            foreach ($hostLinks as $serverId => [$hostname, $siteId, $cluster]) {
                $host = Server::whereRaw('LOWER(hostname) = ?', [mb_strtolower($hostname)])->first()
                    ?? Server::create([
                        'hostname' => $hostname, 'kind' => ServerKind::Physical, 'status' => ServerStatus::Active,
                        'site_id' => $siteId, 'cluster' => $cluster,
                        'description' => 'Hôte de virtualisation créé automatiquement lors d\'un import.',
                    ]);
                // Un hôte sans site prend celui de ses VM
                if ($host->site_id === null && $siteId !== null) {
                    $host->update(['site_id' => $siteId]);
                }
                if ($host->id !== $serverId) {
                    Server::whereKey($serverId)->update(['host_id' => $host->id]);
                }
            }
        });

        return $done;
    }

    private static function number(?string $value): ?int
    {
        return preg_match('/\d+(?:[.,]\d+)?/', (string) $value, $m) ? (int) round((float) str_replace(',', '.', $m[0])) : null;
    }

    private static function str(?int $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Nom d'hôte connu (en minuscules) correspondant à $name : exact, ou au préfixe « srv- » près.
     *
     * @param  Collection<int, string>  $known  noms en minuscules
     */
    private function matchHostname(string $name, $known): ?string
    {
        $lower = mb_strtolower($name);
        if ($known->contains($lower)) {
            return $lower;
        }
        $strip = fn (string $v) => preg_replace('/^(srv|serveur|server)\s+/', '', Normalize::key($v));
        $close = $known->filter(fn ($k) => $strip($k) === $strip($name))->values();

        return $close->count() === 1 ? $close->first() : null;
    }

    /**
     * Site existant correspondant à un libellé : même nom, ou un seul site partageant un mot distinctif
     * (« Annexe Secours » ↔ « Site Annexe »).
     *
     * @param  Collection<int, Site>  $sites
     */
    private function matchSite(string $label, $sites): ?string
    {
        $exact = $sites->first(fn (Site $s) => Normalize::key($s->name) === Normalize::key($label));
        if ($exact) {
            return $exact->name;
        }
        $words = fn (string $v) => array_values(array_filter(explode(' ', Normalize::key($v)), fn ($w) => mb_strlen($w) >= 4 && ! in_array($w, self::SITE_STOP_WORDS, true)));
        $mine = $words($label);
        // mots identiques ou l'un abrégeant l'autre (« FEDE » ↔ « Fédération »)
        $shares = fn (array $a, array $b) => collect($a)->contains(fn ($x) => collect($b)->contains(fn ($y) => str_starts_with($x, $y) || str_starts_with($y, $x)));
        $close = $sites->filter(fn (Site $s) => $shares($mine, $words($s->name)));

        return $close->count() === 1 ? $close->first()->name : null;
    }

    /**
     * @param  list<string|null>  $headers
     * @return array{0: array<string, int>, 1: list<string>}
     */
    private function mapHeaders(array $headers): array
    {
        $map = [];
        $unknown = [];
        foreach ($headers as $index => $header) {
            $key = Normalize::key($header);
            if ($key === '') {
                continue;
            }
            $field = null;
            foreach (self::COLUMNS as $candidate => $aliases) {
                if (in_array($key, $aliases, true)) {
                    $field = $candidate;
                    break;
                }
            }
            if ($field !== null && ! isset($map[$field])) {
                $map[$field] = $index;
            } else {
                $unknown[] = (string) $header;
            }
        }

        return [$map, $unknown];
    }

    /**
     * @param  array<string, int>  $map
     * @return array<string, string>
     */
    private function columnLabels(array $map): array
    {
        $labels = ['hostname' => 'Nom du serveur', 'ip' => 'Adresse IP', 'os' => 'Système', 'kind' => 'Type', 'site' => 'Site',
            'criticality' => 'Criticité', 'environment' => 'Environnement', 'description' => 'Description', 'host' => 'Hôte',
            'fqdn' => 'FQDN', 'status' => 'Statut', 'network' => 'Réseau / VLAN', 'cpu' => 'CPU', 'ram' => 'RAM (Go)',
            'storage' => 'Stockage (Go)', 'disks' => 'Disques', 'nics' => 'Cartes réseau', 'cluster' => 'Cluster', 'annotation' => 'Annotation'];

        return array_intersect_key($labels, $map);
    }
}
