<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { BellRing, Save } from '@lucide/vue';
import { computed } from 'vue';
import ChipToggleGroup from '@/components/cmdb/ChipToggleGroup.vue';
import FormField from '@/components/cmdb/FormField.vue';
import NativeSelect from '@/components/cmdb/NativeSelect.vue';
import PageHeader from '@/components/cmdb/PageHeader.vue';
import Panel from '@/components/cmdb/Panel.vue';
import TextArea from '@/components/cmdb/TextArea.vue';
import { formatDate } from '@/components/licenses/format';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import licenses from '@/routes/licenses';
import type { Option } from '@/types/cmdb';

type Values = Record<string, unknown>;

const props = defineProps<{
    license: { id: number; name: string } | null;
    values: Values;
    options: {
        licenseTypes: Option[];
        billingPeriods: Option[];
        vendors: Option[];
        applications: Option[];
        users: (Option & { email: string })[];
        defaultThresholds: number[];
    };
}>();

defineOptions({
    layout: (p: { license: { id: number; name: string } | null }) => ({
        breadcrumbs: [
            { title: 'Licences', href: licenses.index() },
            p.license
                ? { title: p.license.name, href: licenses.show(p.license.id) }
                : { title: 'Nouvelle licence', href: licenses.create() },
        ],
    }),
});

const str = (v: unknown) =>
    v === null || v === undefined || v === '' ? null : String(v);

const form = useForm({
    name: str(props.values.name) ?? '',
    reference: str(props.values.reference),
    type: str(props.values.type) ?? 'subscription',
    vendor_id: str(props.values.vendor_id),
    application_id: str(props.values.application_id),
    quantity: str(props.values.quantity),
    metric: str(props.values.metric),
    cost: str(props.values.cost),
    currency: str(props.values.currency) ?? 'XAF',
    billing_period: str(props.values.billing_period),
    starts_at: str(props.values.starts_at),
    expires_at: str(props.values.expires_at),
    auto_renew: Boolean(props.values.auto_renew),
    alert_days_text: str(props.values.alert_days_text) ?? '',
    recipient_ids: ((props.values.recipient_ids as number[]) ?? []).map(Number),
    extra_recipients_text: str(props.values.extra_recipients_text) ?? '',
    notes: str(props.values.notes),
});

const expiryRequired = computed(
    () => !['perpetual', 'other'].includes(form.type),
);

// Aperçu des dates d'alerte avec les seuils saisis (ou ceux par défaut)
const thresholds = computed(() => {
    const typed = form.alert_days_text
        .split(/[\s,;]+/)
        .map((v) => Number.parseInt(v, 10))
        .filter((v) => Number.isInteger(v) && v >= 0);
    const list = typed.length ? typed : props.options.defaultThresholds;

    return [...new Set(list)].sort((a, b) => b - a);
});
const preview = computed(() => {
    if (!form.expires_at) {
        return [];
    }

    const end = new Date(`${form.expires_at}T12:00:00`);

    return thresholds.value.map((t) => {
        const d = new Date(end);
        d.setDate(d.getDate() - t);

        return {
            t,
            date: d.toISOString().slice(0, 10),
            past: d.getTime() < Date.now() - 86_400_000,
        };
    });
});

const recipientError = computed(
    () =>
        Object.entries(form.errors).find(([k]) =>
            k.startsWith('recipient_ids'),
        )?.[1],
);
const emailError = computed(
    () =>
        Object.entries(form.errors).find(([k]) =>
            k.startsWith('extra_recipients'),
        )?.[1],
);
const thresholdError = computed(
    () =>
        Object.entries(form.errors).find(([k]) =>
            k.startsWith('alert_days'),
        )?.[1],
);

function submit() {
    if (props.license) {
        form.put(licenses.update(props.license.id).url, {
            preserveScroll: true,
        });
    } else {
        form.post(licenses.store().url, { preserveScroll: true });
    }
}
</script>

<template>
    <Head :title="license ? `Modifier ${license.name}` : 'Nouvelle licence'" />

    <form
        class="flex flex-1 flex-col gap-4 p-4 md:p-6"
        @submit.prevent="submit"
    >
        <PageHeader
            eyebrow="Gestion des actifs"
            :title="license ? `Modifier ${license.name}` : 'Nouvelle licence'"
        >
            <template #actions>
                <Button variant="outline" size="sm" as-child>
                    <Link
                        :href="
                            license
                                ? licenses.show(license.id)
                                : licenses.index()
                        "
                        >Annuler</Link
                    >
                </Button>
                <Button size="sm" type="submit" :disabled="form.processing"
                    ><Save /> Enregistrer</Button
                >
            </template>
        </PageHeader>

        <div class="grid gap-4 lg:grid-cols-3">
            <div class="flex flex-col gap-4 lg:col-span-2">
                <Panel title="Licence">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label="Nom"
                            for="name"
                            :error="form.errors.name"
                            required
                            class="sm:col-span-2"
                        >
                            <Input
                                id="name"
                                v-model="form.name"
                                placeholder="Ex. Microsoft 365 E3, Oracle Database EE, certificat portail…"
                            />
                        </FormField>
                        <FormField
                            label="Type"
                            for="type"
                            :error="form.errors.type"
                            required
                        >
                            <NativeSelect
                                id="type"
                                v-model="form.type"
                                :options="options.licenseTypes"
                                :allow-empty="false"
                            />
                        </FormField>
                        <FormField
                            label="Référence / n° de contrat"
                            for="reference"
                            :error="form.errors.reference"
                        >
                            <Input
                                id="reference"
                                v-model="form.reference"
                                class="font-mono"
                            />
                        </FormField>
                        <FormField
                            label="Éditeur"
                            for="vendor_id"
                            :error="form.errors.vendor_id"
                            hint="Ajoutez un éditeur dans Référentiels → Éditeurs."
                        >
                            <NativeSelect
                                id="vendor_id"
                                v-model="form.vendor_id"
                                :options="options.vendors"
                            />
                        </FormField>
                        <FormField
                            label="Application concernée"
                            for="application_id"
                            :error="form.errors.application_id"
                        >
                            <NativeSelect
                                id="application_id"
                                v-model="form.application_id"
                                :options="options.applications"
                            />
                        </FormField>
                        <div class="grid grid-cols-[1fr_1.4fr] gap-2">
                            <FormField
                                label="Quantité"
                                for="quantity"
                                :error="form.errors.quantity"
                            >
                                <Input
                                    id="quantity"
                                    v-model="form.quantity"
                                    type="number"
                                    min="1"
                                />
                            </FormField>
                            <FormField
                                label="Unité"
                                for="metric"
                                :error="form.errors.metric"
                            >
                                <Input
                                    id="metric"
                                    v-model="form.metric"
                                    placeholder="utilisateurs, cœurs…"
                                />
                            </FormField>
                        </div>
                        <div class="grid grid-cols-[1.4fr_0.8fr] gap-2">
                            <FormField
                                label="Coût"
                                for="cost"
                                :error="
                                    form.errors.cost ?? form.errors.currency
                                "
                            >
                                <Input
                                    id="cost"
                                    v-model="form.cost"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                />
                            </FormField>
                            <FormField label="Devise" for="currency">
                                <Input
                                    id="currency"
                                    v-model="form.currency"
                                    maxlength="3"
                                    class="font-mono uppercase"
                                />
                            </FormField>
                        </div>
                        <FormField
                            label="Périodicité"
                            for="billing_period"
                            :error="form.errors.billing_period"
                        >
                            <NativeSelect
                                id="billing_period"
                                v-model="form.billing_period"
                                :options="options.billingPeriods"
                            />
                        </FormField>
                        <FormField
                            label="Notes"
                            for="notes"
                            :error="form.errors.notes"
                            class="sm:col-span-2"
                            hint="Contact commercial, procédure de renouvellement, emplacement du contrat… Ne saisissez pas de clé de licence ici."
                        >
                            <TextArea
                                id="notes"
                                v-model="form.notes"
                                :rows="3"
                            />
                        </FormField>
                    </div>
                </Panel>

                <Panel
                    title="Personnes à prévenir"
                    description="Elles reçoivent un e-mail et une notification dans MeriMap à chaque seuil."
                >
                    <div class="grid gap-4">
                        <FormField
                            label="Comptes MeriMap"
                            :error="recipientError"
                        >
                            <ChipToggleGroup
                                v-model="form.recipient_ids"
                                :options="options.users"
                                label="Destinataires"
                                empty="Aucun compte."
                            />
                        </FormField>
                        <FormField
                            label="Autres adresses e-mail"
                            for="extra_recipients_text"
                            :error="emailError"
                            hint="Personnes sans compte (achats, éditeur…) : une adresse par ligne ou séparées par des virgules."
                        >
                            <TextArea
                                id="extra_recipients_text"
                                v-model="form.extra_recipients_text"
                                :rows="2"
                                class="font-mono text-xs"
                                placeholder="achats@exemple.cg"
                            />
                        </FormField>
                        <p
                            v-if="
                                !form.recipient_ids.length &&
                                !form.extra_recipients_text.trim()
                            "
                            class="rounded border border-amber-300/60 bg-amber-50 p-2 text-xs text-amber-800 dark:border-amber-700/50 dark:bg-amber-950/30 dark:text-amber-200"
                        >
                            Personne n'est désigné : les administrateurs seront
                            prévenus.
                        </p>
                    </div>
                </Panel>
            </div>

            <div class="flex flex-col gap-4">
                <Panel title="Échéance">
                    <div class="grid gap-4">
                        <div class="grid grid-cols-2 gap-2">
                            <FormField
                                label="Début"
                                for="starts_at"
                                :error="form.errors.starts_at"
                            >
                                <Input
                                    id="starts_at"
                                    v-model="form.starts_at"
                                    type="date"
                                />
                            </FormField>
                            <FormField
                                label="Échéance"
                                for="expires_at"
                                :error="form.errors.expires_at"
                                :required="expiryRequired"
                            >
                                <Input
                                    id="expires_at"
                                    v-model="form.expires_at"
                                    type="date"
                                />
                            </FormField>
                        </div>
                        <label class="flex items-center gap-2 text-sm">
                            <Checkbox v-model="form.auto_renew" />
                            Renouvellement automatique
                        </label>
                        <FormField
                            label="Alertes (jours avant l'échéance)"
                            for="alert_days_text"
                            :error="thresholdError"
                            :hint="`Vide = seuils par défaut (${options.defaultThresholds.join(', ')}). 0 = le jour même.`"
                        >
                            <Input
                                id="alert_days_text"
                                v-model="form.alert_days_text"
                                class="font-mono"
                                :placeholder="
                                    options.defaultThresholds.join(', ')
                                "
                            />
                        </FormField>
                        <div v-if="preview.length" class="rounded border p-2">
                            <p
                                class="mb-1.5 flex items-center gap-1.5 text-xs font-medium"
                            >
                                <BellRing class="size-3.5 text-primary" />
                                Calendrier des alertes
                            </p>
                            <ul class="grid gap-0.5 font-mono text-xs">
                                <li
                                    v-for="p in preview"
                                    :key="p.t"
                                    class="flex justify-between"
                                    :class="
                                        p.past
                                            ? 'text-muted-foreground line-through'
                                            : ''
                                    "
                                >
                                    <span>{{
                                        p.t === 0 ? 'Jour J' : `J-${p.t}`
                                    }}</span>
                                    <span>{{ formatDate(p.date) }}</span>
                                </li>
                            </ul>
                            <p
                                v-if="preview.some((p) => p.past)"
                                class="mt-1.5 text-[11px] text-muted-foreground"
                            >
                                Les seuils déjà passés sont regroupés en une
                                seule alerte au prochain envoi.
                            </p>
                        </div>
                    </div>
                </Panel>
            </div>
        </div>
    </form>
</template>
