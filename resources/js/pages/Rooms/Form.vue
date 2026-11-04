<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { PersonOption } from '@/types';

type RoomData = {
    id: number;
    name: string;
    owner_id: number;
    weekdays: number[];
    start_time: string;
    end_time: string;
    starts_on: string;
    ends_on: string;
    co_teacher_ids: number[];
    student_ids: number[];
};

const props = defineProps<{
    room: RoomData | null;
    teachers: PersonOption[];
    current_co_teachers: PersonOption[];
    students: PersonOption[];
    owners: PersonOption[];
    isPrincipal: boolean;
    capacity: number;
    cancellations: string[];
    today: string;
    has_attendance: boolean;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Rooms', href: '/rooms' }] },
});

const days = [
    { n: 1, label: 'Mon' },
    { n: 2, label: 'Tue' },
    { n: 3, label: 'Wed' },
    { n: 4, label: 'Thu' },
    { n: 5, label: 'Fri' },
    { n: 6, label: 'Sat' },
    { n: 7, label: 'Sun' },
];

const form = useForm({
    name: props.room?.name ?? '',
    owner_id: props.room?.owner_id ?? (null as number | null),
    weekdays: props.room?.weekdays ?? ([] as number[]),
    start_time: props.room?.start_time ?? '09:00',
    end_time: props.room?.end_time ?? '10:00',
    starts_on: props.room?.starts_on ?? props.today,
    ends_on: props.room?.ends_on ?? '',
    co_teacher_ids: props.room?.co_teacher_ids ?? ([] as number[]),
    student_ids: props.room?.student_ids ?? ([] as number[]),
});

// The principal picks the owner on create and may reassign it on edit.
const showOwner = computed(() => props.isPrincipal);
const coTeacherOptions = computed(() => {
    const ownerId = form.owner_id;
    const pool = props.isPrincipal ? props.owners : props.teachers;
    const merged = [...props.current_co_teachers];
    for (const t of pool) {
        if (!merged.some((m) => m.id === t.id)) merged.push(t);
    }
    return merged.filter((t) => t.id !== ownerId);
});
// The owner can't also be a co-teacher.
watch(
    () => form.owner_id,
    (id) => {
        form.co_teacher_ids = form.co_teacher_ids.filter((c) => c !== id);
    },
);
const headcount = computed(
    () => 1 + form.co_teacher_ids.length + form.student_ids.length,
);

function submit() {
    form.transform((d) => (showOwner.value ? d : { ...d, owner_id: undefined }));
    if (props.room) {
        form.put(`/rooms/${props.room.id}`);
    } else {
        form.post('/rooms');
    }
}

const cancelForm = useForm({ date: '' });

function cancelDate() {
    if (!props.room) return;
    cancelForm.post(`/rooms/${props.room.id}/cancellations`, {
        preserveScroll: true,
        onSuccess: () => cancelForm.reset(),
    });
}

function undoCancel(date: string) {
    if (!props.room) return;
    router.delete(`/rooms/${props.room.id}/cancellations/${date}`, {
        preserveScroll: true,
    });
}

function itemErrors(prefix: string) {
    return Object.entries(form.errors)
        .filter(([k]) => k.startsWith(prefix))
        .map(([, v]) => v);
}
</script>

<template>
    <Head :title="room ? 'Edit room' : 'New room'" />

    <div class="mx-auto max-w-3xl space-y-6 p-4">
        <Heading :title="room ? 'Edit room' : 'New room'" />

        <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
            <div class="grid gap-2 sm:col-span-2">
                <Label for="name">Name</Label>
                <Input id="name" v-model="form.name" required />
                <InputError :message="form.errors.name" />
            </div>

            <div v-if="showOwner" class="grid gap-2 sm:col-span-2">
                <Label for="owner_id">Teacher (owner)</Label>
                <select
                    id="owner_id"
                    v-model="form.owner_id"
                    required
                    class="rounded-md border bg-transparent px-3 py-2 text-sm"
                >
                    <option :value="null" disabled>Select a teacher</option>
                    <option v-for="o in owners" :key="o.id" :value="o.id">
                        {{ o.full_name }}
                    </option>
                </select>
                <InputError :message="form.errors.owner_id" />
            </div>

            <p
                v-if="has_attendance"
                class="rounded-md border px-3 py-2 text-sm text-muted-foreground sm:col-span-2"
            >
                This room already has attendance. End it and create a new room
                to change its schedule.
            </p>

            <fieldset class="grid gap-2 sm:col-span-2" :disabled="has_attendance">
                <legend class="text-sm font-medium">Days</legend>
                <div class="flex flex-wrap gap-3">
                    <label
                        v-for="d in days"
                        :key="d.n"
                        class="flex items-center gap-1 text-sm"
                    >
                        <input
                            v-model="form.weekdays"
                            type="checkbox"
                            :value="d.n"
                        />
                        {{ d.label }}
                    </label>
                </div>
                <InputError :message="form.errors.weekdays" />
                <InputError
                    v-for="(m, i) in itemErrors('weekdays.')"
                    :key="i"
                    :message="m"
                />
            </fieldset>

            <div class="grid gap-2">
                <Label for="start_time">Start time</Label>
                <Input id="start_time" v-model="form.start_time" type="time" required :disabled="has_attendance" />
                <InputError :message="form.errors.start_time" />
            </div>
            <div class="grid gap-2">
                <Label for="end_time">End time</Label>
                <Input id="end_time" v-model="form.end_time" type="time" required :disabled="has_attendance" />
                <InputError :message="form.errors.end_time" />
            </div>
            <div class="grid gap-2">
                <Label for="starts_on">Starts on</Label>
                <Input id="starts_on" v-model="form.starts_on" type="date" required :disabled="has_attendance" />
                <InputError :message="form.errors.starts_on" />
            </div>
            <div class="grid gap-2">
                <Label for="ends_on">Ends on</Label>
                <Input id="ends_on" v-model="form.ends_on" type="date" required />
                <InputError :message="form.errors.ends_on" />
            </div>

            <div class="grid gap-2 sm:col-span-2">
                <Label for="co_teacher_ids">Co-teachers</Label>
                <select
                    id="co_teacher_ids"
                    v-model="form.co_teacher_ids"
                    multiple
                    class="min-h-24 rounded-md border bg-transparent px-3 py-2 text-sm"
                >
                    <option v-for="t in coTeacherOptions" :key="t.id" :value="t.id">
                        {{ t.full_name }}
                    </option>
                </select>
                <InputError :message="form.errors.co_teacher_ids" />
                <InputError
                    v-for="(m, i) in itemErrors('co_teacher_ids.')"
                    :key="i"
                    :message="m"
                />
            </div>

            <div class="grid gap-2 sm:col-span-2">
                <Label for="student_ids">
                    Students ({{ headcount }} / {{ capacity }} people including
                    teachers)
                </Label>
                <select
                    id="student_ids"
                    v-model="form.student_ids"
                    multiple
                    class="min-h-40 rounded-md border bg-transparent px-3 py-2 text-sm"
                >
                    <option v-for="s in students" :key="s.id" :value="s.id">
                        {{ s.full_name }}
                    </option>
                </select>
                <InputError :message="form.errors.student_ids" />
                <InputError
                    v-for="(m, i) in itemErrors('student_ids.')"
                    :key="i"
                    :message="m"
                />
            </div>

            <div class="flex gap-2 sm:col-span-2">
                <Button type="submit" :disabled="form.processing">
                    {{ room ? 'Save changes' : 'Create room' }}
                </Button>
                <Button as-child variant="outline">
                    <Link href="/rooms">Cancel</Link>
                </Button>
            </div>
        </form>

        <section v-if="room" class="space-y-3 border-t pt-4">
            <h3 class="text-sm font-medium">Cancel a date</h3>
            <form class="flex items-end gap-2" @submit.prevent="cancelDate">
                <div class="grid gap-2">
                    <Label for="cancel_date">Date</Label>
                    <Input id="cancel_date" v-model="cancelForm.date" type="date" required />
                </div>
                <Button type="submit" variant="outline" :disabled="cancelForm.processing">
                    Cancel this date
                </Button>
            </form>
            <InputError :message="cancelForm.errors.date" />
            <ul v-if="cancellations.length" class="space-y-1 text-sm">
                <li v-for="d in cancellations" :key="d" class="flex items-center gap-2">
                    {{ d }}
                    <Button type="button" variant="ghost" size="sm" @click="undoCancel(d)">
                        Undo
                    </Button>
                </li>
            </ul>
            <p v-else class="text-sm text-muted-foreground">No upcoming cancellations.</p>
        </section>
    </div>
</template>
