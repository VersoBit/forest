import { Callout } from './callout';

export function Php86Notice({ className }: { className?: string }) {
    return (
        <Callout tone="warning" title="PHP 8.6 compatibility" className={className}>
            Octane on PHP 8.6 requires Laravel 13+. Keep Laravel 12 apps on PHP 8.4 or 8.5. Generated Docker images use prerelease igbinary and Redis
            extensions.
        </Callout>
    );
}
