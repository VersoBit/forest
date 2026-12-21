import { registerHeaderItems, registerServerSections, registerSettingsNav } from '@/lib/registry';
import { ArrowUpCircle } from 'lucide-react';
import { LocalServerCard } from './components/local-server-card';
import { UpdateHeaderItem } from './components/update-header-item';
import { forestUpdateOf } from './types';

// "Update available vX" in the top bar: the shared prop is only the install's operators'.
registerHeaderItems({ id: 'controlplane.update', order: 50, permission: 'controlplane.update', component: UpdateHeaderItem });

// Organization settings → Forest updates: only in the install's operator organization.
registerSettingsNav({
    id: 'forest-updates',
    title: 'Forest updates',
    url: '/settings/forest-updates',
    group: 'organization',
    order: 185,
    icon: ArrowUpCircle,
    permission: 'controlplane.update',
    requiresOrganization: true,
    when: (ctx) => forestUpdateOf(ctx.props) !== null,
    keywords: ['update', 'upgrade', 'release', 'version', 'forest-ctl', 'control plane'],
});

// The control plane's own machine as a server: the host installing its agent, live.
registerServerSections({ id: 'controlplane.local-server', order: 10, permission: 'controlplane.update', component: LocalServerCard });
