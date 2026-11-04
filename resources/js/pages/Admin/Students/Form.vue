<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type StudentRow = {
    id: number;
    first_name: string;
    last_name: string;
    full_name: string;
    student_id: string | null;
    status: string;
    teacher_ids: number[];
    teacher_names: string[];
};

const props = defineProps<{
    student: StudentRow | null;
    teachers: { id: number; full_name: string }[];
    canChangeTeachers: boolean;
}>();
const emit = defineEmits<{ done: [] }>();

const form = useForm({
    first_name: '',
    last_name: '',
    student_id: '',
    password: '',
    teacher_ids: [] as number[],
});
const nameExists = ref(false);

watch(
    () => props.student,
    (s) => {
        form.clearErrors();
        form.first_name = s?.first_name ?? '';
        form.last_name = s?.last_name ?? '';
        form.student_id = s?.student_id ?? '';
        form.password = '';
        // Only ids the viewer may assign; others are preserved server-side.
        form.teacher_ids = s
            ? s.teacher_ids.filter((id) =>
                  props.teachers.some((t) => t.id === id),
              )
            : [];
    },
    { immediate: true },
);

const showTeachers = computed(() => !props.student || props.canChangeTeachers);

const teacherItemErrors = computed(() =>
    Object.entries(form.errors)
        .filter(([k]) => k.startsWith('teacher_ids.'))
        .map(([, v]) => v),
);

let timer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => [form.first_name, form.last_name],
    ([first, last]) => {
        clearTimeout(timer);
        nameExists.value = false;
        if (props.student || !first.trim() || !last.trim()) {
            return;
        }
        timer = setTimeout(async () => {
            const qs = new URLSearchParams({
                first_name: first.trim(),
                last_name: last.trim(),
            });
            try {
                const res = await fetch(`/signup/name-check?${qs}`, {
                    headers: { Accept: 'application/json' },
                });
                nameExists.value = res.ok && (await res.json()).exists;
            } catch {
                nameExists.value = false;
            }
        }, 400);
    },
);

function submit() {
    const opts = {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            emit('done');
        },
    };
    form.transform((d) => {
        const { teacher_ids, ...rest } = d;
        return showTeachers.value ? { ...rest, teacher_ids } : rest;
    });
    if (props.student) {
        form.put(`/admin/students/${props.student.id}`, opts);
    } else {
        form.post('/admin/students', opts);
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
        <p v-if="nameExists" class="text-sm text-amber-600 sm:col-span-2">
            A student named {{ form.first_name.trim() }}
            {{ form.last_name.trim() }} already exists — is this the same
            person?
        </p>
        <div class="grid gap-2">
            <Label for="student_id">School ID number</Label>
            <Input id="student_id" v-model="form.student_id" required />
            <InputError :message="form.errors.student_id" />
        </div>
        <div v-if="!student" class="grid gap-2">
            <Label for="password">Password</Label>
            <Input
                id="password"
                type="password"
                v-model="form.password"
                required
                autocomplete="new-password"
            />
            <InputError :message="form.errors.password" />
        </div>
        <div v-if="showTeachers" class="grid gap-2 sm:col-span-2">
            <Label for="teacher_ids">Teachers</Label>
            <select
                id="teacher_ids"
                v-model="form.teacher_ids"
                multiple
                class="min-h-24 rounded-md border bg-transparent px-3 py-2 text-sm"
            >
                <option v-for="t in teachers" :key="t.id" :value="t.id">
                    {{ t.full_name }}
                </option>
            </select>
            <InputError :message="form.errors.teacher_ids" />
            <InputError
                v-for="(msg, key) in teacherItemErrors"
                :key="key"
                :message="msg"
            />
        </div>
        <div class="flex gap-2 sm:col-span-2">
            <Button type="submit" :disabled="form.processing">
                {{ student ? 'Save changes' : 'Create student' }}
            </Button>
            <Button
                v-if="student"
                type="button"
                variant="outline"
                @click="emit('done')"
            >
                Cancel
            </Button>
        </div>
    </form>
</template>
