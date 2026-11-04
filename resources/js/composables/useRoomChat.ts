import { echo } from '@laravel/echo-vue';
import { onScopeDispose, ref } from 'vue';
import { requestJson } from '@/lib/http';

export type ChatMessage = {
    id: number;
    user_id: number;
    name: string;
    is_teacher: boolean;
    body: string;
    created_at: string;
};

export type RaisedHand = { user_id: number; name: string; raised_at: string };

const HEARTBEAT_MS = 60_000;
const RETRY_MS = 10_000;

function handError(status: number): string {
    if (status === 429) {
        return 'Too many hand changes. Wait a moment.';
    }

    if (status === 409) {
        return 'Busy — try that again.';
    }

    return "Couldn't update the raised hand.";
}

/**
 * Chat + raised hands for a room over the private `room.{id}` channel.
 * The 60s hands poll doubles as the site-session heartbeat and heals any missed hand events.
 */
export function useRoomChat(roomId: number) {
    const messages = ref<ChatMessage[]>([]);
    const hands = ref<RaisedHand[]>([]);
    const chatError = ref<string | null>(null);
    const sending = ref(false);
    const offline = ref(false);

    const channelName = `room.${roomId}`;
    let heartbeat: ReturnType<typeof setInterval> | undefined;
    let retry: ReturnType<typeof setTimeout> | undefined;
    let started = false;

    async function loadHands(): Promise<void> {
        const res = await requestJson<RaisedHand[]>(
            'GET',
            `/rooms/${roomId}/hands`,
        );

        if (res.ok && Array.isArray(res.data)) {
            hands.value = res.data;
        }
    }

    async function loadMessages(): Promise<void> {
        const res = await requestJson<ChatMessage[]>(
            'GET',
            `/rooms/${roomId}/messages`,
        );

        if (res.ok && Array.isArray(res.data)) {
            messages.value = res.data;
        }
    }

    function addMessage(m: ChatMessage): void {
        if (!messages.value.some((x) => x.id === m.id)) {
            messages.value = [...messages.value, m];
        }
    }

    function start(): void {
        if (started) {
            return;
        }

        started = true;

        subscribe();
        void loadMessages();
        void loadHands();
        heartbeat = setInterval(() => void loadHands(), HEARTBEAT_MS);
    }

    /** Subscribe to the room channel; on an auth/subscription error, show offline and retry. */
    function subscribe(): void {
        clearTimeout(retry);

        try {
            echo()
                .private(channelName)
                .subscribed(() => {
                    offline.value = false;
                    // Catch up on anything sent while we were offline.
                    void loadMessages();
                })
                .error(() => {
                    offline.value = true;
                    echo().leave(channelName);
                    retry = setTimeout(() => started && subscribe(), RETRY_MS);
                })
                .listen('.chat.sent', (m: ChatMessage) => addMessage(m))
                .listen('.chat.deleted', (e: { id: number }) => {
                    messages.value = messages.value.filter(
                        (m) => m.id !== e.id,
                    );
                })
                .listen('.hand.changed', (e: { hands: RaisedHand[] }) => {
                    hands.value = e.hands ?? [];
                });
        } catch {
            // Echo unusable: the heartbeat poll still keeps hands fresh.
            offline.value = true;
            retry = setTimeout(() => started && subscribe(), RETRY_MS);
        }
    }

    function stop(): void {
        if (!started) {
            return;
        }

        started = false;
        clearInterval(heartbeat);
        clearTimeout(retry);

        try {
            echo().leave(channelName);
        } catch {
            // Nothing to leave.
        }
    }

    async function send(body: string): Promise<boolean> {
        const text = body.trim();

        if (!text || sending.value) {
            return false;
        }

        sending.value = true;
        chatError.value = null;
        const res = await requestJson<ChatMessage>(
            'POST',
            `/rooms/${roomId}/messages`,
            { body: text },
        );
        sending.value = false;

        if (res.ok && res.data) {
            addMessage(res.data);

            return true;
        }

        chatError.value =
            res.status === 429
                ? "You're sending messages too fast. Wait a moment."
                : "Couldn't send your message.";

        return false;
    }

    async function remove(id: number): Promise<void> {
        const res = await requestJson(
            'DELETE',
            `/rooms/${roomId}/messages/${id}`,
        );

        if (res.ok) {
            messages.value = messages.value.filter((m) => m.id !== id);
        } else {
            chatError.value = "Couldn't delete that message.";
        }
    }

    async function raiseHand(): Promise<void> {
        const res = await requestJson<RaisedHand[]>(
            'POST',
            `/rooms/${roomId}/hand`,
        );

        if (res.ok && Array.isArray(res.data)) {
            hands.value = res.data;
            chatError.value = null;
        } else {
            chatError.value = handError(res.status);
        }
    }

    async function lowerHand(userId: number): Promise<void> {
        const res = await requestJson<RaisedHand[]>(
            'DELETE',
            `/rooms/${roomId}/hand/${userId}`,
        );

        if (res.ok && Array.isArray(res.data)) {
            hands.value = res.data;
            chatError.value = null;
        } else {
            chatError.value = handError(res.status);
        }
    }

    onScopeDispose(stop);

    return {
        messages,
        hands,
        chatError,
        sending,
        offline,
        start,
        stop,
        send,
        remove,
        raiseHand,
        lowerHand,
    };
}
