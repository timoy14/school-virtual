<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineProps<{
    room: {
        id: number;
        name: string;
        schedule_label: string;
        closes_at: string | null;
        is_teacher: boolean;
        is_observer: boolean;
        identity: string;
    };
}>();
</script>

<template>
    <Head :title="room.name" />
    <h1 class="p-6 text-xl font-semibold">{{ room.name }}</h1>
</template>
