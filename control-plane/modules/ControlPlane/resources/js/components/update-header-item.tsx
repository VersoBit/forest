import { Button } from '@/components/forest';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { ArrowUpCircle } from 'lucide-react';
import { forestUpdateOf } from '../types';

/** Top bar, for the install's operators only: "Update available vX" once the release check found a newer Forest. */
export function UpdateHeaderItem() {
    const { props } = usePage<SharedData>();
    const update = forestUpdateOf(props);

    if (!update?.update_available || !update.latest) return null;

    return (
        <Button asChild variant="ghost" size="sm" className="text-primary">
            <Link href={update.settings_url} aria-label={`Forest ${update.latest} is available`}>
                <ArrowUpCircle aria-hidden />
                <span className="hidden sm:inline">Update available {update.latest}</span>
            </Link>
        </Button>
    );
}
