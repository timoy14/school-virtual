<script setup lang="ts">
import { SendHorizontal, Trash2 } from '@lucide/vue';
import { nextTick, ref, watch } from 'vue';
import type { ChatMessage, RaisedHand } from '@/composables/useRoomChat';

const props = defineProps<{
    messages: ChatMessage[];
    hands: RaisedHand[];
    canModerate: boolean;
    error: string | null;
    offline?: boolean;
    sending: boolean;
}>();

const emit = defineEmits<{
    send: [body: string, done: (sent: boolean) => void];
    delete: [id: number];
    lower: [userId: number];
}>();

const draft = ref('');
const list = ref<HTMLElement | null>(null);

watch(
    () => props.messages.length,
    async () => {
        await nextTick();
        list.value?.scrollTo({ top: list.value.scrollHeight });
    },
);

function submit(): void {
    if (!draft.value.trim()) {
        return;
    }

    emit('send', draft.value, (sent) => {
        if (sent) {
            draft.value = '';
        }
    });
}

function time(iso: string): string {
    return new Date(iso).toLocaleTimeString([], {
        hour: 'numeric',
        minute: '2-digit',
    });
}
</script>

<template>
    <aside
        class="flex min-h-80 flex-col border-t border-zinc-800 bg-zinc-900 lg:min-h-0 lg:w-72 lg:border-t-0 lg:border-l"
    >
        <section v-if="hands.length" class="border-b border-zinc-800 p-3">
            <h2
                class="mb-2 text-xs font-semibold tracking-wide text-zinc-400 uppercase"
            >
                Raised hands
            </h2>
            <ol class="space-y-1">
                <li
                    v-for="h in hands"
                    :key="h.user_id"
                    class="flex items-center justify-between gap-2 text-sm"
                >
                    <span class="truncate">✋ {{ h.name }}</span>
                    <button
                        v-if="canModerate"
                        type="button"
                        class="rounded bg-zinc-800 px-2 py-0.5 text-xs text-zinc-200 hover:bg-zinc-700"
                        @click="emit('lower', h.user_id)"
                    >
                        Lower
                    </button>
                </li>
            </ol>
        </section>

        <div ref="list" class="flex-1 space-y-2 overflow-y-auto p-3">
            <p v-if="!messages.length" class="text-sm text-zinc-500">
                No messages yet.
            </p>
            <div v-for="m in messages" :key="m.id" class="group text-sm">
                <div class="flex items-baseline gap-2">
                    <span
                        class="font-semibold"
                        :class="
                            m.is_teacher ? 'text-emerald-400' : 'text-zinc-200'
                        "
                        >{{ m.name }}</span
                    >
                    <span class="text-[11px] text-zinc-500">{{
                        time(m.created_at)
                    }}</span>
                    <button
                        v-if="canModerate"
                        type="button"
                        class="ml-auto text-zinc-500 opacity-0 group-hover:opacity-100 hover:text-red-400 focus:opacity-100"
                        aria-label="Delete message"
                        @click="emit('delete', m.id)"
                    >
                        <Trash2 class="size-3.5" />
                    </button>
                </div>
                <!-- Plain text interpolation only: chat bodies are untrusted. -->
                <p class="break-words whitespace-pre-wrap text-zinc-300">
                    {{ m.body }}
                </p>
            </div>
        </div>

        <form class="border-t border-zinc-800 p-3" @submit.prevent="submit">
            <p v-if="offline" class="mb-2 text-xs text-amber-400" role="status">
                Chat is offline — reconnecting…
            </p>
            <p v-if="error" class="mb-2 text-xs text-red-400">{{ error }}</p>
            <div class="flex gap-2">
                <input
                    v-model="draft"
                    type="text"
                    maxlength="1000"
                    placeholder="Message the class"
                    aria-label="Chat message"
                    class="min-w-0 flex-1 rounded-md border border-zinc-700 bg-zinc-950 px-2 py-1.5 text-sm text-zinc-100 placeholder:text-zinc-500 focus:border-zinc-500 focus:outline-none"
                />
                <button
                    type="submit"
                    :disabled="sending || !draft.trim()"
                    class="rounded-md bg-emerald-600 px-2.5 text-white hover:bg-emerald-500 disabled:opacity-50"
                    aria-label="Send"
                >
                    <SendHorizontal class="size-4" />
                </button>
            </div>
        </form>
    </aside>
</template>
