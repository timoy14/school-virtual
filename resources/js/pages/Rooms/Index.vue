<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Lock, Pencil, Plus, Users } from '@lucide/vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type RoomItem = {
    id: number;
    name: string;
    schedule_label: string;
    is_open: boolean;
    opens_at: string | null;
    closes_at: string | null;
    can_enter: boolean;
    can_edit: boolean;
    occupants: string[];
};

defineOptions({ layout: { breadcrumbs: [{ title: 'Rooms', href: '/rooms' }] } });

defineProps<{ rooms: RoomItem[]; canCreate: boolean }>();

const now = ref(Date.now());
let tick: ReturnType<typeof setInterval> | undefined;
let poll: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
    tick = setInterval(() => (now.value = Date.now()), 1000);
    poll = setInterval(() => router.reload({ only: ['rooms'] }), 30000);
});

onBeforeUnmount(() => {
    clearInterval(tick);
    clearInterval(poll);
});

function countdown(room: RoomItem): string {
    if (room.is_open && room.closes_at) {
        const t = new Date(room.closes_at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

        return `Open now · closes ${t}`;
    }

    if (!room.opens_at) {
        return 'No upcoming sessions';
    }

    const mins = Math.max(0, Math.floor((new Date(room.opens_at).getTime() - now.value) / 60000));
    const d = Math.floor(mins / 1440);
    const h = Math.floor((mins % 1440) / 60);
    const m = mins % 60;
    const parts = [d > 0 ? `${d}d` : '', d > 0 || h > 0 ? `${h}h` : '', `${m}m`].filter(Boolean);

    return `Opens in ${parts.join(' ')}`;
}
</script>

<template>
    <Head title="Rooms" />
    <div class="flex flex-col gap-4 p-4">
        <div class="flex items-center justify-between">
            <h1 class="text-xl font-semibold">My Rooms</h1>
            <Button v-if="canCreate" as-child>
                <Link href="/rooms/create"><Plus class="size-4" /> New room</Link>
            </Button>
        </div>

        <p v-if="rooms.length === 0" class="text-muted-foreground">
            You have no rooms yet.
        </p>

        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <div v-for="room in rooms" :key="room.id" class="flex flex-col gap-3 rounded-xl border p-4">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <h2 class="flex items-center gap-2 font-medium">
                            <Lock v-if="!room.is_open" class="size-4 text-muted-foreground" />
                            {{ room.name }}
                        </h2>
                        <p class="text-sm text-muted-foreground">{{ room.schedule_label }}</p>
                    </div>
                    <Badge :variant="room.is_open ? 'default' : 'secondary'">
                        {{ room.is_open ? 'Open' : 'Locked' }}
                    </Badge>
                </div>

                <p class="text-sm">{{ countdown(room) }}</p>

                <p v-if="room.occupants.length" class="flex items-start gap-2 text-sm text-muted-foreground">
                    <Users class="mt-0.5 size-4 shrink-0" />
                    {{ room.occupants.join(', ') }}
                </p>

                <div class="mt-auto flex gap-2">
                    <Button v-if="room.can_enter" as-child>
                        <Link :href="`/rooms/${room.id}`">Enter</Link>
                    </Button>
                    <Button v-else disabled>Enter</Button>
                    <Button v-if="room.can_edit" variant="outline" as-child>
                        <Link :href="`/rooms/${room.id}/edit`"><Pencil class="size-4" /> Edit</Link>
                    </Button>
                </div>
            </div>
        </div>
    </div>
</template>
