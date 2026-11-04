<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        title: 'Almost there',
        description: 'Your account has been created.',
    },
});
</script>

<template>
    <Head title="Pending approval" />

    <div class="flex flex-col items-center gap-6 text-center">
        <p class="text-sm text-muted-foreground">
            Your account is waiting for approval.
        </p>
        <Button variant="outline" @click="router.post('/logout')">
            Log out
        </Button>
    </div>
</template>
