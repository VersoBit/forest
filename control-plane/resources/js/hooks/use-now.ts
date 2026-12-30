import { useEffect, useState } from 'react';

/** Current time (ms), ticking every second while `active`. */
export function useNow(active = true): number {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (!active) return;
        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, [active]);

    return now;
}
