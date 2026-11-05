<script setup lang="ts">
import { computed } from 'vue';
import TrackVideo from '@/components/room/TrackVideo.vue';
import type { LiveParticipant } from '@/composables/useLiveRoom';

const props = defineProps<{ participant: LiveParticipant; screen?: boolean }>();

const track = computed(() =>
    props.screen
        ? props.participant.screenTrack
        : props.participant.cameraTrack,
);
const label = computed(() => {
    const name = props.participant.isLocal
        ? `${props.participant.name} (you)`
        : props.participant.name;

    return props.screen ? `${name} is sharing` : name;
});
</script>

<template>
    <div
        class="relative overflow-hidden rounded-xl bg-zinc-800 ring-2 transition-shadow"
        :class="[
            screen ? 'h-80 lg:h-[28rem]' : 'aspect-video',
            participant.isSpeaking && !screen
                ? 'ring-emerald-500'
                : 'ring-transparent',
        ]"
    >
        <TrackVideo
            v-if="track"
            :track="track"
            :contain="screen"
            :mirror="participant.isLocal && !screen"
        />
        <div
            v-else
            class="flex h-full items-center justify-center text-2xl font-semibold text-zinc-400"
        >
            {{ participant.name }}
        </div>
        <div
            class="absolute bottom-2 left-2 flex items-center gap-1 rounded-md bg-black/60 px-2 py-0.5 text-xs text-zinc-100"
        >
            <span>{{ label }}</span>
            <span v-if="participant.micMuted && !screen" aria-label="Muted"
                >🔇</span
            >
            <span v-if="participant.deafened && !screen" aria-label="Deafened"
                >🎧</span
            >
        </div>
    </div>
</template>
