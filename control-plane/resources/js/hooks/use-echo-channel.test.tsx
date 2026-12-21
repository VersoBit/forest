// @vitest-environment jsdom
import { listenPrivate, useEchoChannel } from '@/hooks/use-echo-channel';
import { act, cleanup, renderHook } from '@testing-library/react';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { afterEach, describe, expect, it, vi } from 'vitest';

const echoState = vi.hoisted(() => ({ client: null as unknown }));

vi.mock('@/lib/echo', () => ({ echo: () => echoState.client }));

type ConnectionState = 'connecting' | 'connected' | 'disconnected' | 'unavailable' | 'failed';

function setupClient() {
    Pusher.isReady = false;

    const client: Echo<'reverb'> = new Echo({
        broadcaster: 'reverb',
        key: 'test-key',
        wsHost: 'localhost',
        wsPort: 8080,
        wssPort: 8080,
        forceTLS: false,
        enabledTransports: ['ws', 'wss'],
        Pusher,
    });

    const pusher = (client.connector as unknown as { pusher: Pusher }).pusher;
    const authCalls: string[] = [];

    pusher.config.channelAuthorizer = ({ socketId, channelName }, callback) => {
        authCalls.push(`${socketId}:${channelName}`);
        callback(null, { auth: 'test-key:signature' });
    };

    echoState.client = client;

    const transition = (state: ConnectionState, socketId = '123.456') => {
        const previous = pusher.connection.state;
        pusher.connection.state = state;

        if (state === 'connected') {
            pusher.connection.socket_id = socketId;
        }

        pusher.connection.emit('state_change', { previous, current: state });
        pusher.connection.emit(state, state === 'connected' ? { socket_id: socketId } : undefined);
    };

    const completeSubscription = (channelName: string) => {
        pusher.connection.emit('message', {
            event: 'pusher_internal:subscription_succeeded',
            channel: channelName,
            data: {},
        });
    };

    const emitEvent = (channelName: string, event: string, data: unknown) => {
        pusher.connection.emit('message', { event, channel: channelName, data });
    };

    return { client, pusher, authCalls, transition, completeSubscription, emitEvent };
}

afterEach(() => {
    cleanup();
    echoState.client = null;
    vi.restoreAllMocks();
});

describe('useEchoChannel', () => {
    it('resubscribes after reconnect cycles without dropping or duplicating listeners and skips the initial connect', () => {
        const { authCalls, transition, completeSubscription, emitEvent } = setupClient();
        const handler = vi.fn();
        const onReconnect = vi.fn();

        renderHook(() => useEchoChannel<{ value: string }>('fleet.commands.1', ['command.output', 'command.updated'], handler, onReconnect));

        expect(authCalls).toHaveLength(0);

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        expect(onReconnect).not.toHaveBeenCalled();
        act(() => completeSubscription('private-fleet.commands.1'));

        expect(authCalls).toEqual(['1.1:private-fleet.commands.1']);
        expect(onReconnect).not.toHaveBeenCalled();

        act(() => emitEvent('private-fleet.commands.1', 'command.output', { value: 'one' }));
        expect(handler).toHaveBeenCalledTimes(1);
        expect(handler).toHaveBeenLastCalledWith('command.output', { value: 'one' });

        act(() => {
            transition('connecting');
            transition('connected', '2.2');
        });
        expect(onReconnect).not.toHaveBeenCalled();
        act(() => completeSubscription('private-fleet.commands.1'));
        expect(onReconnect).toHaveBeenCalledTimes(1);

        act(() => completeSubscription('private-fleet.commands.1'));
        expect(onReconnect).toHaveBeenCalledTimes(1);

        act(() => emitEvent('private-fleet.commands.1', 'command.output', { value: 'two' }));
        expect(handler).toHaveBeenCalledTimes(2);

        act(() => {
            transition('connecting');
            transition('unavailable');
            transition('connecting');
            transition('connected', '3.3');
        });
        expect(onReconnect).toHaveBeenCalledTimes(1);
        act(() => completeSubscription('private-fleet.commands.1'));
        expect(onReconnect).toHaveBeenCalledTimes(2);

        act(() => emitEvent('private-fleet.commands.1', 'command.updated', { value: 'three' }));
        expect(handler).toHaveBeenCalledTimes(3);

        act(() => {
            transition('disconnected');
            transition('connecting');
            transition('connected', '4.4');
        });
        expect(onReconnect).toHaveBeenCalledTimes(2);
        act(() => completeSubscription('private-fleet.commands.1'));
        expect(onReconnect).toHaveBeenCalledTimes(3);

        act(() => emitEvent('private-fleet.commands.1', 'command.output', { value: 'four' }));
        expect(handler).toHaveBeenCalledTimes(4);

        act(() => {
            transition('connecting');
            transition('failed');
            transition('connecting');
            transition('connected', '5.5');
        });
        expect(onReconnect).toHaveBeenCalledTimes(3);
        act(() => completeSubscription('private-fleet.commands.1'));
        expect(onReconnect).toHaveBeenCalledTimes(4);

        act(() => emitEvent('private-fleet.commands.1', 'command.output', { value: 'five' }));
        expect(handler).toHaveBeenCalledTimes(5);
        expect(handler).toHaveBeenLastCalledWith('command.output', { value: 'five' });
        expect(authCalls).toHaveLength(5);
    });

    it('does not treat an already-connected client as a reconnect until it cycles', () => {
        const { pusher, authCalls, transition, completeSubscription } = setupClient();
        const onReconnect = vi.fn();

        pusher.connection.state = 'connected';
        pusher.connection.socket_id = '1.1';

        renderHook(() => useEchoChannel('servers.1', ['server.updated'], vi.fn(), onReconnect));
        act(() => completeSubscription('private-servers.1'));

        expect(authCalls).toEqual(['1.1:private-servers.1']);
        expect(onReconnect).not.toHaveBeenCalled();

        act(() => {
            transition('connecting');
            transition('connected', '2.2');
        });
        expect(onReconnect).not.toHaveBeenCalled();
        act(() => completeSubscription('private-servers.1'));

        expect(onReconnect).toHaveBeenCalledTimes(1);
    });

    it('does not refresh if resubscription does not succeed', () => {
        const { transition, completeSubscription, emitEvent } = setupClient();
        const handler = vi.fn();
        const onReconnect = vi.fn();

        renderHook(() => useEchoChannel('servers.1', ['server.updated'], handler, onReconnect));

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        act(() => completeSubscription('private-servers.1'));

        act(() => {
            transition('connecting');
            transition('connected', '2.2');
        });
        expect(onReconnect).not.toHaveBeenCalled();

        act(() => emitEvent('private-servers.1', 'server.updated', { value: 'missed' }));
        expect(handler).toHaveBeenCalledTimes(1);
        expect(onReconnect).not.toHaveBeenCalled();

        act(() => completeSubscription('private-servers.1'));
        expect(onReconnect).toHaveBeenCalledTimes(1);

        act(() => completeSubscription('private-servers.1'));
        expect(onReconnect).toHaveBeenCalledTimes(1);
    });

    it('drops pending resync state when switching channels before resubscription succeeds', () => {
        const { authCalls, transition, completeSubscription } = setupClient();
        const handler = vi.fn();
        const onReconnect = vi.fn();

        const { rerender } = renderHook(
            (props: { channel: string; callback: (event: string, payload: { value: string }) => void }) =>
                useEchoChannel<{ value: string }>(props.channel, ['build.output'], props.callback, onReconnect),
            {
                initialProps: { channel: 'builds.1', callback: handler },
            },
        );

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        act(() => completeSubscription('private-builds.1'));

        act(() => {
            transition('connecting');
            transition('connected', '2.2');
        });
        expect(authCalls).toEqual(['1.1:private-builds.1', '2.2:private-builds.1']);
        expect(onReconnect).not.toHaveBeenCalled();

        rerender({ channel: 'builds.2', callback: handler });
        act(() => completeSubscription('private-builds.2'));

        expect(authCalls).toEqual(['1.1:private-builds.1', '2.2:private-builds.1', '2.2:private-builds.2']);
        expect(onReconnect).not.toHaveBeenCalled();

        act(() => {
            transition('connecting');
            transition('connected', '3.3');
        });
        expect(onReconnect).not.toHaveBeenCalled();
        act(() => completeSubscription('private-builds.2'));

        expect(onReconnect).toHaveBeenCalledTimes(1);
    });

    it('does not carry pending resync across a channel switch while reconnecting', () => {
        const { authCalls, transition, completeSubscription, emitEvent } = setupClient();
        const handler = vi.fn();
        const onReconnect = vi.fn();

        const { rerender } = renderHook(
            (props: { channel: string; callback: (event: string, payload: { value: string }) => void }) =>
                useEchoChannel<{ value: string }>(props.channel, ['build.output'], props.callback, onReconnect),
            {
                initialProps: { channel: 'builds.1', callback: handler },
            },
        );

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        act(() => completeSubscription('private-builds.1'));

        act(() => {
            transition('connecting');
        });
        rerender({ channel: 'builds.2', callback: handler });
        expect(authCalls).toEqual(['1.1:private-builds.1']);

        act(() => {
            transition('connected', '2.2');
        });
        expect(authCalls).toEqual(['1.1:private-builds.1', '2.2:private-builds.2']);
        act(() => completeSubscription('private-builds.2'));
        expect(onReconnect).not.toHaveBeenCalled();

        act(() => emitEvent('private-builds.2', 'build.output', { value: 'fresh' }));
        expect(handler).toHaveBeenCalledTimes(1);

        act(() => {
            transition('connecting');
            transition('connected', '3.3');
        });
        expect(onReconnect).not.toHaveBeenCalled();
        act(() => completeSubscription('private-builds.2'));

        expect(onReconnect).toHaveBeenCalledTimes(1);
    });

    it('shares a private channel between a standalone listener and a hook until the final cleanup in either order', () => {
        const { client, pusher, transition, completeSubscription, emitEvent } = setupClient();
        const channel = 'deployments.site.site1';
        const privateChannel = `private-${channel}`;
        const standalone = vi.fn();
        const hookHandler = vi.fn();

        const mount = () => renderHook(() => useEchoChannel<{ id: string }>(channel, ['deployment.updated'], hookHandler));

        let stop = listenPrivate<{ id: string }>(client, channel, '.deployment.updated', standalone);
        let view = mount();

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        act(() => completeSubscription(privateChannel));

        act(() => emitEvent(privateChannel, 'deployment.updated', { id: 'one' }));
        expect(standalone).toHaveBeenCalledTimes(1);
        expect(hookHandler).toHaveBeenCalledTimes(1);

        view.unmount();
        expect(Object.keys(pusher.channels.channels)).toContain(privateChannel);

        act(() => emitEvent(privateChannel, 'deployment.updated', { id: 'two' }));
        expect(standalone).toHaveBeenCalledTimes(2);
        expect(hookHandler).toHaveBeenCalledTimes(1);

        stop();
        expect(Object.keys(pusher.channels.channels)).not.toContain(privateChannel);
        expect((client.connector as unknown as { channels: Record<string, unknown> }).channels).not.toHaveProperty(privateChannel);

        standalone.mockClear();
        hookHandler.mockClear();
        stop = listenPrivate<{ id: string }>(client, channel, '.deployment.updated', standalone);
        view = mount();
        act(() => completeSubscription(privateChannel));

        act(() => emitEvent(privateChannel, 'deployment.updated', { id: 'three' }));
        expect(standalone).toHaveBeenCalledTimes(1);
        expect(hookHandler).toHaveBeenCalledTimes(1);

        stop();
        expect(Object.keys(pusher.channels.channels)).toContain(privateChannel);

        act(() => emitEvent(privateChannel, 'deployment.updated', { id: 'four' }));
        expect(standalone).toHaveBeenCalledTimes(1);
        expect(hookHandler).toHaveBeenCalledTimes(2);

        view.unmount();
        expect(Object.keys(pusher.channels.channels)).not.toContain(privateChannel);
    });

    it('cleans up channel and connection listeners on unmount', () => {
        const { client, pusher, transition, completeSubscription, emitEvent } = setupClient();
        const handler = vi.fn();
        const onReconnect = vi.fn();

        const { unmount } = renderHook(() => useEchoChannel<{ value: string }>('builds.1', ['build.output', 'build.updated'], handler, onReconnect));

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        act(() => completeSubscription('private-builds.1'));
        act(() => emitEvent('private-builds.1', 'build.output', { value: 'one' }));
        expect(handler).toHaveBeenCalledTimes(1);

        unmount();

        expect(Object.keys(pusher.channels.channels)).not.toContain('private-builds.1');
        expect((client.connector as unknown as { channels: Record<string, unknown> }).channels).not.toHaveProperty('private-builds.1');

        act(() => {
            transition('connecting');
            transition('connected', '2.2');
        });

        expect(onReconnect).not.toHaveBeenCalled();
        expect(handler).toHaveBeenCalledTimes(1);
    });

    it('keeps a shared channel alive for other consumers until the last one unmounts', () => {
        const { pusher, transition, completeSubscription, emitEvent } = setupClient();
        const firstHandler = vi.fn();
        const secondHandler = vi.fn();
        const firstReconnect = vi.fn();
        const secondReconnect = vi.fn();

        const first = renderHook(() => useEchoChannel<{ value: string }>('servers.1', ['server.updated'], firstHandler, firstReconnect));
        const second = renderHook(() => useEchoChannel<{ value: string }>('servers.1', ['server.updated'], secondHandler, secondReconnect));

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        act(() => completeSubscription('private-servers.1'));

        act(() => emitEvent('private-servers.1', 'server.updated', { value: 'one' }));
        expect(firstHandler).toHaveBeenCalledTimes(1);
        expect(secondHandler).toHaveBeenCalledTimes(1);
        expect(firstReconnect).not.toHaveBeenCalled();
        expect(secondReconnect).not.toHaveBeenCalled();

        first.unmount();

        expect(Object.keys(pusher.channels.channels)).toContain('private-servers.1');

        act(() => {
            transition('connecting');
            transition('connected', '2.2');
        });
        act(() => completeSubscription('private-servers.1'));

        expect(firstReconnect).not.toHaveBeenCalled();
        expect(secondReconnect).toHaveBeenCalledTimes(1);

        act(() => emitEvent('private-servers.1', 'server.updated', { value: 'two' }));
        expect(firstHandler).toHaveBeenCalledTimes(1);
        expect(secondHandler).toHaveBeenCalledTimes(2);
        expect(secondHandler).toHaveBeenLastCalledWith('server.updated', { value: 'two' });

        second.unmount();

        expect(Object.keys(pusher.channels.channels)).not.toContain('private-servers.1');
    });

    it('updates handler closures on re-render and moves listeners when the channel changes', () => {
        const { pusher, authCalls, transition, completeSubscription, emitEvent } = setupClient();
        const firstHandler = vi.fn();
        const nextHandler = vi.fn();

        const { rerender } = renderHook(
            (props: { channel: string; events: string[]; callback: (event: string, payload: { value: string }) => void }) =>
                useEchoChannel<{ value: string }>(props.channel, props.events, props.callback),
            {
                initialProps: { channel: 'builds.1', events: ['build.output'], callback: firstHandler },
            },
        );

        act(() => {
            transition('connecting');
            transition('connected', '1.1');
        });
        act(() => completeSubscription('private-builds.1'));

        act(() => emitEvent('private-builds.1', 'build.output', { value: 'one' }));
        expect(firstHandler).toHaveBeenCalledTimes(1);
        expect(firstHandler).toHaveBeenLastCalledWith('build.output', { value: 'one' });

        rerender({ channel: 'builds.1', events: ['build.output'], callback: nextHandler });
        expect(authCalls).toHaveLength(1);

        act(() => emitEvent('private-builds.1', 'build.output', { value: 'two' }));
        expect(firstHandler).toHaveBeenCalledTimes(1);
        expect(nextHandler).toHaveBeenCalledTimes(1);
        expect(nextHandler).toHaveBeenLastCalledWith('build.output', { value: 'two' });

        rerender({ channel: 'builds.2', events: ['build.output'], callback: nextHandler });
        act(() => completeSubscription('private-builds.2'));

        expect(authCalls).toHaveLength(2);
        expect(Object.keys(pusher.channels.channels)).toContain('private-builds.2');
        expect(Object.keys(pusher.channels.channels)).not.toContain('private-builds.1');

        act(() => emitEvent('private-builds.1', 'build.output', { value: 'old' }));
        act(() => emitEvent('private-builds.2', 'build.output', { value: 'new' }));

        expect(firstHandler).toHaveBeenCalledTimes(1);
        expect(nextHandler).toHaveBeenCalledTimes(2);
        expect(nextHandler).toHaveBeenLastCalledWith('build.output', { value: 'new' });
    });
});
