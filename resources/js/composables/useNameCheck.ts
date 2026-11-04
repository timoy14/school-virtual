import { onBeforeUnmount, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { requestJson } from '@/lib/http';

/**
 * Debounced check of whether a student with this name already exists.
 * `enabled` lets a caller skip the lookup (e.g. when editing an existing student).
 */
export function useNameCheck(
    first: () => string,
    last: () => string,
    enabled: () => boolean = () => true,
): Ref<boolean> {
    const nameExists = ref(false);
    let timer: ReturnType<typeof setTimeout> | undefined;

    watch([first, last], ([f, l]) => {
        clearTimeout(timer);
        nameExists.value = false;

        if (!enabled() || !f.trim() || !l.trim()) {
            return;
        }

        timer = setTimeout(async () => {
            const qs = new URLSearchParams({
                first_name: f.trim(),
                last_name: l.trim(),
            });
            const res = await requestJson<{ exists: boolean }>(
                'GET',
                `/signup/name-check?${qs}`,
            );
            nameExists.value = res.ok && res.data?.exists === true;
        }, 400);
    });

    onBeforeUnmount(() => clearTimeout(timer));

    return nameExists;
}
