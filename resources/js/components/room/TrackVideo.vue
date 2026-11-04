<script setup lang="ts">
import type { Track } from 'livekit-client';
import { onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps<{
    track: Track;
    mirror?: boolean;
    contain?: boolean;
}>();

const video = ref<HTMLVideoElement | null>(null);
let attached: { track: Track; el: HTMLVideoElement } | null = null;

function detach(): void {
    attached?.track.detach(attached.el);
    attached = null;
}

watch(
    [() => props.track, video],
    ([track, el]) => {
        if (attached && (attached.track !== track || attached.el !== el)) {
            detach();
        }

        if (track && el && !attached) {
            track.attach(el);
            attached = { track, el };
        }
    },
    { immediate: true, flush: 'post' },
);

onBeforeUnmount(detach);
</script>

<template>
    <video
        ref="video"
        autoplay
        playsinline
        muted
        class="h-full w-full"
        :class="[
            contain ? 'object-contain' : 'object-cover',
            mirror ? '-scale-x-100' : '',
        ]"
    />
</template>
