/** Local time of day for an ISO timestamp, e.g. "3:05 PM". */
export function formatTime(iso: string): string {
    return new Date(iso).toLocaleTimeString([], {
        hour: 'numeric',
        minute: '2-digit',
    });
}
