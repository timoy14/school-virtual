<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { store } from '@/routes/register';

defineProps<{
    passwordRules: string;
    teachers: { id: number; full_name: string }[];
}>();

const firstName = ref('');
const lastName = ref('');
const nameExists = ref(false);
let checkTimer: ReturnType<typeof setTimeout> | undefined;

watch([firstName, lastName], () => {
    clearTimeout(checkTimer);
    nameExists.value = false;

    if (!firstName.value.trim() || !lastName.value.trim()) {
        return;
    }

    checkTimer = setTimeout(async () => {
        try {
            const params = new URLSearchParams({
                first_name: firstName.value,
                last_name: lastName.value,
            });
            const response = await fetch(`/signup/name-check?${params}`, {
                headers: { Accept: 'application/json' },
            });
            nameExists.value = response.ok && (await response.json()).exists;
        } catch {
            nameExists.value = false;
        }
    }, 400);
});

defineOptions({
    layout: {
        title: 'Create a student account',
        description: 'Enter your details below to create your account',
    },
});
</script>

<template>
    <Head title="Register" />

    <Form
        v-bind="store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label for="student_id">Student ID number</Label>
                <Input
                    id="student_id"
                    type="text"
                    required
                    v-focus
                    :tabindex="1"
                    autocomplete="off"
                    name="student_id"
                    placeholder="Student ID number"
                />
                <InputError :message="errors.student_id" />
            </div>

            <div class="grid gap-2">
                <Label for="first_name">First name</Label>
                <Input
                    id="first_name"
                    type="text"
                    required
                    v-model="firstName"
                    :tabindex="2"
                    autocomplete="given-name"
                    name="first_name"
                    placeholder="First name"
                />
                <InputError :message="errors.first_name" />
            </div>

            <div class="grid gap-2">
                <Label for="last_name">Last name</Label>
                <Input
                    id="last_name"
                    type="text"
                    required
                    v-model="lastName"
                    :tabindex="3"
                    autocomplete="family-name"
                    name="last_name"
                    placeholder="Last name"
                />
                <InputError :message="errors.last_name" />
            </div>

            <p
                v-if="nameExists"
                class="text-sm text-amber-600"
                data-test="name-exists-warning"
            >
                A student named {{ firstName.trim() }} {{ lastName.trim() }}
                already exists — is this the same person?
            </p>

            <div class="grid gap-2">
                <Label for="teacher_id">Your teacher</Label>
                <select
                    id="teacher_id"
                    name="teacher_id"
                    required
                    :tabindex="4"
                    class="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs"
                >
                    <option value="" disabled selected>Select a teacher</option>
                    <option v-for="t in teachers" :key="t.id" :value="t.id">
                        {{ t.full_name }}
                    </option>
                </select>
                <InputError :message="errors.teacher_id" />
            </div>

            <div class="grid gap-2">
                <Label for="password">Password</Label>
                <PasswordInput
                    id="password"
                    required
                    :tabindex="5"
                    autocomplete="new-password"
                    name="password"
                    placeholder="Password"
                    :passwordrules="passwordRules"
                />
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">Confirm password</Label>
                <PasswordInput
                    id="password_confirmation"
                    required
                    :tabindex="6"
                    autocomplete="new-password"
                    name="password_confirmation"
                    placeholder="Confirm password"
                    :passwordrules="passwordRules"
                />
                <InputError :message="errors.password_confirmation" />
            </div>

            <Button
                type="submit"
                class="mt-2 w-full"
                tabindex="7"
                :disabled="processing"
                data-test="register-user-button"
            >
                <Spinner v-if="processing" />
                Create account
            </Button>
        </div>

        <div class="text-center text-sm text-muted-foreground">
            Already have an account?
            <TextLink
                :href="login()"
                class="underline underline-offset-4"
                :tabindex="8"
                >Log in</TextLink
            >
        </div>
    </Form>
</template>
