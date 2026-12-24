<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    AlarmClock,
    BadgeAlert,
    Download,
    KeyRound,
    Plus,
    Search,
    Users,
    Wallet,
    X,
} from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/cmdb/EmptyState.vue';
import KpiCard from '@/components/cmdb/KpiCard.vue';
import NativeSelect from '@/components/cmdb/NativeSelect.vue';
import PageHeader from '@/components/cmdb/PageHeader.vue';
import Pagination from '@/components/cmdb/Pagination.vue';
import SortHeader from '@/components/cmdb/SortHeader.vue';
import ToneBadge from '@/components/cmdb/ToneBadge.vue';
import DeadlineBadge from '@/components/licenses/DeadlineBadge.vue';
import { formatDate, formatMoney } from '@/components/licenses/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useListFilters } from '@/composables/useListFilters';
import licenses from '@/routes/licenses';
import type { License, Option, Paginated } from '@/types/cmdb';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Licences', href: licenses.index() }] },
});

type Filters = {
    search?: string | null;
    status?: string | null;
    type?: string | null;
    vendor?: string | null;
    sort?: string | null;
};

const props = defineProps<{
    licenses: Paginated<License>;
    filters: Filters;
    kpis: {
        total: number;
        expired: number;
        critical: number;
        expiring: number;
        annual_cost: { currency: string; amount: number }[];
    };
    options: {
        licenseTypes: Option[];
        licenseStatuses: Option[];
        vendors: Option[];
    };
}>();

const canEdit = computed(() => usePage().props.auth.can.editCmdb);
const { filters, reset, active } = useListFilters(licenses.index().url, {
    search: null,
    status: null,
    type: null,
    vendor: null,
    sort: null,
    ...props.filters,
} as Filters);

const statusOptions = computed(() => [
    { value: 'due', label: 'À renouveler (< 90 j ou expirée)' },
    ...props.options.licenseStatuses,
]);
const exportUrl = computed(
    () =>
        licenses.export({
            query: Object.fromEntries(
                Object.entries(filters).filter(([, v]) => v),
            ),
        }).url,
);
// Montant compact pour la carte (« 59,2 M FCFA »), détail exact au survol
const compact = (amount: number, currency: string) =>
    `${new Intl.NumberFormat('fr-FR', { notation: 'compact', maximumFractionDigits: 1 }).format(amount)} ${currency === 'XAF' ? 'FCFA' : currency}`;
const budget = computed(
    () =>
        props.kpis.annual_cost
            .map((c) => compact(c.amount, c.currency))
            .join(' + ') || '—',
);
const budgetHint = computed(
    () =>
        props.kpis.annual_cost
            .map((c) => formatMoney(c.amount, c.currency))
            .join(' + ') || `${props.kpis.total} licence(s) suivie(s)`,
);
</script>

<template>
    <Head title="Licences" />

    <div class="flex flex-1 flex-col gap-4 p-4 md:p-6">
        <PageHeader
            eyebrow="Gestion des actifs"
            title="Licences & contrats"
            description="Abonnements, licences, maintenances et certificats : échéances et alertes aux personnes désignées."
        >
            <template #actions>
                <Button variant="outline" size="sm" as="a" :href="exportUrl"
                    ><Download /> Exporter CSV</Button
                >
                <Button v-if="canEdit" size="sm" as-child>
                    <Link :href="licenses.create()"
                        ><Plus /> Nouvelle licence</Link
                    >
                </Button>
            </template>
        </PageHeader>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <KpiCard
                label="Expirées"
                :value="kpis.expired"
                :icon="BadgeAlert"
                :tone="kpis.expired ? 'danger' : 'default'"
                hint="à renouveler en urgence"
                :href="licenses.index({ query: { status: 'expired' } })"
            />
            <KpiCard
                label="Échéance < 30 jours"
                :value="kpis.critical"
                :icon="AlarmClock"
                :tone="kpis.critical ? 'danger' : 'default'"
                hint="rappels chaque semaine"
                :href="licenses.index({ query: { status: 'critical' } })"
            />
            <KpiCard
                label="Échéance < 90 jours"
                :value="kpis.expiring"
                :icon="AlarmClock"
                :tone="kpis.expiring ? 'warning' : 'default'"
                hint="à anticiper"
                :href="licenses.index({ query: { status: 'expiring' } })"
            />
            <KpiCard
                label="Budget annuel en cours"
                :value="budget"
                :icon="Wallet"
                :hint="budgetHint"
            />
        </div>

        <div
            class="flex flex-wrap items-center gap-2 rounded-md border bg-card p-3"
        >
            <div class="relative min-w-56 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Licence, référence, éditeur, application…"
                    class="pl-8"
                    aria-label="Rechercher"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                :options="statusOptions"
                placeholder="Toutes les échéances"
                class="w-56"
                aria-label="Échéance"
            />
            <NativeSelect
                v-model="filters.type"
                :options="options.licenseTypes"
                placeholder="Tous les types"
                class="w-48"
                aria-label="Type"
            />
            <NativeSelect
                v-model="filters.vendor"
                :options="options.vendors"
                placeholder="Tous les éditeurs"
                class="w-44"
                aria-label="Éditeur"
            />
            <Button v-if="active()" variant="ghost" size="sm" @click="reset"
                ><X /> Réinitialiser</Button
            >
        </div>

        <div class="overflow-hidden rounded-md border bg-card">
            <div class="overflow-x-auto">
                <table v-if="props.licenses.data.length" class="w-full text-sm">
                    <thead
                        class="border-b bg-muted/50 font-mono text-[11px] tracking-wider text-muted-foreground"
                    >
                        <tr class="text-left">
                            <th class="px-4 py-2.5 font-medium">
                                <SortHeader
                                    label="Licence"
                                    column="name"
                                    :sort="filters.sort"
                                    @sort="filters.sort = $event"
                                />
                            </th>
                            <th class="px-4 py-2.5 font-medium uppercase">
                                Éditeur / application
                            </th>
                            <th class="px-4 py-2.5 font-medium uppercase">
                                Quantité
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                <SortHeader
                                    label="Coût"
                                    column="cost"
                                    :sort="filters.sort"
                                    @sort="filters.sort = $event"
                                />
                            </th>
                            <th class="px-4 py-2.5 font-medium">
                                <SortHeader
                                    label="Échéance"
                                    column="expires"
                                    :sort="filters.sort ?? 'expires'"
                                    @sort="filters.sort = $event"
                                />
                            </th>
                            <th
                                class="px-4 py-2.5 text-right font-medium uppercase"
                            >
                                Alertes
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border/60">
                        <tr
                            v-for="l in props.licenses.data"
                            :key="l.id"
                            class="group hover:bg-muted/40"
                            :class="
                                l.days_left !== null && l.days_left < 0
                                    ? 'bg-red-50/60 dark:bg-red-950/20'
                                    : ''
                            "
                        >
                            <td class="px-4 py-2.5">
                                <Link
                                    :href="licenses.show(l.id)"
                                    class="font-medium group-hover:text-primary"
                                    >{{ l.name }}</Link
                                >
                                <div
                                    class="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground"
                                >
                                    <span>{{ l.type?.label }}</span>
                                    <span v-if="l.reference" class="font-mono"
                                        >· {{ l.reference }}</span
                                    >
                                </div>
                            </td>
                            <td class="px-4 py-2.5 text-sm">
                                {{ l.vendor?.name ?? '—' }}
                                <div
                                    v-if="l.application"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ l.application.name }}
                                </div>
                            </td>
                            <td class="px-4 py-2.5 text-sm">
                                <template v-if="l.quantity"
                                    >{{ l.quantity }}
                                    <span
                                        class="text-xs text-muted-foreground"
                                        >{{ l.metric }}</span
                                    ></template
                                >
                                <span v-else class="text-muted-foreground/60"
                                    >—</span
                                >
                            </td>
                            <td
                                class="px-4 py-2.5 text-right font-mono text-xs whitespace-nowrap tabular-nums"
                            >
                                {{ formatMoney(l.cost, l.currency) }}
                                <div
                                    v-if="l.billing_period && l.cost !== null"
                                    class="font-sans text-[11px] text-muted-foreground"
                                >
                                    {{ l.billing_period.label }}
                                </div>
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap">
                                <div class="text-sm">
                                    {{ formatDate(l.expires_at) }}
                                </div>
                                <DeadlineBadge :days="l.days_left" />
                                <ToneBadge
                                    v-if="l.auto_renew"
                                    tone="info"
                                    class="ml-1"
                                    >auto</ToneBadge
                                >
                            </td>
                            <td
                                class="px-4 py-2.5 text-right text-xs whitespace-nowrap text-muted-foreground"
                            >
                                <span
                                    class="inline-flex items-center gap-1"
                                    :title="
                                        l.recipients_count
                                            ? 'Personnes prévenues'
                                            : 'Personne de désigné : les administrateurs sont prévenus'
                                    "
                                >
                                    <Users class="size-3.5" />
                                    {{ l.recipients_count || 'admins' }}
                                </span>
                                <div
                                    v-if="l.next_alert"
                                    class="font-mono text-[11px]"
                                    :class="
                                        l.reminding
                                            ? 'text-amber-700 dark:text-amber-300'
                                            : ''
                                    "
                                    :title="
                                        l.reminding
                                            ? 'Rappel chaque semaine jusqu\'au renouvellement'
                                            : 'Début des rappels hebdomadaires'
                                    "
                                >
                                    {{ l.reminding ? 'rappel' : 'dès le' }}
                                    {{ formatDate(l.next_alert) }}
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <EmptyState
                    v-else
                    :icon="KeyRound"
                    title="Aucune licence"
                    :description="
                        active()
                            ? 'Aucune licence ne correspond à ces filtres.'
                            : 'Enregistrez vos licences et contrats : MeriMap préviendra les personnes désignées avant chaque échéance.'
                    "
                />
            </div>
            <Pagination :page="props.licenses" noun="licences" />
        </div>
    </div>
</template>
