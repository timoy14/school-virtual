<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineOptions({ layout: { breadcrumbs: [{ title: 'Rooms', href: '/rooms' }] } });
</script>

<template>
    <Head title="Rooms" />
    <div class="p-4">Rooms</div>
</template>
