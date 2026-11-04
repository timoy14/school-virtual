<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { PersonOption } from '@/types';

export type StaffRow = {
    id: number;
    first_name: string;
    last_name: string;
    full_name: string;
    email: string | null;
    role: 'teacher' | 'head_teacher';
    status: string;
    head_teacher_id: number | null;
    head_teacher_name: string | null;
};

const props = defineProps<{
    staff: StaffRow | null;
    headTeachers: PersonOption[];
}>();
const emit = defineEmits<{ done: [] }>();

const form = useForm({
    first_name: '',
    last_name: '',
    email: '',
    password: '',
    role: 'teacher' as string,
    head_teacher_id: '' as number | '',
});

watch(
    () => props.staff,
    (s) => {
        form.clearErrors();
        form.first_name = s?.first_name ?? '';
        form.last_name = s?.last_name ?? '';
        form.email = s?.email ?? '';
        form.password = '';
        form.role = s?.role ?? 'teacher';
        form.head_teacher_id = s?.head_teacher_id ?? '';
    },
    { immediate: true },
);

// A staff member cannot report to themself.
const options = computed(() =>
    props.headTeachers.filter((h) => h.id !== props.staff?.id),
);

function submit() {
    const opts = {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            emit('done');
        },
    };
    form.transform((d) => ({
        ...d,
        head_teacher_id:
            d.role === 'teacher' && d.head_teacher_id !== ''
                ? d.head_teacher_id
                : null,
    }));
    if (props.staff) {
        form.put(`/admin/staff/${props.staff.id}`, opts);
    } else {
        form.post('/admin/staff', opts);
    }
}
</script>

<template>
    <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
        <div class="grid gap-2">
            <Label for="first_name">First name</Label>
            <Input id="first_name" v-model="form.first_name" required />
            <InputError :message="form.errors.first_name" />
        </div>
        <div class="grid gap-2">
            <Label for="last_name">Last name</Label>
            <Input id="last_name" v-model="form.last_name" required />
            <InputError :message="form.errors.last_name" />
        </div>
        <div class="grid gap-2">
            <Label for="email">Email</Label>
            <Input id="email" type="email" v-model="form.email" required />
            <InputError :message="form.errors.email" />
        </div>
        <div class="grid gap-2">
            <Label for="password">
                Password{{ staff ? ' (leave blank to keep)' : '' }}
            </Label>
            <Input
                id="password"
                type="password"
                v-model="form.password"
                :required="!staff"
                autocomplete="new-password"
            />
            <InputError :message="form.errors.password" />
        </div>
        <div class="grid gap-2">
            <Label for="role">Role</Label>
            <select
                id="role"
                v-model="form.role"
                class="h-9 rounded-md border bg-transparent px-3 text-sm"
            >
                <option value="teacher">Teacher</option>
                <option value="head_teacher">Head Teacher</option>
            </select>
            <InputError :message="form.errors.role" />
        </div>
        <div v-if="form.role === 'teacher'" class="grid gap-2">
            <Label for="head_teacher_id">Head teacher</Label>
            <select
                id="head_teacher_id"
                v-model="form.head_teacher_id"
                class="h-9 rounded-md border bg-transparent px-3 text-sm"
            >
                <option value="">None</option>
                <option v-for="h in options" :key="h.id" :value="h.id">
                    {{ h.full_name }}
                </option>
            </select>
            <InputError :message="form.errors.head_teacher_id" />
        </div>
        <div class="flex gap-2 sm:col-span-2">
            <Button type="submit" :disabled="form.processing">
                {{ staff ? 'Save changes' : 'Create staff member' }}
            </Button>
            <Button
                v-if="staff"
                type="button"
                variant="outline"
                @click="emit('done')"
            >
                Cancel
            </Button>
        </div>
    </form>
</template>
