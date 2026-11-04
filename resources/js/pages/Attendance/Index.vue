<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { PersonOption } from '@/types';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Attendance', href: '/attendance' }] },
});

type AttendanceRow = {
    userId: number;
    name: string;
    studentId: string | null;
    role: string;
    roomName: string;
    date: string;
    firstJoined: string | null;
    lastLeft: string | null;
    minutesPresent: number;
    minutesScheduled: number | null;
};
type LoginRow = {
    name: string;
    identifier: string | null;
    role: string;
    loggedIn: string;
    loggedOut: string | null;
    endedBy: string | null;
    minutes: number;
};

const props = defineProps<{
    tab: 'rooms' | 'logins';
    error: string | null;
    rows: {
        data: (AttendanceRow & LoginRow)[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    filters: {
        from: string;
        to: string;
        room_id: number | null;
        teacher_id: number | null;
        role: string | null;
    };
    rooms: { id: number; name: string }[];
    teachers: PersonOption[];
    roles: { value: string; label: string }[];
}>();

const form = reactive({
    from: props.filters.from,
    to: props.filters.to,
    room_id: props.filters.room_id ?? '',
    teacher_id: props.filters.teacher_id ?? '',
    role: props.filters.role ?? '',
});

function query(tab: string = props.tab) {
    const q: Record<string, string | number> = { tab };
    for (const [k, v] of Object.entries(form)) {
        if (v !== '' && v !== null) q[k] = v;
    }
    return q;
}

function apply(tab: string = props.tab) {
    router.get('/attendance', query(tab), { preserveState: true });
}

// Export what is on screen: the applied filters, not unsaved edits in the form.
function exportUrl() {
    const q: Record<string, string> = {};
    for (const [k, v] of Object.entries(props.filters)) {
        if (v !== '' && v !== null) q[k] = String(v);
    }
    const base = props.tab === 'logins' ? '/attendance/logins/export' : '/attendance/export';
    return `${base}?${new URLSearchParams(q).toString()}`;
}

// A capped or invalid export redirects back here with validation errors.
const page = usePage();
const exportErrors = computed(() =>
    ['range', 'from', 'to', 'room_id', 'teacher_id', 'role']
        .map((k) => (page.props.errors as Record<string, string>)[k])
        .filter(Boolean),
);

const selectClass = 'h-9 rounded-md border bg-background px-2 text-sm';
</script>

<template>
    <Head title="Attendance" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Attendance"
            description="Minutes present per room and site login history"
        />

        <div class="flex gap-2">
            <Button
                size="sm"
                :variant="tab === 'rooms' ? 'default' : 'outline'"
                @click="apply('rooms')"
            >
                Rooms
            </Button>
            <Button
                size="sm"
                :variant="tab === 'logins' ? 'default' : 'outline'"
                @click="apply('logins')"
            >
                Logins
            </Button>
        </div>

        <form
            class="flex flex-wrap items-end gap-3"
            @submit.prevent="apply()"
        >
            <label class="flex flex-col gap-1 text-sm">
                From
                <Input v-model="form.from" type="date" />
            </label>
            <label class="flex flex-col gap-1 text-sm">
                To
                <Input v-model="form.to" type="date" />
            </label>
            <label v-if="tab === 'rooms'" class="flex flex-col gap-1 text-sm">
                Room
                <select v-model="form.room_id" :class="selectClass">
                    <option value="">All rooms</option>
                    <option v-for="r in rooms" :key="r.id" :value="r.id">
                        {{ r.name }}
                    </option>
                </select>
            </label>
            <label v-if="tab === 'rooms'" class="flex flex-col gap-1 text-sm">
                Teacher
                <select v-model="form.teacher_id" :class="selectClass">
                    <option value="">All teachers</option>
                    <option v-for="t in teachers" :key="t.id" :value="t.id">
                        {{ t.full_name }}
                    </option>
                </select>
            </label>
            <label class="flex flex-col gap-1 text-sm">
                Role
                <select v-model="form.role" :class="selectClass">
                    <option value="">All roles</option>
                    <option v-for="r in roles" :key="r.value" :value="r.value">
                        {{ r.label }}
                    </option>
                </select>
            </label>
            <Button type="submit" size="sm">Apply</Button>
            <Button as-child size="sm" variant="outline">
                <a :href="exportUrl()">Export to Excel</a>
            </Button>
        </form>

        <p
            v-for="(m, i) in exportErrors"
            :key="i"
            role="alert"
            class="text-sm text-red-600"
        >
            {{ m }}
        </p>

        <p v-if="error" role="alert" class="text-sm text-red-600">
            {{ error }}
        </p>

        <div v-else class="overflow-x-auto rounded-lg border">
            <table v-if="tab === 'rooms'" class="w-full text-left text-sm">
                <thead class="border-b bg-muted/50">
                    <tr>
                        <th class="p-3">Name</th>
                        <th class="p-3">ID Number</th>
                        <th class="p-3">Role</th>
                        <th class="p-3">Room</th>
                        <th class="p-3">Date</th>
                        <th class="p-3">First joined</th>
                        <th class="p-3">Last left</th>
                        <th class="p-3">Present / Scheduled</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(r, i) in rows.data"
                        :key="`${r.userId}-${r.date}-${r.roomName}-${i}`"
                        class="border-b"
                    >
                        <td class="p-3">{{ r.name }}</td>
                        <td class="p-3">{{ r.studentId ?? '—' }}</td>
                        <td class="p-3">{{ r.role }}</td>
                        <td class="p-3">{{ r.roomName }}</td>
                        <td class="p-3">{{ r.date }}</td>
                        <td class="p-3">{{ r.firstJoined ?? '—' }}</td>
                        <td class="p-3">{{ r.lastLeft ?? '—' }}</td>
                        <td class="p-3">
                            {{ r.minutesPresent }} / {{ r.minutesScheduled ?? '—' }}
                        </td>
                    </tr>
                    <tr v-if="rows.data.length === 0">
                        <td colspan="8" class="p-3 text-muted-foreground">
                            No attendance for this selection.
                        </td>
                    </tr>
                </tbody>
            </table>
            <table v-else class="w-full text-left text-sm">
                <thead class="border-b bg-muted/50">
                    <tr>
                        <th class="p-3">Name</th>
                        <th class="p-3">ID / Email</th>
                        <th class="p-3">Role</th>
                        <th class="p-3">Logged in</th>
                        <th class="p-3">Logged out</th>
                        <th class="p-3">Ended by</th>
                        <th class="p-3">Minutes</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(r, i) in rows.data" :key="i" class="border-b">
                        <td class="p-3">{{ r.name }}</td>
                        <td class="p-3">{{ r.identifier }}</td>
                        <td class="p-3">{{ r.role }}</td>
                        <td class="p-3">{{ r.loggedIn }}</td>
                        <td class="p-3">{{ r.loggedOut ?? '—' }}</td>
                        <td class="p-3">{{ r.endedBy ?? '—' }}</td>
                        <td class="p-3">{{ r.minutes }}</td>
                    </tr>
                    <tr v-if="rows.data.length === 0">
                        <td colspan="7" class="p-3 text-muted-foreground">
                            No logins for this selection.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav v-if="!error && rows.links.length > 3" class="flex flex-wrap gap-1">
            <template v-for="(l, i) in rows.links" :key="i">
                <Link
                    v-if="l.url"
                    :href="l.url"
                    class="rounded border px-3 py-1 text-sm"
                    :class="{ 'bg-primary text-primary-foreground': l.active }"
                    preserve-state
                    v-html="l.label"
                />
                <span
                    v-else
                    class="rounded border px-3 py-1 text-sm opacity-50"
                    v-html="l.label"
                />
            </template>
        </nav>
    </div>
</template>
