<?php

namespace App\Services\Import;

use App\Support\Normalize;

/**
 * Inventaire VMware exporté par RVTools (onglet vInfo) : en-têtes anglais, mémoire et disques
 * en Mio, hôte en nom complet. Ce traducteur le convertit en tableau « serveurs » standard,
 * que ServerSheetImporter sait lire, et écarte ce qui n'est pas un serveur (modèles, VM vCLS).
 */
final class VmwareInventory
{
    /** @param list<string|null> $headers */
    public static function detect(array $headers): bool
    {
        $keys = array_map(fn ($h) => Normalize::key($h), $headers);

        return in_array('vm', $keys, true) && in_array('powerstate', $keys, true) && in_array('host', $keys, true);
    }

    /**
     * @param  list<list<string|null>>  $rows  première ligne = en-têtes RVTools
     * @return array{rows: list<list<string|null>>, skipped: list<array{name: string, reason: string}>}
     */
    public static function convert(array $rows): array
    {
        $headers = array_shift($rows);
        $col = [];
        foreach ($headers as $i => $h) {
            $col[Normalize::key($h)] ??= $i;
        }
        $get = fn (array $r, string $key) => isset($col[$key]) ? (trim((string) ($r[$col[$key]] ?? '')) ?: null) : null;

        $out = [[
            'Serveur', 'FQDN', 'Type', 'Statut', 'Adresse IP', 'Réseau', 'CPU', 'RAM (Go)', 'Stockage (Go)',
            'Disques', 'Cartes réseau', 'Système', 'Site', 'Cluster', 'Hôte', 'Annotation',
        ]];
        $skipped = [];

        foreach ($rows as $r) {
            $name = $get($r, 'vm');
            if ($name === null) {
                continue;
            }
            if (strcasecmp((string) $get($r, 'template'), 'true') === 0) {
                $skipped[] = ['name' => $name, 'reason' => 'modèle de VM (template)'];

                continue;
            }
            if (preg_match('/^vcls-/i', $name)) {
                $skipped[] = ['name' => $name, 'reason' => 'VM système du cluster VMware (vCLS)'];

                continue;
            }

            $replicaOf = preg_match('/^(.+?)[_-]replica$/i', $name, $m) ? $m[1] : null;
            $poweredOn = strcasecmp((string) $get($r, 'powerstate'), 'poweredOn') === 0;
            $status = match (true) {
                $replicaOf !== null => 'Secours',
                $poweredOn => 'En service',
                default => 'Arrêté',
            };

            $networks = [];
            for ($n = 1; $n <= 10; $n++) {
                $net = $get($r, "network {$n}");
                if ($net !== null && strcasecmp($net, 'Not connected') !== 0 && ! in_array($net, $networks, true)) {
                    $networks[] = $net;
                }
            }

            $dns = $get($r, 'dns name');
            $host = $get($r, 'host');

            $out[] = [
                $name,
                $dns !== null && str_contains($dns, '.') ? mb_strtolower($dns) : null,
                'Virtuel',
                $status,
                $get($r, 'primary ip address'),
                implode(', ', $networks) ?: null,
                $get($r, 'cpus'),
                self::mibToGb($get($r, 'memory')),
                self::mibToGb($get($r, 'total disk capacity mib')),
                $get($r, 'disks'),
                $get($r, 'nics'),
                // OS déclaré dans la configuration de la VM, sinon celui remonté par les VMware Tools
                $get($r, 'os according to the configuration file') ?? $get($r, 'os according to the vmware tools'),
                $get($r, 'datacenter'),
                $get($r, 'cluster'),
                $host !== null ? explode('.', $host)[0] : null,
                self::annotation($get($r, 'annotation'), $replicaOf),
            ];
        }

        return ['rows' => $out, 'skipped' => $skipped];
    }

    private static function mibToGb(?string $mib): ?string
    {
        return is_numeric($mib) && (float) $mib > 0 ? (string) max(1, (int) round((float) $mib / 1024)) : null;
    }

    /** Garde l'information durable (job de sauvegarde, rôle), pas la date du dernier passage. */
    private static function annotation(?string $text, ?string $replicaOf): ?string
    {
        $parts = [];
        if ($replicaOf !== null) {
            $parts[] = "Réplica Veeam de {$replicaOf} (site de secours).";
        }
        if ($text !== null) {
            if (preg_match('/Job:\s*\[([^\]]+)\]/i', $text, $job)) {
                $server = preg_match('/Veeam server:\s*\[([^\]]+)\]/i', $text, $s) ? " (serveur {$s[1]})" : '';
                $parts[] = "Sauvegarde Veeam : job {$job[1]}{$server}.";
            } elseif (! preg_match('/^Last backup/i', $text)) {
                $parts[] = mb_substr(preg_replace('/\s+/', ' ', $text), 0, 300);
            }
        }

        return $parts ? implode(' ', $parts) : null;
    }
}
