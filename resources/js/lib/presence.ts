/**
 * Live key presence: a Pusher-protocol connection to Laravel Reverb, with one presence channel per open key.
 * Presence is advisory. A failure here never blocks the editor; version-checked saves still catch conflicts.
 */

export type PresenceConfig = {
    key: string;
    host: string;
    port: number;
    scheme: 'http' | 'https';
};

export type PresenceMember = { id: string; name: string };

/** The signed subscription from the app for one key and this connection. */
export type PresenceAuth = {
    channel: string;
    auth: string;
    channel_data: string;
};

export type Authorize = (
    keyId: string,
    socketId: string,
) => Promise<PresenceAuth>;

/** The subset of WebSocket the client uses, so tests can pass a fake. */
export type PresenceSocket = {
    send(data: string): void;
    close(): void;
    onopen: (() => void) | null;
    onmessage: ((event: { data: string }) => void) | null;
    onclose: (() => void) | null;
    onerror: (() => void) | null;
};

type Options = {
    url: string;
    me: string;
    authorize: Authorize;
    onChange: (members: Record<string, PresenceMember[]>) => void;
    connect?: (url: string) => PresenceSocket;
};

/** Without a reply this long after a ping, the connection is dead: reconnect. */
const PONG_TIMEOUT = 30_000;
const MAX_RETRY_DELAY = 30_000;

export function presenceUrl(config: PresenceConfig): string {
    const scheme = config.scheme === 'https' ? 'wss' : 'ws';

    return `${scheme}://${config.host}:${config.port}/app/${encodeURIComponent(config.key)}?protocol=7&client=js&version=8.4.0&flash=false`;
}

type Message = { event: string; channel?: string; data?: unknown };

function payload<T>(data: unknown): T {
    return (typeof data === 'string' ? JSON.parse(data) : data) as T;
}

export class PresenceClient {
    private socket: PresenceSocket | null = null;
    private socketId: string | null = null;
    private readonly wanted = new Set<string>();
    /** Key ID → the channel it is subscribed (or subscribing) to on the current connection. */
    private readonly channels = new Map<string, string>();
    /** Key ID → members on its channel, by user ID; one entry per person however many tabs they have. */
    private readonly members = new Map<string, Map<string, PresenceMember>>();
    private activityTimer: ReturnType<typeof setTimeout> | null = null;
    private retryTimer: ReturnType<typeof setTimeout> | null = null;
    private retries = 0;
    private activityTimeout = 120_000;
    private closed = false;

    constructor(private readonly options: Options) {
        this.open();
    }

    /** The keys this tab has open now; joins the new ones and leaves the rest. */
    setKeys(keyIds: string[]): void {
        const next = new Set(keyIds);

        for (const keyId of this.wanted) {
            if (!next.has(keyId)) {
                this.leave(keyId);
            }
        }

        for (const keyId of next) {
            if (!this.wanted.has(keyId)) {
                this.wanted.add(keyId);
                this.join(keyId);
            }
        }
    }

    close(): void {
        this.closed = true;
        this.clearTimers();
        const socket = this.socket;
        this.drop();
        socket?.close();
    }

    private open(): void {
        if (this.closed) {
            return;
        }

        let socket: PresenceSocket;

        try {
            socket = (
                this.options.connect ??
                ((url) => new WebSocket(url) as unknown as PresenceSocket)
            )(this.options.url);
        } catch {
            this.scheduleReconnect();

            return;
        }

        this.socket = socket;
        socket.onmessage = (event) => {
            if (this.socket === socket) {
                this.receive(JSON.parse(event.data) as Message);
            }
        };
        socket.onclose = () => {
            if (this.socket === socket) {
                this.drop();
                this.scheduleReconnect();
            }
        };
        socket.onerror = () => socket.close();
    }

    private receive(message: Message): void {
        this.watchActivity();

        switch (message.event) {
            case 'pusher:connection_established': {
                const data = payload<{
                    socket_id: string;
                    activity_timeout?: number;
                }>(message.data);
                this.socketId = data.socket_id;
                this.activityTimeout = (data.activity_timeout ?? 120) * 1000;
                this.retries = 0;
                this.watchActivity();
                this.wanted.forEach((keyId) => this.join(keyId));
                break;
            }
            case 'pusher:ping':
                this.send({ event: 'pusher:pong', data: {} });
                break;
            case 'pusher_internal:subscription_succeeded': {
                const keyId = this.keyOf(message.channel);
                const data = payload<{
                    presence?: {
                        hash?: Record<string, { name?: string }>;
                    };
                }>(message.data);

                if (keyId !== null) {
                    this.members.set(
                        keyId,
                        new Map(
                            Object.entries(data.presence?.hash ?? {}).map(
                                ([id, info]) => [
                                    id,
                                    { id, name: info?.name ?? '' },
                                ],
                            ),
                        ),
                    );
                    this.emit();
                }

                break;
            }
            case 'pusher_internal:member_added': {
                const keyId = this.keyOf(message.channel);
                const data = payload<{
                    user_id: string | number;
                    user_info?: { name?: string };
                }>(message.data);

                if (keyId !== null) {
                    const id = String(data.user_id);
                    this.members
                        .get(keyId)
                        ?.set(id, { id, name: data.user_info?.name ?? '' });
                    this.emit();
                }

                break;
            }
            case 'pusher_internal:member_removed': {
                const keyId = this.keyOf(message.channel);
                const data = payload<{ user_id: string | number }>(
                    message.data,
                );

                if (keyId !== null) {
                    this.members.get(keyId)?.delete(String(data.user_id));
                    this.emit();
                }

                break;
            }
        }
    }

    private join(keyId: string): void {
        const socketId = this.socketId;

        if (socketId === null) {
            return;
        }

        this.options
            .authorize(keyId, socketId)
            .then((auth) => {
                // Left the key, or reconnected with a new socket ID, while the app was signing.
                if (!this.wanted.has(keyId) || this.socketId !== socketId) {
                    return;
                }

                this.channels.set(keyId, auth.channel);
                this.send({
                    event: 'pusher:subscribe',
                    data: {
                        channel: auth.channel,
                        auth: auth.auth,
                        channel_data: auth.channel_data,
                    },
                });
            })
            .catch(() => {
                // No presence for this key (forbidden, offline, presence off); editing carries on.
            });
    }

    private leave(keyId: string): void {
        this.wanted.delete(keyId);
        const channel = this.channels.get(keyId);

        if (channel !== undefined) {
            this.send({ event: 'pusher:unsubscribe', data: { channel } });
        }

        this.channels.delete(keyId);

        if (this.members.delete(keyId)) {
            this.emit();
        }
    }

    /** The connection is gone: everyone it showed may be gone too, so show no one until it is back. */
    private drop(): void {
        this.socket = null;
        this.socketId = null;
        this.channels.clear();

        if (this.activityTimer !== null) {
            clearTimeout(this.activityTimer);
            this.activityTimer = null;
        }

        if (this.members.size > 0) {
            this.members.clear();
            this.emit();
        }
    }

    private scheduleReconnect(): void {
        if (this.closed || this.retryTimer !== null) {
            return;
        }

        const delay = Math.min(MAX_RETRY_DELAY, 1000 * 2 ** this.retries);
        this.retries++;
        this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            this.open();
        }, delay);
    }

    /** After a quiet spell, ping; without an answer the connection has expired. */
    private watchActivity(): void {
        if (this.activityTimer !== null) {
            clearTimeout(this.activityTimer);
        }

        const socket = this.socket;
        this.activityTimer = setTimeout(() => {
            this.send({ event: 'pusher:ping', data: {} });
            this.activityTimer = setTimeout(() => {
                if (this.socket === socket) {
                    this.drop();
                    socket?.close();
                    this.scheduleReconnect();
                }
            }, PONG_TIMEOUT);
        }, this.activityTimeout);
    }

    private clearTimers(): void {
        if (this.activityTimer !== null) {
            clearTimeout(this.activityTimer);
            this.activityTimer = null;
        }

        if (this.retryTimer !== null) {
            clearTimeout(this.retryTimer);
            this.retryTimer = null;
        }
    }

    private keyOf(channel: string | undefined): string | null {
        for (const [keyId, name] of this.channels) {
            if (name === channel) {
                return keyId;
            }
        }

        return null;
    }

    private send(message: Message): void {
        try {
            this.socket?.send(JSON.stringify(message));
        } catch {
            // A socket closing under us; onclose reconnects.
        }
    }

    private emit(): void {
        const snapshot: Record<string, PresenceMember[]> = {};

        for (const [keyId, members] of this.members) {
            const others = [...members.values()].filter(
                (member) => member.id !== this.options.me,
            );

            if (others.length > 0) {
                snapshot[keyId] = others;
            }
        }

        this.options.onChange(snapshot);
    }
}
