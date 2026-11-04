<script setup lang="ts">
import TrackVideo from '@/components/room/TrackVideo.vue';
import type { LiveParticipant } from '@/composables/useLiveRoom';

defineProps<{
    participant: LiveParticipant;
    handRaised?: boolean;
    canMute?: boolean;
}>();

defineEmits<{ mute: [] }>();
</script>

<template>
    <div
        class="group relative aspect-video overflow-hidden rounded-lg bg-zinc-800 ring-2 transition-shadow"
        :class="
            participant.isSpeaking ? 'ring-emerald-500' : 'ring-transparent'
        "
    >
        <TrackVideo
            v-if="participant.cameraTrack"
            :track="participant.cameraTrack"
            :mirror="participant.isLocal"
        />
        <div
            v-else
            class="flex h-full items-center justify-center px-2 text-center text-sm font-medium text-zinc-400"
        >
            {{ participant.name }}
        </div>
        <div class="absolute top-1 right-1 flex gap-1 text-sm">
            <span v-if="participant.micMuted" aria-label="Muted" title="Muted"
                >🔇</span
            >
            <span
                v-if="participant.deafened"
                aria-label="Deafened"
                title="Deafened"
                >🎧</span
            >
            <span v-if="handRaised" aria-label="Hand raised" title="Hand raised"
                >✋</span
            >
        </div>
        <div
            class="absolute right-1 bottom-1 left-1 flex items-center justify-between gap-1"
        >
            <span
                class="truncate rounded bg-black/60 px-1.5 py-0.5 text-[11px] text-zinc-100"
            >
                {{
                    participant.isLocal
                        ? `${participant.name} (you)`
                        : participant.name
                }}
                <template v-if="participant.role === 'teacher'">
                    · Teacher</template
                >
            </span>
            <button
                v-if="canMute && !participant.micMuted"
                type="button"
                class="rounded bg-red-600/90 px-1.5 py-0.5 text-[11px] font-medium text-white hover:bg-red-500"
                @click="$emit('mute')"
            >
                Mute
            </button>
        </div>
    </div>
</template>
