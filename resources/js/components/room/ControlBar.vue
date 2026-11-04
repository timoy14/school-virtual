<script setup lang="ts">
import {
    Hand,
    HeadphoneOff,
    Headphones,
    Mic,
    MicOff,
    MonitorOff,
    MonitorUp,
    PhoneOff,
    Video,
    VideoOff,
} from '@lucide/vue';

defineProps<{
    localState: {
        micMuted: boolean;
        cameraOn: boolean;
        deafened: boolean;
        sharing: boolean;
    };
    isTeacher: boolean;
    observer: boolean;
    handRaised: boolean;
}>();

defineEmits<{
    mic: [];
    deafen: [];
    camera: [];
    share: [];
    hand: [];
    leave: [];
}>();

const base =
    'inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium transition-colors';
const idle = `${base} bg-zinc-800 text-zinc-100 hover:bg-zinc-700`;
const active = `${base} bg-red-600 text-white hover:bg-red-500`;
</script>

<template>
    <div
        class="flex flex-wrap items-center justify-center gap-2 border-t border-zinc-800 bg-zinc-900 px-4 py-3"
    >
        <button
            v-if="!observer"
            type="button"
            :class="localState.micMuted ? active : idle"
            @click="$emit('mic')"
        >
            <MicOff v-if="localState.micMuted" class="size-4" />
            <Mic v-else class="size-4" />
            {{ localState.micMuted ? 'Unmute' : 'Mute' }}
        </button>
        <button
            type="button"
            :class="localState.deafened ? active : idle"
            @click="$emit('deafen')"
        >
            <HeadphoneOff v-if="localState.deafened" class="size-4" />
            <Headphones v-else class="size-4" />
            {{ localState.deafened ? 'Undeafen' : 'Deafen' }}
        </button>
        <button
            v-if="!observer"
            type="button"
            :class="localState.cameraOn ? idle : active"
            @click="$emit('camera')"
        >
            <Video v-if="localState.cameraOn" class="size-4" />
            <VideoOff v-else class="size-4" />
            {{ localState.cameraOn ? 'Camera off' : 'Camera on' }}
        </button>
        <button
            v-if="isTeacher && !observer"
            type="button"
            :class="localState.sharing ? active : idle"
            @click="$emit('share')"
        >
            <MonitorOff v-if="localState.sharing" class="size-4" />
            <MonitorUp v-else class="size-4" />
            {{ localState.sharing ? 'Stop sharing' : 'Share screen' }}
        </button>
        <button
            v-if="!isTeacher && !observer"
            type="button"
            :class="
                handRaised
                    ? `${base} bg-amber-500 text-zinc-950 hover:bg-amber-400`
                    : idle
            "
            @click="$emit('hand')"
        >
            <Hand class="size-4" />
            {{ handRaised ? 'Lower hand' : 'Raise hand' }}
        </button>
        <button
            type="button"
            :class="`${base} bg-red-700 text-white hover:bg-red-600`"
            @click="$emit('leave')"
        >
            <PhoneOff class="size-4" />
            Leave
        </button>
    </div>
</template>
