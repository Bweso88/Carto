<script setup lang="ts">
import { CalendarClock } from '@lucide/vue';
import ToneBadge from '@/components/cmdb/ToneBadge.vue';
import { daysTone, formatDaysLeft } from './format';

defineProps<{ days: number | null }>();
</script>

<template>
    <ToneBadge :tone="daysTone(days)">
        <CalendarClock class="size-3" />
        {{ formatDaysLeft(days) }}
    </ToneBadge>
</template>
