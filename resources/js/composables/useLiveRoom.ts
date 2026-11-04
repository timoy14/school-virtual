import {
    DisconnectReason,
    Room,
    RoomEvent,
    Track,
    type Participant,
    type RemoteAudioTrack,
    type RemoteParticipant,
    type RemoteTrack,
} from 'livekit-client';
import { markRaw, onScopeDispose, reactive, ref, shallowRef } from 'vue';
import { requestJson } from '@/lib/http';

export type ParticipantRole = 'teacher' | 'student' | 'principal';

export type LiveParticipant = {
    identity: string;
    name: string;
    userId: number | null;
    role: ParticipantRole;
    observer: boolean;
    isLocal: boolean;
    cameraTrack: Track | null;
    screenTrack: Track | null;
    micMuted: boolean;
    deafened: boolean;
    isSpeaking: boolean;
};

export type JoinError =
    | 'full'
    | 'locked'
    | 'not_assigned'
    | 'inactive'
    | 'not_configured'
    | 'connect_failed'
    | 'network';

export type EndReason = 'removed' | 'left' | 'lost' | 'replaced';

type JoinPayload = {
    token: string;
    url: string;
    identity: string;
    observer: boolean;
    closes_at: string | null;
};

type Metadata = {
    role?: string;
    observer?: boolean;
    user_id?: number;
    is_teacher?: boolean;
};

const KNOWN_JOIN_ERRORS: JoinError[] = [
    'full',
    'locked',
    'not_assigned',
    'inactive',
    'not_configured',
];

function metadataOf(p: Participant): Metadata {
    try {
        return p.metadata ? (JSON.parse(p.metadata) as Metadata) : {};
    } catch {
        return {};
    }
}

function liveTrack(p: Participant, source: Track.Source): Track | null {
    const pub = p.getTrackPublication(source);

    return pub && !pub.isMuted && pub.track ? markRaw(pub.track) : null;
}

function mediaErrorMessage(device: string, e: unknown): string {
    const name = e instanceof Error ? e.name : '';

    if (name === 'NotAllowedError') {
        return `${device} access was blocked. Allow it in your browser's site settings, then try again.`;
    }

    if (name === 'NotFoundError') {
        return `No ${device.toLowerCase()} was found.`;
    }

    return `Couldn't start your ${device.toLowerCase()}.`;
}

/**
 * LiveKit connection for a class room: who is here, their tracks, and the local controls.
 * Only call connect() from a user gesture — browsers require one for camera/mic and audio playback.
 */
export function useLiveRoom(roomId: number) {
    const status = ref<'idle' | 'connecting' | 'connected' | 'disconnected'>(
        'idle',
    );
    const endReason = ref<EndReason | null>(null);
    const joinError = ref<JoinError | null>(null);
    const mediaError = ref<string | null>(null);
    const audioBlocked = ref(false);
    const observer = ref(false);
    const observerPresent = ref(false);
    const participants = shallowRef<LiveParticipant[]>([]);
    const localState = reactive({
        micMuted: true,
        cameraOn: false,
        deafened: false,
        sharing: false,
    });

    let room: Room | null = null;
    let leaving = false;
    // Bumped by leave()/dispose so an in-flight connect() knows it has been abandoned.
    let generation = 0;
    let micBeforeDeafen = false;
    const remoteDeafened = new Map<string, boolean>();
    const audioElements = new Map<string, HTMLMediaElement[]>();

    function sync(): void {
        if (!room) {
            return;
        }

        const local = room.localParticipant;
        localState.micMuted = !local.isMicrophoneEnabled;
        localState.cameraOn = local.isCameraEnabled;
        localState.sharing = local.isScreenShareEnabled;

        let anyObserver = false;
        const list: LiveParticipant[] = [];

        for (const p of [local, ...room.remoteParticipants.values()]) {
            const meta = metadataOf(p);
            const isLocal = p === local;

            if (meta.observer || (isLocal && observer.value)) {
                anyObserver ||= !isLocal;
                continue;
            }

            const mic = p.getTrackPublication(Track.Source.Microphone);

            list.push({
                identity: p.identity,
                name: p.name || p.identity,
                userId: meta.user_id ?? null,
                role: meta.is_teacher
                    ? 'teacher'
                    : meta.role === 'principal'
                      ? 'principal'
                      : 'student',
                observer: false,
                isLocal,
                cameraTrack: liveTrack(p, Track.Source.Camera),
                screenTrack: liveTrack(p, Track.Source.ScreenShare),
                micMuted: !mic || mic.isMuted,
                deafened: isLocal
                    ? localState.deafened
                    : (remoteDeafened.get(p.identity) ?? false),
                isSpeaking: p.isSpeaking,
            });
        }

        observerPresent.value = anyObserver;
        participants.value = list;
    }

    function setRemoteVolume(volume: number): void {
        room?.remoteParticipants.forEach((p) => {
            p.audioTrackPublications.forEach((pub) =>
                (pub.track as RemoteAudioTrack | undefined)?.setVolume(volume),
            );
        });
        // iOS ignores element volume, so mute the elements as well.
        audioElements.forEach((els) =>
            els.forEach((el) => (el.muted = volume === 0)),
        );
    }

    function attachAudio(track: RemoteTrack): void {
        if (track.kind !== Track.Kind.Audio) {
            return;
        }

        const el = track.attach();
        el.hidden = true;
        document.body.appendChild(el);
        audioElements.set(track.sid ?? '', [
            ...(audioElements.get(track.sid ?? '') ?? []),
            el,
        ]);

        if (localState.deafened) {
            (track as RemoteAudioTrack).setVolume(0);
            el.muted = true;
        }
    }

    function detachAudio(track: RemoteTrack): void {
        if (track.kind !== Track.Kind.Audio) {
            return;
        }

        track.detach().forEach((el) => el.remove());
        audioElements.delete(track.sid ?? '');
    }

    function removeAllAudio(): void {
        audioElements.forEach((els) => els.forEach((el) => el.remove()));
        audioElements.clear();
    }

    async function shareDeafenState(
        destinationIdentities?: string[],
    ): Promise<void> {
        if (!room) {
            return;
        }

        try {
            const payload = new TextEncoder().encode(
                JSON.stringify({
                    type: 'deafen',
                    deafened: localState.deafened,
                }),
            );
            await room.localParticipant.publishData(payload, {
                reliable: true,
                destinationIdentities,
            });
        } catch {
            // Purely cosmetic for other people's tiles; ignore.
        }
    }

    function onData(payload: Uint8Array, from?: RemoteParticipant): void {
        if (!from) {
            return;
        }

        try {
            const msg = JSON.parse(new TextDecoder().decode(payload)) as {
                type?: string;
                deafened?: boolean;
            };

            if (msg.type === 'deafen') {
                remoteDeafened.set(from.identity, msg.deafened === true);
                sync();
            }
        } catch {
            // Not ours.
        }
    }

    function wire(r: Room): void {
        r.on(RoomEvent.ParticipantConnected, (p) => {
            if (localState.deafened) {
                void shareDeafenState([p.identity]);
            }

            sync();
        })
            .on(RoomEvent.ParticipantDisconnected, (p) => {
                remoteDeafened.delete(p.identity);
                sync();
            })
            .on(RoomEvent.TrackSubscribed, (track) => {
                attachAudio(track);
                sync();
            })
            .on(RoomEvent.TrackUnsubscribed, (track) => {
                detachAudio(track);
                sync();
            })
            .on(RoomEvent.TrackPublished, sync)
            .on(RoomEvent.TrackUnpublished, sync)
            .on(RoomEvent.TrackMuted, sync)
            .on(RoomEvent.TrackUnmuted, sync)
            .on(RoomEvent.LocalTrackPublished, sync)
            .on(RoomEvent.LocalTrackUnpublished, sync)
            .on(RoomEvent.ActiveSpeakersChanged, sync)
            .on(RoomEvent.ParticipantMetadataChanged, sync)
            .on(RoomEvent.DataReceived, (payload, from) =>
                onData(payload, from),
            )
            .on(
                RoomEvent.AudioPlaybackStatusChanged,
                () => (audioBlocked.value = !r.canPlaybackAudio),
            )
            .on(
                RoomEvent.MediaDevicesError,
                (e) =>
                    (mediaError.value = mediaErrorMessage(
                        'Camera or microphone',
                        e,
                    )),
            )
            .on(RoomEvent.Disconnected, (reason) => {
                removeAllAudio();
                status.value = 'disconnected';

                if (
                    reason === DisconnectReason.PARTICIPANT_REMOVED ||
                    reason === DisconnectReason.ROOM_DELETED
                ) {
                    endReason.value = 'removed';
                } else if (reason === DisconnectReason.DUPLICATE_IDENTITY) {
                    // The same user joined from another tab/device; LiveKit dropped this one.
                    endReason.value = 'replaced';
                } else if (
                    leaving ||
                    reason === DisconnectReason.CLIENT_INITIATED
                ) {
                    endReason.value = 'left';
                } else {
                    endReason.value = 'lost';
                }
            });
    }

    async function enableLocalMedia(r: Room): Promise<void> {
        const errors: string[] = [];

        try {
            await r.localParticipant.setMicrophoneEnabled(true);
        } catch (e) {
            errors.push(mediaErrorMessage('Microphone', e));
        }

        try {
            await r.localParticipant.setCameraEnabled(true);
        } catch (e) {
            errors.push(mediaErrorMessage('Camera', e));
        }

        mediaError.value = errors.length ? errors.join(' ') : null;
    }

    /** True (after tearing the room down) when leave()/dispose ran while connect() was awaiting. */
    async function abandoned(gen: number, r: Room): Promise<boolean> {
        if (gen === generation) {
            return false;
        }

        await r.disconnect();

        if (room === r) {
            room = null;
        }

        removeAllAudio();

        return true;
    }

    async function connect(): Promise<void> {
        if (status.value === 'connecting' || status.value === 'connected') {
            return;
        }

        status.value = 'connecting';
        joinError.value = null;
        endReason.value = null;
        leaving = false;
        const gen = ++generation;

        const res = await requestJson<JoinPayload & { reason?: string }>(
            'POST',
            `/rooms/${roomId}/join`,
        );

        if (gen !== generation) {
            return;
        }

        if (!res.ok || !res.data?.token) {
            const reason = res.data?.reason as JoinError | undefined;
            joinError.value =
                reason && KNOWN_JOIN_ERRORS.includes(reason)
                    ? reason
                    : 'network';
            status.value = 'idle';

            return;
        }

        observer.value = res.data.observer;
        const r = new Room({ adaptiveStream: true, dynacast: true });
        room = r;
        wire(r);

        try {
            await r.connect(res.data.url, res.data.token);
        } catch {
            r.removeAllListeners();

            if (room === r) {
                room = null;
            }

            if (gen !== generation) {
                return;
            }

            joinError.value = 'connect_failed';
            status.value = 'idle';

            return;
        }

        if (await abandoned(gen, r)) {
            return;
        }

        status.value = 'connected';

        try {
            await r.startAudio();
        } catch {
            // AudioPlaybackStatusChanged will flag it.
        }

        if (await abandoned(gen, r)) {
            return;
        }

        audioBlocked.value = !r.canPlaybackAudio;

        if (!observer.value) {
            await enableLocalMedia(r);

            if (await abandoned(gen, r)) {
                return;
            }
        }

        sync();
    }

    async function toggleMic(): Promise<void> {
        if (!room || observer.value) {
            return;
        }

        try {
            if (localState.deafened) {
                // Unmuting while deafened also undeafens, like most voice apps.
                localState.deafened = false;
                setRemoteVolume(1);
                void shareDeafenState();
                await room.localParticipant.setMicrophoneEnabled(true);
            } else {
                await room.localParticipant.setMicrophoneEnabled(
                    !room.localParticipant.isMicrophoneEnabled,
                );
            }

            mediaError.value = null;
        } catch (e) {
            mediaError.value = mediaErrorMessage('Microphone', e);
        }

        sync();
    }

    async function toggleCamera(): Promise<void> {
        if (!room || observer.value) {
            return;
        }

        try {
            await room.localParticipant.setCameraEnabled(
                !room.localParticipant.isCameraEnabled,
            );
            mediaError.value = null;
        } catch (e) {
            mediaError.value = mediaErrorMessage('Camera', e);
        }

        sync();
    }

    /** Deafen = silence every remote audio track and mute own mic; undeafen restores the mic as it was. */
    async function toggleDeafen(): Promise<void> {
        if (!room) {
            return;
        }

        const local = room.localParticipant;

        try {
            if (!localState.deafened) {
                micBeforeDeafen = !observer.value && local.isMicrophoneEnabled;
                localState.deafened = true;
                setRemoteVolume(0);

                if (micBeforeDeafen) {
                    await local.setMicrophoneEnabled(false);
                }
            } else {
                localState.deafened = false;
                setRemoteVolume(1);

                if (micBeforeDeafen) {
                    await local.setMicrophoneEnabled(true);
                }
            }
        } catch (e) {
            mediaError.value = mediaErrorMessage('Microphone', e);
        }

        void shareDeafenState();
        sync();
    }

    async function toggleShare(): Promise<void> {
        if (
            !room ||
            observer.value ||
            !metadataOf(room.localParticipant).is_teacher
        ) {
            return;
        }

        try {
            await room.localParticipant.setScreenShareEnabled(
                !room.localParticipant.isScreenShareEnabled,
            );
        } catch (e) {
            // Cancelling the picker and an OS-level denial both raise NotAllowedError, so the
            // hint shows for either; it is a dismissible banner, never a blocker.
            mediaError.value =
                e instanceof Error && e.name === 'NotAllowedError'
                    ? 'Screen sharing was blocked. On Mac, allow your browser in System Settings → Privacy & Security → Screen Recording.'
                    : "Couldn't start screen sharing.";
        }

        sync();
    }

    function dismissMediaError(): void {
        mediaError.value = null;
    }

    async function startAudio(): Promise<void> {
        await room?.startAudio();
        audioBlocked.value = room ? !room.canPlaybackAudio : false;
    }

    async function leave(): Promise<void> {
        leaving = true;
        generation++;

        if (room) {
            await room.disconnect();
        }

        // A room still mid-connect may never emit Disconnected; settle the state ourselves.
        status.value = 'disconnected';
        endReason.value ??= 'left';
    }

    onScopeDispose(() => {
        leaving = true;
        generation++;
        void room?.disconnect();
        removeAllAudio();
    });

    return {
        status,
        endReason,
        joinError,
        mediaError,
        audioBlocked,
        observer,
        observerPresent,
        participants,
        localState,
        connect,
        toggleMic,
        toggleCamera,
        toggleDeafen,
        toggleShare,
        startAudio,
        dismissMediaError,
        leave,
    };
}
