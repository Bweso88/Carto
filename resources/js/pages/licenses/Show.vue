<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    BellRing,
    History,
    Mail,
    Pencil,
    Send,
    Trash2,
    UserRound,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import ConfirmDelete from '@/components/cmdb/ConfirmDelete.vue';
import DataItem from '@/components/cmdb/DataItem.vue';
import EnumBadge from '@/components/cmdb/EnumBadge.vue';
import PageHeader from '@/components/cmdb/PageHeader.vue';
import Panel from '@/components/cmdb/Panel.vue';
import ToneBadge from '@/components/cmdb/ToneBadge.vue';
import DeadlineBadge from '@/components/licenses/DeadlineBadge.vue';
import { formatDate, formatMoney } from '@/components/licenses/format';
import { Button } from '@/components/ui/button';
import applications from '@/routes/applications';
import licenses from '@/routes/licenses';
import type { License } from '@/types/cmdb';

const props = defineProps<{
    license: License;
    effectiveRecipients: { fallback: boolean; list: string[] };
    alerts: {
        id: number;
        sent_at: string;
        expires_at: string;
        thresholds: number[];
        days_left: number;
        recipients: string[];
    }[];
    mailer: string;
}>();

defineOptions({
    layout: (p: { license: License }) => ({
        breadcrumbs: [
            { title: 'Licences', href: licenses.index() },
            { title: p.license.name, href: licenses.show(p.license.id) },
        ],
    }),
});

const canEdit = computed(() => usePage().props.auth.can.editCmdb);
const sending = ref(false);

function sendTest() {
    router.post(
        licenses.testAlert(props.license.id).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (sending.value = true),
            onFinish: () => (sending.value = false),
        },
    );
}

const dateTime = (iso: string) =>
    new Date(iso).toLocaleString('fr-FR', {
        dateStyle: 'medium',
        timeStyle: 'short',
    });

// Calendrier : seuils, date de chaque alerte, déjà envoyée ou non
const schedule = computed(() => {
    const l = props.license;

    if (!l.expires_at) {
        return [];
    }

    const end = new Date(`${l.expires_at}T12:00:00`);

    return l.thresholds.map((t) => {
        const d = new Date(end);
        d.setDate(d.getDate() - t);
        const sent = props.alerts.find(
            (a) => a.thresholds.includes(t) && a.expires_at === l.expires_at,
        );

        return {
            t,
            date: d.toISOString().slice(0, 10),
            sent,
            past: l.days_left !== null && l.days_left <= t,
        };
    });
});
</script>

<template>
    <Head :title="license.name" />

    <div class="flex flex-1 flex-col gap-4 p-4 md:p-6">
        <PageHeader
            :eyebrow="license.type?.label ?? 'Licence'"
            :title="license.name"
            :description="license.reference ?? undefined"
        >
            <template #meta>
                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <EnumBadge :value="license.status" dot />
                    <DeadlineBadge :days="license.days_left" />
                    <ToneBadge v-if="license.auto_renew" tone="info"
                        >Renouvellement automatique</ToneBadge
                    >
                </div>
            </template>
            <template #actions>
                <Button
                    v-if="canEdit && license.expires_at"
                    variant="outline"
                    size="sm"
                    :disabled="sending"
                    @click="sendTest"
                    ><Send /> Envoyer une alerte de test</Button
                >
                <Button v-if="canEdit" variant="outline" size="sm" as-child>
                    <Link :href="licenses.edit(license.id)"
                        ><Pencil /> Modifier</Link
                    >
                </Button>
                <ConfirmDelete
                    v-if="canEdit"
                    :href="licenses.destroy(license.id).url"
                    :title="`Supprimer ${license.name} ?`"
                    description="La licence est archivée : plus aucune alerte ne sera envoyée."
                >
                    <Button
                        variant="outline"
                        size="sm"
                        class="text-destructive hover:text-destructive"
                        ><Trash2 /> Supprimer</Button
                    >
                </ConfirmDelete>
            </template>
        </PageHeader>

        <div class="grid gap-4 lg:grid-cols-3">
            <div class="flex flex-col gap-4 lg:col-span-2">
                <Panel title="Contrat">
                    <dl class="grid gap-x-8 sm:grid-cols-2">
                        <div>
                            <DataItem label="Type">{{
                                license.type?.label
                            }}</DataItem>
                            <DataItem label="Référence" mono>{{
                                license.reference
                            }}</DataItem>
                            <DataItem label="Éditeur">{{
                                license.vendor?.name
                            }}</DataItem>
                            <DataItem label="Application"
                                ><Link
                                    v-if="license.application"
                                    :href="
                                        applications.show(
                                            license.application.id,
                                        )
                                    "
                                    class="text-primary hover:underline"
                                    >{{ license.application.name }}</Link
                                ></DataItem
                            >
                        </div>
                        <div>
                            <DataItem label="Quantité"
                                ><template v-if="license.quantity"
                                    >{{ license.quantity }}
                                    {{ license.metric }}</template
                                ></DataItem
                            >
                            <DataItem label="Coût" mono
                                ><template v-if="license.cost !== null"
                                    >{{
                                        formatMoney(
                                            license.cost,
                                            license.currency,
                                        )
                                    }}
                                    <span
                                        v-if="license.billing_period"
                                        class="font-sans text-muted-foreground"
                                        >·
                                        {{ license.billing_period.label }}</span
                                    ></template
                                ></DataItem
                            >
                            <DataItem label="Début">{{
                                license.starts_at
                                    ? formatDate(license.starts_at)
                                    : ''
                            }}</DataItem>
                            <DataItem label="Échéance">{{
                                license.expires_at
                                    ? formatDate(license.expires_at)
                                    : 'Sans échéance'
                            }}</DataItem>
                        </div>
                    </dl>
                    <p
                        v-if="license.notes"
                        class="mt-3 rounded border bg-muted/30 p-3 text-sm whitespace-pre-line"
                    >
                        {{ license.notes }}
                    </p>
                </Panel>

                <Panel
                    title="Historique des alertes"
                    :description="
                        alerts.length
                            ? `${alerts.length} envoi(s)`
                            : 'Aucune alerte envoyée pour l\'instant'
                    "
                    body-class="p-0"
                >
                    <template #actions
                        ><History class="size-4 text-muted-foreground"
                    /></template>
                    <ul v-if="alerts.length" class="divide-y">
                        <li
                            v-for="a in alerts"
                            :key="a.id"
                            class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm"
                        >
                            <span>
                                <span class="font-medium">{{
                                    dateTime(a.sent_at)
                                }}</span>
                                <span class="text-muted-foreground">
                                    ·
                                    {{
                                        a.days_left < 0
                                            ? `expirée depuis ${-a.days_left} j`
                                            : a.days_left === 0
                                              ? "jour de l'échéance"
                                              : `J-${a.days_left}`
                                    }}</span
                                >
                                <span
                                    v-if="a.thresholds.length > 1"
                                    class="ml-1 text-xs text-muted-foreground"
                                    >(rattrape les seuils J-{{
                                        a.thresholds.join(', J-')
                                    }})</span
                                >
                            </span>
                            <span
                                class="font-mono text-xs text-muted-foreground"
                                >{{ a.recipients.join(', ') }}</span
                            >
                        </li>
                    </ul>
                </Panel>
            </div>

            <div class="flex flex-col gap-4">
                <Panel title="Personnes prévenues">
                    <template #actions
                        ><BellRing class="size-4 text-primary"
                    /></template>
                    <ul class="grid gap-2 text-sm">
                        <li
                            v-for="u in license.recipients ?? []"
                            :key="u.id"
                            class="flex items-center gap-2"
                        >
                            <UserRound
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="min-w-0">
                                <span class="font-medium">{{ u.name }}</span>
                                <span
                                    class="block truncate font-mono text-xs text-muted-foreground"
                                    >{{ u.email }}</span
                                >
                            </span>
                        </li>
                        <li
                            v-for="e in license.extra_recipients"
                            :key="e"
                            class="flex items-center gap-2"
                        >
                            <Mail
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="truncate font-mono text-xs">{{
                                e
                            }}</span>
                        </li>
                    </ul>
                    <p
                        v-if="effectiveRecipients.fallback"
                        class="text-sm text-muted-foreground"
                    >
                        Personne n'est désigné : les administrateurs sont
                        prévenus ({{
                            effectiveRecipients.list.join(', ') || 'aucun'
                        }}).
                    </p>
                    <p
                        v-if="mailer === 'log' || mailer === 'array'"
                        class="mt-3 rounded border border-amber-300/60 bg-amber-50 p-2 text-xs text-amber-800 dark:border-amber-700/50 dark:bg-amber-950/30 dark:text-amber-200"
                    >
                        L'envoi d'e-mails n'est pas encore configuré
                        (MAIL_MAILER={{ mailer }}) : les alertes n'arrivent que
                        dans la cloche de MeriMap.
                    </p>
                </Panel>

                <Panel
                    v-if="schedule.length"
                    title="Calendrier des alertes"
                    :description="
                        license.custom_thresholds
                            ? 'Seuils propres à cette licence'
                            : 'Seuils par défaut'
                    "
                >
                    <ul class="grid gap-1.5 text-sm">
                        <li
                            v-for="s in schedule"
                            :key="s.t"
                            class="flex items-center justify-between gap-2"
                        >
                            <span class="font-mono text-xs">{{
                                s.t === 0 ? 'Jour J' : `J-${s.t}`
                            }}</span>
                            <span class="flex items-center gap-2">
                                <span
                                    class="text-xs"
                                    :class="
                                        s.past ? 'text-muted-foreground' : ''
                                    "
                                    >{{ formatDate(s.date) }}</span
                                >
                                <ToneBadge v-if="s.sent" tone="success"
                                    >envoyée</ToneBadge
                                >
                                <ToneBadge v-else-if="s.past" tone="neutral"
                                    >passée</ToneBadge
                                >
                                <ToneBadge v-else tone="info">prévue</ToneBadge>
                            </span>
                        </li>
                    </ul>
                </Panel>
            </div>
        </div>
    </div>
</template>
