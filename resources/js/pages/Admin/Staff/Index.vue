<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { PersonOption } from '@/types';
import Form from './Form.vue';
import type { StaffRow } from './Form.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Staff', href: '/admin/staff' }] },
});

defineProps<{
    status?: string | null;
    staff: StaffRow[];
    headTeachers: PersonOption[];
}>();

const editing = ref<StaffRow | null>(null);

function toggle(s: StaffRow) {
    const action = s.status === 'deactivated' ? 'activate' : 'deactivate';
    router.post(`/admin/staff/${s.id}/${action}`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Staff" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Staff"
            description="Create teachers, assign head teachers and manage access"
        />

        <p v-if="status" class="text-sm text-green-600">{{ status }}</p>

        <section class="rounded-lg border p-4">
            <h2 class="mb-4 font-medium">
                {{ editing ? `Edit ${editing.full_name}` : 'Add staff member' }}
            </h2>
            <Form
                :staff="editing"
                :head-teachers="headTeachers"
                @done="editing = null"
            />
        </section>

        <div class="overflow-x-auto rounded-lg border">
            <table class="w-full text-left text-sm">
                <thead class="border-b bg-muted/50">
                    <tr>
                        <th class="p-3">Name</th>
                        <th class="p-3">Email</th>
                        <th class="p-3">Role</th>
                        <th class="p-3">Head teacher</th>
                        <th class="p-3">Status</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="s in staff" :key="s.id" class="border-b">
                        <td class="p-3">{{ s.full_name }}</td>
                        <td class="p-3">{{ s.email }}</td>
                        <td class="p-3">
                            {{ s.role === 'head_teacher' ? 'Head Teacher' : 'Teacher' }}
                        </td>
                        <td class="p-3">{{ s.head_teacher_name ?? '—' }}</td>
                        <td class="p-3">
                            <Badge
                                :variant="
                                    s.status === 'active' ? 'default' : 'secondary'
                                "
                            >
                                {{ s.status }}
                            </Badge>
                        </td>
                        <td class="flex gap-2 p-3">
                            <Button size="sm" variant="outline" @click="editing = s">
                                Edit
                            </Button>
                            <Button size="sm" variant="outline" @click="toggle(s)">
                                {{ s.status === 'deactivated' ? 'Activate' : 'Deactivate' }}
                            </Button>
                        </td>
                    </tr>
                    <tr v-if="!staff.length">
                        <td colspan="6" class="p-3 text-muted-foreground">
                            No staff yet.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
