<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { PersonOption } from '@/types';
import Form from './Form.vue';
import type { StudentRow } from './Form.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Students', href: '/admin/students' }] },
});

const props = defineProps<{
    status?: string | null;
    tab: 'all' | 'pending';
    students: StudentRow[];
    teachers: PersonOption[];
    canChangeTeachers: boolean;
}>();

const editing = ref<StudentRow | null>(null);
const resetting = ref<StudentRow | null>(null);
const resetForm = useForm({ password: '' });

const pendingCount = computed(
    () => props.students.filter((s) => s.status === 'pending').length,
);
const rows = computed(() =>
    props.tab === 'pending'
        ? props.students.filter((s) => s.status === 'pending')
        : props.students,
);

function toggle(s: StudentRow) {
    const action = s.status === 'deactivated' ? 'activate' : 'deactivate';
    router.post(`/admin/students/${s.id}/${action}`, {}, { preserveScroll: true });
}

function approve(s: StudentRow) {
    router.post(`/admin/students/${s.id}/approve`, {}, { preserveScroll: true });
}

function submitReset() {
    if (!resetting.value) return;
    resetForm.post(`/admin/students/${resetting.value.id}/reset-password`, {
        preserveScroll: true,
        onSuccess: () => {
            resetForm.reset();
            resetting.value = null;
        },
    });
}
</script>

<template>
    <Head title="Students" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Students"
            description="Create students, approve signups and manage access"
        />

        <p v-if="status" class="text-sm text-green-600">{{ status }}</p>

        <section class="rounded-lg border p-4">
            <h2 class="mb-4 font-medium">
                {{ editing ? `Edit ${editing.full_name}` : 'Add student' }}
            </h2>
            <Form
                :student="editing"
                :teachers="teachers"
                :can-change-teachers="canChangeTeachers"
                @done="editing = null"
            />
        </section>

        <section v-if="resetting" class="rounded-lg border p-4">
            <h2 class="mb-4 font-medium">
                Reset password for {{ resetting.full_name }}
            </h2>
            <form class="flex flex-col gap-2" @submit.prevent="submitReset">
                <Input
                    type="password"
                    v-model="resetForm.password"
                    required
                    autocomplete="new-password"
                />
                <InputError :message="resetForm.errors.password" />
                <div class="flex gap-2">
                    <Button type="submit" :disabled="resetForm.processing">
                        Reset password
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        @click="resetting = null"
                    >
                        Cancel
                    </Button>
                </div>
            </form>
        </section>

        <div class="flex gap-2">
            <Button
                size="sm"
                :variant="tab === 'all' ? 'default' : 'outline'"
                @click="router.get('/admin/students')"
            >
                All
            </Button>
            <Button
                size="sm"
                :variant="tab === 'pending' ? 'default' : 'outline'"
                @click="router.get('/admin/students', { status: 'pending' })"
            >
                Pending ({{ pendingCount }})
            </Button>
        </div>

        <div class="overflow-x-auto rounded-lg border">
            <table class="w-full text-left text-sm">
                <thead class="border-b bg-muted/50">
                    <tr>
                        <th class="p-3">Name</th>
                        <th class="p-3">School ID</th>
                        <th class="p-3">Teachers</th>
                        <th class="p-3">Status</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="s in rows" :key="s.id" class="border-b">
                        <td class="p-3">{{ s.full_name }}</td>
                        <td class="p-3">{{ s.student_id }}</td>
                        <td class="p-3">{{ s.teacher_names.join(', ') || '—' }}</td>
                        <td class="p-3">
                            <Badge
                                :variant="
                                    s.status === 'active' ? 'default' : 'secondary'
                                "
                            >
                                {{ s.status }}
                            </Badge>
                        </td>
                        <td class="flex flex-wrap gap-2 p-3">
                            <Button
                                v-if="s.status === 'pending'"
                                size="sm"
                                @click="approve(s)"
                            >
                                Approve
                            </Button>
                            <Button size="sm" variant="outline" @click="editing = s">
                                Edit
                            </Button>
                            <Button size="sm" variant="outline" @click="resetting = s">
                                Reset password
                            </Button>
                            <Button
                                v-if="s.status !== 'pending'"
                                size="sm"
                                variant="outline"
                                @click="toggle(s)"
                            >
                                {{ s.status === 'deactivated' ? 'Activate' : 'Deactivate' }}
                            </Button>
                        </td>
                    </tr>
                    <tr v-if="!rows.length">
                        <td colspan="5" class="p-3 text-muted-foreground">
                            No students.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
