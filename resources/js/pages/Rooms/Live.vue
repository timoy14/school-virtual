<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { Eye } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ChatPanel from '@/components/room/ChatPanel.vue';
import ControlBar from '@/components/room/ControlBar.vue';
import StageTile from '@/components/room/StageTile.vue';
import StudentTile from '@/components/room/StudentTile.vue';
import { useLiveRoom, type JoinError } from '@/composables/useLiveRoom';
import { useRoomChat } from '@/composables/useRoomChat';
import { requestJson } from '@/lib/http';

type LiveRoomProps = {
    id: number;
    name: string;
    schedule_label: string;
    closes_at: string | null;
    is_teacher: boolean;
    is_observer: boolean;
    identity: string;
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Rooms', href: '/rooms' }] },
});

const props = defineProps<{ room: LiveRoomProps }>();

const JOIN_ERRORS: Record<JoinError, string> = {
    full: 'Room full',
    locked: "This room isn't open yet.",
    not_assigned: "You're not on this room's roster.",
    inactive: 'Your account is inactive.',
    not_configured: "Video isn't set up on this server yet. Ask the principal.",
    connect_failed: "Couldn't reach the video server. Try again.",
    network: 'Something went wrong. Try again.',
};

const myUserId = usePage().props.auth.user.id;
const live = useLiveRoom(props.room.id);
const chat = useRoomChat(props.room.id);

const isStudent = computed(
    () => !props.room.is_teacher && !props.room.is_observer,
);
const canModerate = computed(
    () => props.room.is_teacher || props.room.is_observer,
);

const teachers = computed(() =>
    live.participants.value.filter((p) => p.role === 'teacher'),
);
const students = computed(() =>
    live.participants.value.filter((p) => p.role !== 'teacher'),
);
const sharer = computed(
    () => teachers.value.find((p) => p.screenTrack) ?? null,
);
// While a teacher shares, the screen owns the stage and teachers join the tile row.
const gridTiles = computed(() =>
    sharer.value ? [...teachers.value, ...students.value] : students.value,
);
const raisedIds = computed(
    () => new Set(chat.hands.value.map((h) => h.user_id)),
);
const myHandRaised = computed(() => raisedIds.value.has(myUserId));

const now = ref(Date.now());
const minutesLeft = computed(() => {
    if (!props.room.closes_at) {
        return null;
    }

    return Math.max(
        0,
        Math.ceil(
            (new Date(props.room.closes_at).getTime() - now.value) / 60000,
        ),
    );
});

let ticker: ReturnType<typeof setInterval> | undefined;
let ending = false;

async function endClass(): Promise<void> {
    if (ending) {
        return;
    }

    ending = true;
    chat.stop();
    await live.leave();
    router.visit('/rooms', {
        onSuccess: () => toast.info('Class time has ended.'),
    });
}

async function leave(): Promise<void> {
    ending = true;
    chat.stop();
    await live.leave();
    router.visit('/rooms');
}

watch(live.endReason, (reason) => {
    if (ending || !reason) {
        return;
    }

    if (reason === 'removed') {
        void endClass();
    } else if (reason === 'left') {
        void leave();
    }
});

onMounted(() => {
    chat.start();
    ticker = setInterval(() => {
        now.value = Date.now();

        if (
            isStudent.value &&
            props.room.closes_at &&
            now.value >= new Date(props.room.closes_at).getTime()
        ) {
            void endClass();
        }
    }, 1000);
});

onBeforeUnmount(() => clearInterval(ticker));

async function muteStudent(userId: number | null): Promise<void> {
    if (userId === null) {
        return;
    }

    const res = await requestJson(
        'POST',
        `/rooms/${props.room.id}/participants/${userId}/mute`,
    );

    if (!res.ok) {
        toast.error("Couldn't mute that student. Try again.");
    }
}

function toggleHand(): void {
    void (myHandRaised.value ? chat.lowerHand(myUserId) : chat.raiseHand());
}

async function sendMessage(
    body: string,
    done: (sent: boolean) => void,
): Promise<void> {
    done(await chat.send(body));
}
</script>

<template>
    <Head :title="room.name" />

    <div
        class="flex flex-1 flex-col bg-zinc-950 text-zinc-100 lg:h-[calc(100svh-4rem)]"
    >
        <header
            class="flex flex-wrap items-center gap-3 border-b border-zinc-800 px-4 py-3"
        >
            <h1 class="text-lg font-semibold">{{ room.name }}</h1>
            <span class="text-sm text-zinc-400">
                {{
                    minutesLeft !== null
                        ? `${minutesLeft} min left`
                        : room.schedule_label
                }}
            </span>
            <span
                v-if="
                    live.observerPresent.value ||
                    (live.observer.value && live.status.value === 'connected')
                "
                class="ml-auto inline-flex items-center gap-1 rounded-full bg-indigo-500/20 px-2.5 py-0.5 text-xs font-medium text-indigo-300"
            >
                <Eye class="size-3.5" />
                Principal observing
            </span>
        </header>

        <div class="flex min-h-0 flex-1 flex-col lg:flex-row">
            <main class="min-h-0 min-w-0 flex-1 overflow-y-auto p-4">
                <div
                    v-if="live.status.value !== 'connected'"
                    class="mx-auto mt-12 max-w-md rounded-xl bg-zinc-900 p-6 text-center"
                >
                    <template v-if="live.endReason.value === 'lost'">
                        <h2 class="text-lg font-semibold">Connection lost</h2>
                        <p class="mt-1 text-sm text-zinc-400">
                            You were disconnected from the class.
                        </p>
                    </template>
                    <template v-else-if="live.endReason.value === 'replaced'">
                        <h2 class="text-lg font-semibold">Joined elsewhere</h2>
                        <p class="mt-1 text-sm text-zinc-400">
                            You joined this class from another tab or device.
                        </p>
                        <button
                            type="button"
                            class="mt-5 rounded-lg bg-zinc-700 px-4 py-2 text-sm font-semibold text-white hover:bg-zinc-600"
                            @click="leave()"
                        >
                            Back to rooms
                        </button>
                    </template>
                    <template v-else>
                        <h2 class="text-lg font-semibold">{{ room.name }}</h2>
                        <p class="mt-1 text-sm text-zinc-400">
                            {{ room.schedule_label }}
                        </p>
                        <p class="mt-3 text-sm text-zinc-400">
                            {{
                                room.is_observer
                                    ? "You'll watch without camera or microphone."
                                    : 'Your browser will ask to use your camera and microphone.'
                            }}
                        </p>
                    </template>
                    <p
                        v-if="live.joinError.value"
                        class="mt-3 text-sm font-medium text-red-400"
                        role="alert"
                    >
                        {{ JOIN_ERRORS[live.joinError.value] }}
                    </p>
                    <button
                        v-if="live.endReason.value === 'replaced'"
                        type="button"
                        class="mt-3 block w-full text-sm text-zinc-400 underline hover:text-zinc-200 disabled:opacity-50"
                        :disabled="live.status.value === 'connecting'"
                        @click="live.connect()"
                    >
                        Use this tab instead
                    </button>
                    <button
                        v-else
                        type="button"
                        class="mt-5 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-500 disabled:opacity-50"
                        :disabled="live.status.value === 'connecting'"
                        @click="live.connect()"
                    >
                        {{
                            live.status.value === 'connecting'
                                ? 'Joining…'
                                : live.endReason.value === 'lost'
                                  ? 'Rejoin'
                                  : room.is_observer
                                    ? 'Join as observer'
                                    : 'Join class'
                        }}
                    </button>
                </div>

                <template v-else>
                    <p
                        v-if="live.mediaError.value"
                        class="mb-3 flex items-start justify-between gap-3 rounded-lg bg-red-950/60 px-3 py-2 text-sm text-red-300"
                        role="alert"
                    >
                        <span>{{ live.mediaError.value }}</span>
                        <button
                            type="button"
                            class="shrink-0 text-red-200 hover:text-white"
                            aria-label="Dismiss"
                            @click="live.dismissMediaError()"
                        >
                            ✕
                        </button>
                    </p>
                    <button
                        v-if="live.audioBlocked.value"
                        type="button"
                        class="mb-3 rounded-lg bg-amber-500 px-3 py-2 text-sm font-medium text-zinc-950"
                        @click="live.startAudio()"
                    >
                        Click to enable sound
                    </button>

                    <section class="mb-4">
                        <StageTile v-if="sharer" :participant="sharer" screen />
                        <div
                            v-else-if="teachers.length"
                            class="flex flex-wrap justify-center gap-3"
                        >
                            <StageTile
                                v-for="t in teachers"
                                :key="t.identity"
                                :participant="t"
                                class="w-full max-w-2xl"
                                :class="
                                    teachers.length > 1
                                        ? 'sm:w-[calc(50%-0.375rem)]'
                                        : ''
                                "
                            />
                        </div>
                        <p
                            v-else
                            class="rounded-xl bg-zinc-900 py-10 text-center text-sm text-zinc-500"
                        >
                            Waiting for the teacher…
                        </p>
                    </section>

                    <section
                        class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5"
                    >
                        <StudentTile
                            v-for="p in gridTiles"
                            :key="p.identity"
                            :participant="p"
                            :hand-raised="
                                p.userId !== null && raisedIds.has(p.userId)
                            "
                            :can-mute="
                                canModerate &&
                                p.role === 'student' &&
                                !p.isLocal
                            "
                            @mute="muteStudent(p.userId)"
                        />
                    </section>
                </template>
            </main>

            <ChatPanel
                :messages="chat.messages.value"
                :hands="chat.hands.value"
                :can-moderate="canModerate"
                :error="chat.chatError.value"
                :offline="chat.offline.value"
                :sending="chat.sending.value"
                @send="sendMessage"
                @delete="chat.remove"
                @lower="chat.lowerHand"
            />
        </div>

        <ControlBar
            v-if="live.status.value === 'connected'"
            :local-state="live.localState"
            :is-teacher="room.is_teacher"
            :observer="live.observer.value"
            :hand-raised="myHandRaised"
            @mic="live.toggleMic()"
            @deafen="live.toggleDeafen()"
            @camera="live.toggleCamera()"
            @share="live.toggleShare()"
            @hand="toggleHand"
            @leave="leave"
        />
    </div>
</template>
