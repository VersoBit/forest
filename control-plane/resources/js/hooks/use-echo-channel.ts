import { echo } from '@/lib/echo';
import { useEffect, useRef } from 'react';

type EchoClient = NonNullable<ReturnType<typeof echo>>;
type ChannelSubscription = ReturnType<EchoClient['private']>;

interface SharedSubscription {
    refs: number;
    subscription: ChannelSubscription;
}

const subscriptions = new WeakMap<EchoClient, Map<string, SharedSubscription>>();

function acquireSubscription(client: EchoClient, channel: string): ChannelSubscription {
    let channels = subscriptions.get(client);

    if (!channels) {
        channels = new Map();
        subscriptions.set(client, channels);
    }

    let shared = channels.get(channel);

    if (!shared) {
        shared = { refs: 0, subscription: client.private(channel) };
        channels.set(channel, shared);
    }

    shared.refs += 1;

    return shared.subscription;
}

function releaseSubscription(client: EchoClient, channel: string): void {
    const channels = subscriptions.get(client);
    const shared = channels?.get(channel);

    if (!channels || !shared) {
        return;
    }

    shared.refs -= 1;

    if (shared.refs > 0) {
        return;
    }

    channels.delete(channel);

    if (channels.size === 0) {
        subscriptions.delete(client);
    }

    client.leave(channel);
}

export function listenPrivate<T = unknown>(client: EchoClient, channel: string, event: string, listener: (payload: T) => void): () => void {
    const subscription = acquireSubscription(client, channel);
    let active = true;

    subscription.listen(event, listener);

    return () => {
        if (!active) {
            return;
        }

        active = false;
        subscription.stopListening(event, listener);
        releaseSubscription(client, channel);
    };
}

/**
 * Subscribe to a private channel and listen for one or more broadcast events while mounted.
 * Event names are the broadcastAs() names (a leading "." is added automatically).
 */
export function useEchoChannel<T>(
    channel: string | null,
    events: string[],
    handler: (event: string, payload: T) => void,
    onReconnect?: () => void,
): boolean {
    const handlerRef = useRef(handler);
    handlerRef.current = handler;
    const onReconnectRef = useRef(onReconnect);
    onReconnectRef.current = onReconnect;

    const client = echo();
    const hasReconnectHandler = onReconnect !== undefined;
    const eventsKey = Array.from(new Set(events.filter(Boolean))).join('|');

    useEffect(() => {
        if (!client || !channel || !hasReconnectHandler) {
            return;
        }

        const status = client.connectionStatus();
        let connectedOnce = status === 'connected';
        let needsResync = false;
        let lastStatus = status;
        const onSubscribed = () => {
            if (!needsResync) {
                return;
            }

            needsResync = false;
            onReconnectRef.current?.();
        };

        const stopListening = listenPrivate(client, channel, '.pusher:subscription_succeeded', onSubscribed);
        const unsubscribe = client.connector.onConnectionChange((nextStatus) => {
            if (nextStatus === lastStatus) {
                return;
            }

            lastStatus = nextStatus;

            if (nextStatus !== 'connected') {
                if (connectedOnce) {
                    needsResync = true;
                }

                return;
            }

            if (connectedOnce) {
                needsResync = true;
            } else {
                connectedOnce = true;
            }
        });

        return () => {
            unsubscribe();
            stopListening();
        };
    }, [client, channel, hasReconnectHandler]);

    useEffect(() => {
        if (!client || !channel) {
            return;
        }

        const names = eventsKey ? eventsKey.split('|') : [];
        const cleanups = names.map((name) => listenPrivate<T>(client, channel, `.${name}`, (payload) => handlerRef.current(name, payload)));

        return () => cleanups.forEach((cleanup) => cleanup());
    }, [client, channel, eventsKey]);

    return client !== null;
}
