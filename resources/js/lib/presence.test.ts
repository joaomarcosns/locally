import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PresenceClient, presenceUrl } from './presence';
import type { PresenceMember, PresenceSocket } from './presence';

class FakeSocket implements PresenceSocket {
    sent: { event: string; data?: Record<string, unknown> }[] = [];
    closed = false;
    onopen: (() => void) | null = null;
    onmessage: ((event: { data: string }) => void) | null = null;
    onclose: (() => void) | null = null;
    onerror: (() => void) | null = null;

    send(data: string) {
        this.sent.push(JSON.parse(data));
    }

    close() {
        if (!this.closed) {
            this.closed = true;
            this.onclose?.();
        }
    }

    receive(event: string, data: unknown = {}, channel?: string) {
        // Reverb sends the data of these events as a JSON string.
        this.onmessage?.({
            data: JSON.stringify({
                event,
                channel,
                data: JSON.stringify(data),
            }),
        });
    }

    establish(socketId: string) {
        this.receive('pusher:connection_established', {
            socket_id: socketId,
            activity_timeout: 30,
        });
    }

    subscriptions() {
        return this.sent
            .filter((message) => message.event === 'pusher:subscribe')
            .map((message) => message.data?.channel);
    }
}

const channel = (keyId: string) => `presence-project.p1.key.${keyId}`;

function setup(me = 'me') {
    const sockets: FakeSocket[] = [];
    const changes: Record<string, PresenceMember[]>[] = [];
    const authorize = vi.fn(async (keyId: string, socketId: string) => ({
        channel: channel(keyId),
        auth: `key:${socketId}`,
        channel_data: '{}',
    }));
    const client = new PresenceClient({
        url: 'ws://reverb.test:8080/app/key',
        me,
        authorize,
        onChange: (members) => changes.push(members),
        connect: () => {
            const socket = new FakeSocket();
            sockets.push(socket);

            return socket;
        },
    });
    const latest = () => changes.at(-1) ?? {};

    return { client, sockets, authorize, latest };
}

const flush = () => vi.advanceTimersByTimeAsync(0);

describe('PresenceClient', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('builds the Reverb URL from the config', () => {
        expect(
            presenceUrl({
                key: 'app key',
                host: 'reverb.test',
                port: 443,
                scheme: 'https',
            }),
        ).toBe(
            'wss://reverb.test:443/app/app%20key?protocol=7&client=js&version=8.4.0&flash=false',
        );
    });

    it('shows the other editor of an open key, never yourself, and follows who joins and leaves', async () => {
        const { client, sockets, authorize, latest } = setup('me');
        client.setKeys(['k1']);
        sockets[0].establish('1.1');
        await flush();

        expect(authorize).toHaveBeenCalledWith('k1', '1.1');
        expect(sockets[0].subscriptions()).toEqual([channel('k1')]);

        sockets[0].receive(
            'pusher_internal:subscription_succeeded',
            {
                presence: {
                    hash: { me: { name: 'Me' }, u2: { name: 'Bruno' } },
                },
            },
            channel('k1'),
        );
        expect(latest()).toEqual({ k1: [{ id: 'u2', name: 'Bruno' }] });

        sockets[0].receive(
            'pusher_internal:member_added',
            { user_id: 'u3', user_info: { name: 'Carla' } },
            channel('k1'),
        );
        expect(latest().k1.map((member) => member.name)).toEqual([
            'Bruno',
            'Carla',
        ]);

        sockets[0].receive(
            'pusher_internal:member_removed',
            { user_id: 'u2' },
            channel('k1'),
        );
        expect(latest()).toEqual({ k1: [{ id: 'u3', name: 'Carla' }] });
    });

    it('your other tab on the same key does not show you', async () => {
        const { client, sockets, latest } = setup('me');
        client.setKeys(['k1']);
        sockets[0].establish('1.1');
        await flush();
        sockets[0].receive(
            'pusher_internal:subscription_succeeded',
            { presence: { hash: { me: { name: 'Me' } } } },
            channel('k1'),
        );

        expect(latest()).toEqual({});
    });

    it('switching keys leaves the old channel and joins the new one', async () => {
        const { client, sockets, latest } = setup();
        client.setKeys(['k1']);
        sockets[0].establish('1.1');
        await flush();
        sockets[0].receive(
            'pusher_internal:subscription_succeeded',
            { presence: { hash: { u2: { name: 'Bruno' } } } },
            channel('k1'),
        );

        client.setKeys(['k2']);
        await flush();

        expect(sockets[0].sent).toContainEqual({
            event: 'pusher:unsubscribe',
            data: { channel: channel('k1') },
        });
        expect(sockets[0].subscriptions()).toEqual([
            channel('k1'),
            channel('k2'),
        ]);
        expect(latest()).toEqual({});
    });

    it('a key left while the app was signing is not joined', async () => {
        const { client, sockets } = setup();
        sockets[0].establish('1.1');
        client.setKeys(['k1']);
        client.setKeys([]);
        await flush();

        expect(sockets[0].subscriptions()).toEqual([]);
    });

    it('a disconnect clears everyone at once, and the reconnect joins again with the new socket ID', async () => {
        const { client, sockets, authorize, latest } = setup();
        client.setKeys(['k1']);
        sockets[0].establish('1.1');
        await flush();
        sockets[0].receive(
            'pusher_internal:subscription_succeeded',
            { presence: { hash: { u2: { name: 'Bruno' } } } },
            channel('k1'),
        );

        sockets[0].close();
        expect(latest()).toEqual({});

        await vi.advanceTimersByTimeAsync(1000);
        expect(sockets).toHaveLength(2);
        sockets[1].establish('2.2');
        await flush();

        expect(authorize).toHaveBeenLastCalledWith('k1', '2.2');
        expect(sockets[1].subscriptions()).toEqual([channel('k1')]);
    });

    it('a connection that stops answering expires: presence goes stale-free and it reconnects', async () => {
        const { client, sockets, latest } = setup();
        client.setKeys(['k1']);
        sockets[0].establish('1.1');
        await flush();
        sockets[0].receive(
            'pusher_internal:subscription_succeeded',
            { presence: { hash: { u2: { name: 'Bruno' } } } },
            channel('k1'),
        );

        await vi.advanceTimersByTimeAsync(30_000);
        expect(sockets[0].sent.at(-1)?.event).toBe('pusher:ping');

        await vi.advanceTimersByTimeAsync(30_000);
        expect(sockets[0].closed).toBe(true);
        expect(latest()).toEqual({});

        await vi.advanceTimersByTimeAsync(1000);
        expect(sockets).toHaveLength(2);
    });

    it('answers server pings, so a live connection is kept', async () => {
        const { sockets } = setup();
        sockets[0].establish('1.1');
        sockets[0].receive('pusher:ping');

        expect(sockets[0].sent.at(-1)).toEqual({
            event: 'pusher:pong',
            data: {},
        });
    });

    it('a refused signature or a server that is down leaves the editor working', async () => {
        const { client, sockets, authorize, latest } = setup();
        authorize.mockRejectedValueOnce(new Error('403'));
        client.setKeys(['k1']);
        sockets[0].establish('1.1');
        await flush();
        expect(sockets[0].subscriptions()).toEqual([]);

        sockets[0].close();
        await vi.advanceTimersByTimeAsync(1000);
        sockets[1].close();
        await vi.advanceTimersByTimeAsync(2000);

        expect(sockets).toHaveLength(3);
        expect(latest()).toEqual({});
    });

    it('closing stops reconnecting', async () => {
        const { client, sockets } = setup();
        client.close();
        await vi.advanceTimersByTimeAsync(60_000);

        expect(sockets).toHaveLength(1);
        expect(sockets[0].closed).toBe(true);
    });
});
