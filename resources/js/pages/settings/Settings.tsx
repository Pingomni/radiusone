import { SettingsLinkNav } from '@/components/settings';
import AppLayout from '@/layouts/AppLayout';
import { BackupsTab } from '@/settings/BackupsTab';
import { BrandingTab } from '@/settings/BrandingTab';
import { ContractsTab } from '@/settings/ContractsTab';
import { DocumentsTab } from '@/settings/DocumentsTab';
import { PayTab } from '@/settings/PayTab';
import { DomainTab } from '@/settings/DomainTab';
import { FirewallTab } from '@/settings/FirewallTab';
import { LicenseTab } from '@/settings/LicenseTab';
import { NotificationsTab } from '@/settings/NotificationsTab';
import { OverviewTab } from '@/settings/OverviewTab';
import { RegionalTab } from '@/settings/RegionalTab';
import { RetentionTab } from '@/settings/RetentionTab';
import { UsersTab } from '@/settings/UsersTab';
import type { Backups, Branding, ContractSettings, Documents, PaySettings, PortalDomain, Firewall, License, Notifications, Operator, Overview, Regional, Retention, SoftwareUpdate } from '@/settings/types';

export default function Settings({ tab, overview, update, users, usersSummary, roleDescriptions, branding, notifications, documents, contracts, pay, regional, retention, backups, domain, firewall, license }: {
    tab: 'overview' | 'users' | 'notifications' | 'branding' | 'documents' | 'contracts' | 'pay' | 'regional' | 'retention' | 'backups' | 'domain' | 'firewall' | 'license';
    overview: Overview;
    update: SoftwareUpdate | null;
    users: Operator[] | null;
    usersSummary: { enabled: number; total: number };
    roleDescriptions: { role: string; description: string }[];
    branding: Branding;
    notifications: Notifications | null;
    documents: Documents | null;
    contracts: ContractSettings | null;
    pay: PaySettings | null;
    regional: Regional | null;
    retention: Retention | null;
    backups: Backups | null;
    domain: PortalDomain | null;
    firewall: Firewall | null;
    license: License | null;
}) {
    return (
        <AppLayout title="Settings">
            <div className="settings-console">
                <SettingsLinkNav active={tab} />
                <div className="settings-menu-body">
                    {tab === 'overview' && <OverviewTab overview={overview} usersSummary={usersSummary} branding={branding} update={update} />}
                    {tab === 'users' && <UsersTab users={users} usersSummary={usersSummary} roleDescriptions={roleDescriptions} />}
                    {tab === 'notifications' && notifications && <NotificationsTab n={notifications} />}
                    {tab === 'branding' && <BrandingTab branding={branding} />}
                    {tab === 'documents' && documents && <DocumentsTab d={documents} />}
                    {tab === 'contracts' && contracts && <ContractsTab c={contracts} />}
                    {tab === 'pay' && pay && <PayTab p={pay} />}
                    {tab === 'regional' && regional && <RegionalTab r={regional} />}
                    {tab === 'retention' && retention && <RetentionTab r={retention} />}
                    {tab === 'backups' && backups && <BackupsTab b={backups} />}
                    {tab === 'domain' && domain && <DomainTab d={domain} />}
                    {tab === 'firewall' && firewall && <FirewallTab f={firewall} />}
                    {tab === 'license' && license && <LicenseTab l={license} />}
                </div>
            </div>
        </AppLayout>
    );
}
