<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Bell, BellRing, CheckCheck, KeyRound } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import notifications from '@/routes/notifications';
import licenses from '@/routes/licenses';

// Cloche : alertes reçues (échéances de licences…), partagées par le serveur à chaque page
const feed = computed(() => usePage().props.notifications);
const unread = computed(() => feed.value?.unread ?? 0);

const ago = (iso: string) => {
    const minutes = Math.round((Date.now() - new Date(iso).getTime()) / 60000);

    if (minutes < 60) {
        return minutes <= 1 ? "à l'instant" : `il y a ${minutes} min`;
    }

    const hours = Math.round(minutes / 60);

    if (hours < 24) {
        return `il y a ${hours} h`;
    }

    return new Date(iso).toLocaleDateString('fr-FR', {
        day: 'numeric',
        month: 'short',
    });
};

const tone = (days: number | null) =>
    days !== null && days <= 7
        ? 'text-red-600 dark:text-red-400'
        : 'text-amber-600 dark:text-amber-300';

function readAll() {
    router.post(notifications.readAll().url, {}, { preserveScroll: true });
}
</script>

<template>
    <DropdownMenu v-if="feed">
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="relative"
                :aria-label="
                    unread
                        ? `${unread} notification(s) non lue(s)`
                        : 'Notifications'
                "
            >
                <BellRing v-if="unread" class="size-5" />
                <Bell v-else class="size-5" />
                <span
                    v-if="unread"
                    class="absolute top-1 right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 font-mono text-[10px] leading-none text-white"
                    >{{ unread > 9 ? '9+' : unread }}</span
                >
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-80 p-0">
            <div class="flex items-center justify-between px-3 py-2">
                <DropdownMenuLabel class="p-0">Notifications</DropdownMenuLabel>
                <button
                    v-if="unread"
                    type="button"
                    class="inline-flex items-center gap-1 text-xs text-primary hover:underline"
                    @click="readAll"
                >
                    <CheckCheck class="size-3.5" /> Tout marquer comme lu
                </button>
            </div>
            <DropdownMenuSeparator class="m-0" />
            <ul v-if="feed.items.length" class="max-h-96 overflow-y-auto">
                <li v-for="n in feed.items" :key="n.id">
                    <Link
                        :href="notifications.open(n.id)"
                        class="flex gap-2.5 px-3 py-2.5 text-sm hover:bg-muted"
                        :class="n.read ? 'opacity-60' : ''"
                    >
                        <KeyRound
                            class="mt-0.5 size-4 shrink-0"
                            :class="tone(n.days_left)"
                        />
                        <span class="min-w-0 flex-1">
                            <span class="flex items-center gap-1.5 font-medium">
                                <span class="truncate">{{ n.title }}</span>
                                <span
                                    v-if="n.test"
                                    class="rounded bg-muted px-1 font-mono text-[10px] text-muted-foreground"
                                    >TEST</span
                                >
                                <span
                                    v-if="!n.read"
                                    class="ml-auto size-2 shrink-0 rounded-full bg-primary"
                                />
                            </span>
                            <span class="block text-xs text-muted-foreground">{{
                                n.message
                            }}</span>
                            <span
                                class="block font-mono text-[10px] text-muted-foreground/80"
                                >{{ ago(n.created_at) }}</span
                            >
                        </span>
                    </Link>
                </li>
            </ul>
            <p
                v-else
                class="px-3 py-6 text-center text-sm text-muted-foreground"
            >
                Aucune notification.
            </p>
            <DropdownMenuSeparator class="m-0" />
            <Link
                :href="licenses.index({ query: { status: 'due' } })"
                class="block px-3 py-2 text-center text-xs text-primary hover:bg-muted"
                >Licences à renouveler</Link
            >
        </DropdownMenuContent>
    </DropdownMenu>
</template>
